# ADR-0016：订单详情弹窗化交互、原因类型策略与无到院历史订单撤销边界

- 状态：Accepted
- 第六轮修订提示：ADR-0017 修订本 ADR 中删除动作开关矩阵（默认开关下已取消订单经统一弹窗解析为 `soft_delete`）、旧软删除与组合删除的财务保护一致性、幂等重放的动作集合与原因摘要 Locale 归一化、直客付款提示覆盖范围（补齐删除后恢复弹窗与 `OrderEdit`，并按实际提成影响展示）。本 ADR 决策正文与验证历史保留不改写，冲突处以 ADR-0017 为准。
- 日期：2026-12-24
- 关联：[ADR-0007](0007-phase-five-settlement-reminder-processing.md)、[ADR-0010](0010-formal-order-facts-and-bd-commission-history.md)、[ADR-0011](0011-order-registration-and-monthly-settlement-closure.md)、[ADR-0012](0012-scoped-rbac-and-system-execution.md)、[ADR-0013](0013-order-date-contract-lifecycle-snapshot-and-recovery.md)、[ADR-0014](0014-settlement-order-concurrency-and-fail-closed-guards.md)、[ADR-0015](0015-unsettled-order-status-transition.md)
- 边界：本 ADR 修订 ADR-0015 中“UI 统一入口形态”“原因填写规则”“回退/作废前必须有效到院”“删除已完成不在回退前校验范围”等已不适合第五轮业务事实的部分；**保留** ADR-0013/0014/0015 的六方向动作矩阵与权限映射、快照账本/原单恢复/幂等/版本/期间锁/到院行锁/提醒与报表缓存模型、严格未结算守卫、历史完成三类分类、到院候选与补录规则、直客付款缺口边界。**新增一份 migration 仅扩展原因码 CHECK 约束；不新增表/列/权限键/环境变量/Composer 或 npm 依赖，不实现直客付款状态机，不自动执行存量旧回退/无快照历史事实的恢复，不自动创建虚假到院记录。**

## 背景

第四轮在订单详情页加入统一“更改订单状态”面板并落地六方向编排、严格未结算守卫与回退前可恢复性校验，但实际历史订单（例如 `#340` 一类：已完成、历史无有效预约、有提成、金额与明细自洽、无完整历史快照）暴露出以下断层：

1. **首屏信息过载与误导性阻断**：详情页首屏保留大面积操作卡片、旧常驻动作按钮、旧原因区、旧完成面板、旧预览、重复说明和全局阻断聚合；操作者尚未选择目标就看到“不能完成/不能恢复/缺少到院”等汇总提示，把“可通过补录/补传补充资料”误读为“业务不可执行”。数据补录类阻断（到院、凭证、消费日期）与硬性业务阻断（无权限、功能未开启、财务/BD 锁定、历史事实异常）混在同一层级。
2. **原因规则与业务不匹配**：第四轮统一入口要求填写原因说明（或仅 `other` 说明），普通“信息误录/重复登记/测试单/关联错误”等动作被迫输入无意义文本；正常首次完成本无历史完成事实可更正，也被要求原因；而真正需要解释的“其他”、补录真实到院、重新确认时财务字段更正没有被严格区分。旧 `OrderEdit` 又把原因类型默认设为 `other`，容易产生错误审计。
3. **无到院历史订单无法撤销**：第四轮把“有效到院记录”作为 `rollback_completed`、`void_completed`、`delete_with_effects` 的统一前置条件，导致历史无预约的真实订单不能回退/作废/删除。若为了通过校验去取客户档案最新 `arrived_at`、当前时间或自动新建预约，会制造虚假到院事实并污染提醒/客户状态；若保持阻断，则业务被迫长期保留错误订单。
4. **恢复/重确认与撤销的事实要求不同**：恢复原完成状态（`restore_completion`/`restore_original`）与重新确认（`complete_existing` reconfirm）会重建完成财务效果，必须继续要求真实到院、凭证与自洽的提成/金额快照；而“撤销/作废/删除”只需要确认当前完成事实与财务快照可追溯、可恢复性有据，不应强制到院。
5. **删除路径财务保护不完整**：第四轮 `delete_with_effects` 删除已完成订单未经过与回退/作废相同的回退前校验（首次登记时间、提成快照一致性、金额明细一致性）；待完成/已取消删除也未检查金额明细一致性。删除是最不可逆的入口，不能成为绕开财务保护或留下不可恢复快照的路径。
6. **原因码不足以表达真实业务**：快照/操作行的 `reason_code` CHECK 仅允许 `duplicate/misentry/test/wrong_link/other`；无到院撤销需要 `no_arrival`，取消需要 `customer_cancel`，重新打开/恢复需要 `customer_request`，否则只能全部记为 `other` 并丢失结构化原因。
7. **查询与交互成本**：详情页渲染同时计算旧动作、旧预览、统一面板、删除/恢复面板与到院候选；未选目标时仍加载原因/预约/凭证/影响，且多次 Livewire 更新重复查询同一数据。

