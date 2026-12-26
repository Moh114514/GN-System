# ADR-0013：经营日期合同、订单生命周期快照与原单恢复

- 状态：Accepted
- 日期：2026-12-22
- 关联：[ADR-0010](0010-formal-order-facts-and-bd-commission-history.md)、[ADR-0011](0011-order-registration-and-monthly-settlement-closure.md)、[ADR-0012](0012-scoped-rbac-and-system-execution.md)
- 边界：本 ADR 保留 ADR-0011 的登记费率规则、登记提交键与既有账单/差额不可改写约束；只更新 ADR-0010 中“`pending -> completed` 只由机构回传触发”的入口边界，以及回退/删除/恢复的实现方式。历史 `completed_at` 存储值不做批量改写。

## 背景

跨月补录时，订单的 `occurred_on`（消费日）、`created_at`（记录创建日）与 `completed_at`（首次正式登记时点）被不同报表混用，导致经营总览、趋势、排名、复购和部分搜索/导出仍按登记月归属，而机构销售额、月结和 BD 已经按消费日归属。历史导入把消费日上海零点合成为 `completed_at`，而新登记写入真实登记时刻；本机 PostgreSQL 会话时区为 UTC，使 `completed_at` 的历史值同时存在“上海零点形态”和“上海墙钟形态”。如果直接把八小时差写回数据库，会改写直客费率、提醒、审计和历史财务的环境事实，因此不能在本次修复中静默改库。

同时，已完成订单的受控回退只清空日期并删除/作废提成，没有完整快照；重新完成会生成新订单或按新时间重算，原订单 ID、原首次登记时间、原直客费率和原归属无法可靠恢复。删除只能对已取消订单执行，误录订单需要多次业务提交；提醒在人工取消后会被每分钟调度器重新激活，回退取消也会丢失“已发送”事实；已进入月结、已付款或 BD 已确认季度的订单需要在服务端统一阻断破坏性动作。

## 决策

### 1. 经营日期合同

1. `occurred_on` 是消费业务日期，是经营报表、面板统计、机构销售额、月结取单、BD 季度归属和直客术后提醒的默认归属依据；`status=completed`、`record_status=active`、`deleted_at IS NULL` 是有效订单的统一前提，统计口径还要求 `occurred_on IS NOT NULL`。
2. `created_at` 表示记录创建日期；`completed_at` 表示首次正式登记时点，用于直客提成费率选择（继续按原规则以首次登记时间匹配费率，不改按消费日选费率），正常更正不得改写它。`completed_on` 为历史日期列，保留双写兼容。
3. 多维查询、全局搜索、保存查询、排队/同步导出统一增加 `date_field` 白名单：`occurred_on | created_at | completed_at`，默认 `occurred_on`。日期范围按 `Asia/Shanghai` 自然日；`occurred_on` 为纯日期，拒绝时段条件。旧页面链接、无版本保存查询与旧排队导出（缺少 `date_field` 且含 `completed_from/completed_to`）按 `completed_at` 登记口径解释；新快照写入口径版本 `_date_contract_version=2` 与时区，避免旧条件被静默改义。
4. 历史 `completed_at` 混合存储不通过改库处理：`completion_precision=date` 的登记日期按其 `completed_on`/`occurred_on` 日期解释，只显示日期，不伪装成准确时刻，也不参与精确小时筛选；`completion_precision=datetime` 的原始墙钟按上海本地登记时刻解释，查询、排序、显示和导出不再二次加八小时。`created_at` 按现有上海本地时间戳存取。该解释写入字段字典；若目标环境未来要统一 PostgreSQL 时区与历史 `completed_at`，必须另立 ADR、只读盘点并取得生产写入批准。
5. 看板总览的营收、成交、月趋势、代理商销售排名、复购和推广费月份映射改用 `occurred_on`；机构销售额保持既有 `occurred_on` 口径。直客提成看板仍按首次登记时点/登记月统计。待结算与月结进度继续是截至日/批次口径，不因消费日改动重算已生成账单。看板下钻链接显式携带消费日口径。
6. 缺消费日的已完成有效订单不按登记日静默补值：默认消费日口径不纳入统计；登记时间模式可列出并标记缺失；看板快照与只读核查单列数量、金额和有权查看的订单 ID。

### 2. 生命周期操作账本与快照

