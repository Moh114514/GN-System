# ADR-0017：订单生命周期第六轮兼容性、幂等与直客提示一致性

- 状态：Accepted
- 日期：2026-12-25
- 第七轮补充（2026-12-26）：补齐本 ADR 重放规则的落地细节——`REPLAY_ACTION_MAP` 同时约束目标状态并在 `changeStatus()` 新流转逻辑前识别历史请求；网关首次完成无原因历史重放在后续回退留有快照时仍可识别；Livewire 旧页面（删除/状态/恢复）在面板预检前识别已记录操作并直达网关重放，状态变化时提示刷新且不再 404；`OrderEdit` 删除收费明细后刷新财务预览；合法重放不触发额外报表缓存版本失效。本轮为缺陷修复，不改变本 ADR 边界，无新增 migration/环境变量/权限键/依赖；`OrderReasonPolicy::hashText()` 对“手动填写标准原因标签”与空说明的摘要歧义记录为已知限制，另行规划。
- 关联：[ADR-0013](0013-order-date-contract-lifecycle-snapshot-and-recovery.md)、[ADR-0014](0014-settlement-order-concurrency-and-fail-closed-guards.md)、[ADR-0015](0015-unsettled-order-status-transition.md)、[ADR-0016](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)
- 边界：本 ADR 修订 ADR-0015/0016 中关于“旧删除与组合删除适用条件”“删除财务保护覆盖范围”“幂等重放动作识别与原因文本摘要”“直客付款提示覆盖范围”的表述；不改动六方向动作矩阵、权限映射、快照账本、严格未结算守卫、原因必填矩阵、无到院历史单撤销边界、删除完成态快照校验、看板缓存 `v14` 与直客费率口径。**不新增 migration、权限键、环境变量或 Composer/npm 依赖；不改变两个生命周期开关默认值；不实现直客付款状态机或财务对账。**

## 背景

第五轮完成订单详情弹窗化、`OrderReasonPolicy` 与无到院历史单撤销后，代码审查发现以下兼容性与一致性问题：

1. **默认开关下旧删除能力回归**：统一删除弹窗只按 `delete_with_effects` 判断功能开关。组合动作开关关闭（阶段 0/1，默认值）时，已取消订单的删除入口消失；`OrderDetail`/`OrderManagementWorkspace` 没有解析到旧 `soft_delete`。上一轮修复仅把两条 UI 测试固定到 `true/true`，未修复产品行为。
2. **跨动作幂等误判**：`DatabaseOrderLifecycleGateway::replayFor()` 用已落库动作重算期望摘要，且不校验落库动作是否属于当前入口。`void_completed` 成功后复用同一 `requestId`/载荷调用 `delete_with_effects`，或 `cancel` 后调用 `reopen` 等，会被误判为合法重放并返回成功，新动作实际未执行。并发唯一约束冲突后的重放分支也未校验允许动作/操作人/权限。
3. **旧 `soft_delete` 缺少财务保护**：`delete_with_effects` 对已取消订单检查 active 提成/代理提成行与金额明细一致性，而旧 `softDelete()` 仅检查权限、状态、版本和未结算守卫；恢复默认删除入口会把该缺口暴露给统一弹窗。
4. **Locale 影响幂等摘要**：原因说明为空时 `OrderReasonPolicy::resolve()` 用当前 Locale 的标准标签填充 `reason`，该文本进入 `payload_hash`。同一请求在中文提交、韩文重试会得到不同摘要并报 `idempotency_conflict`；历史快照摘要中也保存了首次 Locale 的标签文本。
5. **直客付款提示覆盖不一致**：现有提示只按“直客订单”无条件显示，未区分动作是否实际影响直客提成（取消/重开/待完成或已取消删除不涉及提成却仍提示）；删除后“恢复原完成状态”弹窗与 `OrderEdit` 更正直客订单没有提示，且无服务端影响判定；测试中没有任何 `direct-payment-gap-hint` 断言。

## 决策

### 1. 统一删除入口的服务端动作解析（功能开关矩阵）