## 决策

### 1. 订单详情入口收敛为“标题右侧三入口 + 弹窗”

- 订单详情页标题右侧仅保留三个操作入口：**更正订单**（`can_edit` 时，`data-test="edit-order-action"`）、**更改状态**（`OrderStatusTransitionService::panel()` 的 `visible_targets` 非空且未锁定时，`data-test="change-status-action"`；存在硬性业务阻断但目标可见时入口仍显示，选中后展示阻断并禁用提交）、**更多操作**（`data-test="order-more-actions"`；删除/恢复订单/恢复原完成状态等，菜单项 `delete-order-trigger`/`restore-order-action`/`restore-original-trigger`）。首屏不再渲染大面积操作卡片、旧常驻动作按钮、旧原因区、旧完成面板、旧预览、重复说明和全局阻断聚合。
- 标题附近显示订单状态、结算状态与财务锁定徽标：结算状态由服务端 `OrderManagementWorkspace::settlementState()` 计算（直客为“直客提成已固化/未结算”，代理商按月结状态或“待结算/未结算”；已删除订单数据为 `not_applicable`，页面改显示“已删除”与原状态徽标，不单独渲染结算/锁定徽标）；存在结算明细/差额/BD 锁定时显示财务锁定徽标并展示**具体锁定原因**（结算引用、结算差额、BD 已审核/确认明细、BD 调整，来自 `lock_facts`/`locked_blockers`）。
- **直客付款提示**：直客订单在「更改状态」弹窗与删除确认弹窗内展示 `data-test="direct-payment-gap-hint"`（文案键仍为 `orders.detail.direct_payment_gap_title`/`direct_payment_gap_hint`，含“系统无法判断是否已线下发放、先与财务确认、旧提成置 `voided`/恢复按快照重建 `active`、已发放需人工追回或核对”）；第四轮 `data-test="status-direct-warning"` 钩子随旧面板移除，不再渲染。
- **锁定订单任意入口拒绝**：存在 `order_in_settlement`/`bd_locked` 时，页面不提供可提交的更改状态/删除入口，只显示锁定事实（`lock-reasons`/`lock-reason`）且「更改状态/更多操作」隐藏；旧按动作接口、直接服务调用、Livewire 动作与控制器入口继续经服务端守卫拒绝，超级管理员不能绕过。`forbidden` 不泄露财务摘要，`feature_disabled` 优先于权限检查。已删除订单若被财务锁定，「恢复原完成状态」不显示，`restore`/恢复操作仍由服务端未结算守卫拒绝。
- **删除独立**：删除订单移入“更多操作”，点击后打开独立确认弹窗（`data-test="delete-order-modal"`）；弹窗展示将执行的状态/提成/提醒/快照后果与后续恢复提示，收集原因类型/说明；取消、关闭或点遮罩不写库、不改变任何状态且重置临时输入。删除项在无权限（`orders.delete` 及其组合权限）、功能未开启或财务锁定时隐藏；硬性业务阻断存在时弹窗禁用确认并展示原因。
- **已删除订单恢复入口**：已删除订单从“更多操作”提供“恢复订单”（直接执行、恢复为已取消，无独立弹窗；`can_restore` 且服务端校验权限/未结算锁/版本/幂等）与“恢复原完成状态”（`restorePanel()`；弹窗 `data-test="restore-completion-modal"`）。后者只收集原因类型/说明并展示影响；若订单缺真实到院、凭证、首次登记时间或提成/金额快照不自洽，`restorePanel()` 返回硬阻断，页面展示具体阻断（`restore-hard-blockers`）并禁用提交（`:disabled="! $restoreAllowed"`），**不会在恢复弹窗内提供到院/凭证补录输入**；页面已删除提示“恢复后需重新打开才能继续使用”，推荐操作路径为先“恢复订单”→重新打开→在统一“更改状态”弹窗中重新确认完成（该弹窗按目标提供到院补录与凭证上传；恢复为已取消后直接选择「已完成」也会走同一重新确认/补录校验），已具备真实到院与凭证的快照可经恢复弹窗直接恢复原完成状态。锁定/无权限/开关关闭时“恢复原完成状态”入口不显示。回收站页面入口保持既有语义（`restore` 仍只恢复为已取消），不改回收站页面。
- **统一“更改状态”弹窗**：未选择目标时只展示当前状态与可见目标按钮（`visible_targets`，`data-test="order-status-modal"` 内的目标选择器）；不渲染原因、到院候选/补录、消费日期、凭证与影响预览，也不显示硬性业务阻断。选择目标后按服务端 `selected_target` 动态渲染：
  - 有硬性业务阻断（`allowed=false`，如 `legacy_completion_manual_review`、财务/快照事实异常、缺权限）时，只展示目标、具体阻断原因与必要的历史核查摘要（`legacy_inspector`），**不渲染原因/到院/日期/凭证/影响编辑区**，确认按钮禁用；不把可补充输入（到院/凭证/消费日期）当作硬阻断。
  - 可执行（`allowed=true`）时按目标展示输入：适用原因类型（仅 `reason_required` 或补录到院时显示；正常首次完成不显示原因区）、说明（`other`/补录到院/财务更正时必填，其余可选）、到院候选/补录（仅 `requires_appointment`；已有有效预约时不显示）、消费日期与凭证区（选择「已完成」目标时显示：消费日期预填已有/期望值；`restore_completion` 快照恢复路径锁定为快照原消费日不可改，重新确认路径可改且改日期按财务更正处理；已有凭证默认折叠展示、补充上传默认收起；缺凭证时展开上传；无 `order_evidence.upload` 权限时隐藏上传控件并提示已有凭证可复用）和简洁影响预览（`impact`）。可补充输入类阻断（`supplementable_blockers`）不显示“全局不可执行”，而是展开对应输入区。
