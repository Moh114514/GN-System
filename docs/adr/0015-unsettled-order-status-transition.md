# ADR-0015：未结算订单状态自由更正、回退前可恢复性与历史完成事实边界

- 状态：Accepted
- 第五/六轮修订提示：ADR-0016 已修订本 ADR 的统一入口 UI 形态、原因填写规则、回退/作废前到院要求与删除路径校验范围；ADR-0017 进一步修订删除动作开关矩阵、软删除财务保护、幂等动作识别与原因摘要、直客付款提示覆盖范围。以下 Accepted 决策正文与历史验证记录保留不改写，冲突处以 ADR-0016/0017 为准。
- 日期：2026-12-23
- 关联：[ADR-0010](0010-formal-order-facts-and-bd-commission-history.md)、[ADR-0011](0011-order-registration-and-monthly-settlement-closure.md)、[ADR-0012](0012-scoped-rbac-and-system-execution.md)、[ADR-0013](0013-order-date-contract-lifecycle-snapshot-and-recovery.md)、[ADR-0014](0014-settlement-order-concurrency-and-fail-closed-guards.md)
- 边界：本 ADR 在 ADR-0013/0014 的已有快照账本、经营日期合同、财务失败关闭、并发锁与直客提成模型上补齐“未结算订单状态自由更正”。**不新增数据库表/列/migration、环境变量、Composer/npm 依赖或权限键；不修改历史 `completed_at`、`occurred_on` 统计口径、直客按首次登记时间选择费率的规则，也不改写既有结算/BD/提成事实。** 第四轮实现与测试状态单独记录在[项目状态](../project-status.md)顶部，未在 UAT/Production 验证。

