# GN-System CRM

## 2026-12-29 服务器运行 v0.10.0，最新分支 PR #90 草稿已推送

用户于 2026-12-29 确认服务器当前运行 `v0.10.0`；本轮未连接服务器，未单独核验 UAT/Production 的镜像 digest、发布台账、备份与健康接口。`main` 为 `fdaabe4`（`v0.10.0-rc.1` 与 `v0.10.0` 均指向该提交），`develop` 为 `2838a4f`，`v0.9.2`/`v0.9.2-rc.1` 指向 `8b4b043`。

最新开发分支 `feature/settlement-reconciliation-late-settlement` 的 `becad9d` 已推送并更新草稿 PR #90（base `develop`，未合并、未创建 RC）；提交前本地 `composer ci:check`（1075 passed / 19,995 assertions）与 `vite build` 通过，GitHub Actions [run 52521919539](https://github.com/Moh114514/GN-System/actions/runs/52521919539) 的 `ci` 与 `production-images` 成功。该分支包含月结核对批量更新、受控补结与 R01–R16 修复，**未部署到 UAT/Production**，服务器 `v0.10.0` 不包含这些改动；第二期写入开关默认关闭。详细规则见 [ADR-0018](docs/adr/0018-settlement-reconciliation-batch-updates-and-late-settlement.md)，完整状态、验证与未验证项见[项目状态](docs/project-status.md)顶部。

## 2026-12-28 月结核对批量更新与已结清漏单核查/受控补结（本机分支，未发布）

本机分支 `feature/settlement-reconciliation-late-settlement` 基于 `main` / `fdaabe4`，新增月结核对与更新、
已结清漏单核查，以及受治理且默认关闭的补结写入；详细规则见 [ADR-0018](docs/adr/0018-settlement-reconciliation-batch-updates-and-late-settlement.md)
和 [Phase 5 月结文档](docs/modules/phase-five-settlement-reminder.md)，完整状态、测试结果与未验证项见
[项目状态](docs/project-status.md)顶部。

- **第一期（可用）**：月结中心新增“检查并更新”和“已结清漏单核查与补结”入口、只读周期核对、新旧金额与逐单差异/
  调整/下游影响、短期预览凭证、持久化操作项与队列执行、逐项结果与重试、批量刷新、补生成/补关联、历史导入草稿刷新、
  已审核受控回退指引、已结清漏单候选只读清单与 CSV 导出；保留原生成防重、单张刷新、审批与结清流程。新增付款/预留
  统一资格谓词、订单/账单/补结占用阻断、下游负结转锁定失败关闭及批次汇总同步（不重复通知）。
- **第二期（写入默认关闭）**：漏单个案提交/复核/退回、线下全额已付结案、目标账单明确选择、补结入账、修订追加与撤销/冲正、
  不可变事件历史、`late_order`/`late_reversal` 调整与稳定防重键、目标已结清后的后续调整；由 `SETTLEMENT_LATE_WRITE_ENABLED`
  （默认 `false`）控制，关闭时只读核查和已有记录仍可用。
- 新增 2 个 migration 与 7 个权限键（`settlements.refresh.batch`、`settlements.runs.supplement`、
  `settlements.reconciliation.export`、`settlements.late.submit/review/post/reverse`），不默认授予旧普通角色；
  中韩文案同步。**UAT/Production 未操作、未部署、未迁移、未验收**；本机自动化与浏览器验收结果不代表目标环境已验证。

## 2026-12-26 订单操作异常重试与财务预览一致性修复（第七轮，本机分支，未发布）

本机分支 `feature/order-lifecycle-date-consistency` 在第六轮基础上完成第七轮（缺陷修复，不新增业务功能、不新增 ADR/迁移/环境变量/权限键/依赖）：详细门禁、提交/CI 与环境状态见[项目状态](docs/project-status.md)顶部，决策补充见 [ADR-0017](docs/adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md)。

- **旧页面删除/状态重试**：删除成功后的旧 Livewire 页面使用同一 `requestId` 重试时，先识别已记录操作并直达网关幂等重放（不再在 `deletePanel()` 查询已删除订单时 404）；同 `requestId` 改载荷返回 `idempotency_conflict`；其他页面/用户先删除或使用新 `requestId` 重复删除时提示“订单已被删除或状态已变化，请刷新后查看最新订单信息。”并不写入；删除后恢复订单再收到旧删除请求不会再次删除；旧页面渲染也会显示刷新提示、不显示可操作入口。同样的页面预校验修复覆盖状态弹窗（取消/重开/回退/作废/重新确认/恢复完成）与已删除订单的恢复订单/恢复原完成状态弹窗。
- **状态重放目标校验**：`REPLAY_ACTION_MAP` 集中记录动作与目标状态；`changeStatus()` 先按 `(order_id, operation_id)` 识别历史请求，目标不一致或动作/载荷冲突返回 `idempotency_conflict`，后续流转后重放原始请求不重复产生副作用；修复首次完成无原因请求在回退后再重放被原因校验提前阻断；合法重放不再触发额外报表缓存版本失效。
- **编辑页财务预览**：`OrderEdit` 统一 `refreshFinancialPreviews()`，删除收费明细（`removeItem`）后立即刷新直客付款提示与代理商提成/差额预览；金额恢复原值后提示按实际影响消失；仍保留至少一条明细，不改变金额计算与保存事务规则。
- **已知限制（R7-06 暂缓）**：`OrderReasonPolicy::hashText()` 会将任意受支持语言下与标准原因标签相同的用户手动输入归一为空，手动填写“信息误录”与未填写说明摘要相同；影响低，本轮仅记录，不修改历史快照/摘要格式或新增字段。
- 本轮**无新增 migration、环境变量、权限键或依赖**，默认开关值不变；UAT/Production 未操作、未部署、未验收（本机结果不代表目标环境已验证）。

## 2026-12-25 订单生命周期兼容性与一致性修复（第六轮，本机分支，未发布）

本机分支 `feature/order-lifecycle-date-consistency` 在第五轮基础上完成第六轮；决策见 [ADR-0017](docs/adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md)，完整门禁、提交/CI 与目标环境状态见[项目状态](docs/project-status.md)顶部。