- **复用已有事实**：首次完成/重新确认/恢复原状态时，订单已有有效预约、已有消费日期和已有凭证直接复用，不要求重复选择/上传；已有有效预约时不展示到院候选；已有凭证时默认折叠，仅缺凭证要求上传；`order_evidence.upload` 权限不足时隐藏上传控件（服务端仍拒绝）。
- **不自动伪造到院**：到院候选仅在同客户、同机构、`arrived/completed` 且 `arrived_at` 非空、消费日匹配时展示；唯一候选由页面自动带入但仍需操作者确认，多候选必须显式选择；无候选时由有权限人员填写**真实到院时间**补录（仍按 ADR-0015 第 5 条：优先当前/唯一缺时间既有预约，否则新建 `status=arrived` 预约并写 `appointment_backfilled` 审计）。系统不得用客户档案最新 `arrived_at`、`created_at`、当前时间或推测时间代替真实到院事实。回退/作废/删除动作本身**不自动关联、不自动新建预约**；只有操作者在完成/恢复/重新确认的到院输入区显式提交真实到院事实时才允许关联/补录。
- 切换目标时清空与目标无关的临时预约/日期/凭证/原因/错误；取消/关闭/按 Esc 关闭「更改状态」「删除订单」「恢复原完成状态」弹窗只重置临时字段，不产生任何写入。提交携带 `expectedVersion`、`requestId`，成功后刷新详情与可用动作（若操作者无回收站/已删除订单查看权限，刷新失败时跳转订单中心而非报错）；失败展示服务端错误，不保留本地乐观状态。旧按动作后端接口继续保留兼容并走同一服务/守卫，前端不再渲染旧按钮区。

### 2. 统一原因策略（`OrderReasonPolicy`）

新增 `App\Modules\Order\Application\Services\OrderReasonPolicy` 作为原因码、必填规则、标准文案与规范化审计文本的唯一来源；各动作服务与 `OrderStatusTransitionService` 复用，不再各自维护原因码表。

- **八个原因码**：`duplicate`、`misentry`、`test`、`wrong_link`、`no_arrival`、`customer_cancel`、`customer_request`、`other`；中韩语言包（`orders.reasons.*`、`order_lifecycle.reasons.*`）成对新增后三个码。
- **动作适用原因码矩阵**（服务端校验，不适用码以 `order_lifecycle.errors.invalid_reason_code` 拒绝）：

| 动作 | 可选原因类型 | 是否必选类型 | 说明必填情形 |
|---|---|---|---|
| `cancel` | `customer_cancel`、`duplicate`、`misentry`、`test`、`wrong_link`、`other` | 是 | 选 `other` |
| `reopen` | `customer_request`、`misentry`、`duplicate`、`test`、`other` | 是 | 选 `other` |
| `rollback_completed` / `void_completed` / `delete_with_effects` | `misentry`、`duplicate`、`wrong_link`、`test`、`no_arrival`、`other` | 是 | 选 `other`；删除已完成/回退/作废不要求到院补录 |
| `complete_existing`（首次完成） | 可省略；如填写须为 `misentry`、`duplicate`、`wrong_link`、`test`、`customer_request`、`other` 之一 | **否（可直接不填原因）** | 选 `other`（如主动填写原因码）、或本次提交含真实到院补录（`appointmentArrivedAt` 非空） |
| `complete_existing`（有快照重新确认） | 同上 | 是 | 选 `other`；本次提交含到院补录；重新确认财务字段变化（`financial_fields_changed`）或本次显式更换消费日期（按财务更正处理，需 `orders.correct`） |
| `restore_completion` / `restore_original` | `misentry`、`duplicate`、`wrong_link`、`test`、`customer_request`、`other` | 是 | 选 `other`；本次提交含真实到院补录（`appointmentArrivedAt` 非空） |
| `soft_delete` | `misentry`、`duplicate`、`wrong_link`、`test`、`other` | 否 | 选 `other` |
| `restore` / `restore_trash`（回收站恢复为已取消） | 不记录原因码与原因 | 否 | 否 |