`OrderLifecycleActionEvaluator::resolveDeleteAction(Order)` 成为删除动作的单一解析点；`deletePanel()`、页面展示、原因选项、影响预览与最终执行共用同一规则，执行时服务端重新读取订单状态、开关、权限与财务守卫：

| 订单状态 | 阶段 0 `false/false` | 阶段 1 `true/false` | 阶段 2 `true/true` | 非标准 `false/true` |
|---|---|---|---|---|
| 待完成 | 禁止 | 禁止 | `delete_with_effects` | `delete_with_effects` |
| 已完成 | 禁止 | 禁止 | `delete_with_effects` | 禁止（依赖恢复能力） |
| 已取消 | `soft_delete`（普通删除） | `soft_delete`（普通删除） | `delete_with_effects` | `delete_with_effects` |
| 已删除/非 active | 禁止 | 禁止 | 禁止 | 禁止 |
| 财务锁定 | 禁止（显示锁定事实） | 禁止 | 禁止 | 禁止 |

- 组合动作开关关闭时，已取消订单通过统一删除确认弹窗执行旧 `soft_delete`（不写完成快照、不改提成/提醒）；原因类型按 `OrderReasonPolicy::codesFor('soft_delete')` 且非必选，说明选填（`other` 必填说明）；标题、描述、影响预览与成功提示使用实际动作；不恢复旧版分散操作按钮。
- 组合动作开启时按原第五轮规则使用 `delete_with_effects`；`completed` 仍要求恢复开关开启，非标准 `false/true` 组合不会放行已完成订单删除；待完成/已取消删除只受组合开关约束。
- `OrderManagementWorkspace::deleteOrder(OrderActionData)` 是详情页统一删除执行入口；`OrderStatusTransitionService::delete()` 先按 `requestId` 已记录操作（`deleted`/`delete_with_effects`）路由重放，否则按当前订单状态/开关解析动作。`softDelete` 的 workspace 可见性允许 `withTrashed`，使删除后的合法重试能到达网关重放校验。
- 页面展示、影响预览、原因选项与最终执行使用同一 `action`，`deleteImpactRows()` 按 `preview.summary` 的 `will_rollback`/`will_cancel` 生成影响行，避免 `soft_delete` 或已取消删除展示不存在的提成/提醒/快照影响。

### 2. 旧软删除与组合删除共享已取消/待完成财务保护

- `OrderLifecycleActionEvaluator::addNonCompletedDeletionBlockers()` 成为待完成/已取消删除共有校验：直客存在 `active` 提成 → `commission_snapshot_invalid`；非直客存在 `order_commissions` → `commission_snapshot_invalid`；存在明细且明细合计不等于订单金额 → `order_items_amount_mismatch`；空明细/零金额不因该检查阻断；`voided` 直客提成允许删除；不要求历史完成快照。
- `delete_with_effects` 非完成分支与 `soft_delete` 分支都调用该共享方法；`DatabaseOrderLifecycleGateway::softDelete()` 在状态/版本校验后、写入前重新调用评估器并 `throwIfBlocked()`，保证预览与写入来自同一核心校验，失败在事务内回滚且不写审计/操作行/订单字段。
- 已完成订单继续使用 `addRollbackRecoverabilityBlockers()` 与 `duplicate_active_commission`；未结算/BD 锁、权限、状态、版本和幂等规则不变。`soft_delete` 仍只允许已取消订单、无开关门槛，受严格未结算守卫约束。
- `lang/zh_CN/orders.php` 与 `lang/ko_KR/orders.php` 的 `orders.errors.order_items_amount_mismatch` 改为中/韩双语阻断提示（原为英文占位）。

### 3. 幂等重放按入口限定落库动作，并保持跨 Locale 稳定

- `replayFor()` 增加“本入口允许的落库动作集合”校验，不匹配立即抛 `order_lifecycle.errors.idempotency_conflict`；同时继续校验 `operation_id`、`order_id`、`actor_id`、业务载荷摘要与重放权限。各入口允许集合：