> **第五轮修订提示（2026-12-24）**：本 ADR 记录第四轮已生效的决策，历史文本不重写。第五轮由
> [ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 修订以下部分，阅读时以 ADR-0016 为准：
> 订单详情入口由“首屏统一面板 + 旧按钮兼容”改为“标题右侧入口 + 弹窗、移除旧按钮/旧预览/全局阻断聚合”；
> 原因规则改为“普通动作只要求原因类型、说明选填；首次完成无需原因；`other`/补录到院/财务更正必须说明”；
> `rollback_completed`/`void_completed`/`delete_with_effects` 不再要求有效到院（恢复/重新确认仍要求真实到院与凭证）；
> `delete_with_effects` 纳入回退前可恢复性校验（修订第 3 条末尾“不在该前置校验范围”的表述）；
> 新增 migration `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php` 扩展原因码（修订“无新增 migration”的范围）。
> 其余六方向动作映射、权限方案 A、严格未结算守卫、历史三类分类、到院候选/补录、直客付款缺口边界与并发/幂等/缓存决策继续有效。

## 背景

第三轮后，订单生命周期已经动作化并具备快照账本、原单恢复、财务失败关闭和并发互斥（ADR-0013/0014）。但“未结算订单的状态可以自由更正”仍存在以下断层：

1. **六方向没有统一入口**：`pending → completed` 走 `complete_existing`，`pending → cancelled` 走 `cancel`，`completed → pending` 走 `rollback_completed`，`completed → cancelled` 走 `void_completed`，`cancelled → pending` 走 `reopen`；只有 `cancelled → completed` 必须人工拆成“先重开、再完成/恢复”两次提交，中间会暴露 `pending` 状态，可能被其他动作、提醒或月结读取穿插，也容易出现重开后半途而废。
2. **未结算守卫覆盖不全**：既有财务锁定主要加在回退、作废、删除和原单恢复上；`cancel`、`reopen`、`complete_existing`、`restore_completion`、待完成/已取消订单的删除与恢复并没有在所有方向统一检查结算明细、结算差额和 BD 锁定。草稿月结明细也算已进入结算引用；如果只锁已付款/已结清，订单仍可能通过先取消/重开再改状态的路径绕过财务事实。
3. **回退前不校验“可恢复”**：回退/作废在写入快照前，没有统一要求订单具备可关联的有效到院事实、可解释的首次登记时间、自洽的直客/代理提成快照以及“金额等于明细合计”。一旦带着缺失或不一致事实写入快照，后续恢复只能失败或被迫用当前日期/当前费率猜测。
4. **历史回退未区分三类事实**：存在完整快照的历史回退、确有历史完成/回退审计但没有快照的旧数据，以及从未完成过的订单，三者在 `cancelled → completed` 时不能走同一条路径。旧审计无快照若被当作“首次完成”，会重新生成首次登记时间并套用当前直客费率，直接覆盖历史事实。
5. **无预约历史订单无法满足到院前提**：历史完成/取消/待完成订单可能没有 `appointment_id` 或到院记录未关联；新订单登记仍要求有效预约。若要求历史订单恢复/更正时都先去客户档案取最新 `arrived_at` 或强制新登记，会制造错误到院事实或阻断正常更正。
6. **直客付款锁定缺口**：直客订单没有完整的付款/结算锁定模型。`direct_order_commissions` 只有 `active`/`voided` 提成记录，没有“已付款/已对账”事实；系统无法知道提成是否已线下发放。仅靠现有未结算守卫，直客订单可能在被线下发放提成后仍被回退/作废/删除，形成重复发放或无法追回。
7. **权限入口与页面入口分散**：六个方向分别对应不同按钮和权限；如果新增一个“更改状态”总权限或让快捷授权默认扩大数据范围，会削弱最小权限与高风险校验。需要一个不改变既有细粒度权限和 scope 语义的授权方案。

## 决策

### 1. 六方向统一入口与动作复用

在订单详情页提供统一的“更改订单状态”面板（`data-test="status-transition-panel"`），服务端新增 `OrderStatusTransitionService`（输入 `OrderStatusChangeData`）作为六方向编排入口：它按当前状态与目标状态映射到既有动作，经 `OrderStatusGuard`/`OrderLifecycleActionEvaluator` 校验并由 `OrderLifecycleGateway` 写入；不新增直接改 `orders.status` 的接口或 Livewire 动作。~~既有按动作按钮/预览在未选择目标时保留兼容，选择统一面板目标后隐藏旧按钮区~~（**第五轮由 [ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 修订**：页面改为标题右侧“更改状态/更多操作”入口与独立弹窗，旧按动作按钮/预览/完成面板/原因区不再渲染；旧后端接口与 `changeStatus` 仅保留服务端兼容），最终均走同一服务端守卫。六个方向与复用动作如下：

| 原状态 → 目标状态 | 复用动作/服务 | 所需权限（按 `offline`/`direct` 前缀） | 开关 | 关键校验与效果 |
|---|---|---|---|---|
| `pending → completed` | `complete_existing`（首次确认或重新确认） | 首次确认（无快照）用 `orders.complete`；有快照重新确认用 `orders.restore_completion`（**不要求 `orders.complete`**）；补传凭证/缺凭证叠加 `order_evidence.upload`；重新确认财务字段变化叠加 `orders.correct` | `ORDER_LIFECYCLE_RECOVERY_ENABLED` | 无快照走首次确认：有效到院、凭证、消费日、直客有效费率等；有未消费回退快照走重新确认，保留原首次登记时间与原费率；`legacy_audit_no_snapshot` 阻断为人工核查 |
| `pending → cancelled` | `cancel` | `orders.cancel` | 无（旧动作） | 统一未结算守卫；不写完成快照；与既有取消审计/提醒效果一致 |
| `completed → pending` | `rollback_completed` | `orders.rollback_completed` | `ORDER_LIFECYCLE_RECOVERY_ENABLED` | 统一未结算守卫 + 回退前可恢复性校验；通过后先写快照再清理完成效果 |
| `completed → cancelled` | `void_completed` | `orders.rollback_completed` + `orders.cancel` | 两个开关均需启用 | 统一未结算守卫 + 回退前可恢复性校验；写快照后撤销完成财务效果并置为 `cancelled`，不物理删除 |
| `cancelled → pending` | `reopen` | `orders.reopen` | 无（旧动作） | 统一未结算守卫；不清除既有快照，供后续重新确认/恢复继续使用 |
| `cancelled → completed` | 一步完成：按历史分类自动走 `complete_existing`（首次完成/重新确认）或 `restore_completion`（快照恢复） | 均需 `orders.reopen`：首次确认（无快照）用 `orders.complete`；快照恢复（无业务差异且已有凭证）用 `orders.restore_completion`；重新确认（有快照但有差异/缺凭证）用 `orders.restore_completion`（+ 财务差异 `orders.correct`、缺/补凭证 `order_evidence.upload`） | `ORDER_LIFECYCLE_RECOVERY_ENABLED` | 同一事务、单次版本校验；无快照且从未完成→首次确认；有快照且无业务字段差异（仅预约关联修复不算差异）且已有凭证→快照恢复；有差异/缺凭证→重新确认；`legacy_audit_no_snapshot` 阻断为人工核查；不先暴露 `pending` 中间态 |

- `cancelled → completed` 的“一步完成”不是新动作，而是同一写事务内由 `completeExisting` 或 `restoreCompletion` 处理 `active + cancelled` 订单：服务端要求同时具备 `reopen` 与对应完成路径权限，校验通过后直接进入 `completed`，不单独写一次可见的重开提交，`orders.updated_at` 只推进一次。选择哪条路径由 `OrderCompletionHistoryClassifier::kind` + 快照差异/凭证情况决定；路径选择在服务端重新计算，不信任页面传入的“路径”字段。
- 六方向只适用于未删除的有效订单（`pending/completed/cancelled`）；同状态不是转换方向；回收站内的 `restore`（恢复为 `cancelled`）、`restore_original`（恢复原完成状态）、删除已完成/任意状态等继续使用既有入口，并同样受统一未结算守卫与财务锁定约束。
- 既有按动作拆分的服务方法/旧端点继续保留并接受相同守卫；旧 `changeStatus` 仅作兼容转发，不得绕过 `OrderLifecycleActionEvaluator`、权限、版本、幂等或财务校验。
- 动作可用性判断顺序保持 `feature_disabled` 优先、随后权限，再展示阻断原因；`forbidden` 时不向调用方泄露结算/BD 财务摘要。
- 原因填写规则**第五轮由 ADR-0016 修订**：本 ADR 及第四轮实现中“所有动作必须填写原因说明、`other` 等均须填写原因”的规则不再适用；现行为普通动作只要求选择原因类型、说明选填（选 `other`、补录真实到院、重新确认财务字段更正时说明必填），正常首次完成无需原因，`no_arrival`/`customer_cancel`/`customer_request` 为新增可用原因码。

### 2. 严格未结算守卫（全部方向）

“未结算”在本轮是一个**状态转换前置条件**，不是完整会计结清状态。只要订单存在以下任一引用，即视为已进入财务/BD 锁定，六个方向和删除/恢复均返回阻断，超级管理员不能绕过：

1. 任意状态 `settlement_items` 通过 `order_commissions` 引用该订单（包括 `draft` 月结草稿/待审核/已生成等全部结算状态，**草稿月结明细也锁**）；
2. 任意 `settlement_adjustments` 以该订单或该订单的提成记录为来源；
3. 该订单在 `bd_quarterly_commission_items` 中存在 `reviewed` 或 `confirmed` 季度的明细，或 `bd_commission_adjustments` 存在以该订单为来源的调整。

- 判定复用 `OrderFinancialReader::lifecycleLockFacts()`，阻断码为 `order_in_settlement`（结算引用/差额）与 `bd_locked`（BD 已审核/确认或已有调整）；`Trade`/`BD` 的已锁定事实不做自动冲销、自动解绑或静默回退。
- 原先 `cancel`、`reopen`、`complete_existing`、`restore_completion` 及取消/待完成订单的删除/恢复未统一检查的部分全部补齐；即使功能开关关闭，旧 `cancel`/`reopen`/`soft_delete`/`restore` 仍要经过同一财务守卫。
- 业务要解除锁定，必须走既有月结/BD 流程处理对应引用（例如草稿月结按既有刷新/更正能力处理、BD 按既有审核/调整/人工核对流程处理）；不得直接改表、删结算明细、删 BD 调整或关闭守卫。系统不自动决定冲销。
- 该守卫不代表直客提成“未发放”：直客付款缺口见第 6 条。

### 3. 回退前可恢复性校验

`completed → pending`（`rollback_completed`）与 `completed → cancelled`（`void_completed`）在写入完成快照前，必须先通过可恢复性校验；任一项不满足即失败关闭，不写快照、不改订单/提成/提醒/审计。**第五轮由 [ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 修订**：`appointment_missing` 不再作为回退/作废/删除的前置阻断（仅恢复/重新确认要求真实到院与凭证）；`delete_with_effects` 删除已完成纳入同一回退前可恢复性校验。下表保留第四轮决策口径：

| 阻断码 | 条件 | 处理边界 |
|---|---|---|
| `appointment_missing` | 订单没有有效到院/预约事实（当前 `appointment_id` 或快照预约均无效），也未在同一次动作中显式关联到有效到院记录 | 按第 5 条选择候选或补录后重试；否则先人工核对到院原始凭据 |
| `first_registration_time_missing` | 订单 `completed_at` 为空，缺少可恢复的首次登记时点 | 不猜造首次登记时间；按只读核查与人工凭据核对处理 |
| `commission_snapshot_invalid` | 直客没有恰好一条 `active` 直客提成，或负责人、费率、订单金额、提成金额、规则快照与订单/费算不一致（金额核算兼容既有 `HALF_UP` 与历史截断形态）；或代理商订单缺少 `order_commissions`，或代理/费率/金额/规则快照不能自洽 | 不写入不可恢复快照；核对提成记录后再重试；保留既有 `duplicate_active_commission` 等阻断 |
| `order_items_amount_mismatch` | 订单金额小于 1，或存在项目明细时订单金额与明细金额合计不一致 | 先修正明细/金额事实或人工核对，避免快照保存错误基数 |

- 回退前校验还应保留既有 `order_in_settlement`、`bd_locked`、`duplicate_active_commission` 等阻断；任一失败都不得产生部分快照或半清理状态。
- 校验通过后才允许 `buildSnapshot` 并消费；快照保存原首次登记时间与精度、原消费日/金额/明细、原负责人/原直客费率与规则快照、原到院与提成摘要，使恢复时无需使用当前日期或当前费率。
- `delete_with_effects` 删除已完成订单不是六方向入口，继续使用既有快照/撤销与严格未结算守卫；第四轮可恢复性前置阻断只加在 `rollback_completed`/`void_completed` 上，删除已完成路径不在该前置校验范围（仅对直客多条 active 等既有校验继续生效）；其快照恢复仍按快照完整性与人工核查失败关闭。**（第五轮已由 [ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 修订：删除已完成现与回退/作废共用同一回退前校验，待完成/已取消删除补齐金额明细与提成异常检查。）**

### 4. 历史完成事实三类区分

新增 `OrderCompletionHistoryClassifier`（Application 层只读分类）统一判定订单完成历史：

| `kind` | 判定依据 | `cancelled → completed` / 重新完成路径 | 约束 |
|---|---|---|---|
| `never_completed` | 无未消费完成快照，且审计轨迹中没有完成/回退/作废等历史完成事实 | `complete_existing` 首次确认路径 | 按首次确认规则校验到院、凭证、消费日、直客费率；不得借用不存在的时间/费率 |
| `snapshot` | `latestUnconsumedCompletedSnapshot()` 存在 | 无业务字段差异（仅预约关联修复不算差异）且已有凭证→`restore_completion` 快照恢复；有差异/缺凭证→`complete_existing` 重新确认（权限用 `orders.restore_completion`） | 保留原订单 ID、原首次登记时间/精度、原负责人、原直客费率/规则快照；未修改直接恢复；修改过按重新确认并保留原首次登记时间（显式变更按既有更正规则处理并留痕）；直客原快照缺失或不一致时阻断人工核对 |
| `legacy_audit_no_snapshot` | 无未消费快照，但审计显示历史完成/回退/作废/删除等事实（旧版无快照回退） | **不自动完成/不自动恢复**；以 `legacy_completion_manual_review` 阻断，并引导使用只读 `orders:inspect-recovery` 人工核查 | 不得用当前日期、当前配置/当前费率、`created_at`、客户档案 `arrived_at` 或“首次完成”逻辑覆盖历史完成事实；不自动写入完成事实 |

- 分类优先级：`snapshot` 优先于 `legacy_audit_no_snapshot`；都没有则 `never_completed`。待完成订单若存在旧回退审计而无快照，`complete_existing` 同样按 `legacy_completion_manual_review` 阻断，不能误走首次确认。完成事实审计事件包括 `completed`、`completed_existing`、`reconfirmed`、`restored_completion`、`restored_original`、`voided`、`completion_rolled_back`、`corrected`，以及 `created`/`updated`/`deleted` 中前后状态为 `completed` 或 `previous_status=completed`/`rolled_back` 的记录；`appointment_associated`/`appointment_backfilled` 不属于完成事实。
- `orders:inspect-recovery --order=<ID> [--json]` 保持只读：输出审计候选、缺失字段、阻断原因和既有的 A/B/C 分类/下一步建议；供业务按原始凭据逐单裁定。存量恢复写操作不自动执行。
- 人工核查后的处理仍须保留原订单 ID 与审计追溯，不得直接用 SQL 改写状态/首次登记时间/费率；必要时按已批准的受控流程另行处理并留下依据。

### 5. 无预约历史订单的到院关联与补录

新增 `OrderStatusAppointmentService`（Application 层）作为到院候选、校验、关联/补录的唯一服务；所有方法在服务端校验，不信任客户端提交的客户/机构/到院事实。

1. **新订单不放开**：新登记、首次完成仍按既有规则要求同客户、同机构、状态为 `arrived/completed` 且 `arrived_at` 非空的有效预约；消费日非空时必须等于上海自然日的到院日期。不得通过本服务把新订单绕过预约/到院校验。
2. **历史订单候选匹配**：对缺少有效关联的订单，候选查询限定为**同客户、同机构**、状态 `arrived/completed` 且 `arrived_at` 非空；订单 `occurred_on` 非空时，只保留上海自然日到院日期等于 `occurred_on` 的候选（到院日按 `Asia/Shanghai` 解释）。候选按到院时间、ID 确定顺序；唯一候选由 UI 自动带入但仍需操作者确认，多候选必须由操作者显式选择，不由服务端擅自挑一个；无候选时不得用日期相同就自动关联。
3. **无候选时补录**：有权限人员提交**真实到院时间**后，服务端按以下顺序处理：
   - 显式给出 `appointmentId`：锁定并校验该预约（必须存在、同客户、同机构、`arrived/completed`）；无效/不存在/不匹配以 `orders.errors.appointment_not_found` 拒绝；若其 `arrived_at` 为空则写入提交的真实到院时间，已有 `arrived_at` 永不覆盖；随后关联订单。
   - 未给出 `appointmentId` 但给出 `arrivedAt`：先尝试可用既有记录——当前订单关联的 `arrived/completed` 预约（即使已到院也可作为当前关联），否则同客户/同机构下唯一一条 `arrived/completed` 且 `arrived_at` 为空的预约；写入/沿用真实到院时间并关联。若不存在可用既有记录（包括无记录、多条缺时间记录无法唯一确定），则**新建一条预约**：同客户、同机构，`status=arrived`，`arrived_at` 与 `scheduled_at` 均为提交的真实到院时间（`Asia/Shanghai` 墙钟），`owner_id` 取订单负责人（不存在/无效时回退操作人），`notes` 记录原因，并关联订单。
   - 校验不变：到院时间非空、不晚于业务当前时间、消费日非空时上海自然日到院日等于消费日；**禁止**用客户档案最新 `arrived_at`、`created_at`、当前时间或推测时间充当到院事实；已有 `arrived_at` 永不覆盖（提交不同日期视为矛盾事实，以 `orders.errors.legacy_arrival_locked` 拒绝），未来/非法/日期不一致分别以 `legacy_arrival_invalid`/`occurred_on_arrival_mismatch` 拒绝；补录或改变关联要求非空原因（为空以 `legacy_arrival_invalid`/`reason_required` 拒绝）。
4. **事务、版本与审计**：关联/补录在状态动作同一数据库事务内、版本与幂等校验之后执行，先锁订单行并锁定目标预约（新建在同事务内），再写入关联/到院时间；关联本身不推进 `orders.updated_at`，最终版本仍由原订单 `updated_at` 经 `nextUpdatedAt` 计算。**既有预约补录或改变关联**写订单审计 `appointment_associated`（`orders.audit.appointment_associated`）；**新建预约补录**写 `appointment_backfilled`（`orders.audit.appointment_backfilled`）；均含操作者、原因、IP、前后 `appointment_id`/`arrived_at`、`created`/`backfilled`、消费日。动作失败则新建预约/关联/补录一并回滚。
5. **快照恢复场景**：优先使用快照中的有效预约；快照缺少/失效预约时允许在恢复动作中以当前有效关联或本次显式选择/补录的预约满足到院前提，并记录审计；快照中的原消费日、原金额、原费率/负责人仍按快照恢复，不因本次关联而改用当前日期/费率。仅修复历史预约关联（空/无效→有效，或快照未提供有效预约）不视为业务字段差异，不触发重新确认；在两个有效预约之间改关联仍属于业务变化。**第五轮由 ADR-0016 补充**：到院关联/补录只发生在完成/恢复/重新确认的显式输入中；`rollback_completed`/`void_completed`/`delete_with_effects` 不自动关联、不自动新建预约，也不以客户档案 `arrived_at` 或当前时间补造到院事实。
6. **幂等载荷**：`OrderActionData`/`OrderStatusChangeData` 追加 `appointmentId`、`appointmentArrivedAt` 并纳入幂等 `payload_hash`；同键异载荷/异操作人/异订单按既有 `idempotency_conflict` 拒绝，重复重放返回原结果。
7. 关联/补录的额外角色权限沿用订单/预约维护与动作权限/作用域校验，不新增权限键；无权限用户只能看到阻断和候选信息，不能补录、新建预约或改关联。

### 6. 直客付款锁定缺口与最小保护

**缺口事实**：直客订单只有 `direct_order_commissions`（`active`/`voided`、负责人、费率、金额、首次登记时间、规则快照），没有付款状态机、付款流水、结算单或对账事实；直客提成也不进入 `settlement_items`。因此：

- 严格未结算守卫只能识别直客订单是否存在结算明细/差额/BD 引用，通常直客订单没有这些引用；
- 系统无法判断一笔 `active` 直客提成是否已经线下发放、部分发放或已对账；`active` 只表示“当前有效”，不等于“未付款”，`voided` 只表示“已撤销”，不等于“已退款/已追回”；
- 若员工/财务已线下发放提成，随后有权限人员将订单回退、作废或删除，系统会允许并按既有规则撤销提成（旧记录置 `voided`），恢复/重新确认时再生成新的 `active` 记录；系统不知道应追回旧款，存在重复发放、漏追回和线下对账不一致风险。

**本轮最小保护**（不改变上述模型，不新增表/migration/外部支付集成）：

1. **不伪造付款事实**：不把 `active` 当未付款、不把 `voided` 当已追回；文档、预览和运维手册必须明确声明“系统无法判断直客提成是否已线下发放”。
2. **回退/作废前可恢复性校验**：直客订单必须恰好有一条 `active` 直客提成，且负责人、费率、订单金额、提成金额、首次登记时间、规则快照相互一致并与订单一致；缺失、多条、金额/费率不一致时以 `commission_snapshot_invalid`/`duplicate_active_commission` 阻断，避免在提成事实不完整时进行不可逆撤销。
3. **快照与留痕**：直客提成的 `active` 不可物理删除；回退/作废/删除先写快照，旧提成记录保留并标记 `voided`（记录 `voided_at`、`voided_by`、`void_reason`），快照保留原负责人/费率/规则/首次登记时间；恢复/重新确认按快照生成新 `active` 记录并保留历史 `voided` 行；部分唯一索引继续保证每单最多一条 `active`。这样即使线下已付款，也能从 `active`/`voided` 与审计追溯变动，支持人工对账/追回。
4. **统一未结算守卫仍生效**：若直客订单存在任何结算明细、结算差额或 BD reviewed/confirmed/调整引用，六方向及删除/恢复全部阻断，超级管理员不能绕过。
5. **高风险权限 + 原因 + 审计 + UI 提示**：直客订单的状态更正/回退/作废/恢复要求对应高风险权限（`rollback_completed`、`complete`、`restore_completion`、`correct` 等），必须填写原因码与原因（`other` 等均须填写原因；**第五轮由 ADR-0016 修订为：普通动作必选原因类型、说明选填，`other`/补录到院/财务字段更正时说明必填，首次完成无需原因**）；统一“更改订单状态”面板顶部对直客订单始终展示专用提示（`data-test="status-direct-warning"`，文案 `orders.detail.direct_payment_gap_title`/`direct_payment_gap_hint`，zh_CN/ko_KR）：系统无法判断提成是否已线下发放、更改前先与财务确认、旧记录将置 `voided`/恢复按原快照重建 `active`、已发放款项需人工追回或核对；UI 测试对提示标题与 `data-test` 断言；审计记录操作者、IP、原因、前后状态与关联事实。**残余风险**：旧按动作 `action-preview` 与 `OrderEdit` 尚未显示同一提示，后续统一或引导使用统一面板（见“后果/残余风险”）。
6. **只读盘点与人工确认**：上线前与每次高风险操作前提供只读清单（见[上线手册](../operations/order-lifecycle-date-rollout.md)第四轮盘点 SQL）；`orders:inspect-recovery`、`app:business-anomalies` 的直客提成/重复 `active` 等只读项继续用于核对；财务需按线下发放台账逐一确认。系统不自动扣回、不自动阻止“可能已付款”的订单，也不以未经验证的付款标记限制合法更正。
7. **明确后续边界**：完整直客付款状态机、付款/退款/对账流水、外部支付或工资系统集成、自动追回/冲销、以付款状态自动锁定订单等，必须在后续独立 ADR 中设计表结构、迁移、权限、审计、并发与 UAT 方案；本轮不新增 migration/表/字段，不实现完整付款体系，不以“本轮最小保护”宣称已解决直客付款锁定问题。

### 7. 权限方案 A 与角色权限页快捷组合

采用**方案 A：复用既有五个细粒度权限，不新增“更改状态”权限键**，避免总权限绕过动作差异和既有作用域：

- 权限键保持：`{prefix}.orders.complete`、`{prefix}.orders.rollback_completed`、`{prefix}.orders.cancel`、`{prefix}.orders.reopen`、`{prefix}.orders.restore_completion`（`prefix ∈ {offline, direct}`）；每个方向所需组合见第 1 条。**准确矩阵**：首次确认（无快照）只要求 `orders.complete`；有快照重新确认要求 `orders.restore_completion`（**不要求 `orders.complete`**）；快照恢复要求 `orders.restore_completion`；来自 `cancelled` 的完成路径均追加 `orders.reopen`；重新确认发生财务字段变化时追加 `orders.correct`；缺凭证/补传凭证时追加 `order_evidence.upload`。
- 角色权限编辑页（RolePermissions / `role-permissions.blade.php`）在“未结算订单状态管理”标题下新增两个快捷组合：“线下订单（offline）”（`offline` 五项）与“直客订单（direct）”（`direct` 五项）。勾选后批量选入该 prefix 的上述五个权限；取消勾选只移除这五个权限并清理其待保存 scope 草稿，不改变其它已选权限、其它角色或授权历史。新增 zh_CN/ko_KR 成对文案（仓库不新增 en）。
- **可用性与 scope 不扩大**：快捷组合只对“当前账号的可编辑选择范围覆盖全部五个权限”的用户启用（五个键均为高风险权限，按既有规则通常仅超级管理员可批量选择）；不可用/只读时控件禁用并提示，服务端再次校验，无权限抛 `permissions.status_combos.forbidden`。快捷组合不授予新的数据范围：某个组合键若已选且其既有 scope 在当前允许范围内，保留原 scope 不变；否则按目录顺序复用同 prefix 已选订单权限的 scope（如 `orders.view`/`orders.cancel` 的 `own`、`group`、`organization_read`）；没有可复用时使用该权限允许的最低范围（优先 `own`，`own` 不可用时取该权限允许的第一个）。不得因为快捷组合默认升级为 `group`/`organization_read`；取消组合也不得擅自改变其它权限的 scope。
- 快捷组合的添加/移除只改变角色权限页的待保存选择；预览、保存、高风险确认和审计仍走既有 `PermissionManagementGateway`（权限预览/保存、越权与角色范围校验），非管理员不能操作，不能自助提权。新权限组合不改变权限键集合、`PermissionCatalog` 语义或既有 `requires` 依赖；保存时仍校验依赖权限并给出明确错误。
- 快捷组合与功能开关独立：授予权限不等于启用恢复/作废/删除；动作仍先检查 `ORDER_LIFECYCLE_RECOVERY_ENABLED` / `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`，关闭时 UI 隐藏/说明且服务端拒绝。
- 现有按动作权限校验、作用域（负责人/代理商/业务组/组织读取）和超级管理员系统身份规则保持不变；`forbidden` 不泄露财务摘要。

### 8. UI 统一“更改订单状态”入口

- 订单详情页新增统一“更改订单状态”面板（`data-test="status-transition-panel"`，Livewire `changeOrderStatus` / `OrderManagementWorkspace::changeStatus`）作为六方向主入口：展示当前状态、其余两个目标状态（三状态两两转换即六方向）、锁定阻断、所选目标的影响预览/输入与确认。未选择目标时，既有按动作按钮/原因/预览区保留兼容；选择目标后旧按钮区隐藏，统一由面板预览并提交。目标是否可用、阻断原因与预览数据全部来自 `OrderStatusTransitionService::panel()`/`describeActions`/`previewAction`，页面不自行推断或伪造可用性。回收站/删除/恢复原状态保留既有入口并同样使用服务端结果。**（第五轮由 [ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 修订：改为标题右侧“更改状态/更多操作”入口与统一弹窗；未选目标时不展示原因/预约/凭证/影响，旧按动作按钮/旧预览/完成面板/原因区/全局阻断聚合从页面移除；删除移入“更多操作”并使用独立确认弹窗；已删除订单的恢复订单/恢复原完成状态从“更多操作”进入；目标可见性、硬阻断、可补充输入与锁定原因仍全部来自服务端 `panel()`/`deletePanel()`/`restorePanel()`。）**
- 面板顶部对直客订单（`source_type='direct'`）始终展示直客付款锁定提示（`data-test="status-direct-warning"`，`orders.detail.direct_payment_gap_title`/`direct_payment_gap_hint`，zh_CN/ko_KR，包含“系统无法判断是否已线下发放、先与财务确认、旧提成置 `voided`/恢复按快照重建 `active`、已发放需人工追回”）；选择目标后先调用服务端预览并展示：前后状态、将执行的动作/路径（首次确认、快照恢复或重新确认）、财务锁定阻断、直客提成变更与线下发放核对提示、到院候选/补录、凭证/消费日、原因与输入项；被 `forbidden` 时只显示无权限，不展示财务摘要；`feature_disabled` 优先。财务/BD 锁定时面板整体提示锁定，不展示可直接提交的目标。
- 提交前必须填写原因码（`duplicate/misentry/test/wrong_link/other`）和原因（`other` 等均须填写原因）；`pending → completed` 按既有首次确认表单要求补凭证/消费日；`cancelled → completed` 由服务端按历史分类自动选择路径并在预览中说明，操作者不能手动选择“假装首次完成”或覆盖原费率/首次登记时间；`legacy_audit_no_snapshot` 显示人工核查摘要（核查分类、历史消费日/首次登记时间候选、缺失项）与只读命令提示，不提供直接完成按钮。**（第五轮由 [ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 修订：原因码集合扩展为八码；普通动作只要求原因类型、说明选填；首次完成无需原因；`other`/补录到院/财务字段更正必须说明；说明为空时以当前 Locale 标准原因标签生成规范审计文本并保留 `reason_code`；已有有效预约/消费日期/凭证直接复用，已有凭证默认折叠、无 `order_evidence.upload` 权限时隐藏上传。）**
- 需要到院前提的目标若当前无有效关联，面板列出按同客户/同机构/消费日匹配的候选到院记录：唯一候选自动带入并提示确认，多候选必须由操作者显式选择；无候选时显示“真实到院时间”补录输入。提交时携带 `appointmentId`/`appointmentArrivedAt`。多候选未选择、补录时间非法/未来/与消费日不一致、显式 `appointmentId` 无效时服务端拒绝并返回明确错误，不由前端默认挑一条；无候选提交真实到院时间时，服务端优先使用当前/唯一既有缺时间记录，否则新建已到院预约并关联（见第 5 条）。
- 提交携带 `expectedVersion`、`requestId`；重复点击/重放按幂等返回原结果，版本过期提示刷新后重试，不在失败时保留本地乐观状态。成功后重新加载订单详情和可用动作；不提供“仅改数据库状态”的隐藏字段或通用状态下拉。
- 旧按动作页面/接口保留兼容；新入口和旧入口最终走同一 `OrderStatusTransitionService`/网关、同一权限与守卫。界面与提示仅使用现有 `zh_CN`/`ko_KR` 文案，不新增语言。

### 9. 并发、幂等、开关与缓存

- 六方向写入由 `OrderStatusTransitionService::changeStatus()` 映射到 `DatabaseOrderLifecycleGateway` 单事务：先按既有规则获取 `OrderPeriodLock` 的代理商+消费月键（跨月/恢复按排序键覆盖旧月/新月/快照月），再取订单行锁、到院记录行锁，重放操作键并校验 `expectedVersion`、权限、严格未结算守卫、可恢复性校验与输入，再执行关联/快照/完成效果；任一步失败全部回滚。
- `requestId` + `operation_id` 幂等、`payload_hash`（`OrderActionData`/`OrderStatusChangeData` 新增 `appointmentId`/`appointmentArrivedAt` 并纳入）、`restored_from_snapshot_id` 唯一消费规则沿用 ADR-0013/0014；同键同载荷同操作人重放返回原结果，同键异载荷/异操作人/异订单为 `idempotency_conflict`，版本过期 `stale_version`，非法状态/参数按既有明确错误返回。
- 功能开关沿用两个既有变量，第四轮不新增开关：`ORDER_LIFECYCLE_RECOVERY_ENABLED` 控制 `complete_existing`、`rollback_completed`、`restore_completion` 及其 `cancelled → completed` 一步完成路径；`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` 控制 `void_completed`/`delete_with_effects`；`cancel`、`reopen` 保持既有可用性。关闭开关时新入口隐藏/说明且服务端 `feature_disabled` 拒绝；严格未结算守卫与回退可恢复性校验不受开关影响。
- 写成功后继续通过 `ReportDataVersion::bumpAfterCommit()` 在最外层事务提交后递增报表数据版本；六方向不引入新的缓存键、不直接清缓存、不改变看板 `v14` 键格式。事务回滚/嵌套 savepoint 回滚不递增版本，Redis 异常只记录 warning 不阻断已提交业务。
- 关联到院/补录不改变 `orders.updated_at`，也不提前递增版本；最终版本由原 `updated_at` 推进一次。动作审计、快照、提醒效果与状态在同一事务内提交；外部通知/队列按既有提交后处理。

## 理由

- **统一入口但不统一放宽权限**：把六方向收口到一个页面入口和一份服务端评估器，能让“各方向规则一致、预览与执行一致”；同时保留五个既有权限和原有作用域，比新增“改状态”总权限更符合最小权限，避免一次授权可遍历全部危险方向。
- **严格未结算守卫扩张到所有方向**：如果只锁回退/作废，操作者仍可通过取消/重开/首次完成等路径改变已完成订单事实；草稿月结明细也可能在审核前被改单。统一失败关闭虽增加人工处理，但不会删除或绕开已存在的财务/BD 引用。
- **回退前先证明可恢复**：快照只有在到院、首次登记时间、提成快照、明细金额一致时才值得写；否则恢复时只能猜测或报错。把校验放在破坏性动作之前，避免制造“有快照但不可恢复”的中间状态。
- **历史三类分开**：`never_completed` 与 `snapshot` 可以自动处理，因为事实完整且路径可验证；`legacy_audit_no_snapshot` 缺少原费率/原登记事实，任何自动补齐都会覆盖历史，必须交给只读核查与人工凭据处理。
- **到院候选/补录显式化**：历史订单确实可能缺关联，但“同客户同机构同消费日”的候选可能多解，客户档案最新 `arrived_at` 更可能是最近一次到院而非本单。显式选择与有权限补录能补齐历史事实，又不污染新订单的严格到院规则。
- **直客只做最小保护**：在没有付款模型的前提下声称“已解决直客付款锁定”是不诚实的；可验证的最小保护是保留快照与原费率、留痕旧 `voided`/新 `active`、统一守卫、高风险权限+原因+审计+明确 UI 提示、只读盘点和财务人工确认。完整付款状态机需要独立领域设计与迁移，不能在本轮夹带。
- **复用而非重写**：动作、快照、锁、幂等、缓存失效、日期与提成规则已经过第三轮验证；本轮新增分类器/到院服务/统一入口与守卫，不重复造账本或事件总线。

## 后果

- **无数据库结构变更**：不新增 migration/表/列/索引；快照、审计、提成与到院表沿用既有结构。部署重点为同一提交的 app/web 镜像、语言包与权限页快捷组合；`ORDER_LIFECYCLE_RECOVERY_ENABLED`/`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` 仍默认 `false`，按上线手册分阶段开启。
- **更严格的阻断**：任何带有结算明细（含草稿）、结算差额、BD reviewed/confirmed 明细或 BD 调整的订单，所有状态转换均被阻断；需要先在既有月结/BD 流程处理引用。恢复/作废/删除的可用范围可能缩小，UAT 必须按第 10 节只读清单先盘点并向业务解释。
- **旧数据需要先补事实**：缺少有效到院、首次登记时间、提成快照或明细金额不一致的已完成订单无法直接回退/作废；需先按第 5 条关联/补录到院或人工核对，仍不满足则保持阻断。旧无快照回退只能走只读核查与人工处理，不自动恢复。
- **直客付款缺口仍在**：系统仍不知道直客提成是否线下发放；本轮只能提供可追溯的快照/`voided`/`active`/审计/警告/权限与只读盘点。若财务已发放且需追回，仍需线下流程；未按要求核对就执行高风险动作可能造成重复发放，必须在 UAT/生产前完成财务盘点与操作培训。
- **权限页与文案变化**：角色权限页新增两组快捷勾选和 zh_CN/ko_KR 文案；默认不自动授予任何角色，管理员需按需为角色勾选并走既有预览/保存/高风险确认。权限键、scope 模型、角色历史不变。
- **页面入口变化**：订单详情新增统一“更改订单状态”面板作为六方向主入口，旧按动作按钮在未选择目标时仍保留兼容；旧动作端点/旧 `changeStatus` 受同一守卫；依赖旧按钮文案或旧交互的自动化测试、人工脚本与培训材料需同步更新。**（第五轮由 [ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 进一步收敛为弹窗入口并移除旧按钮/旧预览，旧后端接口继续兼容。）**
- **测试与文档**：既有涉及 `cancel`/`reopen`/`complete_existing`/`restore_completion`/删除恢复的夹具若带结算/BD 引用或缺少到院/首次登记/提成快照，会被新守卫阻断，需按业务规则更新夹具或断言（见 ADR-0014 与项目状态）；新增六方向/守卫/分类/到院/权限组合测试。第四轮测试与完整本地门禁已通过（见“验证”节）；UAT/Production 未验证。
- **残余风险**：直客付款缺口（需后续 ADR）；统一面板已展示直客提示，但旧按动作 `action-preview` 与 `OrderEdit` 未显示同一提示（后续统一或引导使用统一面板）；历史无快照完成事实依赖人工核查；~~`delete_with_effects` 删除已完成不在回退前可恢复性前置校验~~（**第五轮由 ADR-0016 修订：已纳入统一回退前校验**）；BD 跨季度更正既有缺口、应用层 advisory lock 仅同一 PostgreSQL 实例、存量恢复写操作不自动执行等 ADR-0014 残余风险继续存在。

## 验证

- **实现与测试状态（2026-12-23 本机，完整本地门禁已通过；历史记录，第五轮见 ADR-0016 与项目状态顶部）**：`OrderStatusTransitionService`/`OrderStatusGuard`/`OrderStatusChangeData`、`OrderStatusAppointmentService`（含无可用到院记录时新建 `arrived` 预约补录）、`OrderCompletionHistoryClassifier`、评估器/快照/检查器、网关接线、工作区、统一面板与权限页快捷组合、直客面板提示（`data-test="status-direct-warning"` + `orders.detail.direct_payment_gap_title/hint` zh/ko）均已落地；第四轮专项测试、旧测试调整与完整门禁通过（详见下条与[项目状态](../project-status.md)顶部）。**UAT/Production 未部署、未迁移、未验收；本机结果不代表目标环境已验证**（旧 `action-preview`/`OrderEdit` 无直客提示等残余仍在）。
- **必须覆盖的自动化验证**（实现后由 lead 串行执行）：
  1. 六方向矩阵：`pending/completed/cancelled` 两两转换、统一入口路由到 `complete_existing`/`cancel`/`rollback_completed`/`void_completed`/`reopen`/`restore_completion`；`cancelled → completed` 首次完成/快照恢复/已编辑重新确认三分支与 `legacy_audit_no_snapshot` 阻断；同事务无中间 `pending` 提交、版本单次推进、`reopen`+完成权限校验。
  2. 严格未结算守卫：`settlement_items`（draft/generated/reviewed/approved/paid/reconciled 等）、`settlement_adjustments`、BD reviewed/confirmed 明细、BD 调整为 blocker 时，六方向及删除/恢复全部阻断、无任何写入；超级管理员不能绕过；`feature_disabled`/`forbidden` 不泄露财务摘要。
  3. 回退前可恢复性：`appointment_missing`、`first_registration_time_missing`、`commission_snapshot_invalid`（直客 0/多 active、负责人/费率/金额/规则不一致；代理缺失或费率/金额/规则不一致）、`order_items_amount_mismatch` 均在写快照前阻断；通过后快照与恢复保留原首次登记时间/原费率/原负责人/原消费日。
  4. 历史三类与只读核查：`OrderCompletionHistoryClassifier` 三类判定；`legacy_audit_no_snapshot` 阻断 `legacy_completion_manual_review` 且不写完成/费率；`orders:inspect-recovery` 只读、不写表/缓存/文件；旧无快照候选输出。
  5. 到院关联/补录：同客户同机构同消费日候选、唯一候选确认、多候选必须显式选择；无候选提交真实到院时间时先尝试当前/唯一既有 `arrived/completed` 记录，否则新建 `status=arrived`、`arrived_at`/`scheduled_at`=真实到院时间、`owner` 取订单负责人/操作人、`notes` 记原因的预约并关联（不因无记录/多条缺时间记录拒绝；仅显式 `appointmentId` 无效/不匹配才 `appointment_not_found`）；未来时间/日期不一致/用客户档案 `arrived_at` 猜测/覆盖已有 `arrived_at` 被拒；既有预约补录/关联写 `appointment_associated`、新建预约补录写 `appointment_backfilled` 审计，均不推进 `orders.updated_at`；快照缺预约时允许当前/新关联满足且仅预约修复不算业务差异；失败回滚关联/新建/补录；幂等载荷含 `appointmentId`/`appointmentArrivedAt`；新订单严格规则不变。
  6. 直客最小保护：快照保留原提成、旧 `voided` 留存、恢复新增 `active`、部分唯一约束与 `commission_snapshot_invalid`/`duplicate_active_commission`；统一状态面板顶部直客订单显示 `data-test="status-direct-warning"` + `direct_payment_gap_title/hint`（zh/ko），UI 测试断言，原因/权限/审计与只读直客盘点可执行；旧 `action-preview`/`OrderEdit` 不显示同一提示列为残余/后续。
  7. 权限组合与动作权限：首次确认（无快照）只要求 `orders.complete`，有快照重新确认要求 `orders.restore_completion`（不要求 `orders.complete`），快照恢复要求 `orders.restore_completion`，来自 `cancelled` 均追加 `orders.reopen`；角色权限页 offline/direct 两组添加入选五个权限、取消移除五个权限（含 scope 草稿）、不改变其它权限；已有 scope 复用、无 scope 取最低（`own` 优先）；不扩大 scope；预览/保存/高风险校验/非管理员拒绝；中韩文案无缺失。
  8. 回归：`occurred_on` 归因/看板缓存 `bumpAfterCommit`、直客按首次登记选费率、提醒生命周期、月结/导入并发锁、报表日期时区、模块边界、`PermissionCatalogTest`、`LocalizationCompletenessTest` 等既有测试更新后通过。
- **静态/文档/构建门禁（2026-12-23 本机）**：`docker compose exec -T app composer ci:check` **exit 0**（624.73s）：docs check **59 Markdown / 15 ADRs**、Pint **745 files PASS**、PHPStan **604/604 paths, 0 errors**、PHPUnit **916 passed / 10,702 assertions**（第三轮基线 875/9,825 → 新增 41 tests / +877 assertions）、ModuleBoundary **1 passed**；`docker compose exec -T vite npm run build` **exit 0**（**597 modules**；app JS 1,118.59 kB/gzip 370.71 kB、CSS 304.93 kB/gzip 43.20 kB，保留 >500kB 提示）。新增 `OrderStatusTransitionTest` 23/482、`OrderStatusTransitionUiTest` 7/91、`RolePermissionStatusComboTest` 11/304；3 个旧测试夹具/断言调整后回归通过；失败基线复现（`OrderManagementTest` 1 failed、`RolePermissionStatusComboTest` 首版 2 failed、`OrderStatusTransitionTest` 首版 11 failed 及 `REPLAY_ACTION_MAP` 修复）见[项目状态](../project-status.md)顶部。UAT/Production 未部署、未迁移、未验收。
- **UAT/生产前**：按[上线手册](../operations/order-lifecycle-date-rollout.md)完成备份、第四轮只读盘点（草稿月结/BD 占用、无预约候选、历史无快照、直客提成台账）和阶段 1/2 验收；财务先确认直客提成发放台账，再开放对应权限与开关。本机验证不等同于 UAT/Production 已验证。