- **首次完成无需原因**：正常 `pending → completed` 首次确认（无历史完成事实、无未消费完成快照）不要求原因类型，也不要求说明；提交空原因时操作行/审计的 `reason_code` 为 `NULL`、`reason` 为空，不伪造 `other`。操作者仍可主动选择适用原因类型；若主动填写的码不适用或非法，仍被拒绝。
- **普通动作只需类型，说明选填**：`cancel`/`reopen`/回退/作废/删除/重新确认/恢复必选原因类型；说明为空时使用当前 Locale 下该码的标准标签（`order_lifecycle.reasons.{code}`，如“信息误录”“未实际到院”“客户要求取消”“客户要求恢复”）作为规范化审计文本，并始终保留所选 `reason_code`；填写说明时按去空格后的原文保存。
- **说明必填三种情形**：选择 `other`；本次提交包含真实到院补录（`appointmentArrivedAt` 非空；统一入口只对完成/恢复/重新确认目标保留该字段，回退/作废/删除在统一入口被归一化为不携带，旧网关直接调用显式带补录时同样要求说明）；重新确认的 `financial_fields_changed` 为真或本次显式更换消费日期（财务字段变化，面板与提交都按财务更正处理，均要求说明；显式改消费日期还要求 `orders.correct` 权限，否则面板显示 `forbidden` 硬阻断）。说明为空返回 `orders.errors.reason_description_required`；缺少必选原因类型返回 `orders.errors.reason_code_required`。
- **审计/操作行/快照**：`order_lifecycle_snapshots.reason_code` 与 `reason` 记录规范化后的码与文本（首次完成为 `NULL`/空）；订单审计事件属性继续写 `reason` 与 `reason_code`；快照 JSON 中的订单/财务事实不变，不含自由文本原因。幂等 `payload_hash` 包含规范化后的 `reason_code` 与 `reason`，同 `requestId` 重放必须与原请求解析结果一致，否则 `idempotency_conflict`。
- **旧编辑页**：`OrderEdit` 仍要求原因类型 + 原因说明（编辑更正是财务/日期更正，必须解释），但原因类型默认值从 `other` 改为空占位（`orders.fields.reason_code_placeholder`），避免误记 `other`；`OrderEdit` 的既有直客付款提示残余保持（见“后果”）。

### 3. 无到院历史订单的回退/作废/删除边界

- `rollback_completed`、`void_completed`、`delete_with_effects`（`completed` 状态）**不再要求有效到院记录**：`OrderLifecycleActionEvaluator` 从回退前可恢复性校验中移除 `appointment_missing`；创建快照时到院摘要允许为空，不为此伪造或补建预约，不把客户档案最新 `arrived_at` 写入订单或快照。
- 三条路径继续要求（任一失败即失败关闭，不写快照、不改订单/提成/提醒/审计）：
  - 严格未结算守卫：任意状态结算明细（含草稿月结明细）、结算差额、BD `reviewed/confirmed` 明细或 BD 调整 → `order_in_settlement`/`bd_locked`；
  - 权限/数据范围/开关/版本/幂等/期间锁与到院行锁；
  - `first_registration_time_missing`：订单 `completed_at` 为空；
  - `commission_snapshot_invalid` / `duplicate_active_commission`：直客恰好一条 `active` 且负责人/费率/金额/规则快照自洽；代理商订单提成存在且代理商/费率/金额/规则快照自洽；
  - `order_items_amount_mismatch`：订单金额小于 1，或存在项目明细时金额不等于明细合计。
- **恢复/重新确认仍要求真实到院与凭证**：`restore_completion`、`restore_original` 与 `complete_existing`（重新确认）继续校验有效到院（`appointment_missing`）、凭证（`evidence_required`）、首次登记时间、提成与金额快照一致性、历史分类。无到院历史单被回退/作废/删除后，**“恢复原完成状态”弹窗不提供到院/凭证补录输入**：缺真实到院或凭证时该弹窗展示硬阻断并禁用提交；推荐先“恢复订单”（恢复为已取消）→重新打开→在统一“更改状态”弹窗重新确认完成（该弹窗的到院与凭证输入区可补录真实到院时间/上传凭证；恢复为已取消后直接选「已完成」也走同一重新确认/补录校验），或具备真实到院与凭证后按恢复弹窗恢复原状态。首次完成规则不放宽（真实到院、凭证、费率、消费日、未来日期校验不变）。
- `restore`（回收站恢复为已取消）只恢复订单的已取消状态，不恢复完成财务效果、不要求到院；`soft_delete` 仅允许已取消订单移入回收站，不写完成快照。
- **不允许的替代方案**：不得在回退/作废/删除时自动创建 `arrived` 预约、复制最近到院或填当前时间；不得为了让恢复通过而把空到院写进快照后“假装有效”；无到院历史单的恢复只能由操作者以真实凭据补录后走正常恢复/重确认入口。

### 4. 三条路径统一财务保护（`rollback_completed` / `void_completed` / `delete_with_effects`）