| 入口 | 允许的落库 action |
|---|---|
| `updatePending` | `updated`、`corrected` |
| `cancel` / `reopen` / `softDelete` / `restore` | `cancelled` / `reopened` / `deleted` / `restored` |
| `rollbackCompleted` / `voidCompleted` / `deleteWithEffects` | `rollback_completed` / `void_completed` / `delete_with_effects` |
| `completeExisting` | `complete_existing`、`reconfirmed` |
| `restoreCompletion` | `restore_completion`、`restore_original` |

- `persistOperation()` 并发唯一冲突分支使用相同规则：校验落库动作在允许集合内、`order_id`/`actor_id`/`payload_hash` 一致，并调用 `authorizeReplay()` 重新校验当前权限。
- 请求摘要中的原因字段使用稳定身份文本：`OrderReasonPolicy::hashText()` 先保留 `reason_code`；说明为空或等于该码在任一受支持 Locale（`zh_CN`/`ko_KR`）下的标准标签时，摘要中的 `reason` 归一为空字符串；用户显式填写的说明继续参与摘要。
- 审计文本、快照 `reason`、订单取消/删除原因与页面展示仍保存首次请求 Locale 的规范化原因文本，不因摘要归一化而改变；不重写历史快照/审计。
- 历史兼容：仅当本次请求的归一化说明为空、`reason_code` 一致、且旧行 `reason` 是任一受支持 Locale 的标准标签时，`replayFor()` 允许用旧行 `reason` 计算一次 legacy 摘要并 `hash_equals` 比较；旧行自定义说明或本次请求自定义说明变更仍严格冲突。新写入行使用新摘要格式。

### 4. 直客提成与付款风险提示按实际财务影响展示

- 评估器 `summary['direct_commission_affected']` 由服务端根据 `source_type === 'direct'` 且 `commission.original.id` 非空（作废旧提成）或 `commission.expected` 非空（创建/恢复提成）计算；`panel()` 各目标、`deletePanel()`、`restorePanel()` 与只读 `previewAction()` 摘要均携带该布尔值。
- 覆盖范围：
  - 保留：直客已完成回退/作废、删除直客已完成订单、直客重新确认并重建提成、恢复原完成状态（状态弹窗与删除后恢复弹窗）、更正直客已完成订单且财务字段（金额/消费日期/项目合计）变化会 void 并重建提成；
  - 不显示：直客待完成/已取消取消或重开、删除直客待完成/已取消订单、仅恢复为已取消状态、普通非财务字段编辑、代理商订单。
- 提示组件提取为 `resources/views/livewire/orders/_direct-payment-gap.blade.php`（`data-test="direct-payment-gap-hint"`，`data-payment-gap-context="status|delete|restore|edit"`）；状态弹窗使用 `orders.detail.direct_payment_gap_title/hint`，删除弹窗同用该文案，删除后恢复原完成弹窗使用新增 `orders.detail.direct_payment_gap_restore_title/hint`，`OrderEdit` 使用新增 `orders.edit.direct_commission_gap_title/hint`（中韩成对）。
- `OrderManagementWorkspace::previewOrderUpdate()` 提供 `OrderEdit` 服务端影响预览：按网关相同的财务字段规则（明细合计/金额或消费日期变化）与 `direct` 仅 `completed` 判定 `direct_commission_affected`，并比较 active 提成 owner 与订单 `owner_id` 返回 `owner_changed`；预览按当前数据范围授权，不改变权限或操作流程，不新增确认弹窗/勾选框。
- `index` 占位等渲染规则保持：未选目标不渲染提示；同弹窗只渲染一处；无上传/无权限/硬阻断等既有行为不变。`action-preview` 页面钩子在第五轮已移除，旧后端 `previewAction`/`describeActions` 仅保留只读兼容，不承担 UI 提示。
- 完整直客付款状态机、付款登记、财务对账与自动追回仍不在本轮，须另立 ADR；提示不能表述为已实现付款锁定。

### 5. 测试环境开关隔离

