# ADR-0014：月结与订单并发互斥、更正/回滚失败关闭与报表缓存一致性

- 状态：Accepted
- 日期：2026-12-22
- 关联：[ADR-0010](0010-formal-order-facts-and-bd-commission-history.md)、[ADR-0011](0011-order-registration-and-monthly-settlement-closure.md)、[ADR-0013](0013-order-date-contract-lifecycle-snapshot-and-recovery.md)
- 边界：本 ADR 不新增数据库表或 migration，不改变快照、权限、业务日期和直客提成模型；只补充并发写路径的事务互斥、已锁定财务事实的失败关闭、历史导入回滚保护、到院记录并发锁、登记时间查询的会话时区无关性以及报表缓存失效时机。

## 背景

第三轮专项审查确认以下生产风险：

1. 月结生成/刷新读取订单和提成时没有与订单登记、更正、回退、恢复、作废、删除、导入和导入回滚共享互斥；订单写入也只在自身行锁内推进。并发时可能出现月结读取旧金额、回退后月结仍包含已撤销提成、刷新覆盖刚提交的更正等不一致。
2. 普通订单更正路径 `updatePending` 只检查结算锁定，没有阻止已进入已审核/已确认 BD 季度或已有 BD 调整的订单做金额、消费日期更正；BD 服务本身会把 reviewed 季度写成调整目标，连续两次更正还会重复冲销原始季度。
3. 历史导入回滚只检查“导入后是否被修改”和月结批次成员，实际删除前没有检查已审核/已结清/已付款/已对账、结算明细/差额/BD/快照/提醒/直客提成引用；导入时状态即为 paid/reconciled 且未修改、未被月结批次引用的账单可被直接删除。
4. 同一到院的回退、恢复、追加登记和首次完成在读取“有效完成订单集合”时没有统一到院记录锁，两个事务可能同时看到旧集合并留下过期或重复提醒。
5. `completed_at` 是 `timestamptz`；登记时间模式的日期边界和时段过滤使用了直接比较/`::time`，会随 PostgreSQL 会话时区在 UTC 与 Asia/Shanghai 之间漂移，且展示/排序/导出口径不一致。
6. 报表缓存版本在写路径中立即递增；在嵌套事务或外层事务回滚时，缓存版本已经改变而业务数据未提交；历史导入提交/回滚也没有使报表缓存失效。

## 决策

### 1. 代理商 + 消费月事务互斥

新增共享基础设施 `App\Infrastructure\Concurrency\SettlementPeriodLock`，以 PostgreSQL 事务级 advisory lock 作为应用层互斥键：

- 键格式：`gn:settlement-period:agent:{agentId}:month:{YYYY-MM}`，月份按 `Asia/Shanghai` 业务月。
- 必须在数据库事务内调用；锁随事务提交或回滚自动释放，不新增锁表。
- 多个月份/范围操作先去重并按字符串排序后一次性获取，避免跨月更正、跨月恢复和跨期结算互相死锁。
- 订单侧统一通过 `OrderPeriodLock` 接入：登记、完成、`updatePending`、回退、作废、删除、恢复、`completeExisting`、`restoreCompletion` 都在读取或写入订单/提成前获取涉及的月份键；跨月改期同时锁旧月和新月，恢复同时锁当前月、快照原月和输入新月。
- 结算侧在 `SettlementGenerator`、`SettlementWorkflow`（刷新、审批、结清、状态更正、驳回、恢复）及 `DatabaseDailyCommissionGateway` 的写入路径中，先获取涉及的代理商+期间月份键，再获取 run/member/settlement/adjustment/commission 行锁并重读业务状态；`SettlementCalculationService` 的只读预览不强制持锁。
- 历史导入提交和回滚以批次行为根锁，再按批次涉及月份排序获取期间键；提交与回滚使用相同顺序。导入行级 upsert 仍由数据所有者网关校验并写表。
- 同一到院操作在获取期间锁和订单行锁后，统一切换到到院记录行锁（`appointments FOR UPDATE`）：`register`、`rollbackCompleted`、`voidCompleted`、`deleteWithEffects`、`completeExisting`、`restoreCompletion` 以及 `updatePending` 改消费日后的提醒重排。到院行锁先于 `validCompletedOrdersForAppointment` 判定，保证 0→1/1→多/多→1/1→0 的客户、预约和提醒决策串行化。

### 2. 已锁定财务事实失败关闭

- `updatePending` 在 completed 代理商订单发生金额或消费日期等财务字段变化时，读取 `lifecycleLockFacts`；只要 `bd_locked`（BD 明细处于 reviewed/confirmed 或已有 BD 调整）即抛 `order_lifecycle.errors.bd_locked`，不写订单、提成或 BD 调整。纯备注、翻译、项目描述等非财务字段仍允许修改。
- `BdQuarterlyCommissionService::onOrderCorrected` 在事务内执行：先检查该订单已有任意 BD 调整则拒绝（防止连续更正重复冲销）；锁定该订单明细所属全部季度并重读状态；仅 confirmed 来源参与自动冲销，仅有 reviewed 来源时保持 no-op，多个 confirmed 或 confirmed/reviewed 混合来源时抛 `correction_source_ambiguous`；目标季度只选择 draft/generated，跳过 reviewed 与 confirmed；写入前再次检查已有调整。
- `addAdjustment` 对 reviewed 和 confirmed 季度统一拒绝（`period_locked`），与“已审核/已确认季度不可重算、调整或修改”一致；生成态人工调整保持可用。UI 仅在 draft/generated 展示人工调整表单。
- 已审核/已确认 BD 季度、已有 BD 调整、已进入月结的订单仍不允许通过生命周期动作或普通更正绕过；跨季度更正的既有算法缺口不由本次自动重写，继续以只读盘点/人工处理为边界。

