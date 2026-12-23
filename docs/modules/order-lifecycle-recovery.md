# 订单生命周期动作、快照与原单恢复

本文描述 2026-12-22 至 2026-12-23 的订单生命周期能力：第三轮见
[ADR-0013](../adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)、
[ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)；第四轮“未结算订单状态自由更正”见
[ADR-0015](../adr/0015-unsettled-order-status-transition.md) 与下文顶部小节。代码和自动化测试在
`feature/order-lifecycle-date-consistency` 分支；第四轮本机实现与完整门禁已通过（916 passed/10,702 assertions；详见[项目状态](../project-status.md)顶部），
UAT/Production 尚未部署、未验收。

## 2026-12-23 未结算订单状态自由更正（第四轮，本机分支，未发布）

本节是 [ADR-0015](../adr/0015-unsettled-order-status-transition.md) 的模块口径，补充并优先于下文第三轮描述中被覆盖的部分
（尤其是财务守卫范围、动作状态前提、权限组合与“已知限制”）；快照表、动作账本、并发锁、提醒与报表口径仍按 ADR-0013/0014。

### 六方向统一入口与动作矩阵

订单详情页提供统一“更改订单状态”面板；服务端由 `OrderStatusTransitionService`（输入 `OrderStatusChangeData`）编排六方向并映射到
`OrderLifecycleGateway` 的既有动作，`OrderStatusGuard`/`OrderLifecycleActionEvaluator` 统一判断可用性与阻断，`OrderStatusTransitionService::panel()`/
`OrderManagementWorkspace::statusTransitionPanel()` 提供预览与目标可用性。写操作仍只经 `OrderLifecycleGateway`，不直接改 `orders.status`：

| 原状态 → 目标 | 复用动作 | 权限（`offline`/`direct` 前缀） | 开关 | 说明 |
|---|---|---|---|---|
| `pending → completed` | `complete_existing` | 首次确认（无快照）用 `orders.complete`；有快照重新确认用 `orders.restore_completion`（不要求 `orders.complete`）；缺/补凭证叠加 `order_evidence.upload`；重新确认财务字段变化叠加 `orders.correct` | 恢复开关 | 无快照走首次确认；有回退快照走重新确认；旧审计无快照阻断 |
| `pending → cancelled` | `cancel` | `orders.cancel` | 无 | 受严格未结算守卫 |
| `completed → pending` | `rollback_completed` | `orders.rollback_completed` | 恢复开关 | 受严格未结算守卫 + 回退前可恢复性校验；先快照后清理 |
| `completed → cancelled` | `void_completed` | `orders.rollback_completed` + `orders.cancel` | 恢复 + 组合开关 | 同上；写快照并置 cancelled，不物理删除 |
| `cancelled → pending` | `reopen` | `orders.reopen` | 无 | 受严格未结算守卫；保留快照 |
| `cancelled → completed` | 一步完成：按历史分类/差异选 `complete_existing` 或 `restore_completion` | 均需 `orders.reopen`：首次确认（无快照）用 `orders.complete`；无业务差异且已有凭证的快照恢复用 `orders.restore_completion`；有快照的重新确认也用 `orders.restore_completion`（+ 财务差异 `orders.correct`、缺/补凭证 `order_evidence.upload`） | 恢复开关 | 同一事务、一次版本推进，不暴露 `pending` 中间态；有快照且无业务差异（仅预约关联修复不算差异）且已有凭证→快照恢复，否则重新确认；旧审计无快照阻断 |

- 六方向只用于未删除的 `pending/completed/cancelled` 有效订单；同状态不是转换方向；回收站 `restore`（恢复为 cancelled）、
  `restore_original`（恢复原完成状态）与删除已完成继续走既有入口，同样受严格未结算守卫约束。