- **完成态**：`delete_with_effects` 对 `completed` 订单补齐与 `rollback_completed`/`void_completed` 相同的回退前可恢复性校验（`first_registration_time_missing`、`commission_snapshot_invalid`/`duplicate_active_commission`、`order_items_amount_mismatch`）及严格未结算/BD 锁；通过后先写快照，再撤销完成效果、取消提醒并移入回收站/置为已取消；失败不产生部分快照或半清理。删除已完成**不再位于回退前校验范围之外**（修订 ADR-0015 第 3 条末尾的残余说明）。
- **待完成/已取消态**：`delete_with_effects` 不写完成快照，但保留/补齐严格未结算守卫、BD 锁、提成异常检查（直客已存在 `active`、代理商已存在 `order_commissions` → `commission_snapshot_invalid`）与金额明细一致性检查（`order_items_amount_mismatch`）；避免通过删除绕过财务异常。
- 三条路径共享同一服务端校验顺序：可见性/权限与 `forbidden`（不泄露财务摘要）→ `feature_disabled` → 订单行锁/期间锁 → 幂等重放 → 版本校验 → 硬性业务阻断与财务/快照校验 → 到院关联（仅显式补录）→ 写快照/执行效果；任何一步失败整事务回滚。超级管理员不能绕过未结算/BD 锁。
- 保持不变：`ReportDataVersion::bumpAfterCommit()` 仅在事务提交后提升报表缓存版本；幂等键/载荷哈希、操作行、审计事件、提醒与提成效果、期间锁和到院行锁的既有语义不变。

### 5. 原因码迁移与回滚限制

- 新增 migration `database/migrations/2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`：`up()` 删除并重建 `order_lifecycle_snapshots_reason_code_check`，允许 `duplicate/misentry/test/wrong_link/no_arrival/customer_cancel/customer_request/other`（`NULL` 仍允许）；`down()` 在存在任一新原因码（`no_arrival`/`customer_cancel`/`customer_request`）快照记录时抛出 `RuntimeException` 拒绝自动回滚；无新码数据时恢复旧五码 CHECK。迁移只改 CHECK 约束，不改表结构、不改写既有行、不回填原因。
- 部署顺序：必须先在各环境完成迁移，再部署/使用会写入新原因码的代码；旧代码与新 CHECK 兼容（旧码仍合法，旧代码不会写新码）。新增原因码写入后不得自动回滚迁移，也不得删除快照/审计/提成或改表模拟回滚；如需恢复旧版本，保留新码数据并使用已验证备份或向前修复版本；`order_lifecycle_snapshots` 既有的“存在操作记录拒绝回滚”保护继续有效。
- 三套环境各自按既有发布流程执行：**本机开发环境已核对数据库 `gn_system` 并执行 `php artisan migrate`，`2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes` 状态为 `Ran`**；**UAT 与 Production 尚未执行该迁移（两环境均未操作）**，需由管理员按标准 RC/离线发布流程分别备份、`php artisan migrate` 并核对 `migrate:status` 与约束定义。**本轮不新增环境变量、权限键、依赖或前端资源构建配置**；沿用 `ORDER_LIFECYCLE_RECOVERY_ENABLED` 与 `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（默认 `false`）及阶段 0→1→2 顺序。当前环境执行状态、UAT/Production 未操作声明与验收证据见[上线手册](../operations/order-lifecycle-date-rollout.md)与[项目状态](../project-status.md)顶部。

### 6. 查询与性能

- 订单详情 Livewire 渲染改用 `OrderManagementWorkspace::detail($orderId, withActions: false)`，不再在首屏计算旧动作 `describeActions` 与 `complete_existing` 快照预览；统一面板/删除面板/恢复面板/到院候选按需加载并在同一次请求内缓存，避免重复查询。
- `OrderStatusTransitionService::panel()` 未选择目标时只计算目标可见性/可补充输入标志（`previewAction` 评估）与全局财务锁事实（`OrderStatusGuard::facts()`），不加载原因选项、到院候选/当前预约、凭证摘要与影响预览；`deletePanel()`/`restorePanel()` 仅在打开对应弹窗时计算；`current_appointment`、候选与 `impact` 仅在需要时返回。
- 目标切换/输入更新只重算受影响的面板数据；唯一到院候选与已有消费日期自动复用，不重复提交或重复查询。详情返回新增 `can_upload_evidence`、`settlement_state` 与 `lock_facts`/`locked_blockers`，旧字段保留。
- 不新增缓存键、不改变看板 `v14` 缓存格式与失效时机；自动化测试以查询计数断言约束首屏与切换目标时的查询上限（见“验证”，`OrderDetailRound5Test` 与 `OrderStatusTransitionTest` 已通过）。

### 7. 兼容性

- 旧后端 `OrderLifecycleGateway` 的既有动作方法、`OrderActionData`/`OrderStatusChangeData` 字段、旧动作端点与 `OrderEdit` 保留，并走同一服务/评估器/守卫，不能绕过原因策略、权限、版本、幂等、财务锁或到院规则；旧详情页按钮/旧预览/旧完成面板/旧原因区不再渲染。旧详情页 Livewire 动作（旧 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等）已随重构移除；`OrderManagementWorkspace` 的兼容调用方法（`cancel`/`reopen`/`softDelete`/`restore`/`previewAction`/`completeExisting`/`restoreCompletion`/`voidCompleted`/`deleteWithEffects`/`changeStatus`）与后端网关保留，旧调用/旧端点走同一服务/守卫/原因策略；相关 UI 测试改写为新入口断言，后端行为回归保留。
- 数据兼容：既有 `order_lifecycle_snapshots` 行（5 码或 `NULL`）、审计与提成记录不改写；新增原因码仅在新迁移执行后可写入；`reason_code` 为空的首次完成操作行与旧代码读取兼容。
- 权限、开关与 scope 模型不变；直客付款缺口边界与 `action-preview`/`OrderEdit` 未展示同一提示的残余保留；无到院历史单的撤销不改变客户/预约/到院事实，恢复/重确认仍需真实到院与凭证。

## 理由

- **入口收敛与按目标展示**：把危险动作收进“更改状态/更多操作”弹窗，并在未选目标时不展示阻断，避免首屏把可补充资料误报为不可执行；硬性阻断只在选定目标后展示，才符合“先看要做什么，再看能不能做”的操作顺序。
- **原因分级**：普通动作只需一个可统计的原因类型；标准标签作为默认审计文本保证可追溯，`other`/补录/财务更正必须说明保证解释性；首次完成没有历史事实需要更正，强制原因只会制造垃圾文本或错误的 `other`。
- **无到院撤销与“不造假”并重**：回退/作废/删除需要的是财务事实可追溯与快照可恢复，不是到院事实；恢复/重确认会重建完成账务，必须重新证明真实到院和凭证。把两者拆开，既让 `#340` 类历史订单可被受控清理，又不会自动补造到院记录、污染客户/预约/提醒。
- **删除不绕开保护**：删除如果缺少回退前校验，操作者可通过删除已完成订单撤销提成与提醒而跳过快照/提成/金额一致性检查；统一到三条路径后，任何破坏完成事实的入口都受同一财务/快照保护。
- **结构化原因码**：用 `no_arrival`/`customer_cancel`/`customer_request` 替代笼统 `other`，审计、报表与后续对账可区分业务原因；扩展 CHECK 比复用自由文本更可靠，且 `down()` 拒绝在有新码数据时回滚，避免静默丢失原因类型。
- **查询按需**：详情页是高频页面，未选目标就加载原因/预约/凭证/影响既慢又无意义；按目标与弹窗加载、同请求缓存能显著降低首屏查询量且不改变服务端口径。