### 3. 历史导入回滚保护与并发批次锁

- `DatabaseSettlementImportGateway::rollbackBlockers` 与 `DatabaseOrderImportGateway::rollbackBlockers` 统一覆盖：导入后修改、月结批次/月结明细引用、结算调整、状态为 reviewed/confirmed（BD 明细所在季度）或已付款/已结清/已对账的结算、BD 明细或调整、生命周期快照、提醒、直客提成等引用；是否“导入时即为 paid/reconciled”不影响检查，未修改且无月结批次引用的此类账单同样阻断。
- `deleteImportedByBatch` 在实际删除前再次执行相同的财务与引用保护，不依赖预检查结果；预检和删除都失败关闭。
- `ImportBatchRollback::rollback` 在事务内先 `lockForUpdate` 批次行并重读状态、回滚窗口和 `completed_at`，再获取期间锁、聚合 blockers、执行删除和状态更新；并发回滚只有一个成功，另一个重读后得到明确“已过回滚窗口或状态已改变”错误。

### 4. 登记时间查询会话时区无关

- `DatabaseReportOrderReader` 的 `datetime` 精度登记时间继续按存量 UTC 墙钟解释：展示、排序、日期边界、时段过滤和导出统一使用 `(completed_at AT TIME ZONE 'UTC')` 表达式（时段使用 `(completed_at AT TIME ZONE 'UTC')::time`），不再把无时区字符串直接绑定到 `timestamptz` 或使用会话相关的 `completed_at::time`。
- `created_at` 保持无时区 timestamp 语义；`occurred_on` 统计和直客费率选择逻辑不因本次查询修复改变；历史 `completed_at` 不做批量改写。

### 5. 报表缓存只在最外层提交后失效

- `ReportDataVersion::bumpAfterCommit()`：事务层级为 0 时立即 `bump()`；否则通过当前连接的 `afterCommit` 注册。嵌套 savepoint 回滚会丢弃回调，内层提交延迟到最外层提交，最外层回滚不执行。
- 所有业务写路径的 `ReportDataVersion::bump()` 改为 `bumpAfterCommit()`；历史导入提交、回滚成功后同样递增版本。
- `bump()` 内部继续捕获 Redis/缓存异常并记录 warning，缓存不可用不使已提交业务事务失败或回滚；报表读取继续以 TTL 与基础版本兜底。

## 理由

- advisory lock 不需要新表、不改变历史数据，且对多进程/多实例同时生效；排序取键可避免跨月操作之间的环等待。相比仅依赖行锁，提前获取代理商+消费月键能在读取订单集合前建立一致边界，满足月结“读取一致快照”的要求。
- 已审核/已确认季度和已调整订单涉及人工核对与跨期归属，自动重算或重复冲销会破坏财务可追溯性；失败关闭比“尽量写入”更安全，非财务编辑不受影响。
- 导入回滚是不可逆删除；在预检和实际删除两层都检查状态与引用，避免并发或遗漏导致已付款/已对账账单被删除。
- 报表缓存版本递增放在最外层提交后，避免回滚事务污染缓存；缓存异常不影响业务提交，保持既有“缓存失效失败不阻断业务”的可用性取舍。

## 后果

- 所有写路径依赖 PostgreSQL advisory lock；应用层锁要求跨进程访问同一 PostgreSQL 数据库，不支持跨数据库或非 PostgreSQL 部署。锁不替代业务行锁/版本校验与唯一约束，只补齐读集合前的一致性边界。
- 跨月改期、恢复和跨期结算会同时持有多个键；同一事务中锁键按字符串排序。导入以批次行锁为根锁，提交/回滚之间保持一致顺序。
- 已 reviewed/confirmed 季度或已有 BD 调整的订单更正会返回明确错误，需要先走 BD 季度人工处理/核对；多个 confirmed 来源等历史异常会要求人工处理，不会自动猜测。
- 历史导入回滚的阻断范围扩大，某些旧批次可能不再能在 24 小时窗口内一键回滚，需要按提示人工解除引用或走人工核对；这是有意的安全取舍。
- 报表查询不再随会话时区漂移；若未来统一改写历史 `completed_at` 或迁移数据库会话时区，仍需另立 ADR、只读盘点和写入批准。
- 报表缓存失效延迟到提交后；在事务提交前读取到的仍是旧版本（符合隔离语义）。Redis 持续不可用时版本不递增，依赖 TTL 兜底。

## 验证

- 新增/扩展测试：`BdQuarterlyCommissionTest`、`OrderRecoveryTest`、`DataImportCommitTest`、`DataImportRollbackTest`、`DataImportConcurrencyTest`、`SettlementOrderConcurrencyTest`、`OrderSettlementConcurrencyTest`、`OrderAppointmentConcurrencyTest`、`ReportRegistrationTimezoneTest`、`ReportDataVersionTransactionTest`；并在修复前以基线实现复现失败（FIX-01/04/05 已实际回退实现验证失败，FIX-02/03 由独立 PDO 并发测试验证）。
- 并发测试使用独立 PostgreSQL 连接/子进程，覆盖月结与订单写互斥、并发导入回滚、到院回滚/恢复/追加/首次完成锁超时和真实并发场景；不依赖单连接顺序调用的“伪并发”。
- 完整门禁：`docker compose exec app composer ci:check`（含 PHPUnit、Pint、PHPStan、文档与模块边界检查）与 `docker compose exec vite npm run build`；UAT/生产部署前按[上线手册](../operations/order-lifecycle-date-rollout.md)执行只读盘点和备份。