- 旧动作接口与旧 `changeStatus` 仅作兼容转发，不能绕过评估器、权限、版本、幂等与财务/可恢复性校验。
- `cancelled → completed` 由服务端按历史分类与快照差异/凭证自动选路径；操作者不能手动选择路径、把“旧审计无快照”走成首次完成，也不能覆盖原首次登记时间或原直客费率。

### 严格未结算守卫（所有方向）

以下任一引用存在即锁定，六方向与删除/恢复均阻断，超级管理员不能绕过：

- 任意状态 `settlement_items` 通过 `order_commissions` 引用订单，**含草稿月结明细**及待审核/已生成/已审核/已付款/已对账等全部状态；
- 任意 `settlement_adjustments` 以该订单或该订单提成为来源；
- `bd_quarterly_commission_items` 位于 `reviewed`/`confirmed` 季度，或 `bd_commission_adjustments` 以该订单为来源。

阻断码：`order_in_settlement`、`bd_locked`。判定复用 `OrderFinancialReader::lifecycleLockFacts()`；需先在既有月结/BD 流程处理引用，
不得删明细/差额/调整或改表解除，也不自动冲销。关闭恢复/组合开关只停止新动作，不关闭严格未结算守卫；旧
`cancel`/`reopen`/`soft_delete`/`restore` 同样受它约束。

### 回退前可恢复性校验

`rollback_completed` 与 `void_completed` 在写入完成快照前必须通过（任一失败即不写快照、不改订单/提成/提醒/审计）：

- `appointment_missing`：当前订单关联或快照预约均无效，且本次未显式关联到有效到院记录；
- `first_registration_time_missing`：订单 `completed_at` 为空；
- `commission_snapshot_invalid`：直客必须恰好一条 `active` 且负责人/费率/订单金额/提成金额/规则快照自洽一致（金额核算兼容既有 `HALF_UP`
  与历史截断形态）；代理商订单必须有 `order_commissions` 且代理商/费率/金额/规则快照自洽；另保留 `duplicate_active_commission`；
- `order_items_amount_mismatch`：订单金额小于 1，或存在项目明细时订单金额与明细合计不一致。

通过后才允许生成快照并清理。`delete_with_effects` 删除已完成继续使用既有快照/撤销效果与严格未结算守卫；本轮可恢复性前置校验只加在
`rollback_completed`/`void_completed`，删除已完成不在该前置校验范围，其快照恢复仍按快照完整性与人工核查失败关闭。

### 历史完成事实三类

`OrderCompletionHistoryClassifier::classify()` 返回：`never_completed`（无未消费完成快照且无历史完成/回退/作废审计）、
`snapshot`（存在未消费完成快照）、`legacy_audit_no_snapshot`（审计显示历史完成/回退/作废但无快照；完成类审计含
`completed`/`completed_existing`/`reconfirmed`/`restored_completion`/`restored_original`/`voided`/`completion_rolled_back`/`corrected`
及 `created`/`updated`/`deleted` 中前后状态/回退标记为 completed 的记录，`appointment_associated`/`appointment_backfilled` 不算完成事实）。

- `never_completed` 的 `cancelled → completed` 走首次确认（`complete_existing`，权限 `orders.complete`）；`snapshot` 无业务差异且已有凭证走 `restore_completion`，
  有差异/缺凭证走 `complete_existing` 重新确认（权限均为 `orders.restore_completion`，来自 cancelled 均加 `orders.reopen`）；
  `legacy_audit_no_snapshot` 以 `legacy_completion_manual_review` 阻断，不自动完成/恢复，不套用当前日期/当前费率/`created_at`/客户档案到院时间。
- 旧审计无快照或待完成订单的旧回退事实由 `orders:inspect-recovery --order=<ID> [--json]` 只读核查（输出审计候选、缺失字段、阻断原因与
  既有 `A_RESTORABLE`/`B_NEEDS_REVIEW`/`C_BLOCKED` 分类及 `next_step`）；存量恢复写操作不自动执行。

