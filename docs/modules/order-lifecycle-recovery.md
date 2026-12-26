# 订单生命周期动作、快照与原单恢复

本文描述 2026-12-22 至 2026-12-24 的订单生命周期能力：第三轮见
[ADR-0013](../adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)、
[ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)；第四轮“未结算订单状态自由更正”见
[ADR-0015](../adr/0015-unsettled-order-status-transition.md)；第五轮“订单详情弹窗化、原因策略与无到院历史订单撤销边界”见
[ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 与下文顶部小节。代码和自动化测试在
`feature/order-lifecycle-date-consistency` 分支工作区；第五轮本机开发库 `gn_system` 已执行新 migration（`Ran` batch 38），本机完整门禁与浏览器验收已通过
（`ci:check`：docs 61/16、Pint 751 files、PHPStan 606/606、ModuleBoundary 1 passed、PHPUnit 960 passed/17,877 assertions；`npm run build` 597 modules、`BUILD_EXIT=0`；详见[项目状态](../project-status.md)顶部）；
本轮已推送并更新既有 PR #88（不新建 PR；PR #88 open、未合并、mergeable=true；首次推送 head `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`，依赖修复 `b8d5020` 已推送，测试修复提交本次推送后 head 前移，最新以 PR #88 为准；push 时 pre-push hook 已运行并通过：PHPUnit 960 passed/17,877 assertions 562.08s、npm build 597 modules 55.60s）。**CI 两轮失败均已定位并修复**：run 1 51708784095（head `f6ab0cf`）因新披露安全公告 `spomky-labs/pki-framework` 1.6.4 在 `Audit PHP dependencies` 步骤失败（非代码/测试失败），修复 1（锁文件升至 1.7.0，仅 `composer.lock` 1 个包，无 `composer.json` 变更）已在 run 2 的 audit step 验证通过；run 2 51713543585（head `b8d5020`，2026-12-25T03:19Z 完成）audit 通过，但 `Run CI Checks` 958 passed/17,860 assertions、2 failed 均在 `OrderManagementTest`（两旧 UI 用例未显式置生命周期开关，本机 `.env` true 而 CI `.env.testing` 默认 false 导致 `delete_with_effects` 未执行；属测试环境假设问题，非产品回归），修复 2 为两方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);` 并定向复跑 2 passed/27 assertions，随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准；UAT/Production 尚未部署、未迁移、未验收。

## 2026-12-26 第七轮：旧页面重试、目标状态重放与编辑预览一致性（本机分支，未发布）

本轮为缺陷修复，补充 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md) 的落地细节，不改变既有业务边界；无新增 migration、环境变量、权限键或依赖。

- **页面层合法重试（R7-01）**：`OrderManagementWorkspace::recordedOperationAction()` / `OrderStatusTransitionService::recordedOperationAction()` 按 `(order_id, operation_id)` 查询已记录操作（仅用于识别重放路径；摘要、操作人、权限、目标和业务载荷仍由网关 `replayFor()`/`authorizeReplay()` 校验）。`OrderDetail::deleteOrder()`、`changeOrderStatus()`、`restoreOrder()`、`restoreOriginal()` 在面板/表单预检前识别已有操作并直达对应 workspace/gateway 重放；`deletePanel()` 使用 `withTrashed()` 并返回 `trashed`/`state_changed`，`restorePanel()` 返回 `trashed`/`state_changed` 并补齐 view 鉴权；`changeStatus()` 对 trashed 订单抛状态变化提示（不再 404/ModelNotFound）。旧页面与当前状态不一致（订单已被其他页面/用户删除、状态已变化或恢复后旧请求重试）时清理弹窗与临时输入、刷新或跳转订单中心，并提示新增中韩文案 `orders.detail.state_changed_refresh_required`（“订单已被删除或状态已变化，请刷新后查看最新订单信息。”）；旧页面 `render()` 检测到已删除订单时显示 `data-test="state-changed-notice"` 且不显示过期操作入口。
- **历史重放目标状态校验（R7-03）**：`REPLAY_ACTION_MAP` 集中保存 `action` 与 `target`；`changeStatus()` 在 `target===from` 与新流转 `plan()` 之前先按 `(order_id, operation_id)` 识别历史请求：映射存在且目标与本次提交一致 → 按原动作解析原因并走网关重放；目标不一致或映射缺失（如把 `restore_original` 复用为 `complete_existing`/`restore_completion`）→ `idempotency_conflict`；无记录时才进入正常状态转换。订单后续流转后重放原始请求不重新执行副作用、不覆盖后续状态。网关 `completeExisting()` 对已记录的首次完成无原因请求在回退留有快照后仍按首次完成重放解析，新请求仍按快照重新确认校验。
- **财务预览（R7-02）**：`OrderEdit` 统一 `refreshFinancialPreviews()`，`removeItem()` 删除收费明细后立即刷新直客付款提示与代理商预计提成/差额；金额恢复原值且消费日期未变时直客提示消失；保留最少一条明细、不改金额计算口径（各行 `amount_krw` 合计）与保存时事务校验。
- **报表缓存版本**：网关各写入口仅在发生实际写入时调用 `ReportDataVersion::bumpAfterCommit()`；合法幂等重放与冲突不再触发额外缓存版本失效。
- **已知限制（R7-06，暂缓）**：`OrderReasonPolicy::hashText()` 将受支持语言下与标准原因标签相同的文本归一为空，导致用户手动填写“信息误录”等标准标签与未填写说明得到相同摘要；影响低，本轮不修改历史快照/摘要格式或新增字段，后续如需严格区分用户原始说明与自动审计说明再独立规划。
- **测试与验证**：新增 `OrderDetailStateConsistencyTest`（12）、`OrderLifecycleReplayTest`（8）、`OrderEditFinancialPreviewTest`（8）；完整门禁、前端构建、浏览器/视觉验收与目标环境状态见[项目状态](../project-status.md)顶部。UAT/Production 未部署、未验收。