- **默认开关旧删除能力**：统一删除确认弹窗由服务端解析实际动作——组合开关关闭（阶段 0/1）时已取消订单走旧 `soft_delete`（原因类型 5 码非必选、说明选填、不写完成快照、不改提成/提醒），待完成/已完成无删除入口；组合开启（阶段 2）走 `delete_with_effects`，已完成仍要求恢复开关；非标准 `false/true` 不放行已完成删除。不恢复旧分散按钮。
- **旧软删除财务保护**：`soft_delete` 与 `delete_with_effects` 共用已取消/待完成提成异常（直客 `active` / 代理 `order_commissions`）与金额明细一致性阻断，`softDelete()` 写入前复用评估器并整事务回滚；空明细/零金额/仅 `voided` 提成允许；`orders.errors.order_items_amount_mismatch` 补齐中韩双语。
- **幂等修复**：`replayFor()`/`persistOperation()` 校验落库动作属于本入口允许集合（跨动作复用同一 `requestId` 返回 `idempotency_conflict`）并继续校验订单/操作人/摘要/重放权限；原因摘要使用 `OrderReasonPolicy::hashText()` 归一化（空说明或标准标签不参与摘要），切换 `zh_CN`/`ko_KR` 重放同一请求不再冲突并兼容历史标准标签摘要；用户显式说明仍参与摘要，审计/快照展示文本不变。
- **直客提成与付款提示**：服务端 `direct_commission_affected` 仅在直客且实际作废/创建/恢复提成时标记；状态弹窗、删除已完成弹窗、删除后「恢复原完成状态」弹窗（新增 `orders.detail.direct_payment_gap_restore_title/hint`）与 `OrderEdit` 财务字段变更（新增 `orders.edit.direct_commission_gap_title/hint`，由 `previewOrderUpdate()` 服务端预览判定）显示统一 `direct-payment-gap-hint`；取消/重开、非完成删除、普通非财务编辑及代理商订单不显示；不引入付款状态机。
- **测试环境**：`.env.testing.example` 与本地 `.env.testing` 显式设置两个生命周期开关为 `false`，测试按需显式 `config(['order_lifecycle.*' => ...])`，不再依赖开发机 `.env`。
- 本轮**无新增 migration、环境变量、权限键或依赖**，默认开关值不变；UAT/Production 未操作、未部署、未验收（本机结果不代表目标环境已验证）。

## 2026-12-24 订单详情弹窗化、原因策略与无到院历史单撤销（第五轮，本机分支，未发布）

本机分支 `feature/order-lifecycle-date-consistency` 在第四轮基础上完成第五轮；**本机实现、完整自动化门禁（docs/Pint/PHPStan/ModuleBoundary/PHPUnit）与浏览器验收均已完成并通过；本轮已推送并更新既有 PR #88（不新建 PR）：PR #88 open、未合并、mergeable=true（base `develop`）；首次推送 head 为 `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`，依赖修复提交 `b8d5020` 已推送，测试修复提交（`tests/Feature/OrderManagementTest.php` + 本轮文档）本次推送后 PR head 继续前移（最新 head/状态以 PR #88 最新状态与 lead 交付说明为准）；尚未合入 `develop`/`main`、未创建 RC、未部署 UAT/Production，也未完成目标环境业务验收**。第四轮及更早记录保留在下文，未删除。

- 决策与完整边界见 [ADR-0016](docs/adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)（修订 ADR-0015 的 UI 入口、原因规则、回退到院前提与删除校验范围）；
  模块与运维同步更新[订单生命周期动作、快照与原单恢复](docs/modules/order-lifecycle-recovery.md)、[订单中心](docs/modules/order-management.md)、
  [上线手册](docs/operations/order-lifecycle-date-rollout.md)、[完整运维手册](docs/operations/operations-manual.md)与[小白运维指南](docs/operations/beginner-operations-guide.md)。
- **详情页入口收敛与按需弹窗**：标题右侧仅保留「更正订单/更改状态/更多操作」，标题附近显示订单/结算/财务锁定徽标（已删除订单显示“已删除”与原状态）；移除首屏大面积操作卡片、旧常驻按钮、旧原因区、
  旧完成面板、旧预览、重复说明与全局阻断聚合。未选目标时不加载原因/到院/凭证/影响；选择目标后才显示硬性业务阻断与对应输入（硬阻断时只展示阻断与历史核查摘要并禁用确认、不渲染可编辑输入；可执行时才渲染输入与影响）；可补充输入（到院/凭证/消费日期）显示为输入区；
  已有有效预约/日期/凭证直接复用，已有凭证默认折叠、无上传权限隐藏上传；删除移入「更多操作」并使用独立确认弹窗（取消/关闭无写入）；已删除订单从「更多操作」恢复订单或恢复原完成状态；
  直客付款锁定提示显示在「更改状态」与删除确认弹窗内（`data-test="direct-payment-gap-hint"`，文案键不变；第四轮 `status-direct-warning` 钩子随旧面板移除）；
  旧后端接口/工作区兼容调用保留并走同一服务/守卫/原因策略；旧详情页 Livewire 动作（旧 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等）已移除。
- **原因策略 `OrderReasonPolicy`**：八个原因码 `duplicate/misentry/test/wrong_link/no_arrival/customer_cancel/customer_request/other`；普通动作只要求选择原因类型、说明选填；
  选 `other`、提交真实到院补录、重新确认财务字段更正（含显式更换消费日期，按财务更正处理并需 `orders.correct`）时说明必填；正常首次完成无需原因（记录 `NULL`/空，不写 `other`）；说明为空时用当前 Locale 标准原因标签写审计/操作行/快照并保留 `reason_code`；
  `cancel` 可用 `customer_cancel`、`reopen`/恢复/重新确认可用 `customer_request`、回退/作废/删除可用 `no_arrival`；中韩文案成对新增。
- **无到院历史单撤销边界**：`rollback_completed`/`void_completed`/`delete_with_effects` 不再要求有效到院，但继续受未结算/BD 锁、首次登记时间、提成快照一致性、金额明细一致性、权限/开关/版本/幂等/期间锁保护；
  不自动关联/新建预约，不用客户档案最近到院或当前时间补造事实；恢复原完成状态与重新确认仍要求真实到院与凭证——「恢复原完成状态」弹窗缺到院/凭证时只展示硬阻断并禁用提交（不提供补录），
  页面提示恢复后需重新打开；推荐操作路径为先「恢复订单」→重新打开→在「更改状态」弹窗重新确认完成（可补录真实到院+上传凭证；恢复为已取消后直接选「已完成」也走同一重新确认/补录校验）；新登记/首次完成规则不放宽。
- **删除统一财务保护**：`delete_with_effects` 删除已完成单与回退/作废共用首次登记时间、提成快照、金额明细、重复 active 校验及严格未结算/BD 锁；待完成/已取消删除不写完成快照，
  但保留未结算/BD 锁、提成异常与金额明细一致性检查；不能通过删除绕开保护；失败整事务回滚。