### 无预约历史订单到院关联

`OrderStatusAppointmentService` 统一候选、有效性校验和关联/补录（`candidates()`/`validAppointmentForOrder()`/`associate()`）：

- 候选限同客户、同机构、`arrived/completed` 且 `arrived_at` 非空的到院记录；`occurred_on` 非空时只保留上海自然日到院日期等于消费日的候选；
  唯一候选由页面自动带入并需操作者确认，多候选必须显式选择（单选）；无候选不因日期相同自动关联。
- 无候选时由有权限人员提交**真实到院时间**补录并关联：
  - 显式 `appointmentId`：锁定并校验预约（存在、同客户、同机构、`arrived/completed`），无效/不存在/不匹配以 `orders.errors.appointment_not_found` 拒绝；
    若 `arrived_at` 为空则写入真实到院时间，已有 `arrived_at` 永不覆盖，随后关联订单。
  - 未显式给出 `appointmentId` 但给出 `arrivedAt`：先尝试当前关联的 `arrived/completed` 预约，否则同客户/同机构下唯一一条 `arrived/completed` 且 `arrived_at` 为空的预约；
    若没有可用既有记录（无记录、多条缺时间记录无法唯一确定），则**新建一条 `status=arrived` 的预约**（同客户/同机构，`arrived_at`/`scheduled_at`=提交的真实到院时间上海墙钟，
    `owner_id` 取订单负责人，缺失/无效时回退操作人，`notes`=原因）并关联订单——不再因无记录/多条缺时间记录拒绝补录。
  - 校验：到院时间非空、不晚于业务当前时间、消费日非空时上海自然日到院日等于消费日；禁止用客户档案最新 `arrived_at`、`created_at`、当前时间或推测时间充当事实；
    已有 `arrived_at` 永不覆盖（提交不同日期以 `orders.errors.legacy_arrival_locked` 拒绝）；未来/非法/日期不一致以 `legacy_arrival_invalid`/`occurred_on_arrival_mismatch` 拒绝。
- 禁止用客户档案最新 `arrived_at`、`created_at`、当前时间或推测时间充当到院事实。
- 关联/补录与状态动作同一事务、版本/幂等校验之后、锁订单与目标预约后执行；补录或改变关联要求非空原因；**既有预约补录/关联**写 `appointment_associated`
  （`orders.audit.appointment_associated`），**新建预约补录**写 `appointment_backfilled`（`orders.audit.appointment_backfilled`）；审计含操作者、原因、IP、
  前后 `appointment_id`/`arrived_at`、`created`/`backfilled`、消费日；直接更新 `orders.appointment_id` 而**不推进 `orders.updated_at`**；
  失败随动作回滚（新建预约一并回滚）；`appointmentId`/`appointmentArrivedAt` 纳入幂等载荷。
- 快照恢复优先快照内有效预约；快照缺/失效预约时允许当前/新关联的预约满足到院前提（仅预约关联修复不算业务差异，不触发重新确认；
  在两个有效预约之间改关联仍属业务变化）；原消费日/金额/费率/负责人仍按快照。
- 新登记/首次完成继续要求同客户同机构有效预约且到院日等于消费日，不因本服务放宽；补录/关联沿用现有订单/预约维护与动作权限/作用域，不新增权限键。
- 首次完成后若消费日为空且已有有效关联预约，可按到院日期推导消费日且必须等于到院日（`occurred_on_derived_from_arrival`）；有消费日但与到院日不一致仍拒绝。
  快照恢复时消费日按快照原消费日恢复；原消费日缺失且非快照恢复路径要求人工核查，不套用当前日期。

### 直客付款锁定缺口与最小保护（必读）

直客订单只有 `direct_order_commissions` 的 `active`/`voided` 提成记录，**没有付款/退款/对账/结算锁定模型**，也不进入 `settlement_items`；
系统无法知道提成是否已线下发放，`active` 不等于未付款、`voided` 不等于已追回。本轮最小保护：