## 备选方案

- 保留首屏动作卡片与全局阻断提示，仅优化文案：仍会在未选目标时暴露误导性阻断，且旧按钮/旧预览与统一弹窗并存造成规则分叉，不采用。
- 所有动作统一“必选原因类型 + 必填说明”：与业务实际不符，会增加无意义文本与 `other` 滥用；不采用，仅对 `other`/补录/财务更正要求说明。
- 首次完成也强制原因码：会迫使操作者随意选码或误记 `other`，与“首次完成没有可更正历史事实”矛盾；不采用。
- 回退/作废/删除继续强制到院，或自动取客户档案最新到院/自动新建预约：前者阻断合法历史单清理，后者制造虚假到院事实与提醒污染；不采用。
- 恢复/重确认也放宽到院要求：会允许重建完成账务时使用不真实到院事实，且与首次完成/提醒/客户状态规则冲突；不采用。
- 删除已完成不纳入回退前校验，或为删除单独放宽财务锁：删除将可绕过其他入口的保护；不采用。
- 复用 `other` + 自由文本表达新原因、或新增独立原因表/枚举：丢失结构化原因或为单一 CHECK 约束引入过度设计；不采用，仅扩展原因码 CHECK 并保留 `OrderReasonPolicy` 单一来源。
- 新权限键或“更改状态”总权限：延续 ADR-0015 的方案 A，复用五个既有细粒度权限，避免一次授权遍历全部危险方向；不采用。

## 后果