1. 新增 `order_lifecycle_snapshots` 表，同时承担操作账本和快照：`operation_id` 唯一、`payload_hash` 防同键异载荷、按订单/版本检索、`restored_from_snapshot_id` 唯一防止同一快照被重复消费；`down()` 在存在任何操作记录时拒绝回滚。快照只保存恢复和审计必要的订单、明细、凭证摘要、到院、提成、结算/BD 引用与提醒摘要，不保存凭证二进制或客户敏感信息。
2. 每个写动作传入 `expectedVersion`（沿用规范化后的 `orders.updated_at`，写入时单调递增）和 `request_id`；服务端在锁订单后先按操作键重放，再校验版本、权限、财务锁定和关联事实。Livewire 不得由客户端指定操作人、费率、首次登记时间或绕过恢复校验。
3. 新增动作：`completeExisting`（待完成首次确认）、`restoreCompletion`（原单恢复，覆盖待完成与回收站“恢复并恢复原状态”）、`voidCompleted`（作废一次提交）、`deleteWithEffects`（任意未删状态一次删除）。旧 `rollbackCompleted` 改为先写快照再清理，`restore` 保持“恢复为已取消”的兼容语义，不自动计佣；回收站“恢复并恢复原状态”才消费快照。
4. 原单恢复保持原订单 ID、客户、机构、来源、原始回传文件/凭证、首次登记时间与 `completion_precision`；原消费日、原金额/明细、原负责人、直客原费率和规则依据、代理原提成快照均按快照恢复。未修改的待完成单走 `restoreCompletion`；编辑过金额/日期/明细的待完成单不得被无提示覆盖，需走重新确认路径并保留首次登记时间；直客恢复不得按当前配置或消费日静默重算费率，原快照缺失或不一致时阻断并提示人工核对。
5. 作废/删除已完成订单沿用“先撤销完成”的财务效果；默认恢复为已取消、不重新计提。删除/作废/恢复在一个事务中完成状态、提成、提醒、审计与操作行；任一步失败全部回滚，外部通知和缓存失效在提交后处理。
6. 权限区分 `*.orders.complete` 与 `*.orders.restore_completion`；`rollback_completed`、`cancel`、`delete`、`restore`、`reopen`、`correct` 仍按既有作用域校验。作废/删除已完成分别要求组合权限（如 `rollback_completed + cancel`、`delete` 视原状态）；回收站恢复原状态要求 `restore + reopen + restore_completion`，财务字段有变化时再要求 `correct`。新权限默认不向普通角色批量授予，超级管理员按既有系统身份拥有全部权限。

### 3. 财务与到院/提醒防线

1. 任意状态 `settlement_items` 引用、`settlement_adjustments` 引用、或 `reviewed/confirmed` 的 BD 季度明细/已有 BD 调整，服务端阻断回退、作废、删除与恢复；不能用超管绕过。已结算/已付款/已对账账单保持原样，已付款代理商订单更正继续只追加差额记录，并同时要求 `settlements.paid_orders.correct` 与超级管理员身份。
2. 直客提成保持按首次登记时点选费率；恢复时保留原负责人、原首次时刻和经验证的历史费率，新建一条可追溯的 `active` 记录，旧 `voided` 记录留存。直客金额计算统一半入取整（`HALF_UP`）；已有 `active` 记录先校验基数、费率、金额和归属；在只读盘点确认无重复后增加 PostgreSQL 部分唯一索引（`WHERE status='active'`），有重复时迁移阻断，不自动清洗。
3. 代理商恢复按快照重建推广费；消费日改变时按新消费日匹配有效政策/归属，仅金额改变且日期未变时沿用原快照费率。已确认/已审核或已有调整的 BD 季度不通过生命周期动作产生冲销；BD 跨季度更正的既有独立缺口不在本次自动修复，保留为已知风险并在只读核查中输出。
4. 到院与提醒以“本次到院的有效完成订单数”处理：0→1 补齐客户成交、预约完成与预约提醒取消，并生成/复活一套直客术后 7/30 天提醒；1→多或多→1 不重复变更客户，保留一套提醒并重挂到仍有效的直客订单；1→0 不自动改回客户/预约事实，只撤销该单触发且未完成的提醒并保留真实到院记录。
5. 人工取消的提醒不被调度器复活；只有因订单回退/作废/删除取消且到期时间仍为未来的提醒才可在原单恢复后重新激活；已完成不重开，已过期不补发，已发送事实保持 `sent` 不重复推送。无到院历史订单按订单键去重，禁止仅按客户和日期自动合并；同一到院多单消费日冲突时不自动重排/取消提醒，转只读异常核对。
6. 提醒中心、历史与订单详情显示真实状态（待处理、已完成、已关闭、已延期、已转交、未知），取消原因与回退备注继续可见，不再把取消/延后/转交显示为待处理。

### 4. 缓存、导出与发布