- **新增 migration**：`2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php` 将 `order_lifecycle_snapshots_reason_code_check` 扩展为 8 码（保留 `NULL`），
  `down()` 在存在 `no_arrival`/`customer_cancel`/`customer_request` 快照数据时抛 `RuntimeException` 拒绝自动回滚，无新码时恢复旧五码 CHECK；`up()` 可重复执行。
  **本机开发库 `gn_system` 已执行 `php artisan migrate` 并显示 `Ran`；UAT 与 Production 均未执行、未操作**，须按上线手册第 12–13 节分别备份后由标准发布流程执行。
  本轮**无新增环境变量、权限键、依赖或缓存键**；沿用 `ORDER_LIFECYCLE_RECOVERY_ENABLED`/`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（默认 `false`）与阶段 0→1→2。
- **推送、PR 与 CI（2026-12-25 更新；两轮失败与修复）**：已推送并更新既有 PR #88（不新建 PR）；PR #88 open、未合并、mergeable=true（base `develop`；首次推送时 updated 2026-12-25T02:22:31Z，此后 head 随修复提交前移）。首次推送 head `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`（`d27ef02` 代码/迁移/测试等 + `8e18b38` 文档 + `f6ab0cf` 最终验证文档）；push 时 pre-push hook 已运行并通过（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions，562.08s；npm build 597 modules，55.60s）。**run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）结论 failure**：`production-images` success；`ci` job 在 step 13 `Audit PHP dependencies` 失败、step 15 `Run CI Checks` skipped；原因非代码/测试失败，而是上次成功 run 51331755489（2026-12-23 12:41Z）后新披露的安全公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，2026-12-23T19:58Z 发布，affected `>=1.6.2,<1.6.5`；经 `laravel/passkeys`→`web-auth/webauthn-lib`→`web-auth/cose-lib` 传递）。**修复 1（依赖，已生效）**：定向更新锁文件 `spomky-labs/pki-framework` 1.6.4 → 1.7.0（仅 `composer.lock` 1 个包；无 `composer.json` 变更；0 installs / 1 update，无新增包）；`composer audit` → `No security vulnerability advisories found.`；`SecurityTest`/`AuthenticationTest`/`TwoFactorChallengeTest` 13 passed/40 assertions；随提交 `b8d5020 fix(deps): update pki-framework for composer audit and record CI state` 推送，**在 run 2 的 `Audit PHP dependencies` step 验证通过（composer audit 通过）**。**run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）结论 failure**：`production-images` success；`ci` step 13 `Audit PHP dependencies` success；但 step 15 `Run CI Checks` failure：**958 passed / 17,860 assertions，2 failed 均在 `OrderManagementTest`**（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）。根因：这两个重写的旧 UI 用例依赖 `deleteOrder` 新入口但未显式设置生命周期开关；本机 `.env` 为 true 而 CI 隔离 `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除；**属测试环境假设问题，不是产品回归**。**修复 2（测试）**：在 `tests/Feature/OrderManagementTest.php` 这两个方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`；已用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 复现 CI 环境定向跑两用例 → **2 passed / 27 assertions**；测试修复（`tests/Feature/OrderManagementTest.php` + 本轮文档更新）已随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；**最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准，本文不预写新 run 已通过**。
- **查询与兼容**：详情页使用 `OrderManagementWorkspace::detail($orderId, withActions: false)`；未选目标/未打开弹窗不加载原因选项、到院候选/当前预约、凭证列表与影响预览；面板/删除/恢复/候选同请求缓存；
  已删除/旧按动作按钮不再渲染，旧后端接口兼容；`OrderEdit` 仍要求原因类型+说明，原因类型默认改为空占位；不改变看板缓存 `v14`、`occurred_on` 统计、历史 `completed_at` 与直客费率规则。
- **本机验证与目标环境状态（2026-12-24；2026-12-25 补充 pre-push 结果）**：`docker compose exec -T app composer ci:check` 全部子步骤通过（日志 `.codex-temp-php/round5-ci2.log`）：测试数据库配置检查通过、docs `61 Markdown/16 ADRs`、Pint **751 files**、PHPStan **606/606 [OK] No errors**、ModuleBoundary **1 passed (1 assertion)**、PHPUnit **960 passed / 17,877 assertions**（565.53s；无失败/跳过）；PowerShell 直接包装因 docker stderr 的 git dubious ownership/PHPUnit result cache 权限警告显示 exit 1，但 composer 链无 `Script ... returned with error code`，各子步骤均 PASS；**push 时 pre-push hook 已运行并通过**（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions，562.08s；npm build 597 modules，55.60s）。`docker compose exec -T vite sh -lc 'npm run build …; echo BUILD_EXIT=$?'` → **BUILD_EXIT=0**（`✓ built in 52.82s`；第二次运行同样成功；**597 modules transformed**；CSS 307.83 kB/gzip 43.54 kB、JS 1,118.59 kB/gzip 370.71 kB，产物为 22:05 版本）；直接 PowerShell 包装因 docker stderr 插件提示显示 exit 1，属包装层提示。文档门禁 `docs:check` exit 0（61 Markdown/16 ADRs；61 含未跟踪 `docs/manuals/business-user-manual.md`、本机验收记录与 `.workbuddy` 记忆文件；仓库跟踪文档含新增 ADR-0016 为 56 篇/16 ADRs）。本机浏览器验收 12 张截图（未跟踪 `docs/manuals/round5-screenshots/`，详细记录见未跟踪 `.codex-temp-php/round5-browser/acceptance-report.md`）：只读 45/45、写流程 38 项 37 通过（1 项为验收脚本误断言：代理单首次完成不生成术后提醒，属既有设计）、服务层 16/16、最终探针 5/5；0 console error / 0 失败请求 / 0 HTTP>=400。**UAT/Production 未部署、未迁移、未验收；本机结果不代表目标环境已验证。** 直客付款缺口、`action-preview`/`OrderEdit` 未展示统一提示、旧审计无快照不自动恢复、BD 跨季度更正等残余仍见 ADR-0016/0015。

## 2026-12-23 未结算订单状态自由更正（第四轮，本机分支，未发布）

本机分支 `feature/order-lifecycle-date-consistency` 在第三轮基础上完成“未结算订单状态自由更正”的第四轮：
**本机实现与完整本地门禁已通过；尚未合入、未创建 RC、未部署 UAT/Production，也未完成目标环境业务验收**。第四轮完整门禁与专项测试结果
已回填到[项目状态](docs/project-status.md)顶部。第三轮记录保留在下节，未删除。

- 决策与完整口径见 [ADR-0015](docs/adr/0015-unsettled-order-status-transition.md)；模块与运维同步更新
  [订单生命周期动作、快照与原单恢复](docs/modules/order-lifecycle-recovery.md)、[订单中心](docs/modules/order-management.md)、
  [Phase 5 月结/结算/提醒](docs/modules/phase-five-settlement-reminder.md)、[BD 季度提成](docs/modules/phase-six-bd-quarterly-commission.md)、
  [报表口径](docs/modules/phase-six-reporting-configuration.md)、[上线手册](docs/operations/order-lifecycle-date-rollout.md)、
  [完整运维手册](docs/operations/operations-manual.md)与[小白运维指南](docs/operations/beginner-operations-guide.md)。
- **六方向统一入口**：订单详情页新增统一“更改订单状态”面板（`OrderStatusTransitionService`/`OrderStatusChangeData`）作为待完成/已完成/已取消之间
  六个方向的主入口，未选目标时旧动作按钮保留兼容；复用 `complete_existing`、`cancel`、`rollback_completed`、`void_completed`、`reopen`、
  `restore_completion`；`cancelled → completed` 同一事务一步完成（无快照首次确认；有快照且无业务差异/已有凭证→快照恢复，否则重新确认；
  旧审计无快照阻断人工核查），不暴露 `pending` 中间态。权限：首次确认需 `orders.complete`，有快照重新确认/快照恢复需 `orders.restore_completion`
  （重新确认不要求 `orders.complete`），来自已取消的完成路径均加 `orders.reopen`，重新确认财务差异加 `orders.correct`，缺/补凭证加 `order_evidence.upload`。
- **严格未结算守卫覆盖全部方向**：任意状态 `settlement_items`（含草稿月结明细）、`settlement_adjustments`、BD `reviewed/confirmed`
  明细或 BD 调整均阻断六方向及删除/恢复（`order_in_settlement`/`bd_locked`），超级管理员不能绕过；不能靠先取消/重开绕过。
- **回退前可恢复性**：回退/作废写快照前校验有效到院、首次登记时间、直客/代理提成快照自洽、订单金额=明细合计
  （`appointment_missing`/`first_registration_time_missing`/`commission_snapshot_invalid`/`order_items_amount_mismatch`）。
- **历史三类与无预约关联**：`never_completed`/`snapshot`/`legacy_audit_no_snapshot` 分类；旧审计无快照走
  `orders:inspect-recovery --order=<ID>` 人工核查，不用当前日期/费率覆盖；无预约历史订单按同客户同机构同消费日匹配到院候选，
  唯一候选自动带入并需确认、多候选显式选择、无候选有权限提交真实到院时间补录并关联：优先当前/唯一一条缺到院时间的既有 `arrived/completed` 预约并写入时间，
  没有可用既有记录（无记录或多条缺时间记录无法唯一确定）时新建 `status=arrived` 预约（`arrived_at`/`scheduled_at`=真实到院时间，`owner`=订单负责人/操作人，
  `notes`=原因）；已有到院时间永不覆盖，禁止用客户档案最新 `arrived_at` 猜测；既有预约补录/关联写 `appointment_associated`、新建预约补录写
  `appointment_backfilled` 审计；新订单规则不放宽。
- **直客付款锁定缺口**：直客没有付款/结算锁定模型，`active`/`voided` 不代表已付款/已追回；本轮只做最小保护
  （快照+旧 `voided`/恢复新增 `active` 可追溯、回退前提成快照校验、高风险权限+原因+审计、统一面板顶部直客订单显示
  `data-test="status-direct-warning"` 即 `direct_payment_gap_title/hint` 提示“先与财务确认/已发放需人工追回”、只读台账盘点；
  旧 `action-preview`/`OrderEdit` 尚未显示同一提示）。
  **完整付款状态机/对账不在本轮，须另立 ADR**；系统仍无法知道提成是否已线下发放，上线前财务必须按上线手册第 10 节逐笔核对。
- **权限方案 A + 快捷组合**：不新增权限键，角色权限页在“未结算订单状态管理”下新增“线下订单（offline）/直客订单（direct）”两组快捷勾选，
  批量选中/移除对应五个既有权限（并清理其待保存 scope 草稿），不改变其它权限；仅当前账号可编辑范围覆盖五键时启用（高风险键通常仅超管可批量选择）；
  已选键保留允许内原 scope、其余复用同 prefix 订单 scope、无则取最低允许范围（优先 `own`），不扩大数据范围；仍走既有预览/保存/高风险校验，不替代功能开关。
- **本轮无新增 migration、环境变量、依赖或权限键**；仍使用 `ORDER_LIFECYCLE_RECOVERY_ENABLED` 与
  `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（默认 `false`）分阶段开启；旧 `cancel`/`reopen`/已取消删除/恢复保留但同样受严格未结算守卫约束。
  新增中韩文案（仓库仍仅 `zh_CN`/`ko_KR`）。上线/权限/回退步骤与只读盘点 SQL 见[上线手册](docs/operations/order-lifecycle-date-rollout.md)第 10–11 节。