## 2026-12-25 第六轮：开关兼容、删除财务一致性、幂等与直客提示（本机分支，未发布）

本节是 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md) 的模块口径，修订下文第五/四/三轮关于删除动作开关解析、旧软删除财务保护、幂等动作/原因摘要与直客提示的表述。

- **开关与删除动作矩阵**：统一删除弹窗由服务端 `OrderLifecycleActionEvaluator::resolveDeleteAction()` 解析实际动作；`deletePanel()` 返回 `action`，页面标题/描述/影响预览/原因选项与最终执行共用同一规则：

  | 状态 | 阶段 0 `false/false` | 阶段 1 `true/false` | 阶段 2 `true/true` | 非标准 `false/true` |
  |---|---|---|---|---|
  | 待完成 | 禁止 | 禁止 | `delete_with_effects` | `delete_with_effects` |
  | 已完成 | 禁止 | 禁止 | `delete_with_effects` | 禁止（依赖恢复能力） |
  | 已取消 | `soft_delete` | `soft_delete` | `delete_with_effects` | `delete_with_effects` |

  组合开关关闭时执行旧 `soft_delete`（不写完成快照、不改提成/提醒；原因类型 5 码、非必选、说明选填）；组合开启时按第五轮规则执行。`OrderManagementWorkspace::deleteOrder()` 为统一执行入口，执行时服务端重新读取状态/开关/权限/财务守卫；`softDelete` 的 workspace 可见性允许 `withTrashed` 以支持删除后合法重放。旧 `soft_delete` 不支持待完成/已完成订单，非标准 `false/true` 不会放行已完成删除。
- **待完成/已取消删除统一财务保护**：`addNonCompletedDeletionBlockers()` 同时用于 `delete_with_effects` 非完成分支与 `soft_delete` 分支：直客存在 `active` 提成、非直客存在 `order_commissions` → `commission_snapshot_invalid`；存在明细且明细合计与订单金额不一致 → `order_items_amount_mismatch`；`voided` 直客提成、空明细、零金额不因该检查阻断；不要求历史完成快照。`DatabaseOrderLifecycleGateway::softDelete()` 在写入前重新调用评估器并 `throwIfBlocked()`，与预览共用核心校验，失败整事务回滚；未结算/BD 锁、权限、状态、版本和幂等规则不变。`orders.errors.order_items_amount_mismatch` 已补齐中韩双语。
- **幂等重放动作集合**：`replayFor()` 与 `persistOperation()` 校验落库动作必须属于本入口允许集合（`updated/corrected`、`cancelled`、`reopened`、`deleted`、`restored`、`rollback_completed`、`void_completed`、`delete_with_effects`、`complete_existing/reconfirmed`、`restore_completion/restore_original`），跨动作复用同一 `requestId` 返回 `idempotency_conflict`；继续校验订单、操作人、载荷摘要与重放权限。
- **原因摘要与 Locale**：`OrderReasonPolicy::hashText()` 使摘要使用稳定 `reason_code` 与归一化的用户说明——空说明或等于该码在 `zh_CN`/`ko_KR` 标准标签时，摘要 `reason` 归一为空；用户显式说明仍参与摘要。审计/快照/订单展示文本仍保存首次请求 Locale 的规范化原因文本。历史旧格式摘要仅在“本次归一化说明为空 + 原因码一致 + 旧行 `reason` 为受支持 Locale 标准标签”时做 legacy 候选比较，不重写历史行。
- **直客付款提示覆盖**：评估器摘要提供 `direct_commission_affected`（直客且 `commission.original.id` 非空或 `commission.expected` 非空）；`panel()` 各目标、`deletePanel()`、`restorePanel()`、只读 `previewAction()` 均带该标记。提示覆盖直客已完成回退/作废、删除已完成、重新确认重建提成、恢复原完成状态（状态弹窗与删除后恢复弹窗）及 `OrderEdit` 更正值客已完成订单的财务字段（金额/消费日期/项目合计）；直客取消/重开/待完成或已取消删除/普通非财务字段编辑及代理商订单不显示。提示统一由 `_direct-payment-gap.blade.php` 渲染（`data-test="direct-payment-gap-hint"`、`data-payment-gap-context`），新增 `orders.detail.direct_payment_gap_restore_title/hint` 与 `orders.edit.direct_commission_gap_title/hint`（中韩成对）。`OrderEdit` 使用 `OrderManagementWorkspace::previewOrderUpdate()` 服务端预览；不新增确认弹窗/勾选框/权限，不改付款状态机；旧只读 `previewAction` 仍无 UI 提示。
- **测试环境**：`.env.testing.example` 与本地 `.env.testing` 显式加入两开关 `false`；测试需显式 `config(['order_lifecycle.*' => ...])`，不依赖开发机 `.env`。本轮无新增 migration、环境变量、权限键或依赖，默认开关值不变；UAT/Production 未部署、未验收。完整验证记录见[项目状态](../project-status.md)顶部。