1. 看板缓存键包含数据版本、权限指纹、区间与业务截至日；缓存值保持语言无关，翻译在展示/导出投影层完成，因此不把语言作为缓存维度。订单登记、更正、回退、恢复、删除、提成/结算写入成功后递增共享报表数据版本，失败不回滚业务但依赖 TTL 兜底；不全局清缓存。
2. 看板导出使用当前版本快照，历史已生成文件保留原样；排队/同步查询导出记录口径版本、时区与筛选模式，旧任务按无版本登记口径稳定解释。报表页面、计数、分页、导出共用同一查询 DTO 与读取器。
3. 生命周期恢复与组合动作由 `ORDER_LIFECYCLE_RECOVERY_ENABLED`、`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` 分阶段控制，默认关闭；发布时先启用报表，再开放恢复，最后开放作废/删除原状态。旧取消/重开/已取消删除/已取消恢复保持可用。关闭开关时服务端拒绝新动作，页面按动作可用性隐藏/说明。
4. 历史异常与 `#339` 类无快照回退先使用只读 `orders:inspect-recovery` 核对审计、凭证、提成、到院、提醒和重录嫌疑；该命令不写任何表。存量恢复写操作不在本次自动执行，需按只读分类由有权限人员逐单确认。机构回传指定待完成原单（P2 可选）不在本次范围，旧模板仍按原契约处理并提示重复风险。

## 理由

- 用消费日承载经营/月结/BD/提醒，保留首次登记时点承载直客费率，能同时满足跨月补录归期和历史费率不变。
- 不改写历史 `completed_at` 避免生产数据写入、直客费率漂移和审计失真；以精度感知的查询/显示统一口径，风险可控，并保留后续单独治理时区的空间。
- 原单恢复必须保留原 ID 和完整依据；把操作键、版本、快照与恢复消费放在同一持久化账本，才能在重复点击、网络重试、并发恢复和“先回退再编辑”之间可靠判定。
- 已结算/已付款/BD 已封季度优先阻断而非自动冲销，避免在缺少完整反结算流程时制造重复调整；旧账单和历史审计保持可追溯。
- 分期开关与只读先行符合当前发布流程，避免新增入口在 UAT 未验收前直接扩大生产写面。

## 后果

- 新增 `2026_12_22_000100_add_order_lifecycle_snapshots.php` 与 `2026_12_22_000200_add_direct_order_commission_active_unique_index.php` 两个增量 migration；不改旧 migration、不清空旧列。新表有事实后禁止直接回滚；直客唯一索引迁移遇到重复 active 时阻断，需先人工核对。
- `orders` 新增动作服务端校验结算/BD 锁定；`OrderLifecycleGateway`、`OrderFinancialReader`、`DirectOrderCommissionGateway`、`DailyCommissionGateway`、提醒网关与订单页接口扩展。跨模块仍只通过 Application Contracts/Data 协作，不引入领域事件总线。
- 订单详情页移除通用状态下拉，改为按状态与可用动作展示；新增原因码、影响预览、凭证补充、恢复预览与回收站“恢复原状态”。旧 `changeStatus` 仅作为兼容入口保留。
- 旧 URL、旧保存查询与旧排队导出按登记模式解释并可见提示；新旧口径不会在同一导出中混合。历史 `completed_at` 的时区/精度差异仍是已知环境事实，字段字典与只读核查需明确标注。
- 多语言仅仓库现有 `zh_CN`/`ko_KR`；方案中的“英文”不适用于当前仓库，本次不新增语言。

## 验证

- 新增 `OrderRecoveryTest`（含 L01–L04 回滚/恢复/作废/删除/锁定）、`OrderLifecycleAccessTest`、`OrderRecoveryInspectorTest`、`OrderLifecycleFinanceTest`、`OrderDetailActionsTest`、`ReportDateConsistencyTest`、`ReportCacheInvalidationTest`，并更新 `OrderManagementTest`、`PhaseSixReportingConfigurationTest`、`PhaseFiveReminderTest`、`DashboardTest`、`DirectCustomerOrderCommissionTest` 等；权限与文案由 `PermissionCatalogTest`、`LocalizationCompletenessTest` 及 `OrderLifecycleAccessTest`/`OrderDetailActionsTest` 覆盖。L07/L08/L09 等用例合并在上述生命周期测试文件中，未单独建立 `OrderLifecycleActionsTest`/`OrderReminderLifecycleTest`/`PermissionBaselineTest`。
- 本机完整门禁：`docker compose exec app composer ci:check`（测试预检、文档、Pint、PHPStan、模块边界、完整 PHPUnit）与 `docker compose exec vite npm run build`。
- UAT/生产前：先备份数据库与私有文件并验证可还原；只读执行 `php artisan app:business-anomalies` 与 `php artisan orders:inspect-recovery --order=<ID>`，核对历史重复 active、回退无快照、BD/结算占用和缺消费日清单；再按[上线手册](../operations/order-lifecycle-date-rollout.md)迁移、分阶段开启开关并验收。本机验证不等同于 UAT/生产已验证。