- **正面**：详情页首屏聚焦订单事实，危险操作按目标/弹窗按需呈现；原因审计更准确、低摩擦；历史无到院订单可在财务/快照/权限保护下撤销或删除；删除不再绕过保护；恢复/重确认的到院与凭证底线不变；查询量下降且未选的阻断不会误导。
- **更严格的删除**：`delete_with_effects` 删除已完成订单需要首次登记时间、提成与金额明细自洽；待完成/已取消订单删除也要金额明细与提成异常检查；不满足的历史脏数据将无法直接删除，需先更正（可编辑状态）或人工核对/受控处理——这是有意的失败关闭，操作手册与 UAT 必须说明。
- **无到院历史单的后续恢复**：作废/删除后可保留快照，但要恢复原完成状态必须补录/关联真实到院并具备凭证；无法提供真实凭据的订单只能保持已取消/回收站状态或走人工核查，不自动恢复。
- **迁移与回退成本**：新 migration 必须在写入新原因码前执行；一旦产生新码快照，`down()` 拒绝自动回滚，恢复旧版本需保留数据并使用已验证备份或向前修复；旧代码/旧镜像不识别新原因码的业务含义。
- **兼容与残余**：旧按动作接口与 `OrderEdit` 保留但页面不再展示旧按钮/旧预览；旧自动化脚本、培训材料与依赖 `action-preview`/旧原因区的断言需更新。直客付款缺口仍在（`active`/`voided` 不代表已付款/已追回；完整付款状态机另立 ADR）；`action-preview`/`OrderEdit` 仍未显示统一面板的直客付款提示；旧审计无快照回退只能只读核查、不自动恢复；BD 跨季度更正与 advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在；本 ADR 不改变 `occurred_on` 统计、`completed_at` 历史值、直客首次登记时间费率规则、月结/BD 已有事实。
- **文档与验收**：上线手册需记录新 migration 的三环境执行、`down()` 限制、第五轮验收清单（原因矩阵、无到院撤销与恢复约束、删除校验、锁定订单拒绝、取消弹窗无写入、幂等、查询性能与截图证据）；[项目状态](../project-status.md) 与两份运维文档同步当前状态。

## 上线与迁移

- 迁移：`2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`。**本机开发环境已核对数据库 `gn_system` 并执行 `php artisan migrate`，该迁移状态为 `Ran`（batch 38）**；**UAT 与 Production 尚未执行（两环境均未操作）**，需在各自独立目录/环境文件/备份完成后由标准发布流程执行 `php artisan migrate`，并在 `migrate:status` 与数据库约束定义中确认新 CHECK 生效。**不得**在未迁移的库上部署会写新原因码的代码；**不得**用 SQL 手工改约束或删除快照行代替迁移。
- 回退：优先关闭两个生命周期开关并重建 app/queue/scheduler 止损；权限通过角色权限页撤回；代码回退前确认无依赖新原因码/新弹窗/无到院撤销的在途业务；新码快照存在时禁止自动 `migrate:rollback`，需保留数据并使用已验证备份/向前修复；不删除快照、审计、提成历史或直接改表。
- 三环境差异与验证边界：本机开发环境使用 Docker Compose 本地卷与 `gn_system`/`gn_system_test`；UAT/Production 使用独立目录、Compose 项目、`.env`、卷、备份、证书与发布台账，必须分别执行迁移、开关和业务验收；本机结果不代表目标环境已验证。当前执行状态、UAT/Production 未操作声明与证据记录见[上线手册](../operations/order-lifecycle-date-rollout.md)第 12–13 节和[项目状态](../project-status.md)顶部。

## 验证