- 回退/作废前的 `commission_snapshot_invalid`/`duplicate_active_commission` 校验；快照保留原负责人/费率/首次登记时间/规则；旧记录置 `voided`
  并保留 `voided_at`/`voided_by`/`void_reason`，恢复/重新确认新增 `active`，不物理删除提成、不突破每单一条 `active` 唯一索引；
- 存在结算/差额/BD 引用时统一未结算守卫照常阻断；直客提成本身不构成“未结算”阻断；
- 高风险权限 + 必填原因码/原因 + 统一“更改订单状态”面板顶部对直客订单显示 `data-test="status-direct-warning"` 与 `orders.detail.direct_payment_gap_title/hint`
  （zh/ko：无法判断是否已线下发放、先与财务确认、旧记录置 `voided`/恢复按原快照重建 `active`、已发放需人工追回或核对；UI 测试断言）+ 审计；
  **残余风险**：旧 `action-preview` 与 `OrderEdit` 尚未显示同一提示，后续统一或引导使用统一面板。
- 上线前按[上线手册](../operations/order-lifecycle-date-rollout.md)第四轮盘点 SQL 输出直客 active/voided 台账交财务核对；`orders:inspect-recovery`
  与 `app:business-anomalies` 的直客提成/重复 active 只读项继续使用；系统不自动追回、不自动以线下付款事实锁单。
- **完整付款状态机、付款/退款/对账流水、外部支付集成与自动追回不在本轮范围，必须另立 ADR；不得把本轮最小保护表述为已实现直客付款锁定。**

### 权限方案 A 与快捷组合

- 复用五个既有权限键（`orders.complete`、`orders.rollback_completed`、`orders.cancel`、`orders.reopen`、`orders.restore_completion`），
  不新增“更改状态”总权限；各方向所需组合见上表。**权限矩阵**：首次确认只要求 `orders.complete`；有快照重新确认/快照恢复要求 `orders.restore_completion`（**不要求 `orders.complete`**）；
  来自 `cancelled` 的完成路径均追加 `orders.reopen`；重新确认财务字段变化加 `orders.correct`；缺/补凭证加 `order_evidence.upload`；作用域校验仍按负责人/代理商/业务组/组织读取与既有 `requires`。
- 角色权限页在“未结算订单状态管理”下新增“线下订单（offline）”与“直客订单（direct）”两组快捷勾选：勾选批量选中该 prefix 五项，取消仅移除五项及其 scope 草稿，
  不改变其它权限；已选组合键在其允许范围内保留原 scope，否则复用同 prefix 已选订单 scope，无可复用则取该权限允许的最低范围（优先 `own`），
  不默认扩大 `group`/`organization_read`；仅当前账号可编辑范围覆盖全部五键时启用（高风险键通常仅超级管理员可批量选择），不可用/只读时禁用并提示；
  添加/移除仍通过既有权限预览、保存与高风险校验/审计，不绕过 `PermissionManagementGateway`，非管理员不可操作；新增 zh_CN/ko_KR 文案。
- 权限快捷组合不替代功能开关，也不自动授予角色；授权后仍受恢复/组合开关与财务守卫约束。

### UI、并发、开关与缓存

- 订单详情页新增统一“更改订单状态”面板（`data-test="status-transition-panel"`）作为六方向主入口：展示当前状态与其余两个目标状态、锁定阻断；
  对直客订单在面板顶部显示 `status-direct-warning` 直客付款锁定提示（见上节）；
  选择目标后展示预览（前后状态、将执行动作/路径、财务/BD 阻断、直客提成与线下发放提示、快照/恢复路径、到院候选/补录、凭证/消费日与所需输入），
  填写原因码/原因并确认后一次提交；未选择目标时旧按动作按钮/预览保留兼容（选中目标后旧按钮区隐藏）；`forbidden` 不泄露财务摘要，
  `feature_disabled` 优先；旧动作接口走同一服务/守卫。