- **本机验证（2026-12-23）**：`docker compose exec -T app composer ci:check` exit 0（624.73s）：docs check 59 Markdown/15 ADRs、Pint 745 files PASS、
  PHPStan 604/604 paths 0 errors、PHPUnit **916 passed / 10,702 assertions**（第三轮基线 875/9,825 → 新增 41 tests / +877 assertions）、ModuleBoundary 1 passed；
  `docker compose exec -T vite npm run build` exit 0（597 modules；JS 1,118.59 kB/gzip 370.71 kB、CSS 304.93 kB/gzip 43.20 kB，保留 >500kB 提示）。
  新增 `OrderStatusTransitionTest`（23/482）、`OrderStatusTransitionUiTest`（7/91）、`RolePermissionStatusComboTest`（11/304）；3 个旧测试夹具/断言调整后回归通过（详见项目状态顶部）。
  本轮无新增 migration/env/dependency/permission keys，`.env` 两开关未改（默认 `false`）。**UAT/Production 未部署、未迁移、未验收；本机结果不代表目标环境已验证。**

## 2026-12-22 订单日期口径与生命周期恢复（本机分支，未发布）

本机分支 `feature/order-lifecycle-date-consistency`（基线 `develop` / `5ff0150`，第二/三轮基于 `d9024b0`）
完成经营日期合同、订单生命周期快照/原单恢复、财务与提醒防线、看板缓存口径、详情页动作化，
以及第三轮并发互斥/更正与回滚保护/报表时区与缓存修复。**尚未合入、未创建 RC、
未部署 UAT/Production，也未完成目标环境业务验收**；当前 UAT/Production 运行状态仍以
[项目状态](docs/project-status.md)顶部只读核验记录为准。

- 新增 migration `2026_12_22_000100_add_order_lifecycle_snapshots.php`、
  `2026_12_22_000200_add_direct_order_commission_active_unique_index.php`；不改旧迁移、不改库时区、
  不批量重写历史 `completed_at`。
- 新环境变量 `ORDER_LIFECYCLE_RECOVERY_ENABLED`、`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`，默认均为
  `false`，需按上线手册分阶段开启；旧取消/重开/已取消删除/恢复保持可用。