- **实现位置**：`OrderReasonPolicy`（原因矩阵/必填/标准文案）、`OrderStatusTransitionService`（`panel`/`deletePanel`/`restorePanel` 与按目标加载）、`OrderStatusGuard::facts()`、`OrderManagementWorkspace`（`detail(..., withActions: false)`、`settlement_state`、`can_upload_evidence`）、`OrderLifecycleActionEvaluator`（回退/作废/删除统一保护、移除回退到院要求）、`DatabaseOrderLifecycleGateway`（原因策略接入、无到院快照/恢复约束）、`OrderDetail`/`order-detail.blade.php`（头部入口、弹窗、更多操作、删除/恢复弹窗、查询缓存）、`OrderEdit`（原因类型占位/空默认）、`order_lifecycle`/`orders` 中韩语言包、migration `2026_12_24_000100`。
- **自动化覆盖（最终）**：`tests/Unit/OrderReasonPolicyTest.php`（9 用例：原因码矩阵、必填/说明规则、首次完成无原因、标准文案、还原动作不记录原因）；`tests/Feature/OrderLifecycleReasonMigrationTest.php`（6 用例：迁移 `up()` 接受 8 码与 `NULL`、未知码拒绝、`down()` 有新码拒绝且可重复、无新码回滚旧五码并重新 `up()`）；`tests/Feature/OrderStatusTransitionTest.php`（39 用例：原因规则、无到院回退/作废/删除、恢复/重确认仍要求到院与凭证、删除统一保护、迁移约束、幂等/版本/财务锁、`panel` 分类与按需候选查询）；`tests/Feature/OrderStatusTransitionUiTest.php`（16 用例：头部入口与徽标、无旧动作/全局阻断、未选目标不渲染输入/影响、`other`/补录/财务更正说明必填、切换清理、已有凭证折叠/无权限隐藏、锁定订单隐藏与锁定说明、更多操作/删除独立弹窗取消无写入、已删除恢复与硬阻断、直客付款提示 `direct-payment-gap-hint`）；`tests/Feature/OrderDetailRound5Test.php`（7 用例：`#340` 初始页、作废/删除与重确认、删除恢复提示/恢复原状态硬阻断、弹窗开关无写入、重复提交 requestId 轮换、删除入口权限、查询预算与按需候选查询）；`OrderDetailActionsTest`（7）、`OrderManagementTest`（23）、`DirectCustomerOrderCommissionTest`（14）与 `LocalizationCompletenessTest`（4，含数据提供器）等回归通过。
- **完整门禁与验收（2026-12-24 本机；2026-12-25 更新推送/CI 状态）**：`docker compose exec -T app composer ci:check` 全部子步骤通过（日志 `.codex-temp-php/round5-ci2.log`）：测试数据库配置检查通过、docs **61 Markdown/16 ADRs**、Pint **751 files**、PHPStan **606/606 [OK] No errors**、ModuleBoundary **1 passed (1 assertion)**、全量 PHPUnit **960 passed / 17,877 assertions**（565.53s；无失败/跳过；第四轮基线 916 passed/10,702 assertions）。PowerShell 直接包装因 docker stderr 的 git dubious ownership/PHPUnit result cache 权限警告显示 exit 1，但 composer 链无 `Script ... returned with error code`，各子步骤均 PASS（result cache 权限警告不影响测试通过）；**push 时 pre-push hook 已运行并通过**（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions，562.08s；npm build 597 modules，55.60s）。`docker compose exec -T vite sh -lc 'npm run build …; echo BUILD_EXIT=$?'` → **BUILD_EXIT=0**（`✓ built in 52.82s`；第二次运行同样成功；**597 modules transformed**；CSS 307.83 kB/gzip 43.54 kB、JS 1,118.59 kB/gzip 370.71 kB，产物为 22:05 版本）；直接 PowerShell 包装因 docker stderr 插件提示显示 exit 1，属包装层提示。本机浏览器验收（仅本机 dev 临时账号/订单）：12 张截图在未跟踪 `docs/manuals/round5-screenshots/`（01–07b、`08-void-success.png`、`09-deleted-restore.png`、`09b-deleted-restore-modal.png`）；只读 45/45、写流程 38 项 37 通过（1 项为验收脚本误断言：代理单首次完成不生成术后提醒，属既有设计）、服务层 16/16、最终探针 5/5；0 console error / 0 失败请求 / 0 HTTP>=400；`#340`/`#343` 只读未动；截图不提交、不代表 UAT/Production 已验收。**本轮已推送并更新既有 PR #88（不新建 PR）：PR #88 open、未合并、mergeable=true（base `develop`；首次推送时 updated 2026-12-25T02:22:31Z，此后 head 随修复提交前移）；首次推送 head 为 `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`（`d27ef02` + `8e18b38` + `f6ab0cf`），依赖修复提交 `b8d5020` 已推送，测试修复提交（`tests/Feature/OrderManagementTest.php` + 文档）本次推送后 head 继续前移（最新 head/PR 状态以 PR #88 为准）；**CI 两轮失败均已定位并修复**：**run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）结论 failure**：`production-images` success；`ci` job 在 step 13 `Audit PHP dependencies` 失败、step 15 `Run CI Checks` skipped；原因非代码/测试失败，而是新披露安全公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，affected `>=1.6.2,<1.6.5`；经 laravel/passkeys→web-auth/webauthn-lib→web-auth/cose-lib 传递，为上次成功 run 51331755489 后新发）。**修复 1（依赖，已生效）**：定向更新锁文件 `spomky-labs/pki-framework` 1.6.4 → 1.7.0（仅 `composer.lock` 1 个包；无 `composer.json` 变更；0 installs/1 update，无新增包；`composer audit` → `No security vulnerability advisories found.`；`SecurityTest`/`AuthenticationTest`/`TwoFactorChallengeTest` 13 passed/40 assertions），随提交 `b8d5020` 推送，**在 run 2 的 `Audit PHP dependencies` step 验证通过（composer audit 通过）**。**run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）结论 failure**：`production-images` success；`ci` step 13 `Audit PHP dependencies` success；但 step 15 `Run CI Checks` failure：**958 passed / 17,860 assertions，2 failed 均在 `OrderManagementTest`**（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）；根因：这两个重写的旧 UI 用例依赖 `deleteOrder` 新入口但未显式设置生命周期开关，本机 `.env` 为 true 而 CI 隔离 `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除；**属测试环境假设问题，不是产品回归**；**修复 2（测试）**：在 `tests/Feature/OrderManagementTest.php` 这两个方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`，已用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 定向复跑 → **2 passed / 27 assertions**；测试修复已随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；**最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准，不预写新 run 已通过**。尚未合入 `develop`/`main`、未创建 RC；UAT/Production 未操作、未部署、未验收。**
- **必须由 UAT/Production 验收**：新 migration 执行与 `down()` 保护；原因矩阵与标准审计文本；无到院历史订单作废/删除/恢复边界；锁定订单任意入口拒绝；删除弹窗取消/关闭无写入；幂等与版本；查询性能观察；中韩界面；备份恢复。按[上线手册](../operations/order-lifecycle-date-rollout.md)第 12–13 节逐项留存证据；**UAT/Production 未部署、未迁移、未验收前不得表述为目标环境已验证**。
