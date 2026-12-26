# 订单中心

## 2026-12-26 第七轮：旧页面重试与编辑页财务预览（本机分支，未发布）

本轮为缺陷修复，页面交互与业务动作矩阵不变；动作/重放细节见[订单生命周期动作、快照与原单恢复](order-lifecycle-recovery.md)顶部第七轮小节。

- **删除/状态/恢复弹窗旧页面重试**：已成功执行的删除请求在旧 Livewire 页面（旧 `orderDetails`/旧 `expectedVersion`/旧 `requestId`）再次提交时不再因重新查询已删除订单抛出 404，而是先识别已记录操作并直达网关幂等重放；同 `requestId` 改原因/说明等载荷返回 `idempotency_conflict`；其他页面/用户先删除或新 `requestId` 重复提交时，弹窗关闭、临时输入清空并提示“订单已被删除或状态已变化，请刷新后查看最新订单信息。”（中韩成对 `orders.detail.state_changed_refresh_required`），不写入；已删除订单恢复后收到旧删除请求不会再次删除，并提示最新状态；无回收站查看权限时删除成功后跳转订单中心，旧页面重试同样跳转且不重复写入。状态弹窗（取消/重开/回退/作废/重新确认/恢复完成）与恢复订单/恢复原完成弹窗存在相同根因的预校验阻断已一并修复，旧页面过期时显示 `data-test="state-changed-notice"` 并隐藏过期操作入口。
- **编辑页删除收费明细后的财务预览**：`OrderEdit` 的 `removeItem()` 删除明细后立即按当前行金额合计重新计算代理商预计提成/差额与直客提成风险提示（`directCommissionPreview`）；删除直客已完成订单的非零金额明细即显示 `direct-payment-gap-hint`，把剩余行金额改回原订单总金额后提示按实际影响消失；仅修改备注/翻译等非财务字段不刷新；仍至少保留一条明细，金额仍为各行 `amount_krw` 合计（不改为数量×单价），保存时才由服务端事务正式校验与写入，删除后不保存不会改动数据库。
- **测试**：新增 `OrderEditFinancialPreviewTest`（F01–F08）、`OrderDetailStateConsistencyTest`（旧页面重试/状态变化/失权/无回收站权限等）与 `OrderLifecycleReplayTest`（I01–I08）；详见[项目状态](../project-status.md)顶部。UAT/Production 未部署、未验收。

## 2026-12-25 第六轮：开关兼容、删除一致性、幂等与直客提示（本机分支，未发布）

本节是 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md) 的页面与操作口径，修订下文第五/四/三轮关于删除入口、旧软删除、幂等提示与直客付款提示的表述；动作/财务边界见[订单生命周期动作、快照与原单恢复](order-lifecycle-recovery.md)顶部第六轮小节。

- **统一删除弹窗按开关解析动作**：阶段 0/1（`combined_actions_enabled=false`）下已取消订单仍从「更多操作 → 移入回收站」打开同一删除确认弹窗，服务端解析为 `soft_delete`（标题/描述/成功提示/原因规则按实际动作：原因类型 5 码非必选、说明选填，`other` 必填说明；影响预览仅显示移入回收站，不展示提成/提醒/快照）；阶段 2 使用 `delete_with_effects`（`completed` 另需恢复开关；非标准 `false/true` 不会放行已完成删除）；待完成/已完成在阶段 0/1 无删除入口。不恢复旧版分散式按钮。
- **删除财务保护一致**：旧 `soft_delete` 与 `delete_with_effects` 对已取消/待完成订单共用提成异常与金额明细一致性阻断（直客 active 提成、代理提成行 → `commission_snapshot_invalid`；明细合计≠金额 → `order_items_amount_mismatch`；空明细/零金额/仅 `voided` 提成允许）；预览与写入共用评估器，失败整事务回滚。阻断文案已补齐中韩双语。
- **幂等与跨 Locale**：同一 `requestId` 必须绑定同一业务动作；跨动作复用返回 `idempotency_conflict`；相同动作同载荷同操作人重放返回原结果；空说明的标准原因标签按 `zh_CN`/`ko_KR` 归一化后参与摘要，切换语言重试不再冲突（历史旧摘要按受控 legacy 候选兼容），用户显式填写的说明仍参与摘要；审计/快照展示文本保持首次 Locale。
- **直客付款风险提示**：服务端 `direct_commission_affected` 仅在直客且实际作废/创建/恢复提成时标记。状态弹窗（回退/作废/重新确认/状态内恢复）、删除已完成弹窗、删除后「恢复原完成状态」弹窗（新增 `direct_payment_gap_restore_title/hint`）及 `OrderEdit` 更正直客已完成订单财务字段（金额/消费日期/项目合计；新增 `orders.edit.direct_commission_gap_title/hint`，由 `previewOrderUpdate()` 服务端判定）显示提示；直客取消/重开、删除待完成/已取消、普通非财务字段编辑及代理商订单不显示。提示统一使用 `_direct-payment-gap.blade.php`（`data-test="direct-payment-gap-hint"`、`data-payment-gap-context="status|delete|restore|edit"`）；同弹窗只显示一处；不改变权限、操作步骤或付款状态机。
- **纠偏下文过时当前态表述**：回收站查看/恢复与订单删除/取消/重开按作用域权限（`*.orders.recycle_bin.view`、`restore`/`delete`/`cancel`/`reopen` 等）校验并受未结算守卫约束，不再仅限超级管理员；待完成订单可通过「更改状态」弹窗受开关/权限控制首次确认完成（仍校验到院、凭证、费率、消费日期）；普通动作原因类型必选、说明选填，首次完成无需原因；「当前限制」节所述待完成编辑/取消/软删除仅为早期阶段，当前能力以第五/六轮记录为准。