- 报表/看板默认按 `occurred_on` 归属，`completed_at` 按 `completion_precision` 与上海墙钟解释；
  看板缓存键升级为 `v14` + 共享数据版本 + 权限指纹，缓存值语言无关；旧保存查询/旧 URL/旧队列导出按登记口径兼容。
- 只读核查命令：`php artisan orders:inspect-recovery --order=<ID> [--json]` 与
  `php artisan app:business-anomalies`（新增缺消费日、回退无快照、直客重复 active、同到院日期冲突、
  已进入月结/BD 锁定占用等只读项）。存量无快照回退不自动恢复。
- 第三轮专项修复（无新增 migration/环境变量/依赖）：月结生成/刷新/审批/结清/状态更正/驳回/恢复与订单登记/更正/回退/恢复/作废/删除/导入/回滚按
  “代理商 + 消费月”获取 PostgreSQL 事务级 advisory lock，跨月/跨期按排序键；到院回退/恢复/追加/首次完成统一切换到院记录行锁；
  reviewed/confirmed BD 季度或已有 BD 调整的代理商订单财务更正返回 `bd_locked`，非财务字段仍可改；BD 服务层拒绝重复冲销与多 confirmed 歧义来源；
  历史导入回滚在预检与实际删除前都阻断已审核/已结清/已付款/已对账及被月结/明细/差额/BD/快照/提醒/直客提成引用的账单，并发回滚仅一次成功；
  登记时间查询改为会话时区无关的 UTC 墙钟表达式；报表缓存版本改为最外层事务提交后递增（历史导入/回滚也递增）。
- 文档入口：[ADR-0013](docs/adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)、
  [ADR-0014](docs/adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)、
  [字段字典](docs/modules/order-date-field-dictionary.md)、
  [生命周期与恢复](docs/modules/order-lifecycle-recovery.md)、
  [上线与回退手册](docs/operations/order-lifecycle-date-rollout.md)。
- 依赖安全补丁：CI 首次运行发现 2026-12-16～22 新披露的 Composer/npm 公告，已升级 `composer.lock` / `package-lock.json`
  中的补丁版本（Symfony 7.4.27、Guzzle 7.19.1、Fortify 1.45.0、CommonMark 2.11.1、Vite 8.4.5 等），`composer audit` 与
  `npm audit --audit-level=high` 均无漏洞；应用代码未因依赖升级改动。
- 本机完整门禁结果见[项目状态](docs/project-status.md)顶部；未在 UAT/Production 执行迁移、开关、备份恢复或业务验收。

## 2026-12-16 v0.9.2-rc.1 UAT 候选已构建并离线传输（待 UAT 部署）