- 六方向由 `OrderStatusTransitionService::changeStatus()` 编排，继续走 `OrderPeriodLock`（代理商+消费月，跨月/恢复按排序键）+ 订单行锁 + 到院记录行锁 +
  `expectedVersion` + `requestId` 幂等（载荷含预约参数）；`cancelled → completed` 同事务一次版本推进、不产生可见 `pending` 提交；失败全部回滚。
- 不新增开关：沿用 `ORDER_LIFECYCLE_RECOVERY_ENABLED` 与 `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（默认 `false`）；
  `cancel`/`reopen` 仍不需要开关。写成功后继续 `ReportDataVersion::bumpAfterCommit()` 在最外层提交后失效报表缓存，不新增缓存键、不直接清缓存。
- 本轮不新增 migration/表/列/环境变量/依赖/权限键，仅新增/调整服务、权限页快捷组合、页面入口、中韩文案与测试；第四轮新增/调整测试与完整本机门禁已通过
  （`ci:check` exit 0：916 passed/10,702 assertions；`npm run build` exit 0：597 modules；详见[项目状态](../project-status.md)顶部），UAT/Production 未验证。

## 1. 开关与权限

| 配置 | 环境变量 | 默认 | 控制范围 |
|---|---|---|---|
| `order_lifecycle.recovery_enabled` | `ORDER_LIFECYCLE_RECOVERY_ENABLED` | `false` | `rollback_completed`、`complete_existing`、`restore_completion`、`restore_original`；`void_completed` / 删除已完成订单也要求它 |
| `order_lifecycle.combined_actions_enabled` | `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` | `false` | `void_completed`、`delete_with_effects`（任意未删状态一次删除） |

- 旧 `cancel`、`reopen`、`soft_delete`、`restore` 不需要上述开关，保持兼容；`restore` 仍只恢复为已取消、不自动计佣。
- 新增权限键（高/中风险，默认不批量授予普通角色）：`*.orders.complete`、`*.orders.restore_completion`；旧 `rollback_completed`、`cancel`、`delete`、`restore`、`reopen`、`correct` 继续按原作用域校验。
- 组合动作权限：`void_completed` 需 `rollback_completed + cancel`；`delete_with_effects` 按原状态需 `rollback_completed + cancel + delete`（completed）、`cancel + delete`（pending）或 `delete`（cancelled）；`restore_original` 需 `restore + reopen + restore_completion`，财务字段有变化时再要求 `correct`。
- `previewAction` / 直接服务调用均在服务端重新鉴权；`forbidden` 时不泄露财务摘要，`feature_disabled` 优先于权限检查。

## 2. 动作矩阵

| 动作 | 允许原状态 | 关键效果 |
|---|---|---|
| `rollback_completed` | completed 有效未删 | 先写快照；清空消费日/登记字段，撤销直客/代理提成，取消回退来源提醒，回到 pending；不改 1→0 的客户/预约历史事实 |
| `void_completed` | completed 有效未删 | 先写快照；撤销完成财务效果并置为 cancelled；不物理删除 |
| `delete_with_effects` | pending / completed / cancelled 有效未删 | 一个事务完成撤销（如需要）、置 cancelled、移入回收站、取消提醒与写审计；completed 写快照，cancelled/pending 仅记操作行不新建完成快照 |
| `complete_existing` | pending 有效未删 | 首次确认完成；无快照走首次确认校验（到院、凭证、费率、未来日期等），有回退快照时走重新确认，保留首次登记时间与原费率（财务字段/消费日变化时要求 `correct`） |
| `restore_completion` | pending 有效未删；或 trashed + cancelled 有效 | 消费最近未消费快照恢复原完成状态；未编辑直接恢复，编辑过要求重新确认；回收站场景写 `restore_original` 操作行 |
| `restore_original` | trashed + cancelled 有效 | `restoreCompletion` 自动识别回收站并在恢复完成状态时移除软删除；快照缺失/原费率缺失则阻断 |
| `cancel` / `reopen` / `soft_delete` / `restore` | 各自既有状态 | 保持兼容；`restore` 恢复为 cancelled，不自动计佣/不消费完成快照 |

状态与版本：每个动作要求 `expectedVersion`（`orders.updated_at` 规范化字符串）与 UUID `requestId`（旧动作可选）；同一 `requestId` 同载荷同操作人重放返回原结果，不重复写入；同键异载荷、异操作人或异订单抛 `idempotency_conflict`；版本过期抛 `stale_version`，不写任何表或文件。

## 3. 操作账本与快照

表 `order_lifecycle_snapshots`（migration `2026_12_22_000100_add_order_lifecycle_snapshots.php`）：

- `operation_id` 唯一；`payload_hash` 防止同键异载荷；`order_id/action/before_status/after_status/actor_id/created_at` 用于审计和重放。
- `snapshot` JSONB 保存恢复与审计所需的订单、明细、凭证摘要、到院、提成规则、结算/BD 引用和提醒摘要；不保存凭证二进制、客户敏感信息或原始文件名。
- `restored_from_snapshot_id` 唯一，防止同一快照被并发重复消费；只有存在 `snapshot` 的完成状态操作行可被恢复。
- `down()` 在表内存在任何操作记录时拒绝回滚。
- 审计事件：`completion_rolled_back`、`voided`、`deleted`、`restored_completion`、`restored_original`、`completed_existing`、`reconfirmed`、`corrected`、`cancelled`、`reopened`、`restored`、`updated`；completed 订单编辑由 `updated` 改为 `corrected`。

## 4. 财务守卫与恢复

- 任意状态的 `settlement_items` 引用、`settlement_adjustments` 引用、BD 季度 `reviewed/confirmed` 明细或已有 BD 调整，均阻断回退、作废、删除和恢复，超级管理员不能绕过。
- 已付款订单更正仍只追加差额，并同时要求 `settlements.paid_orders.correct` 与超级管理员身份；差额/幂等/唯一冲突处理保持原语义。
- 直客提成：新记录统一 `HALF_UP`；记录前校验已有 `active` 唯一与字段一致；部分唯一索引 `direct_order_commissions_active_order_unique (order_id) WHERE status='active'` 由 `2026_12_22_000200` 创建，迁移前只读盘点，存在重复 `active` 时阻断迁移，不清洗数据。
- 直客恢复：保留原负责人、原首次登记墙钟、原费率与规则快照；新 `active` + 旧 `voided` 留存；原快照缺失/不一致时阻断并提示人工核对，不套用当前配置。
- 代理恢复：消费日改变时按新 `occurred_on` 重配当前有效规则；仅金额变化且日期未变时沿用原快照费率与 `override_reason`；写 `corrections` / `restored_at` 追踪。
- 普通更正 `updatePending` 在 completed 代理商订单的金额/消费日期变化时检查 `lifecycleLockFacts.bd_locked`：
  已审核/已确认 BD 季度或已有 BD 调整即抛 `order_lifecycle.errors.bd_locked`，不写订单/提成/BD 调整；备注、翻译等非财务字段仍可修改。
- BD 服务层 `onOrderCorrected` 在事务内锁定订单明细所属季度并重读状态：已有任意 BD 调整拒绝（`order_already_adjusted`），
  多个 confirmed 或 confirmed/reviewed 混合来源拒绝（`correction_source_ambiguous`）；仅 reviewed 来源 no-op；
  目标季度跳过 reviewed/confirmed，只写 draft/generated；`addAdjustment` 也拒绝 reviewed/confirmed 季度。
  BD 跨季度更正既有算法（新归属仍待后续生成）未重构，保留为已知风险。

## 5. 到院与提醒

- 以“本次到院的有效完成订单数”处理：0→1 补齐客户成交、预约完成与预约提醒取消并生成/复活一套直客术后 7/30 天提醒；1→多或多→1 不重复改客户，保留一套提醒并重挂到仍有效的直客订单；1→0 不回退客户/预约事实，只取消该单触发且未完成的提醒。
- 所有入口（登记、回退、作废、删除、首次确认、原单恢复、消费日更正后的提醒重排）在判定有效完成订单集合和客户/预约/提醒效果前，先锁定到院记录行（`appointments FOR UPDATE`）；
  同一到院的并发回退/恢复/追加/首次完成因此串行化，不会因读取旧集合残留过期提醒或重复生成一套提醒。
- 人工取消（`source=manual`）的提醒不复活；只有回退/作废/删除来源且到期时间仍为未来的提醒才在原单恢复后重新激活；`sent` 事实保留且不重复推送；`completed` 不重开；已过期不补发；`snoozed` 不自动重排；`transferred` 保留状态与负责人。
- 有到院保持 `visit:{appointmentId}` 到院键；无到院改按 `order:{orderId}` 键，兼容旧日期键并记录冲突；同到院多单消费日冲突或旧键多候选时跳过并写 `Log::warning`，不自动合并/翻转。
- 提醒中心、历史与订单详情显示真实状态（`pending/completed/cancelled/snoozed/transferred/unknown`），未知状态使用 `reminders.statuses.unknown` 兜底。

## 6. 页面与兼容

- 订单详情移除通用状态下拉，按 `detail.actions` 展示动作、阻断原因、影响预览、差异表、凭证补充、原因码（`duplicate/misentry/test/wrong_link/other`，`other` 必填说明）和确认；恢复/重新确认/回收站“恢复原状态”均先预览。
- `OrderDetail::changeStatus` 仅作为旧测试/旧调用兼容入口保留；`OrderEdit` 传递 `requestId` 与 `reasonCode`；`OrderUpdateData` 尾部追加可选字段保持旧构造兼容。
- 详情接口保留旧 `can_*` 字段，并新增 `version/evidence_count/actions/snapshot`；新动作由独立方法提供。

## 7. 只读核查与异常清单

- `php artisan orders:inspect-recovery --order=<ID> [--json]`：只读检查订单、快照、审计候选、财务引用、提醒、关联订单和分类（可恢复/需人工核对/阻断）；不写表、不写缓存、不输出客户姓名/凭证路径。
- `php artisan app:business-anomalies`：除既有异常外，新增“已完成有效订单缺少消费日期”“历史回退缺少生命周期快照”“直客存在多条有效提成”“同一到院存在多个生效消费日”“已完成订单已进入月结（回退/作废/删除将被阻断）”“已完成订单被已审核/确认 BD 季度占用”只读项。
- 存量恢复写操作不在本次自动执行；需按只读分类由有权限人员逐单确认并走正常动作入口。

## 8. 已知限制

- 月结/订单/导入并发通过 PostgreSQL 事务级 advisory lock（代理商 + 消费月）互斥，要求同一 PostgreSQL 数据库；不替代行锁、版本校验和唯一约束。
  跨月更正/恢复与跨期月结按排序键取锁；仍有历史异常（多个 confirmed 来源、已有 BD 调整、导入后已被修改或存在引用）需人工核对。
- 直客仍无付款/结算锁定模型；复核已发放提成需业务另行确认。
- 导入批次回滚已付款/已对账、已审核/已结清、被月结/差额/BD/快照/提醒/直客提成引用的账单会在预检与实际删除前阻断；
  但历史 `intdiv` 直客行与严格 `HALF_UP` 校验的兼容、已存在引用的人工解除仍需按只读盘点结果处理。
- 机构回传指定待完成原单（P2 可选）不在本次范围；旧模板沿用原契约并提示重复风险。