## 2026-12-24 第五轮：详情页弹窗化、原因策略与无到院历史单撤销（本机分支，未发布）

本节是 [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 的页面与操作口径，修订下文第四轮/第三轮描述中的
“首屏统一面板 + 旧按钮兼容”“所有动作必填原因说明”“回退/作废前必须有效到院”“删除已完成不在回退前校验”等表述；动作/快照/权限/财务边界见
[订单生命周期动作、快照与原单恢复](order-lifecycle-recovery.md) 顶部第五轮小节。当前本机开发库 `gn_system` 已执行新 migration（`Ran` batch 38）；
本机完整门禁与浏览器验收已通过（`ci:check`：docs 61/16、Pint 751 files、PHPStan 606/606、ModuleBoundary 1 passed、PHPUnit 960 passed/17,877 assertions；`npm run build` 597 modules、`BUILD_EXIT=0`；详见[项目状态](../project-status.md)顶部）；
本轮已推送并更新既有 PR #88（不新建 PR；PR #88 open、未合并、mergeable=true；首次推送 head `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`，依赖修复 `b8d5020` 已推送，测试修复提交本次推送后 head 前移，最新以 PR #88 为准；push 时 pre-push hook 已运行并通过：PHPUnit 960 passed/17,877 assertions 562.08s、npm build 597 modules 55.60s）。**CI 两轮失败均已定位并修复**：run 1 51708784095（head `f6ab0cf`）因新披露安全公告 `spomky-labs/pki-framework` 1.6.4 在 `Audit PHP dependencies` 步骤失败（非代码/测试失败），修复 1（锁文件升至 1.7.0，仅 `composer.lock` 1 个包，无 `composer.json` 变更）已在 run 2 的 audit step 验证通过；run 2 51713543585（head `b8d5020`，2026-12-25T03:19Z 完成）audit 通过，但 `Run CI Checks` 958 passed/17,860 assertions、2 failed 均在 `OrderManagementTest`（两旧 UI 用例未显式置生命周期开关，本机 `.env` true 而 CI `.env.testing` 默认 false 导致 `delete_with_effects` 未执行；属测试环境假设问题，非产品回归），修复 2 为两方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);` 并定向复跑 2 passed/27 assertions，随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准；UAT/Production 未部署、未迁移、未验收。

- **标题右侧三入口**：订单详情页标题右侧显示「更正订单」（`can_edit` 时，进入 `OrderEdit`）、「更改状态」（`visible_targets` 非空且未锁定时；存在硬性阻断但目标可见时入口仍显示，选中后展示阻断并禁用提交）、「更多操作」。
  标题附近展示订单状态、结算状态（直客：直客提成已固化/未结算；代理商：月结状态或待结算/未结算；已删除订单改显示“已删除”与原状态徽标，`settlement_state` 数据为 `not_applicable`）与财务锁定徽标；锁定/结算状态由
  `OrderManagementWorkspace::detail` 的 `settlement_state` 与 `OrderStatusTransitionService::panel()` 的 `lock_facts`/`locked_blockers` 提供。首屏不再有旧操作卡片、
  旧常驻按钮、旧原因区、旧完成面板、旧预览、重复说明或“不能完成/不能恢复/缺少到院”等全局阻断聚合。
- **更改状态弹窗**：未选目标时不渲染原因类型/说明、到院候选/补录、消费日期、凭证与影响，也不展示硬性业务阻断；只列出服务端 `visible_targets` 对应的目标。
  选择目标后按 `selected_target` 动态显示：存在硬性业务阻断（`allowed=false`）时只展示目标、`hard_blockers` 与历史核查摘要，不渲染可编辑输入/影响且禁用确认；可执行时显示：原因类型（仅 `reason_required` 或补录到院时显示；占位“请选择”，默认空；正常首次完成不显示原因区）、说明、
  到院候选/真实到院时间补录（仅 `requires_appointment`；已有有效预约时不显示）、消费日期与凭证区（选择「已完成」目标时显示：消费日期预填已有/期望值；已有凭证默认折叠、补充上传默认收起；缺凭证时展开上传；无上传权限隐藏上传控件）、
  影响预览 `impact`；`restore_completion` 快照恢复路径的消费日期锁定原消费日，重新确认路径可改且改日期按财务更正处理。可补充输入（到院/凭证/消费日期）显示为输入区而非“全局不可执行”；
  切换目标清除无关临时预约/日期/凭证/原因/错误；取消/关闭/按 Esc 关闭三个弹窗只重置临时字段、不写入任何数据；已有有效预约/消费日期/凭证直接复用，已有凭证默认折叠、补充上传默认收起；无 `{prefix}.order_evidence.upload`
  权限时隐藏上传控件。提交携带 `expectedVersion`/`requestId`，成功后刷新详情和可用动作；失败显示服务端错误、不保留本地乐观状态。
- **删除在“更多操作”+ 独立确认弹窗**：删除订单不再作为首屏主按钮；点击“更多操作”中的删除打开独立确认弹窗，展示状态/提成/提醒/快照影响与恢复提示并收集原因类型/说明；
  取消/关闭/遮罩不写库并重置临时字段；无权限、开关关闭或财务锁定时不显示删除入口；硬性业务阻断时禁用确认并展示原因。
- **已删除订单恢复**：已删除订单在“更多操作”提供「恢复订单」（直接执行、恢复为已取消，无独立弹窗；`can_restore`，服务端校验权限/未结算锁/版本/幂等）与「恢复原完成状态」（`restorePanel()`，独立弹窗）。后者只收集原因类型/说明并展示影响；
  缺真实到院、凭证、首次登记时间或提成/金额快照不自洽时返回硬阻断，弹窗禁用提交且**不提供到院/凭证补录输入**；页面已删除提示“恢复后需重新打开才能继续使用”，
  推荐操作路径为先「恢复订单」→ 重新打开 → 在「更改状态」弹窗重新确认完成（可补录真实到院+上传凭证；恢复为已取消后直接选「已完成」也走同一重新确认/补录校验），或对已具备真实到院与凭证的快照直接经恢复弹窗恢复。锁定/无权限/开关关闭时「恢复原完成状态」不显示；
  已删除订单被财务锁定时「恢复订单」仍由服务端未结算守卫拒绝且不写入；回收站页面保持“恢复订单=恢复为已取消”。
- **直客付款提示**：直客订单在「更改状态」弹窗与删除确认弹窗内显示直客付款锁定提示（`data-test="direct-payment-gap-hint"`，文案键 `orders.detail.direct_payment_gap_title/hint`）；第四轮 `status-direct-warning` 钩子随旧面板移除；旧 `action-preview`/`OrderEdit` 仍未显示同一提示。
- **原因类型与说明**：按 `OrderReasonPolicy` 的八码矩阵校验（`duplicate`、`misentry`、`test`、`wrong_link`、`no_arrival`、`customer_cancel`、`customer_request`、`other`）：
  普通动作（取消/重新打开/回退/作废/删除/重新确认/恢复原完成状态）必选原因类型，说明选填；选 `other`、提交真实到院补录或重新确认发生财务字段变化时必须填写说明；
  正常首次完成无需原因类型与说明（记录 `NULL`/空，不写 `other`）；`cancel` 可用 `customer_cancel`，`reopen`/恢复/重新确认可用 `customer_request`，回退/作废/删除可用 `no_arrival`。
  说明为空时审计/操作行/快照保存当前 Locale 的标准原因标签文本并保留 `reason_code`；说明必填为空时提示 `orders.errors.reason_description_required`；详情见
  [生命周期与恢复](order-lifecycle-recovery.md) 的矩阵与 [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)。
- **无到院历史订单**：已完成、无有效预约、金额明细与提成快照自洽、`completed_at` 非空的历史订单（例如 `#340` 类），在未结算/BD 未锁定、权限与开关满足时，
  可通过「更改状态」或「更多操作」执行回退、作废、删除；不要求先补到院、不自动新建预约、不用客户档案最近到院或当前时间补造事实。若缺首次登记时间、提成/金额快照不自洽或进入结算/BD 锁定，仍阻断且无写入。
  作废/删除后要恢复原完成状态，仍需真实到院与凭证：恢复原完成状态弹窗不提供补录；推荐先恢复订单并重新打开，再在「更改状态」弹窗重新确认完成（补录真实到院/上传凭证；恢复为已取消后直接选「已完成」也走同一校验）；新登记与首次完成规则不放宽。
- **删除统一财务保护**：`delete_with_effects` 删除已完成单与回退/作废共用首次登记时间、提成快照、金额明细、提成异常/重复 active 校验和严格未结算/BD 锁；
  待完成/已取消单删除不写完成快照，但保留未结算/BD 锁、提成异常与金额明细一致性检查；不能通过删除绕开财务/快照保护；失败整事务回滚、无部分写入；提交后按既有 `ReportDataVersion::bumpAfterCommit()` 失效报表缓存。
- **锁定订单**：存在结算明细（含草稿月结）、结算差额、BD 已审核/确认明细或 BD 调整的订单，页面只显示具体锁定原因，不提供更改状态/删除入口；旧后端接口、直接服务调用与旧动作端点仍被拒绝；
  超级管理员不能绕过；`forbidden` 不泄露财务摘要，`feature_disabled` 优先。
- **旧入口与兼容**：旧按动作按钮/旧预览/旧完成面板/旧原因区/旧 `detail.actions` 按钮不再渲染；旧后端 gateway/workspace 接口继续兼容并走同一服务/评估器/守卫/原因策略；旧详情页 Livewire 动作（旧 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等）已移除。
  `OrderEdit` 仍要求原因类型+说明，默认原因类型由 `other` 改为空占位。`OrderManagementWorkspace::detail($orderId, withActions: false)` 用于详情页跳过旧动作预览；
  旧 `can_*` 字段保留，新增 `can_upload_evidence`、`settlement_state`。
- **查询与性能**：未选目标/未打开弹窗时不加载原因选项、到院候选/当前预约、凭证列表与影响预览；面板/删除面板/恢复面板/到院候选在同一次请求内缓存；唯一候选/已有日期自动复用。
  自动化通过查询计数断言约束（见[项目状态](../project-status.md)顶部与[上线手册](../operations/order-lifecycle-date-rollout.md)第 6 节 29 项）；UAT 记录真实数据规模下的查询/响应观察。
- **上线与状态**：新增 migration `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`（原因码 CHECK 扩展至 8 码；有新增原因码记录时 `down()` 拒绝自动回滚）；
  **本机开发库 `gn_system` 已执行并显示 `Ran`（batch 38）；UAT/Production 未执行、未操作**，需按[上线手册](../operations/order-lifecycle-date-rollout.md)第 12–13 节分别备份后由发布流程执行。
  本轮不新增环境变量、权限键、依赖或缓存键；沿用两个生命周期开关（默认 `false`）与阶段顺序。本机完整门禁（960 passed/17,877 assertions；docs 61/16）、`npm run build`（597 modules，`BUILD_EXIT=0`）与浏览器验收（12 张截图）已通过；本轮已推送并更新既有 PR #88（不新建 PR；pre-push hook 通过）。CI 两轮失败均已定位并修复：run 51708784095 因新披露安全公告 `spomky-labs/pki-framework` 1.6.4 在依赖审计步骤失败（非代码/测试失败），锁文件升至 1.7.0 后在 run 51713543585 的 audit step 验证通过；run 51713543585 的 `Run CI Checks` 有 2 个 `OrderManagementTest` 旧 UI 用例失败（未显式打开生命周期开关，CI 默认关闭；属测试环境假设问题，非产品回归），已显式置开关并定向复跑通过（2 passed/27 assertions），随本次提交推送；最新 CI 以 PR #88 最新运行/lead 交付说明为准（详见[项目状态](../project-status.md)顶部）。

## 2026-12-23 未结算订单状态自由更正（第四轮，本机分支，未发布）

本节是 [ADR-0015](../adr/0015-unsettled-order-status-transition.md) 的页面与操作口径，覆盖下文较早日期中
“状态编辑入口分散/需先重开后完成”等描述；第三轮动作化与快照记录保留在下文 2026-12-22 小节。
第四轮本机实现、测试与完整门禁已通过（详见[项目状态](../project-status.md)顶部）；UAT/Production 未部署、未验收。

> **第五轮修订（2026-12-24）**：本小节中“首屏统一面板 + 旧按钮兼容”“所有动作必填原因说明”“回退/作废前必须有效到院”“删除已完成不在回退前校验”等表述已由
> [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 与顶部第五轮小节修订；其余动作映射、权限与财务边界继续有效。

- **统一“更改状态”入口**（**第五轮已改为标题右侧“更改状态/更多操作”入口与按需弹窗；旧按钮/旧预览不再渲染；未选目标不加载原因、到院、凭证与影响；见顶部第五轮小节**）：订单详情页新增“更改订单状态”统一面板（`data-test="status-transition-panel"`，`OrderStatusTransitionService::panel()` /
  `OrderDetail::changeOrderStatus`），按当前状态列出其余两个目标状态（三状态两两转换即六方向；同状态不算转换），可用性、阻断原因与预览来自服务端；
  页面不自行判断或绕过。未选目标时旧按动作按钮/预览保留兼容，选择目标后旧按钮区隐藏、由统一面板预览并提交；确认后携带
  `expectedVersion`/`requestId` 经 `OrderManagementWorkspace::changeStatus(OrderStatusChangeData)` 一次提交；不提供仅改数据库状态的隐藏字段，
  旧按动作接口/`changeStatus` 仅作兼容并受同一服务/守卫约束。
- **六方向复用既有动作**：待完成→已完成（`complete_existing`）；待完成→已取消（`cancel`）；已完成→待完成（`rollback_completed`）；
  已完成→已取消（`void_completed`）；已取消→待完成（`reopen`）；已取消→已完成一步完成（由 `OrderStatusTransitionService` 按
  `OrderCompletionHistoryClassifier` 分类与快照差异/凭证选择：无快照首次确认走 `complete_existing`；有快照且无业务差异、已有凭证走
  `restore_completion`；有快照但有差异或缺凭证走 `complete_existing` 重新确认；同一事务、不暴露待完成中间态，旧审计无快照阻断为
  `legacy_completion_manual_review`）。**权限**：首次确认只要求 `orders.complete`；有快照重新确认或快照恢复要求 `orders.restore_completion`
  （不要求 `orders.complete`）；来自已取消的完成路径均追加 `orders.reopen`；重新确认财务字段变化加 `orders.correct`，缺/补凭证加 `order_evidence.upload`。权限与开关组合见
  [生命周期动作、快照与原单恢复](order-lifecycle-recovery.md)
  顶部第四轮小节；恢复/组合开关仍沿用既有 `ORDER_LIFECYCLE_RECOVERY_ENABLED`/`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`，默认 `false`。
- **严格未结算守卫覆盖所有方向**：任意状态结算明细（含草稿月结明细）、结算差额、BD `reviewed`/`confirmed` 明细或 BD 调整都会阻断六个方向
  及删除/恢复，返回 `order_in_settlement`/`bd_locked`，超级管理员不能绕过；不能通过“先取消/重开再改状态”规避。需先在既有月结/BD 流程处理引用。
  关闭开关只停止新动作，不关闭财务守卫；旧 `cancel`/`reopen`/`soft_delete`/`restore` 也受约束。
- **回退/作废前先校验可恢复**（**第五轮修订：`appointment_missing` 不再阻断回退/作废/删除；`delete_with_effects` 完成态也纳入同一校验；待完成/已取消删除补齐金额明细与提成异常检查；恢复/重新确认仍要求真实到院与凭证**）：已完成订单回退（`rollback_completed`）或作废（`void_completed`）写快照前必须有效到院/预约、`completed_at` 非空、
  自洽的直客/代理提成快照、金额不小于 1 且存在明细时金额等于明细合计；否则以 `appointment_missing`、`first_registration_time_missing`、
  `commission_snapshot_invalid`、`order_items_amount_mismatch` 阻断，不写快照、不改账。`delete_with_effects` 删除已完成保留既有快照/撤销与
  严格未结算守卫，本轮可恢复性前置校验只加在回退/作废（恢复阶段仍按快照完整性/人工核查失败关闭）。
- **历史完成事实三类**：从未完成走首次确认；有未消费快照走快照恢复/重新确认，保留原订单与首次登记时间、原直客费率/负责人；
  仅历史审计无快照的旧回退以 `legacy_completion_manual_review` 阻断，使用只读 `orders:inspect-recovery --order=<ID>` 人工核查，
  不套用当前日期/当前费率/客户档案到院时间，也不自动执行存量恢复。
- **无预约历史订单到院关联**：订单缺有效到院/预约时，在预览/确认中按同客户、同机构、同消费日（上海自然日）列出 `arrived/completed` 且
  `arrived_at` 非空的到院候选；唯一候选自动带入并需确认、多候选必须显式单选、无候选时由有权限人员提交**真实到院时间**补录。
  补录优先写入当前关联或唯一一条同客户/同机构、`arrived/completed` 且缺 `arrived_at` 的既有预约；若没有可用既有记录（无记录或
  多条缺时间记录无法唯一确定），则**新建一条 `status=arrived` 的预约**（`arrived_at`/`scheduled_at`=真实到院时间上海墙钟，`owner` 取订单负责人或操作人，
  `notes`=原因）并关联订单；显式 `appointmentId` 无效/不匹配才以 `appointment_not_found` 拒绝。已有 `arrived_at` 永不覆盖，不用客户档案最新
  `arrived_at` 猜测。既有预约补录/关联写 `appointment_associated` 审计，新建预约补录写 `appointment_backfilled` 审计；均与状态动作同一事务、
  不推进 `orders.updated_at`、失败回滚；新登记/首次完成仍要求有效预约与到院日=消费日，不放宽。
- **直客付款缺口与提示**：直客提成没有付款/结算锁定模型，系统无法判断 `active` 提成是否已线下发放。回退/作废/恢复会保留快照并把旧提成
  置 `voided`、恢复时新增 `active`。第六轮已按服务端 `direct_commission_affected` 在状态弹窗、删除已完成弹窗、删除后恢复原完成弹窗与 `OrderEdit`（财务字段变更）展示 `direct-payment-gap-hint`（文案键 `orders.detail.direct_payment_gap_title/hint`、`direct_payment_gap_restore_title/hint`、`orders.edit.direct_commission_gap_title/hint`，中韩成对，UI 测试已断言）；直客取消/重开/非完成删除、普通非财务编辑与代理商订单不显示。同时要求高风险权限、原因码/原因与审计（**第五轮原因规则改按 `OrderReasonPolicy`：普通动作只要求原因类型、说明选填；`other`/补录到院/财务字段更正必填说明；首次完成无需原因**）。**残余**：旧只读 `previewAction` 不渲染页面提示（旧页面 `action-preview` 钩子已移除）；完整付款状态机/对账不在本轮，不得把本轮保护表述为已实现直客付款锁定
  （详见 [ADR-0015](../adr/0015-unsettled-order-status-transition.md) 第 6 条与 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md)）。
- **权限方案 A + 快捷组合**：不新增权限键，复用 `orders.complete`、`rollback_completed`、`cancel`、`reopen`、`restore_completion`；
  角色权限页在“未结算订单状态管理”下新增“线下订单（offline）”与“直客订单（direct）”两个快捷勾选，批量选中/移除（并清理其 scope 草稿）该 prefix 五项，
  不改变其它权限；已选键允许范围内保留原 scope、否则复用同 prefix 订单 scope、无可复用取最低允许范围（优先 `own`），不扩大数据范围；
  仅当前账号可编辑范围覆盖五键时启用（高风险键通常仅超管可批量选择），其余禁用并提示；仍走既有预览/保存/高风险确认，非管理员不可操作。
- **兼容与旧入口**：旧按动作端点/`changeStatus` 保留但走同一服务端守卫；已取消订单删除/恢复、回收站恢复为已取消/恢复原状态继续可用并受统一财务守卫。
  本轮无新增 migration/环境变量/依赖/权限键，仅新增中韩文案；第四轮新增/调整测试与完整本机门禁已通过（详见[项目状态](../project-status.md)顶部），UAT/Production 未验证。

## 2026-12-22 经营日期与生命周期动作（本机，未发布）

本节为当前订单中心动作、详情页和日期口径的现状，覆盖下文较早日期中“不提供人工完成入口”“已完成订单不允许取消/删除”等历史描述；
长期决策见 [ADR-0013](../adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md) 与
[ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)，字段口径见
[订单经营日期字段字典](order-date-field-dictionary.md)，完整动作/快照/恢复规则见
[订单生命周期动作、快照与原单恢复](order-lifecycle-recovery.md)。
**（第五轮修订：详情页改为标题右侧入口+按需弹窗，旧 `actions` 按钮/预览/完成面板不再渲染；回退/作废/删除不再要求到院；原因规则与删除保护见顶部第五轮小节与
[ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)。）**

- 订单详情页按服务端返回的 `actions` 展示可执行动作，不再提供绕过校验的通用状态下拉；旧 `changeStatus` 仅作为兼容入口保留。
  pending 可走“首次确认完成”（`complete_existing`，必须已到院、有凭证、有有效直客费率且消费日不晚于业务日）；completed 可预览后
  “撤销完成”（`rollback_completed`）、“作废订单”（`void_completed`）或“删除订单”（`delete_with_effects`）；cancelled 可“重新打开”或删除；
  trashed 可“恢复订单”（恢复为 cancelled）或“恢复原状态”（`restore_completion`，消费最近未消费快照）。所有新动作均先预览影响、填写原因码和原因。
- 受控回退/作废/删除会先写入 `order_lifecycle_snapshots` 操作账本，再在同一事务内清理提成、重挂/取消提醒、更新订单和审计；
  原单恢复保留原订单 ID、首次登记墙钟、原消费日/金额/明细、负责人、直客原费率和代理提成快照。已进入月结、已付款或被 BD 已审核/确认季度占用的订单由服务端统一阻断。
- 普通更正 `updatePending` 对已进入 reviewed/confirmed BD 季度或已有 BD 调整的 completed 代理商订单，
  在金额或消费日期等财务字段变化时抛 `order_lifecycle.errors.bd_locked`；备注、翻译、项目描述等非财务修改仍允许。
  登记/更正/回退/恢复/作废/删除/首次完成/原单恢复统一先获取代理商+消费月 advisory lock，再取订单行锁和到院记录行锁，
  与月结生成/刷新/审批/结清/状态更正及历史导入/回滚互斥；同一到院的并发回退/恢复/追加/首次完成不会残留过期或重复提醒。
- 新动作受 `ORDER_LIFECYCLE_RECOVERY_ENABLED` 和 `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` 控制，默认均关闭；旧取消、重开、已取消删除/恢复继续可用。
  新增权限 `*.orders.complete`、`*.orders.restore_completion`；组合动作按原状态叠加既有权限，已付款更正仍要求超级管理员。
- 订单中心日期筛选与展示继续区分消费日与登记时间；报表/看板默认归属改为 `occurred_on`，
  `completed_at` 按 `completion_precision` 解释为历史登记日期或上海墙钟，不在展示层二次 `+8`。
- 只读核查：`php artisan orders:inspect-recovery --order=<ID> [--json]` 与 `php artisan app:business-anomalies`；
  存量无快照回退不自动恢复，按只读分类逐单人工确认。上线/开关/回退步骤见
  [上线手册](../operations/order-lifecycle-date-rollout.md)。

## 2026-10-30 业务时间和 UAT 数据核对

订单时间口径已在 `v0.8.0-rc.1` 中：`occurred_on` 是业务消费日，用于代理商推广费账期及 BD 业务归属；
`completed_at` 是登记事务时点，用于直客提成费率生效判断。历史订单保留原日期精度和归属/金额快照，
费率调整不重算已完成订单。

2026-10-30 已离线部署候选，订单登记 migration 为 batch 12 / Ran。升级前后均为 15 笔订单（13 完成、
2 取消），完成订单缺业务日期或登记时间均为 0。迁移前业务归属、状态、代理商关联及推广费快照检查无缺失；
升级后只读异常清单列出 11 笔完成订单缺项目明细且金额与明细合计不符、2 笔完成订单未关联到院记录、
11 条完成到院记录缺实际时间。保留历史缺口，依据原始凭据受控补录，不从客户状态或消费日期猜测到院时间。

凭证实现使用 `required_without`：沟通截图或结算小票任一类单独上传即可，两类均空时拒绝；Feature 用例覆盖
单类、两类及缺凭证。RC 自动化门禁通过；2026-10-30 UAT 浏览器实测确认：缺凭证拒绝，只有截图或只有小票
均可成功登记（测试订单 #31/#32）。测试后两单已受控取消且推广费清除；Excel 回传路径仍待目标环境实测。

## 访问与状态编辑安全

- 普通内部用户只能查询未删除订单；订单中心通过独立的“回收站”二级页面提供已删除订单入口，回收站读取与恢复按作用域权限（`*.orders.recycle_bin.view`、`*.orders.restore`，并受严格未结算守卫约束）校验，不再仅限超级管理员。
- 订单详情页不再提供绕过校验的通用完成入口：2026-10-30 时待完成订单仅由机构固定表单回传生成已完成事实；2026-12-22 起增加受开关和权限控制的
  `complete_existing` 首次确认/重新确认动作（仍然校验到院、凭证和费率），2026-12-23/24 起通过详情页「更改状态」弹窗按目标选择使用（仍要求有效到院、凭证、费率与消费日期），并见本页顶部现状。
- 订单生命周期迁移的 `down()` 在存在已取消、已删除或相关原因/操作人记录时会拒绝回滚，避免把业务事实静默改回待完成或丢失审计字段。

## 交付范围

订单中心是侧栏一级业务页面，面向全部已认证内部用户，提供全量订单查询和订单详情；
机构回传中心是独立的二级业务页面，负责下载版本化机构模板和上传原始回传文件。
客户详情中的“登记订单”入口在当前页面打开 Order 模块的登记 Modal：它锁定当前客户，
优先使用当前可登记预约的机构，并复用同一模板服务和机构回传 Processor；原有客户订单页和
机构回传中心暂时保留，作为管理员兜底、异常处理和旧链接兼容入口。普通人工新建、人工完成
入口已移除。客户详情同时展示预约的预计到院时间、实际到院时间和预约机构；已预约、已到院
或已完成状态下，当前负责人客服、BD 和超级管理员均可调整预计时间。

PR1 已在客户详情登记 Modal 中增加系统直接登记流程：客户必须为“已到院”且存在实际到院时间，
消费日期由 `arrived_at` 的日期固化；一张订单可以保存多条项目明细，订单金额等于明细金额之和。
手工登记、客户详情 Excel 回传和独立机构回传中心统一要求沟通截图与结算小票合计至少一份，
可只上传其中一类，也可上传多份。各文件继续校验类型与 20 MiB 大小上限，并以加密内容保存在
私有存储中；订单详情只向当前客户业务范围内的用户提供凭证下载。机构 Excel 下载/回传入口仍保留为辅助流程。

当前列表支持按订单号、客户姓名/编号、项目名称、状态、机构、代理商、来源，以及创建或完成日期筛选；日期边界按应用时区覆盖完整自然日。
项目名称同时匹配订单摘要和 `order_items.project_snapshot`，因此一单多项目时任一明细都能命中。结果使用窄屏单列、宽屏最多五列的响应式订单卡片展示，
并支持 20/50/100 条分页；状态包含待完成、已完成和已取消。超级管理员从订单中心
进入独立二级回收站页面查看回收站订单。机构回传中心先按机构和客户生成固定 XLSX 模板，
模板包含隐藏元数据、表单 UUID 和 HMAC 完整性签名；上传时校验客户、日期、项目、数量、
金额和重复文件。订单卡分别显示业务消费日期与系统完成时间，完成时间使用 `completed_at`，不以消费日期替代。
订单详情展示客户、机构、代理商、业务归属快照、财务快照、关联提醒和操作记录；
待完成订单可编辑允许编辑的业务字段；2026-12-23/24 起可通过详情页「更改状态」弹窗在功能开关与权限控制下首次确认完成（仍校验到院、凭证、费率与消费日期）。

订单中心卡片在宽屏保持五列、单卡最小高度 230px，长内容可撑开卡片；项目、客户和机构最多显示两行，其余摘要信息
单行截断，整张卡片进入订单详情。来源行按 `source_type` 标记为代理商或渠道。系统完成时间仅在
`completion_precision=datetime` 时展示时分；历史 `date` 精度只显示完成日期，不补造午夜时间。

## 数据与事务规则

- 首次预约支持空负责人和空意向项目。管理员/BD 建立的待分配客户不因订单登记而自动归属操作者；
  未分配代理商客户的正式登记订单保留空负责人，代理商推广费仍按原代理商规则计算。
- 直客必须先分配负责人再完成订单；手工登记、两个 Excel 回传入口和日常订单完成契约都在服务端拒绝
  未分配直客成交。直客订单和提成使用客户当前负责人，操作人仍单独用于审计。

- Order 只写 `orders`；客户、代理商、机构和字典均通过数据所有者的 Application
  Contract 读取。
- 机构回传成功在一个数据库事务中创建 `orders`、`order_items`、推广费快照、客户完成状态、
  预约完成状态、术后 7/30 天提醒和审计；任一环节失败，订单、推广费、客户状态、预约和提醒
  全部回滚，原始回传文件仍以失败状态保留在私有加密存储中。
- 预约状态按 `scheduled → arrived → completed` 推进：客户变更为已到院时预约变为 `arrived`，
机构回传成功时变为 `completed`；登记订单 Modal 只读取 `scheduled` 或 `arrived` 的当前可登记预约，
而客户详情的预约卡片同时保留 `scheduled`、`arrived` 和 `completed` 的最近预约历史。
- 预计到院时间由预约 `scheduled_at` 保存，已预约、已到院或已完成时均可由当前负责人客服、BD 或
  超级管理员更正。未实际到院时会取消旧的未发送到院提醒并按新时间生成前一天 18:00 的提醒；若
  该时间已过但预计到院仍在未来，则立即生成一条幂等补偿提醒。已到院或已完成时不重新生成到院
  提醒；已经发送的通知历史保持 `sent` 不变。
- 订单事实使用 `occurred_on` 作为业务发生日期；`completed_at` 记录订单登记事务发生的真实系统时间，`completion_precision` 对新登记订单为 `datetime`、历史日期导入为 `date`。直客提成费率按真实 `completed_at` 选择。`record_status` 和业务归属快照保留可追溯语义；订单明细保存项目、规格、数量、单价和金额快照。
- 机构模板为版本化记录，当前 v2 可见字段仅包括客户姓名、消费日期、项目、数量、金额和业务备注；
  客户编号、客户 ID、机构和表单 UUID 继续保存在隐藏元数据中并由 HMAC 签名保护。回传文件使用
  SHA-256 和表单 UUID 双重去重，原始文件只能通过客户业务范围或超级管理员授权下载。
- 手工登记与机构回传共同使用 Order 模块的 `CompletedOrderRegistrar`，统一创建订单、明细、推广费
  快照、客户完成状态、预约状态、术后提醒、业务归属快照和审计记录；机构回传 v2 强制要求客户当前
  为“已到院”，并要求每条明细的消费日期与客户 `arrived_at` 日期一致。
- 已完成订单及推广费快照在订单中心默认只读；受控回退会先写生命周期快照、清理未进入月结明细的推广费快照并取消未执行的术后提醒；
  已进入月结/BD 锁定的订单阻断，详见本页顶部 2026-12-22 记录。
- 待完成订单可以编辑；客户关联不可更换，编辑会记录前后字段差异。
- 取消、重新打开、移入回收站和恢复按作用域权限（`*.orders.cancel`/`reopen`/`delete`/`restore` 等）校验，不再仅限超级管理员；普通动作必选原因类型、说明选填（`other` 必填说明），首次完成无需原因（`OrderReasonPolicy`）；已取消订单删除在组合开关关闭时走旧 `soft_delete`，开启时走 `delete_with_effects`（第六轮）。
- 既有状态流转为 `pending → cancelled`、`cancelled → pending`、`completed → pending`（受控回退，必选原因类型、说明选填）；`pending → completed` 由机构回传或
  `complete_existing` 确认触发。2026-12-22 起受开关控制新增作废、任意未删状态一次删除与回收站恢复原状态；`restore` 仍只恢复为 cancelled。
- 旧软删除入口只作用于已取消订单，恢复后保持已取消；新 `delete_with_effects` 可按原状态一次删除已完成/待完成/已取消订单（需开组合开关），
  不提供永久物理删除。
- 订单中心不静默修改客户归属；选定客户后把客户归属代理商作为新订单默认值，
  用户仍可按本次业务需要选择订单代理商。
- 直客负责人读取订单中心、多维查询和机构销售时，订单可见范围依据订单客户当前负责人；`orders.owner_id` 与直客提成负责人快照继续保存订单完成时的历史归属，不随客户转移改写。
- 订单详情的直客提成快照仅返回给提成记录的 `owner_id` 本人和超级管理员；客户转给新负责人后，新负责人仍可查看历史订单，但不能查看前负责人的提成金额或费率。代理商订单详情显示“推广费”和对应月结状态，直客订单详情标示“直客提成”，不显示代理商月结状态。
- 客户订单页的直客提成摘要也按同一历史负责人规则过滤：只有快照负责人本人和超级管理员能读取金额与费率；客户转移后新负责人仍可查看历史订单，但摘要不返回旧负责人的财务字段。
- 所有订单完成入口均将 `occurred_on`/`completed_on` 保持为消费业务日期，并以 `BusinessClock` 的当前业务时点写入 `completed_at`；直客提成按 `completed_at` 选择规则，代理商推广费及 BD 业务归属按 `occurred_on` 日期选择规则。

## PR5 订单编辑

- 超级管理员和 BD 只能在各自权限范围内编辑待完成订单；普通已完成订单只有在尚未被月结引用时可编辑。代理商订单已结清/已付款后，仅超级管理员可按差额更正，不得直接改写原月结提成快照。客户、机构、代理商和原始回传文件不可变。
- 业务日期、项目明细、数量、单价、金额、翻译字段和备注通过同一事务保存；必须提交修改原因和页面加载时的 `updated_at` 乐观锁值。
- 更正先比较金额与消费日期。仅改备注、翻译或项目描述时保留推广费快照；金额变化且消费日期不变时由 Settlement 校验并沿用最近一次确认的快照费率重算；消费日期变化时必须按新日期匹配有效费率，并更新对应业务组归属。缺少必要快照、快照与订单金额或费率计算不一致时拒绝自动套用当前规则。已被未结算明细引用的订单保持锁定；已结清/已付款订单不改原账单和推广费，通过 Settlement 差额记录更正。
- 直客已完成订单的消费日期更正会同步重排或关闭术后 7/30 天提醒：未来到期实例按新消费日期调整，更正后已过期的不再保留待办，避免跟进时间继续沿用订单登记日期。
- 订单编辑页展示原金额、新金额、采用费率及来源、预计推广费和差额。金额更正使用整数 KRW 半入取整；已付款订单连续更正以最近一次差额快照作为前值。

## 当前限制

当前已实现待完成/已完成受控编辑、取消、重开、受开关控制的完成/回退/作废/删除/恢复、回收站恢复、订单详情与凭证下载、版本化机构 v2 模板和机构回传原子入账；普通动作原因规则按 `OrderReasonPolicy`（详见本页顶部第五/六轮记录）。历史订单迁移仍要求先通过 pending/缺日期/缺代理商/缺推广费快照/不可映射状态预检。退款、完整财务冲正、直客付款状态机/对账、已结算订单反结算和 Settlement 完整 CRUD 仍不在当前阶段；UAT/Production migration、历史数据回填和人工业务验收尚未完成。

## PR6 BD 提成事实协作

机构回传成功形成正式订单时，Order 将 `occurred_on` 和发生日对应的代理商、业务组、BD 成员
写入 `business_attribution_snapshot`。Settlement 通过 `BdCommissionOrderReader` 按订单
事实生成季度提成，订单更正只通过 `BdCommissionCorrectionGateway` 通知已确认季度的差额；
Order 不直接写 Settlement 表。季度规则、明细、确认和调整记录由 Settlement 独占，历史订单
不会因为当前业务组或 BD 归属变化而重新解释。

该边界和正式订单入口见
[ADR-0010](../adr/0010-formal-order-facts-and-bd-commission-history.md)。

## 直客方案 PR6 收尾

- 订单中心支持来源筛选及创建/完成时间范围筛选；自然日边界按应用时区计算。完成订单卡片分开展示 `occurred_on` 业务日期和 `completed_at` 系统完成时间。
- 团队概览和 BD 季度提成归入可折叠的“团队管理”菜单；多维查询位于月结中心之后。菜单顺序调整不更改路由。
- UAT 业务数据重置显式清理直客订单提成、直客提成规则和渠道字典；基础参考 seeder 在重置后恢复默认直客渠道，提成规则不会自动恢复。

## 2026-10-20 订单登记闭环（当日状态：本地未发布）

- `occurred_on` 表示消费业务日期并决定代理商推广费账期；`completed_at` 保留首次正式登记时点。订单详情分别显示消费日期、首次登记时间和推广费账期。
- 订单编辑保留全部项目明细及项目字典 ID。已进入已结清/已付款月结的代理商订单仅超级管理员可更正；更正生成 Settlement 差额，不回写原订单的提成快照，订单详情展示逐次更正记录。
- 人工登记可保存只含项目输入的待完善草稿；正式登记仍要求现行到院、证据和费率校验。登记键按规范化载荷指纹幂等，Excel 回传使用原始回传文件 ID 幂等。
- 订单正式关联到院记录且订单机构必须与本次到院机构一致。同次追加不会再次完成客户/预约或重新排随访；重新到院创建新的预约事实及提醒幂等范围。补偿提醒任务也复用预约 ID，避免把同日再次到院合并。

旧版本的 `appointments` 没有实际到院时间。升级不自动猜测历史到院日期；在开放登记前运行
`app:business-anomalies`，同时检查已到院但未登记和已完成的缺时记录。管理员核对原始凭据后，使用
`app:backfill-appointment-arrival <预约ID> --arrived-at="YYYY-MM-DD HH:MM:SS"` 预览指定记录，
再显式提供 `--apply --actor=<启用的超级管理员ID> --reason="核对依据"` 写入。
时间按 Asia/Shanghai 解释，不能晚于业务当前时间；只能填补 `arrived`/`completed` 记录的 NULL 时间，不能覆盖
已有时间。补录保存原因、操作人和前后值审计，不修改客户状态或创建订单、费用、提醒。信息不明确时先留在异常清单中。
- 以上能力依赖 `2026_10_20_000100_add_order_registration_lifecycle.php`。迁移拒绝在新业务事实存在时直接回滚；仍需执行定向/完整测试及 UAT 数据核对，不能视为已部署。