机构销售额区间口径与直客术后提醒修复（PR #84）经 PR #85 合入 `main`（`8b4b043`）。annotated
`v0.9.2-rc.1` 固定指向该提交，[RC 工作流 49742557228](https://github.com/Moh114514/GN-System/actions/runs/49742557228)
门禁与 app/web 镜像构建成功；manifest digest 为 app
`sha256:0fbf76bc80e574a17c5856afab9c9b13eca215a637976fc5b86a44d06903246e`、web
`sha256:77ce4d1e1c9636db56dfb8a9771e719e55887f8da46c2dc77e7efc6b286f48a2`。本机离线包
`D:\GN-System-Deployment\gn-system-v0.9.2-rc.1.tar` 为 369,653,248 bytes，SHA-256
`a677c93126c7537936613a08514064bfe49ee76c73b720019bf15d6ce615a7d0`，已传至服务器
`/tmp/gn-system-v0.9.2-rc.1.tar` 并 `docker load` 导入核对（app/web 镜像 ID、`linux/amd64` 架构一致）。
UAT 当前运行 `v0.9.1-rc.1`，`v0.9.2-rc.1` 待 UAT 部署与业务验收；只读核验（2026-12-16）Production
运行 `v0.9.1`（发布台账未核验），本轮未部署 UAT 或 Production。

## 2026-12-15 v0.9.1 正式发布，UAT 已验收，Production 待离线部署

数据看板客户口径调整（PR #78）与 Livewire 安全修复（PR #82）经 PR #79/#81 合入 `main`。
annotated `v0.9.0` 曾按已验收 RC `v0.9.0-rc.2` 的同一提交 `75304ee` 晋级成功，但随后 PR #81 CI 发现
新的 [Livewire 安全公告 GHSA-vw9g-2c4c-g767](https://github.com/livewire/livewire/security/advisories/GHSA-vw9g-2c4c-g767)
（medium），`v0.9.0` 未部署到 Production，由包含 `livewire/livewire 4.4.13` 修复的 `v0.9.1` 取代。
annotated `v0.9.1` 指向 `81854a4`（与 `v0.9.1-rc.1` 同一提交），
[晋级工作流 49483437483](https://github.com/Moh114514/GN-System/actions/runs/49483437483) 按原 digest
晋级成功（app `sha256:3f8b5e70…`、web `sha256:7222d21e…`）。UAT 已离线部署并验收 `v0.9.1-rc.1`
（台账 `current=v0.9.1-rc.1`）；正式离线包 `gn-system-v0.9.1.tar` 为 369,649,664 bytes，SHA-256
`af6430b080bd7e917f99909cb6d9a4c2e92e6f55894c8ecfcaba7d74d83c1308`，已传至服务器 `/tmp` 并导入核对。
Production 当前运行 `v0.8.1`，待维护窗口按运维手册升级到 `v0.9.1`。

发布历史补记：`v0.8.0` 已于 2026-10-31 按 `v0.8.0-rc.3` 原 digest 晋级成功
（[工作流](https://github.com/Moh114514/GN-System/actions/runs/41204128646)），`v0.8.1` 于
2026-11-03 按 `v0.8.1-rc.1` 原 digest 晋级成功。下方 2026-10-31 记录中的“正式标签 `v0.8.0`
尚未创建”仅代表当时状态，不是当前事实。

## 2026-10-31 v0.8.0-rc.3 已构建，UAT 部署待管理员认证

PR #67、#69 已合入 `develop`，PR #68 已合入 `main`。不可变 annotated 标签
`v0.8.0-rc.3` 指向 `ab1cb51eef90347c90d38ee4a6cb44b16e1da931`；[RC 发布工作流](https://github.com/Moh114514/GN-System/actions/runs/41083389896)
门禁与 app/web 构建成功，manifest digest 为 `sha256:be51649457712b42030e8f707306c0f91d136fb35f43b8a5d083b96954fe3dc6`、
`sha256:416c3c73a9cee5cebfe326012d9ceeaa7f83d0b30fa9882772fd34d9f1f65298`。

本机离线包 `docker-images/gn-system-v0.8.0-rc.3.tar` 为 369,907,200 bytes，SHA-256
`43bd4157c777353b8fa6b1aa9f101ac850567722b45176f866746208c6acdba7`；已传至 UAT `/tmp/gn-system-v0.8.0-rc.3.tar`，
服务器副本哈希及大小一致。UAT 仓库只读核验仍为干净的 detached RC2 提交 `ce411b7700509a4322752c40c786f94b6adc9ddb`；
本轮 `sudo -n` 要求管理员密码，故 RC3 尚未导入、备份、部署或迁移，UAT 仍待部署和重新验收。Production 未操作。
用户已于 2026-10-31 确认 Production 规范地址为 `https://192.168.0.141`，与服务器当前 `APP_URL` 一致。证书 SAN 包含该 IP，
有效期至 2027-08-11；Windows 系统 CA 验证通过，`/up`、`/health`、`/health/operations` 均为 HTTP 200。
生产备份和发布台账仍待管理员权限核验；正式发布须补齐后续检查，并以已验收 RC3 原 digest 晋级。

## 2026-10-30 v0.8.0-rc.2 UAT 验收通过，Production 晋级暂缓

PR #63 已将修复合入 `develop`，PR #65 同步 main 发布历史，PR #64 合入 `main`。
annotated `v0.8.0-rc.2` 指向 `ce411b7700509a4322752c40c786f94b6adc9ddb`；
[RC 发布工作流](https://github.com/Moh114514/GN-System/actions/runs/41039604852)通过应用检查和 app/web 镜像构建。
app/web digest 分别为 `sha256:8f1aa5c898f64d69d37edd71156ae51dd218e4c2d55709dbee7524a57531640c`、
`sha256:681d417d1f08d02204185df105cb8202a975d9d481d47fc2fe0767d467b4d5b4`。

已按[离线指南](docs/operations/offline-deployment.md)下载、核对并通过局域网部署。
部署包 `D:\GN-System-Deployment\gn-system-v0.8.0-rc.2.tar` 为 369,906,176 bytes，SHA-256 为
`434064174a257b0979334384a17674da96580f1b85fd7d7f092bb5df3539628c`；服务器副本曾在
`/tmp/gn-system-v0.8.0-rc.2.tar` 完成校验和导入，并在验收后清理。部署前备份
`/srv/gn-system/data/backups/GN-System UAT/2026-10-30-18-41-50.zip` 为 71,325,256 bytes，
257 个文件/目录，完整性验证通过。

服务器 `.env.uat` 为 `RELEASE_TAG=v0.8.0-rc.2`、权限 `0600`，数据库为 `gn_system_uat`。
迁移命令结果为 `Nothing to migrate`；所有迁移状态均为 `Ran`。六个服务运行，app/web/queue/scheduler
使用 RC2；`/up`、`/health`、`/health/operations` 严格 TLS 均为 200，队列和调度状态为 ok。
2026-10-30 22:28（Asia/Shanghai）用户确认 RC2 业务验收通过；UAT `releases/current` 与 `history.tsv`
已记录 `v0.8.0-rc.2`，服务器传输包已按离线指南清理，旧镜像保留。

Production 预检发现当前服务运行 `v0.6.2`，但独立仓库仍停在 `v0.6.0-rc.1` 且有 3 个未提交文件。
其中客户看板翻译和测试已包含在 RC2；`AppServiceProvider` 中的生产 URL origin 修正未包含在 RC2，已在新分支
`feature/production-origin-url` 纳入代码评审并补充回归测试。包含该修正的 `v0.8.0-rc.3` 已发布，
当前等待 UAT 部署和重新验收；正式标签 `v0.8.0` 尚未创建，Production 未修改或部署。

Production `.env.production` 当前为 `RELEASE_TAG=v0.6.2`、`APP_URL=https://192.168.0.141`，该地址已由用户确认；
Production `current/history.tsv` 缺失，生产备份完整性仍未验证；证书 IP SAN、有效期和 Windows 系统 CA 信任已核验，
当前服务的三个健康端点返回 200。这些项与未提交源码一起，都是恢复正式部署前必须核实的事项。

## 2026-10-30 v0.8.0-rc.1 离线部署与业务验收记录（RC2 部署前）

PR #57、#58 已依次合入 `develop`、`main`。annotated `v0.8.0-rc.1` 固定指向
`3e0d9f935c4756b845fe4e931fe53b591c0bb14c`；[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/40855469756)
通过 596 项测试、4261 条断言及镜像构建。app/web 摘要分别为
`sha256:7c86fa42b70410868d789cb8bb985ff9e4152cec5405358eaa11b5f804b76a10`、
`sha256:87f1cd9e91b1e697cbaf38d7e0b6a2f0f74f7034051c53fded073ab592d03dbf`。

2026-10-30 已按离线指南在本机下载并核对镜像，导出到 D 盘后通过局域网传输、校验并导入 UAT。
重新生成的全量备份通过归档完整性检查；三项候选 migration 均为 batch 12 / Ran。六个服务运行，
app/web/queue/scheduler 使用候选镜像，三个严格 TLS 健康接口均返回 200，队列和调度心跳正常。
实际数据库为 `gn_system_uat`，BusinessClock 为真实时间；`.env.uat` 为候选版本且权限 `0600`。

历史数据缺口已记录，未推算回写。2026-10-30 独立超管浏览器实测通过凭证二选一、19 个主要页面、TOTP 登录、
凭证下载授权及 BD/两位客服的权限抽查；老板/运营总监、Excel 回传、导入和月结完整流程仍待验收。按离线指南，
`releases/current` 和 `history.tsv` 暂保留原发布标记 `v0.6.0-rc.1`，当前运行镜像已是候选版本。
Production 未操作。2026-10-29 的 GHCR 下载失败已通过离线转运解决；10 月 22 日历史验收说明与服务器
发布历史的差异仍待核对。该次发布时本机 hook 无法访问 Docker，曾使用一次性 bypass，远程 CI 已复核。

备份、历史异常和待验项目见[完整运维手册](docs/operations/operations-manual.md)及
[离线镜像部署指南](docs/operations/offline-deployment.md)。
后续[历史与新增联合验收](docs/operations/business-flow-uat-review.md)通过了部分服务层计算场景，但确认历史导入与新增业务仍有衔接缺口；
原表预检失败未正式提交；服务夹具已回滚，后续网页独立样本与审计保留。跨月登记及已付款更正通过，
但当期历史月结衔接、历史状态映射和终止合作页面仍有优先问题，未标记全部验收通过。

## 2026-10-22 正式版本 v0.7.0

用户确认服务器 UAT 已验收通过；annotated `v0.7.0` 已推送，与 `v0.7.0-rc.1` 均指向
`4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4`，并与发布时的 `origin/main` 一致。
[正式发布流水线](https://github.com/Moh114514/GN-System/actions/runs/39781680735)成功，app/web
按已验收 RC 的原 manifest/digest 晋级，已独立读取两组镜像核对一致，未重新构建。
标签推送共享 hook 完整通过 `composer ci:check`（579 项测试/3928 断言）与前端构建。
两份运维指南已同步正式镜像摘要、生产升级前置条件和恢复边界；Agent 本轮未连接或部署生产服务器。
生产升级步骤见[完整运维手册](docs/operations/operations-manual.md)。下方日期记录保留对应阶段当时状态。

## 2026-10-22 UAT 候选版本 v0.7.0-rc.1

订单登记与月结闭环及审查修复经 PR #52、#53 合入 `main`；annotated `v0.7.0-rc.1` 固定指向
`4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4`，创建时已核对与 `origin/main` 一致。
[RC 发布流水线](https://github.com/Moh114514/GN-System/actions/runs/39776845868)记录门禁、app/web 构建及发布结果；
部署前须确认该流水线成功，并核对 GHCR 上的两个镜像摘要。Vite 已定向升级至 8.1.6，PHP/npm 审计通过。
本机完整门禁和标签共享 hook 通过 579 项测试/3928 断言及前端构建。UAT/Production 本轮未部署、迁移或人工验收；
升级前备份、历史到院资料核对与恢复边界见[完整运维手册](docs/operations/operations-manual.md)。
后续文档提交不移动此标签；正式版本必须指向本 RC 的同一提交并按原镜像 digest 晋级。

## 2026-10-15 正式制品发布

annotated `v0.6.2` 已发布，与 `v0.6.2-rc.1` 均指向提交
`20275f605b5a5e9629bc9b295e237566b0e6f0df`。[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/38745069895)
和[正式发布工作流](https://github.com/Moh114514/GN-System/actions/runs/38749794915)均成功，app/web
按原 digest 晋级且已独立核对一致。客户档案可选字段、订单凭证、团队客户入口、看板文案及 Symfony
安全补丁已纳入本版。用户确认业务 UAT 已验收通过；Agent 未连接服务器复核，生产部署由用户执行。
此前 `v0.6.1` 因正式与 RC 提交不一致而失败，旧标签保留，不应部署该缺失镜像的版本。
镜像 digest、部署前拉取和回退要求见[完整运维手册](docs/operations/operations-manual.md)。
下方日期记录描述对应日期当时状态。

GN-System 是面向医美/医疗代理业务的内部客户管理系统，用于逐步替代分散的
Excel 客户、代理商、订单和结算数据。当前已完成 Phase 1 基础架构、Phase 2
核心数据与导入能力、Phase 3 客户全生命周期及 Phase 4 代理商与推广费核算核心
闭环、Phase 5 月结、结算单与主动提醒中心，以及 Phase 6 多维查询、真实数据看板
和配置中心，并已启用独立订单中心。角色/业务组、权限范围、负责人移交、机构回传订单事实、
BD 季度提成及机构月度销售额总览已进入版本历史。2026-10-07 发布准备时，远程最新正式
标签为 `v0.5.3`（`9001f7b`），对应 RC 为 `v0.5.3-rc.1`；标签不代表服务器已部署或验收。
2026-10-09，直客业务线及管理员渠道维护已通过 PR #41 合入 `develop`，通过 PR #42 合入
`main`；annotated 候选标签 `v0.6.0-rc.1` 指向发布提交 `290a368`。镜像状态和 digest 以
[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/37924051352)及 GHCR 为准。
正式 `v0.6.0` 尚未创建，须等 UAT 验收通过后按同一提交和镜像 digest 晋级。服务器部署
暂缓，UAT/Production 实际版本、迁移及验收状态待核验。真实历史数据迁移仍待正式
源文件、错误处理和抽样核对。

## 技术基线

- 架构：Laravel 模块化单体
- 后端：PHP 8.3、Laravel 13、Laravel Fortify
- 前端：Livewire 4、Flux UI 2（免费版）、Tailwind CSS 4、Alpine.js、ECharts
- 数据：PostgreSQL 16、Redis 7
- 运行：Nginx、PHP-FPM、独立 Queue / Scheduler、Vite
- 质量：PHPUnit、Pint、Larastan / PHPStan level 6
- 可观测性与运维：Sentry（可选）、Spatie Backup、存活及就绪检查

PHP、Composer、Node.js、PostgreSQL 和 Redis 全部由 Docker 提供，Windows
主机不需要单独安装这些运行时。

## 首次启动

前置条件是 Git、Docker Desktop，以及已启用的 WSL2 / Linux 容器后端。

```powershell
git clone https://github.com/Moh114514/GN-System.git
Set-Location GN-System
Copy-Item .env.example .env
docker compose build app
docker compose up --no-build -d
```

app、queue 和 scheduler 共用同一开发镜像，因此只构建 app，再启动全部服务；
避免新版本 Docker/BuildKit 并行导出同名镜像时发生冲突。此步骤仅适用于本地开发，
UAT/Production 继续使用标签工作流构建的 app/web 镜像和标准发布脚本。

首次启动会安装 PHP 依赖、生成本地 `APP_KEY` 并执行数据库迁移。服务就绪后：

- 应用入口：<http://localhost:8080>
- Vite 开发服务：<http://localhost:5173>
- 存活检查：<http://localhost:8080/up>
- 就绪检查：<http://localhost:8080/health>
- 运维心跳检查：<http://localhost:8080/health/operations>

PostgreSQL 和 Redis 不暴露主机端口，仅在 Compose 内部网络中通信。若 8080
或 5173 已占用，可在 `.env` 中修改 `APP_PORT` 或 `VITE_PORT`。需要从其他设备
访问开发服务时，将 `VITE_PUBLIC_HOST` 设置为浏览器实际访问的主机名或 IP。

## 创建首个超级管理员

项目不会生成默认账号或默认密码。容器启动后运行交互式命令：

```powershell
docker compose exec app php artisan app:create-admin
```

密码通过隐藏输入读取，不会出现在 shell 历史中。超级管理员首次登录后必须在
“账户安全”中确认 TOTP 双因素认证，之后才能进入仪表盘。公开注册已关闭，
`/register` 返回 404。

## 日常开发

首次运行测试前，创建本地测试环境文件：

```powershell
Copy-Item .env.testing.example .env.testing
```

根据本机环境在被 Git 忽略的 `.env.testing` 中补充测试数据库密码。PostgreSQL 首次创建全新数据卷时，
`docker/postgres/init/01-create-test-database.sql` 会创建 `gn_system_test`；已有旧数据卷但缺少测试库时，
请按[测试与数据库隔离指南](docs/development/testing.md)中的非破坏性步骤创建。

```powershell
# 启动或重建
docker compose build app
docker compose up --no-build -d

# 查看服务状态和日志
docker compose ps
docker compose logs -f app nginx queue scheduler

# 数据库迁移
docker compose exec app php artisan migrate

# 生成完整、可重复执行的本地开发场景数据
docker compose exec app php artisan db:seed

# 也可以显式执行开发场景 Seeder
docker compose exec app php artisan db:seed --class=DevelopmentScenarioSeeder

# 运行完整质量门禁
docker compose exec app composer ci:check
docker compose exec vite npm run build

# 运维心跳（用于确认独立队列和调度容器）
docker compose exec app php artisan app:queue-heartbeat
docker compose exec app php artisan schedule:run

# 停止服务（保留数据库、Redis 和备份卷）
docker compose down
```

本地热更新由 `vite` 服务提供。亮色、暗色和跟随系统三种主题可在“外观设置”
中切换。邮件默认写入应用日志；`SENTRY_LARAVEL_DSN` 为空时 Sentry 不发送事件。
站内提醒始终可用；只有设置 `DINGTALK_ENABLED=true` 并提供
`DINGTALK_WEBHOOK_URL`、`DINGTALK_SECRET` 后才会发送钉钉机器人通知。
开发环境用户邀请使用 `MAIL_MAILER=log`，密码设置链接写入应用日志；若需实际收件，
应改用开发专用 SMTP。查询 Excel 和看板 PDF/HTML 导出均写入
`storage/app/private/reports`，必须由 Queue 与 Scheduler 容器共同保障生成和
24 小时过期清理，不能把该目录作为公开 Web 目录。
开发 Compose 将 storage 和 bootstrap/cache 放入 Docker 命名卷，避免 Windows
源码挂载的文件时间和属主语义影响 Blade 缓存、私有导出及队列任务。

权限与业务归属只读核验：`docker compose exec -T app php artisan app:permission-baseline --summary`
查看代码目录和路由；附加 `--stored` 对比数据库预置模板。确认归属撤销迁移已应用后，可运行
`docker compose exec -T app php artisan app:business-group-diagnostics`。范围、退出码与复核步骤见
[权限与业务归属 S0 基线](docs/modules/auth-assignment-baseline.md)。

## 备份

Scheduler 每小时执行 PostgreSQL 备份，每天 02:00 执行 PostgreSQL 和
`storage/app/private` 全量备份，03:00 清理，04:00 检查备份健康；备份保留
7 天全部和 30 天每日最新。开发环境备份写入独立 Docker 命名卷：

```powershell
docker compose exec app php artisan backup:run
docker compose exec app php artisan backup:list
docker compose exec app php artisan backup:clean
```

开发环境本地卷不是异地备份。生产环境采用小时级加密备份和异机同步，暂不使用
WAL/PITR。

## 局域网生产部署

生产部署与开发环境完全分离，使用 `compose.production.yaml`、不可变 app/web
镜像、HTTPS、Redis 鉴权和宿主机持久化；不运行 Vite、不挂载源码，也不会在容器
启动时生成 `APP_KEY` 或自动迁移。

第一次连接服务器或使用 Codex 排障时先读
[小白运维指南](docs/operations/beginner-operations-guide.md)。服务器准备、环境变量、
发布、回退、异机同步和恢复演练见
[完整运维手册](docs/operations/operations-manual.md)；Production 首次部署和恢复
原则见[局域网生产部署与恢复](docs/operations/production-deployment.md)；版本从
开发、UAT 验收到正式镜像晋级的完整步骤见
[UAT 测试版本与正式发布流程](docs/operations/release-management.md)。不要把
`.env.production`、`.env.uat`、TLS 私钥或真实凭据提交到 Git。

## 模块边界

业务代码按以下十个命名空间组织：

```text
app/Modules/
├── Auth
├── Customer
├── Agent
├── Order
├── Settlement
├── Reminder
├── Report
├── Config
├── Audit
└── DataImport
```

共享技术能力放在 `app/Infrastructure`。当前边界测试仅允许 Application 层定向
引用数据所有者模块的 `Application/Contracts` 和 `Application/Data`，继续禁止
跨模块具体实现引用和直接写表。具体规则见
[模块边界文档](docs/architecture/module-boundaries.md)。

## 环境变量与安全

复制 `.env.example` 后只在本地修改 `.env`。不得提交密码、令牌、证书、真实
Sentry DSN、钉钉 Webhook/Secret 或云存储凭据。模板已包含 PostgreSQL、Redis、
日志邮件、备份、Sentry、可选钉钉机器人和可选 S3 配置。
订单生命周期恢复开关 `ORDER_LIFECYCLE_RECOVERY_ENABLED` 与
`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` 在 `.env.example`、`.env.testing.example`、`.env.uat.example`、`.env.production.example` 四套模板中默认 `false`；开启/回退步骤见
[上线手册](docs/operations/order-lifecycle-date-rollout.md)。
月结核对/漏单补结开关 `SETTLEMENT_LATE_WRITE_ENABLED` 在 `.env.example`、`.env.testing.example`、`.env.uat.example`、`.env.production.example` 四套模板中默认 `false`；第二期写入须在业务规则确认后按环境显式开启，关闭只读核查仍可用。预览有效期与超时可选配置为 `SETTLEMENT_PREVIEW_TTL_MINUTES`（默认 30）和 `SETTLEMENT_OPERATION_ITEM_TIMEOUT_MINUTES`（默认 15）。
本地和 UAT 模板默认开启 `APP_IMPERSONATION_ENABLED`，允许超级管理员在网页中以启用且已接受邀请的 BD/客服用户身份测试权限；Production 模板明确关闭，代码还会按 `APP_DEPLOYMENT_ENV=production` 硬关闭。该功能只保存会话中的真实账号和目标账号 ID，不修改任何用户角色或权限数据。

## 分支规范

- `main`：稳定基线
- `develop`：日常集成
- `feature/<topic>`：从 `develop` 创建，验收后合并回 `develop`

CI 在 Pull Request 及推送到 `develop` / `main` 时执行 Composer 校验、Pint、
PHPStan、PHPUnit、前端构建和 Composer / npm 安全审计。

## 项目文档

- [文档导航与权威性说明](docs/README.md)
- [前端页面风格与格式](docs/development/frontend-style-guide.md)
- [当前项目状态](docs/project-status.md)
- [当前架构概览](docs/architecture/overview.md)
- [小白运维指南](docs/operations/beginner-operations-guide.md)
- [完整运维手册](docs/operations/operations-manual.md)
- [CRM 需求文档 v1.9](docs/source/CRM-需求文档-v1.9.md)
- [架构决策记录](docs/adr/README.md)
- [PR7 UAT 迁移与发布收尾手册](docs/operations/pr7-uat-migration-runbook.md)

当前实现状态和后续范围以[项目状态](docs/project-status.md)为准。