- `.env.testing.example` 显式补充 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false` 与 `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false`；本地 `.env.testing` 同步（忽略文件），避免 compose `.env` 的 true 注入测试子进程导致本机与 CI 行为分叉。
- 测试必须显式 `config(['order_lifecycle.*' => ...])` 设置所需阶段，不依赖开发机 `.env` 默认值；覆盖四种开关组合、跨动作幂等、Locale 切换/历史摘要兼容、旧 `soft_delete` 财务保护及直客提示覆盖。禁止为通过测试而开启全部开关或删除既有断言。

## 理由

- 统一删除入口必须按当前阶段解析到实际动作，才能在默认关闭状态下保持上线手册承诺的旧能力，同时让阶段 2 的组合删除继续生效；保留单一确认弹窗比恢复旧按钮更符合第五轮交互收敛方向。
- 删除是最不可逆入口，旧 `soft_delete` 与 `delete_with_effects` 若校验不同会形成绕过路径；共享评估器方法并在网关写入前再次评估可消除预览/写入漂移。
- `requestId` 必须绑定一笔业务操作；按入口限定 stored action 既修复误判，又保留 `complete_existing/reconfirmed`、`restore_completion/restore_original` 等合法别名重放。
- 自动翻译的原因文本是展示层派生数据，不应改变请求身份；在摘要边界归一化并保留 legacy 回退，可同时解决跨 Locale 重放与历史行兼容，而不改写历史数据。
- 直客付款提示应提示“真实发生提成变化的风险”，用评估器已有影响摘要驱动展示，避免对取消/重开等不产生提成的动作制造噪音，并补齐恢复弹窗与编辑页两个可见入口。

## 备选方案

- 恢复旧版分散式删除按钮或新增独立旧删除弹窗：与第五轮弹窗化目标冲突，不采用。
- 直接给 `soft_delete` 放宽完成态/待完成态能力：会绕过已完成严格快照校验与组合开关门禁，不采用。
- 通过新增 `payload_hash_version` 列或重写历史 `payload_hash`：需要 migration 且历史行缺少重建 extra 的原始原料，收益不抵成本；采用摘要归一化 + 受控 legacy 候选比较。
- 为幂等冲突按当前订单状态重新推断历史动作：合法重试会因状态变化失败，不采用。
- 所有直客动作无条件显示付款提示，或仅在前端判断是否财务变化：前者噪音误导，后者可能漂移；采用服务端影响摘要判定。
- 仅做文案调整而不补测试：上一轮文档曾声称 UI 已断言但实际无测试，本轮以自动化断言补齐。

## 后果

- 正面：默认开关下已取消订单删除恢复且沿用统一弹窗；两条删除路径财务保护一致；跨动作幂等误判与跨 Locale 重放冲突消除；直客提示覆盖恢复弹窗与编辑页并按实际影响展示；测试环境开关不再依赖开发机配置。
- 限制/残余：无到院历史单撤销后恢复仍需补录真实到院与凭证；旧审计无快照不自动恢复；直客付款缺口仍在（`active`/`voided` 不代表已付款/已追回，完整付款状态机/对账另立 ADR）；旧只读 `previewAction` 无 UI 提示；`soft_delete` 仍只支持已取消订单；历史旧格式摘要只对“空说明 + 标准标签”做兼容重放，旧行自定义说明变更仍冲突；BD 跨季度更正、advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在。
- 部署：无新增 migration、环境变量、权限键或依赖；三套环境无需新增迁移步骤，默认开关值不变。仍需按标准 RC/离线流程执行 UAT/Production 部署与验收，本机结果不代表目标环境已验证。

## 验证

- 自动化覆盖见 [项目状态](../project-status.md) 顶部第六轮小节：`OrderStatusTransitionTest` 新增/覆盖开关矩阵、旧 `soft_delete` 财务保护、跨动作幂等、Locale 切换与历史摘要兼容、直客影响标记；`OrderStatusTransitionUiTest` 覆盖默认开关删除弹窗、状态/删除/恢复原完成弹窗提示与 `OrderEdit` 提示（含韩文文案）；`OrderLifecycleConfigTest` 校验环境模板开关默认关闭；`OrderManagementTest` 两条旧 UI 用例恢复为显式 `false/false` 默认路径。
- 完整门禁、前端构建与未验证环境项记录在 [项目状态](../project-status.md) 顶部；UAT/Production 的迁移/验收步骤仍按 [上线手册](../operations/order-lifecycle-date-rollout.md)。