## 2026-12-24 第五轮：详情弹窗、原因策略与无到院历史单撤销（本机分支，未发布）

本节是 [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 的模块口径，补充并修订下文第四轮/第三轮描述中
被覆盖的部分（尤其是“所有动作必填原因说明”“回退/作废前必须有效到院”“删除已完成不在回退前校验”“首屏统一面板 + 旧按钮兼容”等表述）；
快照账本、并发/幂等/版本/期间锁、历史完成三类分类、到院候选与补录、提醒、直客付款缺口边界与报表缓存口径仍按 ADR-0013/0014/0015 与下文对应章节。

### 交互入口与弹窗（页面）

- 订单详情页标题右侧仅保留：**更正订单**（`can_edit` 时，进入既有 `OrderEdit`）、**更改状态**（`visible_targets` 非空且未锁定时；有硬性阻断但目标可见时入口仍显示，选中后展示阻断并禁用提交）、**更多操作**；
  标题附近显示订单状态、结算状态（`OrderManagementWorkspace::detail` 新增 `settlement_state`：直客为“直客提成已固化/未结算”，代理商为月结状态或
  “待结算/未结算”；已删除订单数据为 `not_applicable`，页面改显示“已删除”与原状态徽标）与财务锁定徽标（`lock_facts`/`locked_blockers` 的结算引用、结算差额、BD 已审核/确认明细、BD 调整）。
  首屏移除大面积操作卡片、旧常驻按动作按钮、旧原因区、旧完成面板、旧预览、重复说明与全局阻断聚合。
- **“更改状态”统一弹窗**：未选目标时只展示当前状态与 `visible_targets`，不渲染原因类型/说明、到院候选/补录、消费日期、凭证与影响预览，也不显示硬性业务阻断；
  选择目标后按 `selected_target` 动态渲染：若存在硬性业务阻断（`allowed=false`），只展示目标、`hard_blockers` 与必要的历史核查摘要（`legacy_inspector`），不渲染原因/到院/日期/凭证/影响编辑区且禁用确认；可执行（`allowed=true`）时才渲染：适用原因类型（仅 `reason_required` 或补录到院时显示；正常首次完成不显示原因区）、说明、
  到院候选/补录（仅 `requires_appointment`；已有有效预约时不显示）、消费日期与凭证区（选择「已完成」目标时显示：消费日期预填已有/期望值；已有凭证默认折叠、补充上传默认收起；缺凭证时展开上传；无上传权限隐藏上传控件并提示已有凭证可复用）、
  简洁影响预览（`impact`）；其中 `restore_completion` 快照恢复路径的消费日期锁定为快照原消费日，重新确认路径可改且改日期按财务更正处理。`supplementable_blockers`（到院/凭证/消费日期等可补输入）
 显示为对应输入区而非“不可执行”；切换目标清空无关的临时预约/日期/凭证/原因/错误；取消/关闭/按 Esc 关闭三个弹窗只重置临时字段、不写入任何数据；提交携带 `expectedVersion`/`requestId`，成功后刷新详情与可用动作
  （若操作者无回收站/已删除订单查看权限，刷新失败时跳转订单中心而非报错）。
- **复用已有事实**：已有有效预约、消费日期与凭证直接复用；已有有效预约不显示候选，已有凭证默认折叠且补充上传默认收起；无 `{prefix}.order_evidence.upload`
  权限时隐藏上传控件（服务端仍会拒绝）。仅在缺有效预约/缺消费日期/缺凭证时要求对应输入；到院候选唯一时自动带入仍需确认，多候选必须显式选择，无候选才出现真实到院时间补录。
- **删除独立确认**：删除入口只在“更多操作”菜单；点击打开独立删除确认弹窗，展示状态/提成/提醒/快照后果与恢复提示，收集原因类型/说明；
  取消、关闭或点遮罩不产生任何写入并重置临时字段。无删除权限、开关关闭或财务锁定时不提供删除入口；硬阻断时禁用确认并展示原因。
- **已删除订单恢复**：已删除订单在“更多操作”提供“恢复订单”（直接执行、恢复为已取消，无独立弹窗；`can_restore`，服务端校验权限/未结算锁/版本/幂等）与“恢复原完成状态”（`restorePanel()`，独立弹窗）。
  “恢复原完成状态”弹窗只收集原因类型/说明并展示影响；若缺少真实到院、凭证、首次登记时间或提成/金额快照不自洽，`restorePanel()` 返回硬阻断，
  页面展示具体阻断并禁用提交，**不在该弹窗提供到院/凭证补录**；页面已删除提示“恢复后需重新打开才能继续使用”，推荐操作路径为先“恢复订单”→重新打开→在“更改状态”弹窗中重新确认完成（可补录真实到院+上传凭证；恢复为已取消后直接选「已完成」也走同一重新确认/补录校验），
  或对已具备真实到院与凭证的快照直接经恢复弹窗恢复。锁定/无权限/开关关闭时“恢复原完成状态”入口不显示；已删除订单被财务锁定时“恢复订单”仍由服务端未结算守卫拒绝且不写入；回收站页面保持既有“恢复订单=恢复为已取消”语义。
- **直客付款提示**：直客订单在「更改状态」弹窗与删除确认弹窗内显示直客付款锁定提示（`data-test="direct-payment-gap-hint"`，文案键仍为 `orders.detail.direct_payment_gap_title`/`direct_payment_gap_hint`）；第四轮 `status-direct-warning` 钩子随旧面板移除；旧 `action-preview`/`OrderEdit` 仍未显示同一提示（残余）。
- **锁定订单任意入口拒绝**：存在 `order_in_settlement`/`bd_locked` 时页面只展示具体锁定原因，不提供可提交的更改状态/删除入口；旧按动作后端接口、直接服务调用、
  Livewire 动作与控制器入口继续经服务端守卫拒绝；超管不能绕过；`forbidden` 不泄露财务摘要，`feature_disabled` 优先。无权限或功能未开启的目标不进入 `visible_targets`。
- 旧后端 `OrderLifecycleGateway` 动作方法、`OrderActionData`/`OrderStatusChangeData`、旧动作端点与 `OrderEdit` 保留并走同一评估器/守卫/原因策略；
  详情页旧按动作按钮/旧预览/旧完成面板/旧原因区不再渲染；旧 Livewire 详情页动作（旧 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等）已随重构移除；`OrderManagementWorkspace` 的兼容调用方法（`cancel`/`reopen`/`softDelete`/`restore`/`previewAction`/`completeExisting`/`restoreCompletion`/`voidCompleted`/`deleteWithEffects`/`changeStatus`）与后端网关保留。
  `OrderEdit` 仍要求原因类型+说明，默认原因类型改为空占位（`orders.fields.reason_code_placeholder`），不再默认 `other`。

### 原因策略（`OrderReasonPolicy`）

新增 `App\Modules\Order\Application\Services\OrderReasonPolicy`，统一原因码集合、动作适用矩阵、必填规则、标准标签与规范审计文本；
`OrderStatusTransitionService`、`DatabaseOrderLifecycleGateway`（`rollbackCompleted`/`voidCompleted`/`deleteWithEffects`/`completeExisting`/`restoreCompletion`/`cancel`/`reopen`/`softDelete`/`updatePending`）
与 `OrderEdit` 均按此校验。八个原因码：`duplicate`、`misentry`、`test`、`wrong_link`、`no_arrival`、`customer_cancel`、`customer_request`、`other`（zh_CN/ko_KR 的 `orders.reasons.*` 与 `order_lifecycle.reasons.*` 成对新增后三个码；仓库仍无 `en`）。

| 动作 | 适用原因类型 | 类型必选 | 说明必填情形 |
|---|---|---|---|
| `cancel` | `customer_cancel`、`duplicate`、`misentry`、`test`、`wrong_link`、`other` | 是 | `other` |
| `reopen` | `customer_request`、`misentry`、`duplicate`、`test`、`other` | 是 | `other` |
| `rollback_completed`、`void_completed`、`delete_with_effects` | `misentry`、`duplicate`、`wrong_link`、`test`、`no_arrival`、`other` | 是 | `other` |
| `complete_existing`（首次完成，无快照且无历史完成事实） | 可省略；若填写须在 `misentry`、`duplicate`、`wrong_link`、`test`、`customer_request`、`other` 内 | **否** | `other`（如主动填写原因码）、本次提交含到院补录（`appointmentArrivedAt` 非空） |
| `complete_existing`（有快照重新确认） | 同上 | 是 | `other`、本次提交含到院补录、财务字段变化（`financial_fields_changed`）或本次显式更换消费日期（按财务更正处理，需 `orders.correct`；否则面板 `forbidden` 硬阻断） |
| `restore_completion`、`restore_original` | `misentry`、`duplicate`、`wrong_link`、`test`、`customer_request`、`other` | 是 | `other`、本次提交含到院补录 |
| `soft_delete`（旧软删除/回收站移入） | `misentry`、`duplicate`、`wrong_link`、`test`、`other` | 否 | `other` |
| `restore` / `restore_trash`（回收站恢复为已取消） | 不记录原因码与原因 | 否 | 否 |

- **首次完成无需原因**：正常 `pending → completed` 首次确认可完全不填原因类型与说明；操作行/审计记录 `reason_code = NULL`、`reason` 为空，不默认 `other`。仍可主动选择适用类型；所填码不适用/非法仍以 `order_lifecycle.errors.invalid_reason_code` 拒绝。
  首次完成成功后的幂等重放按操作行识别，仍接受原无原因请求；旧无快照历史回退不会被当作首次完成。
- **普通动作只需类型**：必选类型缺失抛 `orders.errors.reason_code_required`；说明为空时用当前 Locale 的标准标签（`order_lifecycle.reasons.{code}`，如“信息误录”“未实际到院”“客户要求取消”“客户要求恢复”）作为规范化审计文本，
  并保留 `reason_code`；填写说明时按去空格原文保存。选择 `other`、补录真实到院或重新确认财务字段变化而说明为空时抛 `orders.errors.reason_description_required`。
- **重新确认的财务更正判定**：有快照重新确认时，`financial_fields_changed` 或本次显式更换消费日期均视为财务更正：必须填写说明，且需 `orders.correct` 权限；面板在选定目标/日期时即校验并展示 `forbidden` 硬阻断，不等到提交才失败。普通无差异恢复/重新确认不需要 `correct`。
- **数据落点**：`order_lifecycle_snapshots.reason_code`/`reason`（操作行）与订单审计事件属性 `reason_code`/`reason` 记录规范化结果；首次完成为 `NULL`/空；
  快照 JSON 只保存订单/财务/到院事实，不保存自由文本原因。`payload_hash` 纳入规范化后的 `reason_code`/`reason`（及补录/凭证输入），同 `requestId` 同载荷同操作人重放返回原结果；
  异载荷/异操作人/异订单为 `idempotency_conflict`。旧接口（`updatePending`/`cancel`/`reopen`/`softDelete`）为兼容只传说明文本的调用，缺原因类型且说明非空时按 `other` 处理（仍要求说明非空）；保留旧审计/幂等哈希兼容。

### 无到院历史订单的回退/作废/删除边界

- `rollback_completed`、`void_completed` 与 `delete_with_effects`（`completed`）**不再要求有效到院记录**；`OrderLifecycleActionEvaluator::addRollbackRecoverabilityBlockers` 已移除 `appointment_missing`。
  快照的到院摘要允许为空；不自动关联、不自动新建预约，不把客户档案最新 `arrived_at`、`created_at` 或当前时间写入订单/快照。统一入口与页面不为回退/作废/删除提供到院输入；
  后端 `rollbackCompleted`/`voidCompleted` 的旧可选到院参数仅保留给显式传入的兼容调用（显式传入时仍走既有补录校验与审计）。
- 三条路径继续强制：严格未结算/BD 锁；`first_registration_time_missing`（`completed_at` 为空）；`commission_snapshot_invalid`/`duplicate_active_commission`
  （直客恰一条 `active` 且负责人/费率/金额/规则快照自洽；代理商提成存在且自洽）；`order_items_amount_mismatch`（金额 <1 或与明细合计不符）；权限/作用域/开关/版本/幂等/期间锁/到院行锁。
- **恢复/重新确认仍要求真实到院与凭证**：`restore_completion`/`restore_original` 与 `complete_existing`（重新确认）继续校验有效到院（`appointment_missing`）、
  凭证（`evidence_required`）、首次登记时间、提成/金额快照与历史分类；首次完成规则不放宽。无到院历史单被回退/作废/删除后，不能直接经“恢复原完成状态”恢复：
  该弹窗只展示硬阻断并禁用提交，不提供到院/凭证补录；推荐操作路径为先“恢复订单”→重新打开→在“更改状态”弹窗重新确认完成（可补录真实到院/上传凭证；恢复为已取消后直接选「已完成」也走同一重新确认/补录校验），
  或具备真实到院与凭证的快照可直接恢复原状态。
- `restore`（回收站恢复为已取消）不恢复完成财务效果、不要求到院，也不记录原因；`soft_delete` 仍只允许已取消订单移入回收站，不写完成快照。
- 到院候选/补录规则保持 ADR-0015 第 5 条：候选限同客户、同机构、`arrived/completed` 且 `arrived_at` 非空、消费日匹配；唯一候选需确认、多候选显式选择；
  无候选才由有权限人员填写真实到院时间（优先当前/唯一缺时间既有预约，否则新建 `status=arrived` 预约并写 `appointment_backfilled` 审计）；已有 `arrived_at` 永不覆盖，禁止使用客户档案最近到院猜测。
  **只有完成/恢复/重新确认的显式输入区会执行关联/补录**；回退/作废/删除动作本身不触发新建预约。

### 三条路径统一财务保护

- **完成态**：`delete_with_effects` 对 `completed` 与 `rollback_completed`/`void_completed` 共用同一 `addRollbackRecoverabilityBlockers` 快照前校验（首次登记时间、提成快照、金额明细、提成异常/重复 active）及严格未结算/BD 锁；
  通过后才写快照并撤销完成效果/取消提醒/移入回收站或置为已取消；失败不写快照、不改订单/提成/提醒/审计。删除已完成不再处于回退前可恢复性校验之外。
- **待完成/已取消态**：`delete_with_effects` 不写完成快照，但保留/补齐严格未结算/BD 锁、提成异常检查（直客已有 `active` 或代理商已有 `order_commissions` → `commission_snapshot_invalid`）与金额明细一致性检查
  （存在明细时明细合计须等于订单金额；无明细/零金额不因该检查阻断）；不能通过删除绕开财务/快照保护。
- 顺序保持不变：可见性/权限（`forbidden` 不泄露财务摘要）→ `feature_disabled` → 订单行锁/期间锁 → 幂等重放 → 版本校验 → 硬阻断/财务与快照校验 →（显式到院输入时）关联/补录 → 写快照/执行效果；
  任一失败整事务回滚；`ReportDataVersion::bumpAfterCommit()` 仅在提交后递增；已取消/待完成删除不写完成快照。

### 原因码迁移与三环境部署

- 新增 migration `database/migrations/2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`：`up()` 重建 `order_lifecycle_snapshots_reason_code_check`，
  允许八个原因码并保留 `NULL`；`down()` 在存在任一新码（`no_arrival`/`customer_cancel`/`customer_request`）快照记录时抛 `RuntimeException` 拒绝自动回滚，无新码数据时恢复旧五码 CHECK；
  `up()` 重复执行安全（先 drop if exists）；不改表/列/索引/既有行。
- **当前执行状态**：本机开发库 `gn_system` 已执行迁移并显示 `Ran`；UAT 与 Production **未执行、未操作**，需按[上线手册](../operations/order-lifecycle-date-rollout.md)第 12–13 节分别备份后由标准发布流程执行。
  UAT/Production 验收时需核对 `migrate:status`、约束定义与 `down()` 保护。完整门禁/测试/提交与 PR 状态见[项目状态](../project-status.md)顶部。
- 不新增环境变量、权限键、Composer/npm 依赖或前端构建配置；沿用 `ORDER_LIFECYCLE_RECOVERY_ENABLED`/`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（默认 `false`）与阶段 0→1→2；
  原因类型/首次完成无原因/删除/恢复语义均在开关开启后生效，旧 `cancel`/`reopen`/已取消删除/恢复继续受财务守卫约束。

### 查询、缓存与兼容

- 详情页渲染使用 `OrderManagementWorkspace::detail($orderId, withActions: false)`，跳过旧动作 `describeActions` 与旧 `complete_existing` 快照预览；统一/删除/恢复面板按需加载并在同一次请求内缓存；
`OrderStatusTransitionService::panel()` 未选目标时只计算目标可见性/可补充输入标志与全局财务锁事实（`OrderStatusGuard::facts()`），不加载原因选项、到院候选/当前预约、凭证摘要或影响预览；
  `deletePanel()`/`restorePanel()` 仅在打开弹窗时计算；`candidates()` 仅在 `requires_appointment` 时查询；唯一候选/已有日期自动复用，避免重复提交与重复查询。
- 不新增缓存键、不改变看板 `v14` 键与失效时机；列表/详情不改变 `occurred_on`、`completed_at`、直客费率与提醒规则。UI 新文案成对写入 `lang/zh_CN/orders.php`、`lang/ko_KR/orders.php`（含 `settlement_*`、`impact_*`、`reason_code_placeholder`、`reason_description_required` 等）与 `order_lifecycle.php`。
- **残余/限制**：直客付款缺口仍在（完整付款状态机/对账另立 ADR）；第六轮已补齐删除后恢复弹窗与 `OrderEdit` 的直客提示并按实际提成影响展示，旧页面 `action-preview` 钩子已移除、旧只读 `previewAction` 不承担 UI 提示；旧审计无快照回退只能只读核查、不自动恢复；
  `delete_with_effects` 现更严格（缺首次登记时间、提成/金额明细不自洽的完成单，以及金额明细不一致/提成异常的待完成/已取消单不能直接删除，需先更正或人工核查）；
  无到院历史单撤销后恢复必须补真实到院与凭证；BD 跨季度更正、advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在。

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

- ~~`appointment_missing`：当前订单关联或快照预约均无效，且本次未显式关联到有效到院记录~~（**第五轮已由 [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 修订：回退/作废/删除不再提前置到院要求；恢复/重新确认仍校验 `appointment_missing`，见顶部第五轮小节**）；
- `first_registration_time_missing`：订单 `completed_at` 为空；
- `commission_snapshot_invalid`：直客必须恰好一条 `active` 且负责人/费率/订单金额/提成金额/规则快照自洽一致（金额核算兼容既有 `HALF_UP`
  与历史截断形态）；代理商订单必须有 `order_commissions` 且代理商/费率/金额/规则快照自洽；另保留 `duplicate_active_commission`；
- `order_items_amount_mismatch`：订单金额小于 1，或存在项目明细时订单金额与明细合计不一致。

通过后才允许生成快照并清理。`delete_with_effects` 删除已完成继续使用既有快照/撤销效果与严格未结算守卫；本轮可恢复性前置校验只加在
`rollback_completed`/`void_completed`，删除已完成不在该前置校验范围，其快照恢复仍按快照完整性与人工核查失败关闭。
**（第五轮修订：`delete_with_effects` 完成态已纳入同一回退前校验，待完成/已取消删除补齐金额明细与提成异常检查；回退/作废/删除不再要求到院；见顶部第五轮小节。）**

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
- **第五轮修订（ADR-0016）**：到院关联/补录只发生在完成/恢复/重新确认的显式输入区；回退/作废/删除不要求、不自动关联、不自动新建预约；恢复原完成状态弹窗在缺真实到院/凭证时展示硬阻断并禁用提交（不提供补录输入），需恢复订单→重新打开→在“更改状态”弹窗重新确认。
- 新登记/首次完成继续要求同客户同机构有效预约且到院日等于消费日，不因本服务放宽；补录/关联沿用现有订单/预约维护与动作权限/作用域，不新增权限键。
- 首次完成后若消费日为空且已有有效关联预约，可按到院日期推导消费日且必须等于到院日（`occurred_on_derived_from_arrival`）；有消费日但与到院日不一致仍拒绝。
  快照恢复时消费日按快照原消费日恢复；原消费日缺失且非快照恢复路径要求人工核查，不套用当前日期。

### 直客付款锁定缺口与最小保护（必读）

直客订单只有 `direct_order_commissions` 的 `active`/`voided` 提成记录，**没有付款/退款/对账/结算锁定模型**，也不进入 `settlement_items`；
系统无法知道提成是否已线下发放，`active` 不等于未付款、`voided` 不等于已追回。本轮最小保护：

- 回退/作废前的 `commission_snapshot_invalid`/`duplicate_active_commission` 校验；快照保留原负责人/费率/首次登记时间/规则；旧记录置 `voided`
  并保留 `voided_at`/`voided_by`/`void_reason`，恢复/重新确认新增 `active`，不物理删除提成、不突破每单一条 `active` 唯一索引；
- 存在结算/差额/BD 引用时统一未结算守卫照常阻断；直客提成本身不构成“未结算”阻断；
- 高风险权限 + 必填原因码/原因（**第五轮改按 `OrderReasonPolicy`：普通动作必选原因类型、说明选填；`other`/补录到院/财务字段更正必填说明；首次完成无需原因**）+ 统一“更改订单状态”面板顶部对直客订单显示 `data-test="status-direct-warning"`（**第五轮已改为弹窗内 `direct-payment-gap-hint`**）与 `orders.detail.direct_payment_gap_title/hint`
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

- **第五轮修订（ADR-0016）**：以下第四轮 UI 描述已被取代——详情页首屏改为标题右侧“更正订单/更改状态/更多操作”与按需弹窗，旧常驻按钮/旧原因区/旧完成面板/旧预览/全局阻断聚合移除；删除移入更多操作并使用独立确认弹窗；已删除订单从更多操作恢复；未选目标不加载原因/到院/凭证/影响。并发、幂等、开关与缓存口径继续适用。以下保留第四轮记录：
- 订单详情页新增统一“更改订单状态”面板（`data-test="status-transition-panel"`）作为六方向主入口：展示当前状态与其余两个目标状态、锁定阻断；
  对直客订单在面板顶部显示 `status-direct-warning` 直客付款锁定提示（见上节；**第五轮改为弹窗内 `direct-payment-gap-hint`**）；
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

- 旧 `cancel`、`reopen`、`soft_delete`、`restore` 不需要上述开关，保持兼容；`restore` 仍只恢复为已取消、不自动计佣。**第六轮补充**：统一删除弹窗在组合开关关闭时对已取消订单解析为 `soft_delete`，组合开启时使用 `delete_with_effects`（见顶部第六轮小节）。
- 新增权限键（高/中风险，默认不批量授予普通角色）：`*.orders.complete`、`*.orders.restore_completion`；旧 `rollback_completed`、`cancel`、`delete`、`restore`、`reopen`、`correct` 继续按原作用域校验。
- 组合动作权限：`void_completed` 需 `rollback_completed + cancel`；`delete_with_effects` 按原状态需 `rollback_completed + cancel + delete`（completed）、`cancel + delete`（pending）或 `delete`（cancelled）；`restore_original` 需 `restore + reopen + restore_completion`，财务字段有变化时再要求 `correct`。
- `previewAction` / 直接服务调用均在服务端重新鉴权；`forbidden` 时不泄露财务摘要，`feature_disabled` 优先于权限检查。

## 2. 动作矩阵

| 动作 | 允许原状态 | 关键效果 |
|---|---|---|
| `rollback_completed` | completed 有效未删 | 先写快照；清空消费日/登记字段，撤销直客/代理提成，取消回退来源提醒，回到 pending；不改 1→0 的客户/预约历史事实 |
| `void_completed` | completed 有效未删 | 先写快照；撤销完成财务效果并置为 cancelled；不物理删除 |
| `delete_with_effects` | pending / completed / cancelled 有效未删 | 一个事务完成撤销（如需要）、置 cancelled、移入回收站、取消提醒与写审计；completed 写快照，cancelled/pending 仅记操作行不新建完成快照 |
| `complete_existing` | pending / cancelled 有效未删 | 首次确认完成；无快照走首次确认校验（到院、凭证、费率、未来日期等），有回退快照时走重新确认，保留首次登记时间与原费率（财务字段/消费日变化时要求 `correct`）；cancelled 一步完成另需 `reopen` 权限 |
| `restore_completion` | pending / cancelled 有效未删（回收站场景由 `restore_original` 处理） | 消费最近未消费快照恢复原完成状态；未编辑直接恢复，编辑过要求重新确认；cancelled 另需 `reopen` 权限 |
| `restore_original` | trashed + cancelled 有效 | `restoreCompletion` 自动识别回收站并在恢复完成状态时移除软删除；快照缺失/原费率缺失则阻断 |
| `cancel` / `reopen` / `soft_delete` / `restore` | 各自既有状态 | 保持兼容；`restore` 恢复为 cancelled，不自动计佣/不消费完成快照 |

状态与版本：每个动作要求 `expectedVersion`（`orders.updated_at` 规范化字符串）与 UUID `requestId`（旧动作可选）；同一 `requestId` 同载荷同操作人重放返回原结果，不重复写入；同键异载荷、异操作人或异订单抛 `idempotency_conflict`；版本过期抛 `stale_version`，不写任何表或文件。

## 3. 操作账本与快照

表 `order_lifecycle_snapshots`（migration `2026_12_22_000100_add_order_lifecycle_snapshots.php`）：

- `operation_id` 唯一；`payload_hash` 防止同键异载荷；`order_id/action/before_status/after_status/actor_id/created_at` 用于审计和重放。
- `snapshot` JSONB 保存恢复与审计所需的订单、明细、凭证摘要（类型、原始文件名、MIME、大小、SHA-256 等）、到院、提成规则、结算/BD 引用和提醒摘要；不保存凭证二进制或客户敏感信息。（第六轮核对更正：`evidenceSummary()` 实际保存 `original_name`，此前“不保存原始文件名”的描述有误。）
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

- 订单详情移除通用状态下拉，按 `detail.actions` 展示动作、阻断原因、影响预览、差异表、凭证补充、原因码（`duplicate/misentry/test/wrong_link/other`，`other` 必填说明）和确认；恢复/重新确认/回收站“恢复原状态”均先预览。**（第三轮记录；第五轮已改为标题右侧入口+按需弹窗，旧 `detail.actions` 按钮/旧预览不再渲染；旧后端接口与工作区兼容调用保留，详见顶部第五轮小节与 ADR-0016。）**
- ~~`OrderDetail::changeStatus` 仅作为旧测试/旧调用兼容入口保留~~（**第五轮：旧 Livewire 详情页方法 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等已移除；后端 gateway/workspace 兼容调用保留**）；`OrderEdit` 传递 `requestId` 与 `reasonCode`（第五轮原因类型默认空占位，仍必填类型+说明）；`OrderUpdateData` 尾部追加可选字段保持旧构造兼容。
- 详情接口保留旧 `can_*` 字段，并新增 `version/evidence_count/actions/snapshot`（第五轮新增 `can_upload_evidence`、`settlement_state`；`actions/snapshot` 在详情页以 `withActions: false` 跳过）；新动作由独立方法提供。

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
