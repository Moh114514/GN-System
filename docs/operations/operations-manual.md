# GN-System 完整运维手册

## 2026-12-29 服务器版本与 PR #90 草稿状态同步

- **服务器版本（用户 2026-12-29 确认）**：服务器当前运行 `v0.10.0`；本轮未连接服务器，未单独核验 UAT/Production 的镜像 digest、发布台账、备份与健康接口。2026-12-16 的只读核验（UAT `v0.9.1-rc.1`、Production `v0.9.1`）仅保留为历史记录，§2.1、§2.3、§2.4 的当前状态已按本次确认同步。
- **最新分支与 PR**：`feature/settlement-reconciliation-late-settlement` 已推送 `becad9d` 并更新草稿 PR #90（base `develop`，未合并、未创建 RC）；GitHub Actions [run 52521919539](https://github.com/Moh114514/GN-System/actions/runs/52521919539) 的 `ci`/`production-images` 成功。分支包含 2026-12-28 两份迁移与 2026-12-29 一份迁移；按当前发布记录，**UAT/Production 未执行这些迁移、未部署或验收该分支**（本轮未连接服务器核验），服务器运行的 `v0.10.0` 不包含该分支改动，`SETTLEMENT_LATE_WRITE_ENABLED=false` 保持默认关闭。

## 2026-12-29 月结修复方案 R01–R16 实施与发布说明（已推送 PR #90 草稿，未发布）

- 状态：本机分支 `feature/settlement-reconciliation-late-settlement` 基于 `0a5fbab` 完成第一阶段（A/B/C）与
  第二阶段（D/E/F）修复及 R01–R16 回归；本机实现与自动化验收已完成，最新提交 `becad9d` 已推送并更新草稿 PR #90，CI `ci`/`production-images` 通过；**尚未合并、未创建 RC、未部署；UAT 与 Production 未执行本轮迁移或验收**，本机结果不代表
  目标环境已验证。完整验证与剩余风险见[项目状态](../project-status.md)顶部；业务规则见
  [Phase 5 月结模块](../modules/phase-five-settlement-reminder.md)与 [ADR-0018](../adr/0018-settlement-reconciliation-batch-updates-and-late-settlement.md) 2026-12-29 补充。
- **新增迁移**：`2026_12_29_000100_create_settlement_late_requests_table.php`（补差修订/冲正请求幂等表，
  `(actor_id, request_id)` 唯一，保存载荷摘要、期望/结果版本、结果事件/调整与原始结果快照）。
  该迁移 `down()` 在存在请求记录时抛异常拒绝回滚；不修改 2026-12-28 两份迁移，不自动修复历史数据或历史差额。
  升级顺序：三套环境备份 PostgreSQL 与私有文件目录 → 只读盘点/演练 → 停止旧队列 worker 接收新任务并排空在途项
  （或隔离旧版本）→ 部署同版本 app/queue/scheduler 并执行 `php artisan migrate --force` → 核对 `migrate:status`。
  不得在服务器修改业务表或源码临时构建；已有请求/补结记录时禁止盲目 `migrate:rollback`。
- **默认开关与版本兼容**：`SETTLEMENT_LATE_WRITE_ENABLED=false` 保持默认；第一阶段常规月结修复（批量指纹、
  审核/结算阻断、权限与重试）不依赖该开关，第二阶段补差修订/冲正仍仅在开关开启时允许写入，关闭时只读核对、
  只读导出与已有补结/进度查看可用。指纹版本升级为 2：旧版未提交的批量预览、旧 `late_post`/`late_revise`/
  `late_reverse` 预览在提交/执行时被拒绝并要求重新预览；升级前应让旧预览过期或通知重新核对；队列中旧版本
  任务必须在切换前完成或隔离，不得新旧 worker 混跑同一批操作。
- **第一阶段上线验收**：在 UAT 核对 R01–R06、R11–R12 及真实并发场景：同预览批量补生成/补关联（换序/通知状态
  变化不改结果）、仅改动项过期并重试、仅主表/表头异常在 KRW/CNY 审核与结算、纠正结算均阻断且无单据/成功审计、
  上游待审核/退回/未验证阻断下游前向操作而合法退回仍可用、调岗撤权后查询/轮询/重放/重试不泄露并按当前范围
  重新核对、批量重试逐项关联且拒绝伪造/跨任务/成功项。
- **第二阶段上线验收**：仅在隔离测试环境显式开启开关，核验 R07–R10、R13–R16：新增订单/其他调整/等额换单
  不被修订或冲正吸收、同版本并发仅一次成功、同请求并发/超时重发返回同一原始回执且同键异参拒绝、修订
  100000→80000→全额冲正增量分别为 −20000/−80000、失败注入整事务回滚可重试一次、关闭开关/旧预览/历史
  冲正可读、已审核/已结清/预览后状态变更禁止偷偷切换处理模式且锁定账单金额明细不变；列表、详情、订单提示
  与 `/settlements/late/export` 导出使用同一进度口径与范围权限。
- **只读盘点与回退**：迁移前执行 `php artisan app:business-anomalies`、核对历史主表与明细/调整不一致、旧目标
  仅填 `target_settlement_id` 的调整、异常上游依赖与未入账冲正个案并列出月份/代理商交授权人员处理；禁止在迁移
  中自动修账。异常时先关闭 `SETTLEMENT_LATE_WRITE_ENABLED` 并停止相关队列任务，保留已入账调整、版本与请求回执；
  常规月结异常应暂停受影响写入口、保存对账结果后再按[发布流程](release-management.md)回退兼容镜像，不得清库、
  执行破坏性 `down()` 或删除历史调整；已发生金额变更须走授权更正/冲正流程。

## 2026-12-28 月结核对批量更新与已结清漏单核查/受控补结（本机分支，未发布）

- 状态：本机分支 `feature/settlement-reconciliation-late-settlement` 实现完成并通过本机自动化与本地浏览器验收；
  决策见 [ADR-0018](../adr/0018-settlement-reconciliation-batch-updates-and-late-settlement.md)，详细验证见
  [项目状态](../project-status.md)顶部。**UAT 与 Production 未操作、未部署、未迁移、未验收**；本机结果不代表目标环境已验证。
- **数据库**：新增 `2026_12_28_000100_create_settlement_update_operation_tables.php`（`settlement_update_operations/items/previews`）与
  `2026_12_28_000200_extend_settlement_adjustments_and_create_late_case_tables.php`（`settlement_late_cases/events`、调整 `kind`/个案/修订/预留列、
  仅按稳定键和快照分类可证明旧调整）。两份迁移在存在更新操作、个案、事件或已分类差额时 `down()` 抛出异常拒绝回滚；
  升级前必须按本手册备份 PostgreSQL 与私有文件目录，只读盘点后再迁移。禁止直接执行破坏性回滚；恢复须使用受控备份或向前修复。
- **环境变量与三套环境**：`.env.example`（本机开发）、`.env.testing.example`、`.env.uat.example`、`.env.production.example`
  均新增 `SETTLEMENT_LATE_WRITE_ENABLED=false`；可选 `SETTLEMENT_PREVIEW_TTL_MINUTES`（默认 30）与
  `SETTLEMENT_OPERATION_ITEM_TIMEOUT_MINUTES`（默认 15）。三套环境语义一致：开关关闭时只读核对、只读漏单清单、已有记录查看与
  导出仍可用，第二期提交/复核/补结/冲正写入返回明确禁用错误；开启只应在目标环境经备份、只读比对和业务确认后显式配置，
  不得假设各环境数据规模、凭据、域名或外部服务相同。第一期批量更新不依赖第二期开关，但要求 Queue 与 Scheduler 运行
  （`app:reconcile-settlement-updates` 每分钟恢复超时项）。
- **权限**：新增 `settlements.refresh.batch`、`settlements.runs.supplement`、`settlements.reconciliation.export`、
  `settlements.late.submit/review/post/reverse`；不自动授予旧普通角色。上线后须由超管在角色权限页按最小范围分配，
  并配置业务组归属；队列执行时重新解析账号、权限与代理商范围。禁止以页面隐藏替代权限核验。
- **发布与只读盘点**：按[发布流程](release-management.md)创建 RC、部署 UAT 前，先在目标环境执行备份与只读命令：
  `php artisan app:business-anomalies`（新增周期重叠、成员错链、跨账单重复订单、待处理个案、未分配补结调整等只读项）及
  `php artisan app:permission-baseline --summary`；核对无异常或记录人工裁定。UAT 先只读比对月结核对与已结清清单、导出；
  再小批量验证刷新/补生成/补关联；第二期写入默认保持关闭，待业务确认线下付款证据、目标选择、撤销/冲正与禁止自审规则后
  再单独开启并小批量验收。不得由定时任务自行确认应付，不得在服务器手工改业务表或从源码临时构建生产版本。
- **回退**：关闭 `SETTLEMENT_LATE_WRITE_ENABLED=false` 只是停止第二期新写入，不删除或忽略已入账补结记录，读取逻辑仍识别
  `late_order`/`late_reversal` 防重占用；已有补结记录时禁止破坏性数据库降级，错误款项通过受控撤销/冲正或后续差额处理。
  应用回退按[发布流程](release-management.md)回退到上一已验收镜像；若回退版本不识别补结调整，须先停写/停队列并在新版本
  保留识别逻辑或等待修复，不得删除 `settlement_late_cases` 或改回 `unknown` 掩盖记录。
- **已知限制与未验证项**：UAT/Production 的迁移、开关、异步队列、真实历史数据、并发、权限模板与中韩界面尚未验证；
  本机浏览器验收使用隔离本地数据与临时同步队列配置（验收后已恢复）不代表目标环境；已审核更正不支持批量回退；
  已锁定下游负余额结转会阻止源账单操作；历史 `unknown` 调整/疑似重复导入只转人工核实。


## 2026-12-26 第七轮：旧页面重试、目标状态重放与编辑预览一致性修复（本机分支，未发布）

- 状态：第七轮在 `feature/order-lifecycle-date-consistency` 分支完成实现；完整门禁、前端构建、浏览器/视觉验收、提交/CI 与未验证环境项见[项目状态](../project-status.md)顶部第七轮小节；补充说明见 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md) 第七轮补充。**UAT 与 Production 未操作、未部署、未迁移、未验收**；本机结果不代表目标环境已验证。
- **无新增 ADR、migration、环境变量、权限键或依赖，默认开关值不变**；三套环境沿用现有发布与阶段 0→1→2 流程，无新增升级/迁移步骤；上线验收与回退见[上线手册](order-lifecycle-date-rollout.md)第 15 节与第 6 节 35–38 项。
- 旧页面重试：旧 Livewire 页面使用原 `requestId`/`expectedVersion`/载荷重试删除、状态变更、恢复订单/恢复原完成状态时，先识别已记录操作并直达网关幂等重放，不再因重新查询已删除订单出现 404；同请求改载荷/目标/动作/操作人返回幂等冲突；订单已被其他页面/用户删除或状态变化、删除后恢复再收到旧删除请求、新请求号重复删除时清理弹窗与临时输入，刷新或跳转订单中心并提示“订单已被删除或状态已变化，请刷新后查看最新订单信息。”；旧页面渲染显示 `data-test="state-changed-notice"` 并隐藏过期操作入口；无回收站查看权限删除后跳转订单中心；失去删除权限后重放被拒绝。
- 状态重放：`REPLAY_ACTION_MAP` 同时约束动作与目标状态；`changeStatus()` 在正常状态规划前识别历史请求，目标不一致或跨动作复用返回 `idempotency_conflict`，后续流转后重放原始请求不重复产生业务副作用；首次完成无原因历史请求在回退留有快照后仍可重放；合法重放不再触发额外报表缓存版本失效。
- 编辑页预览：`OrderEdit` 删除收费明细后立即刷新代理商预计提成/差额与直客提成风险提示；直客金额改回原订单总金额且消费日期未变时提示消失；仅修改备注等非财务字段不刷新；仍至少保留一条明细、不改变金额计算与保存后正式校验；删除后不保存不改数据库。
- 已知限制（R7-06）：`OrderReasonPolicy::hashText()` 将手动填写的标准原因标签与空说明摘要归一相同，影响低，本轮不修改历史快照/摘要格式或新增字段。第五轮及更早记录保留在下文，不删除。

## 2026-12-25 第六轮：订单生命周期兼容性、删除一致性与直客提示修复（本机分支，未发布）

- 状态：第六轮在 `feature/order-lifecycle-date-consistency` 分支完成实现；完整门禁、前端构建、提交/CI 与未验证环境项见[项目状态](../project-status.md)顶部第六轮小节；决策见 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md)。**UAT 与 Production 未操作、未部署、未迁移、未验收**；本机结果不代表目标环境已验证。
- **无新增 migration、环境变量、权限键或依赖，默认开关值不变**；三套环境（本机开发、服务器验收 UAT、正式 Production）沿用 `ORDER_LIFECYCLE_RECOVERY_ENABLED`/`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` 与阶段 0→1→2，无需新增升级步骤；上线/验收/回退步骤见[上线手册](order-lifecycle-date-rollout.md)第 14 节与第 6 节 31–34 项。
- 删除兼容：统一删除确认弹窗按开关解析动作——阶段 0/1 已取消订单走旧 `soft_delete`（原因类型 5 码非必选、说明选填，不写完成快照、不改提成/提醒）；阶段 2 走 `delete_with_effects`（已完成需恢复开关；非标准 `false/true` 不放行已完成删除）；待完成/已完成在阶段 0/1 无删除入口。
- 财务保护：旧 `soft_delete` 与组合删除共用已取消/待完成提成异常与金额明细一致性阻断（空明细/零金额/仅 `voided` 提成允许）；预览与写入共用评估器，失败回滚；`orders.errors.order_items_amount_mismatch` 已补齐中韩双语。
- 幂等与语言：跨动作复用同一 `requestId` 返回 `idempotency_conflict`；同动作同载荷同操作人重放保持原结果；空说明的标准原因标签在 `zh_CN`/`ko_KR` 归一化后参与摘要，切换语言重试不再冲突并兼容历史标准标签摘要；用户显式说明仍参与摘要，审计/快照展示文本不变。
- 直客付款提示：服务端 `direct_commission_affected` 仅在直客且实际作废/创建/恢复提成时标记；提示覆盖状态弹窗、删除已完成弹窗、删除后恢复原完成弹窗（`orders.detail.direct_payment_gap_restore_title/hint`）与 `OrderEdit` 财务字段变更（`orders.edit.direct_commission_gap_title/hint`，服务端 `previewOrderUpdate()` 判定）；取消/重开、非完成删除、普通非财务编辑及代理商订单不显示；完整直客付款状态机/对账仍未实现（另立 ADR）。
- 测试环境：`.env.testing.example` 与本地 `.env.testing` 显式设置两开关为 `false`；测试显式 `config(['order_lifecycle.*' => ...])`，不依赖开发机 `.env`。第五轮及更早记录保留在下文，不删除。

## 2026-12-24 第五轮：订单详情弹窗化、原因策略与无到院历史单撤销（本机分支，未发布）

- 状态：第五轮在 `feature/order-lifecycle-date-consistency` 分支工作区完成实现。**本机实现、完整自动化门禁与浏览器验收均已完成并通过**：`docker compose exec -T app composer ci:check` 全部子步骤 PASS
  （日志 `.codex-temp-php/round5-ci2.log`：docs **61 Markdown/16 ADRs**、Pint **751 files**、PHPStan **606/606 0 errors**、ModuleBoundary **1 passed (1 assertion)**、PHPUnit **960 passed / 17,877 assertions** 565.53s、无失败/跳过）；
  `docker compose exec -T vite sh -lc 'npm run build …; echo BUILD_EXIT=$?'` → **BUILD_EXIT=0**（`✓ built in 52.82s`；第二次运行同样成功；**597 modules transformed**；CSS 307.83 kB/gzip 43.54 kB、JS 1,118.59 kB/gzip 370.71 kB，产物为 22:05 版本；日志 `.codex-temp-php/round5-build.log`）。
  PowerShell 直接包装因 docker stderr 的 git dubious ownership/PHPUnit result cache 权限警告显示 exit 1，composer 链无 `Script ... returned with error code`，各子步骤均 PASS（result cache 权限警告不影响测试通过）；**push 时 pre-push hook 已运行并通过**（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions，562.08s；npm build 597 modules，55.60s）；直接 PowerShell 包装 `npm run build` 的 exit 1 亦属 docker stderr 提示，`BUILD_EXIT=0` 已复跑确认。
  **本机开发库 `gn_system` 已执行 `php artisan migrate`，`2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes` 状态为 `Ran`（batch 38）；UAT 与 Production 未执行、未操作、未部署、未验收。**
  **本轮已推送并更新既有 PR #88（不新建 PR）：PR #88 open、未合并、mergeable=true（base `develop`；首次推送时 updated 2026-12-25T02:22:31Z，此后 head 随修复提交前移）；首次推送 head 为 `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`（`d27ef02` + `8e18b38` + `f6ab0cf`）；push 时 pre-push hook 已运行并通过（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions，562.08s；npm build 597 modules，55.60s）。**CI 两轮失败均已定位并修复**：**run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）结论 failure**：production-images success；ci job 在 step 13 Audit PHP dependencies 失败、step 15 Run CI Checks skipped；原因非代码/测试失败，而是新披露安全公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，affected `>=1.6.2,<1.6.5`；经 laravel/passkeys→web-auth/webauthn-lib→web-auth/cose-lib 传递，为上次成功 run 51331755489 后新发）；**修复 1（依赖，已生效）**：锁文件定向更新 `spomky-labs/pki-framework` 1.6.4 → 1.7.0（仅 composer.lock 1 个包；无 composer.json 变更；0 installs/1 update，无新增包；composer audit → No security vulnerability advisories found.；SecurityTest/AuthenticationTest/TwoFactorChallengeTest 13 passed/40 assertions），随提交 `b8d5020` 推送，并在 run 2 的 Audit PHP dependencies step 验证通过。**run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）结论 failure**：production-images success；ci step 13 Audit PHP dependencies success；但 step 15 Run CI Checks failure：**958 passed / 17,860 assertions，2 failed 均在 `OrderManagementTest`**（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）；根因：这两个重写的旧 UI 用例依赖 `deleteOrder` 新入口但未显式设置生命周期开关，本机 `.env` 为 true 而 CI 隔离 `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除；属测试环境假设问题，不是产品回归；**修复 2（测试）**：在 `tests/Feature/OrderManagementTest.php` 这两个方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`，已用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 复现 CI 环境定向跑两用例 → **2 passed / 27 assertions**；测试修复（`tests/Feature/OrderManagementTest.php` + 本轮文档更新）已随本次提交推送（提交 hash 以 git log 为准），pre-push hook 会再次运行全量门禁与构建；**最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准，不预写新 run 已通过**。尚未合入 `develop`/`main`、未创建 RC**；
  第四轮及更早记录保留在下文，不得因本轮删除。目标环境操作必须由管理员按[上线手册](order-lifecycle-date-rollout.md)第 12–13 节执行，不能把本机结果表述为目标环境已验证。
- 变更范围：**新增 migration `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`**（仅扩展 `order_lifecycle_snapshots_reason_code_check` 为 8 码；
  `down()` 在存在 `no_arrival`/`customer_cancel`/`customer_request` 记录时抛 `RuntimeException` 拒绝自动回滚；无新码时恢复旧五码 CHECK；`up()` 可重复执行）。
  **无新增环境变量、权限键、Composer/npm 依赖或缓存键**；沿用两个生命周期开关（默认 `false`）与阶段 0→1→2。
  新增 `OrderReasonPolicy`：首次完成无需原因；普通动作（取消/重新打开/回退/作废/删除/重新确认/恢复原完成状态）必选原因类型、说明选填；
  选 `other`、补录真实到院、重新确认财务字段更正（含重新确认时显式更换消费日期，按财务更正处理，需 `orders.correct`）必须填写说明；说明为空时用当前 Locale 标准原因标签写审计/操作行/快照并保留 `reason_code`；
  新增原因码 `no_arrival`/`customer_cancel`/`customer_request`（中韩文案成对新增）。
- 页面与行为：订单详情标题右侧仅保留「更正订单/更改状态/更多操作」，标题附近展示订单/结算/财务锁定徽标（已删除订单显示“已删除”与原状态）；移除首屏操作卡片、旧常驻按钮、旧原因区、旧完成面板、旧预览、重复说明和全局阻断聚合；
  「更改状态」为统一弹窗，未选目标不加载原因选项/到院候选/当前预约/凭证列表/影响预览，选目标后按服务端 `panel()`/`deletePanel()`/`restorePanel()` 动态展示硬阻断与可补充输入；
  删除只在「更多操作」并使用独立确认弹窗（取消/关闭无写入）；已删除订单从「更多操作」恢复订单（直接执行、无独立弹窗，服务端校验权限/未结算锁/版本/幂等）或恢复原完成状态（独立弹窗）；已有有效预约/日期/凭证复用，已有凭证默认折叠，无上传权限隐藏上传；
  直客付款锁定提示显示在「更改状态」与删除确认弹窗内（`data-test="direct-payment-gap-hint"`，文案键 `orders.detail.direct_payment_gap_title/hint`；第四轮 `status-direct-warning` 钩子随旧面板移除；旧 `action-preview`/`OrderEdit` 仍未显示同一提示）；
  `rollback_completed`/`void_completed`/`delete_with_effects` 不再要求有效到院（不自动关联/新建预约、不用客户档案最近到院或当前时间），恢复/重新确认仍要求真实到院与凭证；
  `delete_with_effects` 完成态纳入与回退/作废相同的回退前校验（首次登记时间/提成快照/金额明细/重复 active），待完成/已取消删除补齐金额明细与提成异常检查；
  **「恢复原完成状态」弹窗不提供到院/凭证补录**：缺真实到院或凭证时显示硬阻断并禁用提交，推荐操作路径为先恢复订单→重新打开→在「更改状态」弹窗重新确认完成（恢复为已取消后直接选「已完成」也走同一重新确认/补录校验）；锁定订单只显示具体锁定原因且任意入口拒绝（已删除锁定单的“恢复订单”也由服务端未结算守卫拒绝）。
- 三环境与迁移：本机开发库 `gn_system` 已执行并 `Ran`；**UAT 与 Production 未执行、未操作、未部署**，需分别在备份与只读盘点（上线手册第 12 节）后，由标准 RC/离线发布流程执行 `php artisan migrate`，
  并核对 `migrate:status` 与 `pg_get_constraintdef`（8 码且保留 `NULL`）。先迁移后使用新原因码；旧代码与新 CHECK 兼容；存在新码快照后禁止自动 `migrate:rollback`，
  不得为回滚删除快照/审计/提成/结算/BD 历史或改表；恢复旧版本需已验证备份或向前修复。三套环境独立执行、独立验收。
- 只读盘点与验收：按[上线手册](order-lifecycle-date-rollout.md)第 12 节盘点受新校验影响的完成单与待完成/已取消单、无到院历史单、直客提成发放台账、结算/BD 占用；
  按第 6 节 **21–30（第五轮 1–10）** 逐项验收并记录操作人/时间/订单号/原因码/审计与快照/截图；本机开发库演练截图保存在未跟踪 `docs/manuals/round5-screenshots/`（不提交、不代表目标环境验收），
  UAT/Production 证据由管理员保存在该环境受控验收记录中。
- 回退/止损：优先关闭两个开关并重建 app/queue/scheduler；代码/镜像回退前确认无依赖新原因码/无到院撤销/新入口的在途业务；保留新码快照/审计/提成数据；禁止删数据、改表或用 SQL 代替正常入口；
  详见[上线手册](order-lifecycle-date-rollout.md)第 7 节“第五轮回退/止损补充”与第 13 节。
- 本机验证与验收（2026-12-24）：完整门禁与前端构建结果见上；本机浏览器验收（仅本机 dev 临时账号/订单）：12 张截图在未跟踪 `docs/manuals/round5-screenshots/`
  （`01-order-detail-initial.png`、`02-status-modal-empty.png`、`03-status-modal-rollback.png`、`03b-status-modal-pending-rollback.png`、`04-status-modal-other-required.png`、`05-more-actions-menu.png`、`06-delete-modal.png`、`07-locked-order.png`、`07b-locked-bd-order.png`、`08-void-success.png`、`09-deleted-restore.png`、`09b-deleted-restore-modal.png`）；
  只读检查 45/45、写流程 38 项 37 通过（1 项为验收脚本误断言：代理单首次完成不生成术后提醒，属既有设计）、服务层 16/16、最终探针 5/5；0 console error/0 失败请求/0 HTTP>=400；`#340`/`#343` 只读未动；无到院 `#350`/`#361` 类可作废/删除，恢复/重新确认仍要求真实到院+凭证；已删除恢复走官方路径；截图不提交、不代表 UAT/Production 已验收。
  完整测试清单与失败/差异记录见[项目状态](../project-status.md)顶部与 [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md) 验证节。
  已知限制：直客付款状态机/对账未实现；`action-preview`/`OrderEdit` 未显示统一面板的直客付款提示；无到院历史单撤销后无真实到院/凭证无法恢复；`delete_with_effects` 更严格
  （缺首次登记时间、提成/金额明细不自洽的完成单及金额明细不一致/提成异常的待完成/已取消单需先更正或人工核查）；旧审计无快照回退不自动恢复；旧详情页 Livewire 动作（旧 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等）已移除，旧后端与 workspace 兼容调用保留；
  BD 跨季度更正、advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在。**UAT/Production 未验证；本机结果不代表目标环境已验证。**

## 2026-12-23 第四轮：未结算订单状态自由更正（本机分支，未发布）

- 状态：第四轮在 `feature/order-lifecycle-date-consistency` 分支基于第三轮继续实现，**本机实现与完整本地门禁已通过**（`ci:check` exit 0：916 passed/10,702 assertions；
  `npm run build` exit 0：597 modules；详见[项目状态](../project-status.md)顶部）；尚未合入、未打 RC、未部署 UAT/Production，未完成目标环境验收。
  第三轮记录保留在下节，不得因本轮删除。
- 变更范围：**无新增 migration、环境变量、依赖或权限键**。新增/调整六方向“更改订单状态”统一面板（`OrderStatusTransitionService`/`OrderStatusChangeData`，
  未选目标时旧动作按钮保留兼容；复用 `complete_existing`/`cancel`/
  `rollback_completed`/`void_completed`/`reopen`/`restore_completion`）、严格未结算守卫覆盖全部方向（任意 `settlement_items` 含草稿月结明细、
  `settlement_adjustments`、BD `reviewed/confirmed` 明细或 BD 调整均阻断，返回 `order_in_settlement`/`bd_locked`，超管不能绕过）、回退/作废前可恢复性校验
  （`appointment_missing`/`first_registration_time_missing`/`commission_snapshot_invalid`/`order_items_amount_mismatch`）、历史完成三类分类
  （`never_completed`/`snapshot`/`legacy_audit_no_snapshot`，旧审计无快照阻断为 `legacy_completion_manual_review` 并走只读核查）、无预约历史订单到院候选/
  唯一候选自动带入并确认、多候选显式选择、无候选有权限提交真实到院时间补录并关联（优先当前/唯一缺时间既有到院预约；无可用既有记录则新建 `status=arrived` 预约，
  审计为 `appointment_backfilled`；既有预约补录/关联为 `appointment_associated`；不覆盖已有到院时间；禁止用客户档案最新 `arrived_at`）、直客付款缺口最小保护
  （统一面板顶部对直客订单显示 `data-test="status-direct-warning"` + `orders.detail.direct_payment_gap_title/hint`；旧 `action-preview`/`OrderEdit` 未显示同一提示，列为残余）、
  角色权限页“未结算订单状态管理”下“线下订单（offline）/直客订单（direct）”快捷组合、
  订单详情统一“更改订单状态”面板与 zh_CN/ko_KR 文案。决策见 [ADR-0015](../adr/0015-unsettled-order-status-transition.md)。
- 开关与权限：沿用 `ORDER_LIFECYCLE_RECOVERY_ENABLED`（待完成→已完成、已完成→待完成、已取消→已完成、原单恢复）与
  `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（已完成→已取消/作废、组合删除），默认均 `false`；`cancel`/`reopen` 仍不需要开关但受严格未结算守卫约束。
  修改开关后必须重建 app/queue/scheduler 容器并 `optimize:clear`、`queue:restart`；分阶段仍按[上线手册](order-lifecycle-date-rollout.md)第 5 节。
  角色权限页快捷组合不是新权限键：勾选批量授予对应 prefix 的 `orders.complete`/`rollback_completed`/`cancel`/`reopen`/`restore_completion`，
  取消仅移除五项及其待保存 scope 草稿，不改变其它权限；已选键在允许内保留原 scope，否则复用同 prefix 订单 scope，无可复用取最低允许范围（优先 `own`），
  **不得扩大数据范围**；仅当前账号可编辑范围覆盖全部五键时启用（高风险键通常仅超级管理员可批量选择），不可用/只读时禁用并提示；
  必须通过既有权限预览/保存/高风险校验与审计，不直接改权限表；授权不等于开启开关。
  动作权限按路径：首次确认（无快照）需 `orders.complete`；有快照重新确认或快照恢复需 `orders.restore_completion`（重新确认不要求 `orders.complete`）；
  来自 `cancelled` 的完成路径均需 `orders.reopen`；重新确认财务字段变化加 `orders.correct`，缺/补凭证加 `order_evidence.upload`。
- 直客付款锁定缺口（必须向业务/财务说明）：直客没有付款/退款/对账/结算锁定模型，`direct_order_commissions` 的 `active`/`voided` 不代表已付款/已追回；
  系统无法判断提成是否已线下发放。本轮仅提供快照保留原费率/负责人/首次登记时间、旧 `voided` 留存、恢复新增 `active`、回退前 `commission_snapshot_invalid`
  校验、高风险权限+原因+审计、统一“更改订单状态”面板顶部对直客订单显示 `data-test="status-direct-warning"` 与 `orders.detail.direct_payment_gap_title/hint`
  （zh/ko：无法判断是否已线下发放、先与财务确认、旧记录置 `voided`/恢复按原快照重建 `active`、已发放需人工追回或核对；UI 测试断言）、只读盘点等最小保护；
  **完整付款状态机与对账不在本轮，须另立 ADR**。**残余**：旧 `action-preview` 与 `OrderEdit` 尚未显示同一提示，后续统一或引导使用统一面板；
  旧预览执行直客操作时须人工提醒财务核对。
  上线前财务必须按上线手册第 10 节 SQL 逐笔核对直客提成发放台账；未核对不得开放相关权限/开关。UAT 验收时需在直客订单的统一面板实际看到上述提示文案。
- 只读核查：`php artisan orders:inspect-recovery --order=<ID> [--json]`（历史候选/缺失字段/阻断原因/既有 A/B/C 分类；不写表/缓存/文件）；
  `php artisan app:business-anomalies`（月结/BD 占用、直客重复 `active`、缺消费日、回退无快照、同到院日期冲突等只读项）。第四轮新增上线前只读 SQL 见
  [上线手册](order-lifecycle-date-rollout.md)第 10 节；存量旧回退不自动恢复，不用当前日期/费率/客户档案到院时间覆盖。
- 部署/回退：按标准不可变 RC 流程部署同一提交 app/web 镜像并重启 queue/scheduler；无第四轮 migration。上线前备份数据库/私有文件并验证可还原，
  完成第四轮只读盘点、财务直客台账确认与业务月结/BD 占用确认。优先通过关闭两个开关止损；权限组合可在角色权限页撤回五项并走保存/审计；
  代码回退前确认无依赖 `cancelled → completed` 一步完成/新分类提示的在途需求，旧镜像不识别新路径/阻断码；禁止删快照/审计/提成历史、改表或用 SQL 代替入口。
  完整验收项（第 6 节 13–20）与回退说明见[上线手册](order-lifecycle-date-rollout.md)与[生命周期文档](../modules/order-lifecycle-recovery.md)。
- 本机验证（2026-12-23）：`docker compose exec -T app composer ci:check` **exit 0**（624.73s）：docs check 59 Markdown/15 ADRs、Pint 745 files PASS、
  PHPStan 604/604 paths 0 errors、PHPUnit **916 passed/10,702 assertions**（基线 875/9,825，新增 41 tests/+877 assertions）、ModuleBoundary 1 passed；
  `docker compose exec -T vite npm run build` **exit 0**（597 modules；JS 1,118.59 kB/gzip 370.71 kB、CSS 304.93 kB/gzip 43.20 kB）。
  新增 `OrderStatusTransitionTest` 23/482、`OrderStatusTransitionUiTest` 7/91、`RolePermissionStatusComboTest` 11/304；3 处旧测试调整与 53 项回归通过；
  失败基线复现记录见[项目状态](../project-status.md)顶部。**目标环境 UAT/Production 未部署、未迁移、未验收；本机结果不代表目标环境已验证。**

## 2026-12-22 订单日期口径与生命周期恢复（本机分支，未发布）

- 状态：分支 `feature/order-lifecycle-date-consistency` 完成本机实现与完整门禁，尚未合入、未打 RC、未部署；
  UAT/Production 均未执行本次 migration、环境变量变更或业务验收。当前目标环境运行状态仍以 2026-12-16 只读核验记录为准。
- 新增 migration：`2026_12_22_000100_add_order_lifecycle_snapshots.php`（生命周期操作账本/快照，有记录时 `down()` 拒绝）、
  `2026_12_22_000200_add_direct_order_commission_active_unique_index.php`（直客 active 部分唯一索引；迁移前检测到重复 active 会中止，不清洗数据）。
- 新环境变量（`.env.example`/`.env.uat.example`/`.env.production.example` 默认 `false`，旧环境文件缺省也按 `false`）：
  `ORDER_LIFECYCLE_RECOVERY_ENABLED`（回退/首次确认/原单恢复）与 `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（作废/任意未删状态一次删除）。
  修改后必须重建 app/queue/scheduler 容器（`env_file` 变化仅 `restart` 不生效），再 `optimize:clear` 与 `queue:restart`；
  分阶段为阶段 0（均 false）→阶段 1（仅 recovery）→阶段 2（均 true），详见
  [上线手册](order-lifecycle-date-rollout.md)。
- 只读预检/核查：`php artisan app:business-anomalies`（新增已完成缺消费日、历史回退无快照、直客多条有效提成、同到院多消费日、
  已完成订单已进入月结、被已审核/确认 BD 季度占用共 6 项只读输出）；`php artisan orders:inspect-recovery --order=<ID> [--json]`
  （只读分类可恢复/需人工核对/阻断，不写表/缓存/文件）。存量恢复写操作不在本次自动执行。
- 报表口径：默认经营归属改为 `occurred_on`；历史 `completed_at` 不改库、不重写，`date` 精度只显示日期，`datetime` 按上海墙钟解释且不二次 `+8`；
  旧保存查询/旧 URL/旧排队导出按登记口径兼容并提示；看板缓存键升级为 `v14` + 共享数据版本 + 权限指纹，缓存值语言无关。
- 第三轮专项修复（同分支后续提交，2026-12-22，无新增 migration/环境变量/依赖）：月结生成/刷新/审批/结清/状态更正/驳回/恢复与订单登记/更正/回退/恢复/作废/删除/导入/回滚按“代理商 + 消费月”获取 PostgreSQL 事务级 advisory lock（跨月/跨期按排序键）；到院回退/恢复/追加/首次完成统一切换到院记录行锁；reviewed/confirmed BD 季度或已有 BD 调整的代理商订单财务更正返回 `bd_locked`，非财务字段仍可改；历史导入回滚在预检和实际删除前都阻断已审核/已结清/已付款/已对账及被月结/明细/差额/BD/快照/提醒/直客提成引用的账单，并发回滚只有一次成功；登记时间查询改为会话时区无关的 UTC 墙钟表达式；报表缓存版本改为最外层事务提交后递增（历史导入/回滚也递增）。详见 [ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md) 与上线手册第 9 节只读盘点。
- 部署/回退：先备份数据库与私有文件并验证可还原；按标准 RC 流程使用 `deploy/deploy.sh` 迁移并保持两个开关 `false`；
  按阶段重建容器启用开关并完成 UAT 验收。优先通过关闭开关止损；代码/镜像回退前确认无依赖新快照的恢复需求。
  `000100` 有记录时拒绝回滚，禁止删除操作/审计/提成数据或手工改表；回退到迁移前状态须使用已验证备份并匹配旧镜像。
  完整命令、验收清单和残余风险见[上线手册](order-lifecycle-date-rollout.md)与
  [生命周期文档](../modules/order-lifecycle-recovery.md)。
- 本机完整门禁：`docker compose exec app composer ci:check`（含文档、Pint、PHPStan、模块边界、完整 PHPUnit）与
  `docker compose exec vite npm run build`；实际测试数量与结果见[项目状态](../project-status.md)顶部。

## 2026-12-16 v0.9.2-rc.1 UAT 候选构建、离线镜像导入与只读核验（UAT 待部署）

- 发布：看板机构销售额区间口径与直客消费日期更正后重排术后提醒（PR #84）在 CI 通过后合入 `develop`
  （`542a914`），经 PR #85 合入 `main`（`8b4b043`）。annotated `v0.9.2-rc.1` 指向 `8b4b043`；
  [RC 工作流 49742557228](https://github.com/Moh114514/GN-System/actions/runs/49742557228) 门禁与
  app/web 镜像构建成功，manifest digest 为 app
  `sha256:0fbf76bc80e574a17c5856afab9c9b13eca215a637976fc5b86a44d06903246e`、web
  `sha256:77ce4d1e1c9636db56dfb8a9771e719e55887f8da46c2dc77e7efc6b286f48a2`。
- 离线包：`D:\GN-System-Deployment\gn-system-v0.9.2-rc.1.tar` 为 369,653,248 bytes，SHA-256
  `a677c93126c7537936613a08514064bfe49ee76c73b720019bf15d6ce615a7d0`；已传至服务器
  `/tmp/gn-system-v0.9.2-rc.1.tar` 并核对一致，`docker load` 导入后 app/web 镜像 ID 与本机一致、
  均为 `linux/amd64`。未修改 UAT/Production 的仓库、环境文件或运行容器。
- 只读核验（2026-12-16）：UAT 六个服务运行 `v0.9.1-rc.1`（仓库、`.env.uat`、`releases/current` 一致）；
  Production 六个服务运行 `v0.9.1`（仓库与 `.env.production` 一致），`/up`、`/health`、
  `/health/operations` 严格 TLS 均为 200；Production `releases` 台账无权限核验。`v0.9.2-rc.1` 待 UAT
  部署与业务验收；部署时按[离线镜像部署](offline-deployment.md)使用 `--pull never`，先备份并完成
  数据/私有文件核对，再切换 `.env.uat` 的 `RELEASE_TAG`、迁移和健康检查。
- 无新 migration、依赖或环境变量；v0.9.2 正式标签须在 UAT 验收通过后按原提交与原 digest 晋级。

## 2026-12-15 看板机构销售额跟随统计区间与消费日期更正重排术后提醒（本机，未发布）

- 本机分支 `feature/dashboard-institution-revenue-followup-date` 完成两项修复，尚未合入 `develop`、未创建 RC、未部署：
  Dashboard「各机构销售额」改用看板所选统计区间并按订单 `occurred_on` 汇总，跨月区间不提供单月下钻；
  直客已完成订单更正消费日期后，术后 7/30 天提醒按新消费日期重排，未来实例记录 `rescheduled`，更正后已过期的实例记录 `cancelled`，不再沿用订单登记时间。
- 无 migration、依赖、环境变量或调度变更。该修复上线后，`app:materialize-reminders`（每分钟）会遍历既有直客完成订单并按当前 `occurred_on` 重算术后提醒，历史上按登记日期生成的错误到期日会在调度运行后自动重排或关闭，无需手工修改提醒数据；执行前仍须按标准发布流程完成备份和 UAT 验收。
- 只读核验（2026-12-15 16:52）：Production 六个容器运行 `v0.9.1` 镜像且启动约 1 小时，UAT 运行 `v0.9.1-rc.1`；本轮未核验发布台账、备份完整性和业务验收，不据此改写既有发布记录。本次修复未部署到任何目标环境。

## 2026-12-15 v0.9.0 被安全公告取代、v0.9.1 正式晋级（Production 待离线部署）

- v0.9.0：UAT 验收 `v0.9.0-rc.2` 后，annotated `v0.9.0` 在 `75304ee` 上创建并晋级成功；随后 PR #81 CI
  发现 Livewire 安全公告 [GHSA-vw9g-2c4c-g767](https://github.com/livewire/livewire/security/advisories/GHSA-vw9g-2c4c-g767)
  （medium，持久中间件 Host 绕过；本应用使用 `Livewire::addPersistentMiddleware`），PR #82 将依赖升级到
  `livewire/livewire v4.4.13` 后 CI 恢复。`v0.9.0` 标签不可删除或移动，但未部署到 Production，由 `v0.9.1` 取代。
- v0.9.1：`v0.9.1-rc.1`（`81854a4`）的
  [RC 工作流 49452126875](https://github.com/Moh114514/GN-System/actions/runs/49452126875) 成功；UAT 离线部署
  `v0.9.1-rc.1` 后通过健康检查与业务验收，台账 `current` 于 2026-12-15 14:47 记录 `v0.9.1-rc.1`。annotated
  `v0.9.1` 指向同一提交，[晋级工作流 49483437483](https://github.com/Moh114514/GN-System/actions/runs/49483437483)
  按原 digest 晋级（与 rc.1 digest 一致，未重新构建）。
- 生产离线包：`gn-system-v0.9.1.tar` 为 369,649,664 bytes，SHA-256
  `af6430b080bd7e917f99909cb6d9a4c2e92e6f55894c8ecfcaba7d74d83c1308`，已传至服务器
  `/tmp/gn-system-v0.9.1.tar` 并核对一致；`docker load` 后 app/web 镜像 ID 为 `sha256:3f8b5e70...`、
  `sha256:7222d21e...`，均为 `linux/amd64`。Production 仍运行 `v0.8.1`（六个服务健康），待维护窗口按
  §9.3 与[离线镜像部署](offline-deployment.md)执行。
- 生产升级注意：`v0.8.1`→`v0.9.1` 包含 5 个 migration（`2026_11_13_000100`、`2026_11_13_000200`、
  `2026_11_14_000300`、`2026_12_10_000100`、`2026_12_13_000100`，涉及权限与业务组）。部署前必须备份
  数据库和私有文件；迁移写入 RBAC 数据后不能回退到旧的单值 `users.role` 模型，异常时按部署前备份恢复，
  不能只切回旧镜像。本条同时更新 §2.1、§2.3、§2.4 的当前状态。

## 2026-12-14 v0.9.0-rc.2 候选构建与离线镜像传输（UAT 待部署）

- 发布准备：数据看板客户口径调整（PR #78）与 rc.1 文档记录经 PR #79 合入 `main`；annotated
  `v0.9.0-rc.2` 于 2026-12-14 推送，指向 `75304ee7a692d9af19b0c7b9b31530508a302eb6`。
  [RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/49247024788) 门禁、依赖审计与
  app/web 镜像构建成功；manifest digest 为 app
  `sha256:c661301d59afb182bde87859258fcc6598e66551e914db6a88927737de100394`、web
  `sha256:d2cf819f10da3fcdaa2499235d44e6c8ffd7f955c21be7fa97110544e62bc5fb`。
- 离线镜像：本机导出 `D:\GN-System-Deployment\gn-system-v0.9.0-rc.2.tar`（369,644,032 bytes，
  SHA-256 `c50905a152438dbb8681cc545c4b2ca50ffec3409836071b854433d877868561`），已传输到 UAT
  `/tmp/gn-system-v0.9.0-rc.2.tar` 并核对一致；`docker load` 后 app/web 镜像 ID 与本机一致
  （app `sha256:c661301d...`、web `sha256:d2cf819f...`），架构均为 `linux/amd64`。传输包保留到
  部署验收完成后再清理。
- 只读核验（2026-12-14）：UAT 六个服务运行 `v0.9.0-rc.1`，仓库 detached 于 `v0.9.0-rc.1`，
  `.env.uat` 的 `RELEASE_TAG=v0.9.0-rc.1`，`releases/current` 仍为 `v0.8.1-rc.1`，三个健康接口
  （自签名证书用 `-k` 诊断）均为 200；`v0.9.0-rc.2` 尚未部署，待管理员执行离线部署命令并完成
  业务验收。Production 运行 `v0.8.1`（镜像、仓库 detached `v0.8.1`、`RELEASE_TAG=v0.8.1` 一致），
  三个健康接口 200；`releases` 台账为 root `750`，本轮未核验；本轮未操作 Production。
- 本条更新 §2.1、§2.3、§2.4 的当前状态；上方 rc.1 记录中的“UAT = `v0.8.1-rc.1`、
  Production = `v0.6.2`”是 2026-12-14 早前状态，已被本节只读核验结果取代。

## 2026-12-14 v0.9.0-rc.1 候选准备、发布事实补记与状态校准（本机，待 CI/UAT）

- 发布事实补记：`v0.8.0` 正式标签（2026-10-31，指向 `ab1cb51` = `v0.8.0-rc.3` 提交）的
  [正式镜像晋级工作流](https://github.com/Moh114514/GN-System/actions/runs/41204128646)成功；
  `v0.8.1` 与 `v0.8.1-rc.1` 同指 `93b394d`，2026-11-03 按原 digest 晋级成功
  （[工作流](https://github.com/Moh114514/GN-System/actions/runs/41550188872)）。README、项目状态与
  本文此前缺少 `v0.8.0` 正式发布记录，本轮补齐。`v0.8.0-rc.4` 与 `v0.8.1-rc.1` 指向同一提交，
  RC4 工作流成功但未对应正式版本；标签不可变，保留待负责人核对历史语义。
- 状态校准：§2.1 环境矩阵、§2.3 UAT 当前状态、§2.4 Production 当前状态按最新事实更新
  （UAT = `v0.8.1-rc.1` 已验收；Production = `v0.6.2`，未升级、台账与备份待核验）；
  `ADR-0012` 更新为 Accepted，架构概览与模块边界文档同步。
- 发布准备：`develop` 的 11 个未发布提交（含文档校准提交）按流程经 PR 合入 `main`，创建 annotated
  `v0.9.0-rc.1`。本机完整门禁：`docker compose exec -T app composer ci:check` 通过
  750 项测试 / 8,061 条断言（文档检查 52 Markdown / 12 ADR、Pint 708 文件、PHPStan 585 路径
  0 errors），`docker compose exec -T vite npm run build` 成功转换 597 个模块。annotated `v0.9.0-rc.1` 于 2026-12-14 推送（指向 `1ee4b50`；
  [RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/49210478855)），门禁、依赖审计与 app/web 镜像构建成功；
  manifest digest 为 app `sha256:82f9449a9cae73658c56c25544cba2ce535d492f43145154457d7028601ebdee`、
  web `sha256:379f0b7e0a5437a90ecd3fed3ab00eb172ffb4e81949e69868cad1ec578e49f8`。UAT 仍运行 `v0.8.1-rc.1`，
  本候选尚未部署，Production 未操作。
- 本机开发库：已应用 `2026_12_13_000100` 迁移并恢复容器；核对发现早期 WIP 迁移遗留的
  schema/预置模板数据漂移（旧 `permission_delegations` 结构、RESTRICT 外键、旧触发器函数、
  预置模板 38/29/35 条且缺 `business_roles_system_key_reserved`）。测试库与目标环境从 migration
  全新建库不受影响；开发库完整对齐或重建需另行确认，本次未清空任何数据。详见
  [项目状态](../project-status.md)顶部记录。

## 2026-12-13 权限配置中心整合与用户确认基线迁移（本机，未发布）

- 新增幂等数据库迁移 `2026_12_13_000100_update_customer_service_group_view_template.php`：将库内 `customer_service` 预置角色的 `offline.customers.view` 从 `["own"]` 升级为 `["group","own"]`，并递增该角色版本及现有持有者的 `permission_version`。迁移尚未应用到本地开发库 `gn_system`；UAT 与 Production 均未执行迁移、部署或验收。
- 固定系统身份（`super_admin`、`operations_director`）的创建、变更和停用收紧为仅 `super_admin` 可执行，UAT/Production 发布前需由超级管理员核对运营总监账号状态；`/_test/impersonation` 路由在 `production` 环境（及未开启模拟开关的非测试环境）下完全不注册，模拟态下禁止调用 `PermissionManagementGateway` 写入口。
- 本机完整门禁通过：`docker-compose exec -T app composer ci:check` 通过 750 项测试 / 8,061 条断言（含文档检查 52 Markdown / 12 ADRs、Pint 708 文件、PHPStan 585 路径 0 errors 及模块边界检查），`docker-compose exec -T vite npm run build` 构建成功（597 个模块）；不得把本机门禁通过当作 UAT 或 Production 已验收。

## 2026-12-12 权限与归属检查、授权编辑保护（本机，未发布）

- 本机开发库查到 2026-11-13 两项和 2026-12-10 软撤销迁移，已无待执行迁移；此前“未应用”是历史状态。本次无新迁移、服务、环境变量或调度。未连接、部署或验收 UAT/Production。
- [授权编辑保护](../modules/auth-permissions.md)依赖现有的 `business_roles.version` 和 `users.permission_version`，应用与页面须同版更新。发布后要求管理员刷新旧页面。UAT 用两个会话编辑同一角色或同一员工覆盖：先保存一份，另一份须提示冲突；确认首份数据、版本和审计未被后一次修改，再重载提交。用仅委托本人范围的管理员尝试解除更大范围的禁止、改为个人允许及恢复受限依赖，均应拒绝；另验合法恢复。增加跨角色和共享模板用例：当第二位持有人会意外获得未委托的编辑能力，或扩大读取会开放未委托的敏感资料时，整笔操作均须拒绝。在 UAT 预览同一共享模板，核对范围增减、个人禁止或多角色重复授权的计数、敏感依赖提示和无员工查看权限时的统计隐藏。另一会话等人数换人或调整个人覆盖后，旧预览提交须被拒绝，重新预览后才能保存。独立预览用只读快照，提交时锁定持有人。须用代表性规模的 UAT 数据观察两次事务耗时和提交时的锁等待。生产只做获批的只读核查，不用真实账号做扩权演练。
- UAT 区分无委托记录（拒绝创建空模板）与明确的空委托（可创建空模板）。搜索或切回角色页后，失效模板须解释只读原因；版本冲突须可重新加载。共用模板含跨组持有人时核对全部有效组和显式目标。
- UAT 另验模块全选和取消：只委托 `group` 时不得默认 `own`；旧模板含超出委托的范围时，全选和取消均须保持原项。撤销委托后重试预览和提交应拒绝越权草稿。超管批量选择也须排除敏感、高风险及系统专属项。
- 回退不会撤销已保存的授权。若有异常，先暂停授权写入，核对权限审计与实际生效范围，优先向前修复；必须回退时按发布手册选择兼容当前结构的已验收镜像，旧版若缺少上述保护，不得在未排除风险前重开授权写入。
- 后续按发布流程核对目标标签、镜像、环境隔离、数据库备份、迁移状态及业务时钟。`php artisan app:permission-baseline --summary` 只盘点代码；确认权限表已就绪后可加 `--stored`。确认撤销字段已就绪后，低峰执行 `php artisan app:business-group-diagnostics`；先在隔离副本评估排序开销。命令仅在包含本次实现的版本可用。
- 对照[核验基线](../modules/auth-assignment-baseline.md)检查退出码和 JSON。未来配置、合法模板差异单独复核，不自动覆盖；非零退出须区分异常和检查失败。按身份与业务对象抽验权限，核对交接边界、撤销、历史快照及金额。诊断本身无数据需回退，停用命令即可；既有不可逆迁移按已验证备份恢复或向前修复，禁止直接降回单角色。

## 2026-12-10 客户管理系统综合优化改造：本机实现与门禁完成，尚未发布

分支 `feature/crm-optimization-plan` 已完成客户管理系统综合优化改造并通过本机完整门禁。以下状态与升级约束优先于历史记录：

- 本机执行 `docker-compose exec -T app composer ci:check` 通过 689 项测试 / 5,923 条断言（含文档检查、Pint 695 文件、PHPStan 0 errors、模块边界检查），`docker-compose exec -T vite npm run build` 构建成功。不得把本机结果当作 UAT 或 Production 已验收。
- 新增 PostgreSQL 迁移 `2026_12_10_000100_add_business_group_assignment_cancellation.php`（软撤销字段、索引、重建 4 条排他约束及触发器），尚未应用到开发库 `gn_system`（仅在独立测试库 `gn_system_test` 验证）；UAT 与 Production 未操作、未迁移、未部署。
- 上线前需先完成数据库和私有文件备份，按标准不可变 RC 流程执行迁移；上线后建议执行只读命令 `php artisan app:business-anomalies` 核查存量缺少推广费快照的已完成代理商订单（命令只读，不自动修复历史数据）。
- 历史数据导入升级口径：客户跟进与月明细模板中生成已完成代理商订单的行必须提供独立「实际消费日期」和原始推广费比例/金额，旧预检结果需重新上传解析；看板缓存键已升至 `v11`，升级后旧 Redis 缓存自然过期无需手工清库。
- 产生已撤销归属记录后，迁移 `2026_12_10_000100_add_business_group_assignment_cancellation.php` 的 `down()` 会明确拒绝回滚；若需恢复，必须使用部署前已验证备份并匹配应用版本，或发布向前修复版本。

## 2026-11-19 按模块权限改造：本机实现完成，尚未发布

当前工作区已实现 scoped RBAC、个人权限覆盖、权限委托和业务组多岗位，并通过本机完整门禁。以下状态优先于历史发布记录：

- 本机执行 `docker compose exec app composer ci:check` 通过：660 项测试 / 5,715 条断言，文档检查 51 Markdown / 12 ADR，Pint 687 个文件、PHPStan 573 个路径和模块边界检查均通过。`docker compose exec vite npm run build` 成功转换 597 个模块。不得把本机结果当作目标环境验收。
- 新权限迁移尚未应用到本地 `gn_system` 开发库；测试仅使用独立测试数据库。UAT/Production 未操作、未迁移、未部署。
- 新增迁移包含权限/角色/覆盖/委托和业务组岗位约束。正式执行前，先确认目标环境、数据库名称和当前发布标签，备份数据库与私有文件，核对用户、角色、个人覆盖、当前/未来岗位、BD 唯一性和直客负责人，再按标准不可变 RC 发布流程执行。测试只使用独立测试数据库。
- 迁移过程中应按发布手册安排维护窗口，停止新的员工写入并排空或取消旧员工队列任务和调度；迁移后重启并核对应用、队列、调度、权限版本、导出/下载及通知。入队导入和人工月结保存发起人、操作类型、权限快照和 `task_token`；导出由独立的 export ID 标识，并保存已有权限快照和资源清单。执行、重试、下载时重新恢复发起人当前授权，缺少指纹或权限版本已失效的旧任务必须拒绝并重新发起，不能默认成功。不得使用 `migrate:fresh`、`docker compose down -v` 或直接 SQL 清空/修复数据。
- `users.permission_version` 只能单调递增；撤权、停用、角色/覆盖/范围变化必须使旧任务 token 失效，不能因旧快照恢复授权。已在事务中完成的业务事实不因随后撤权自动回滚；尚未执行的任务应标记授权失效并保留审计。
- 新权限表已有业务数据后，不能把旧应用切回单值 `users.role`。迁移 `down()` 的拒绝是保护措施；发生问题时使用经过验证的数据库/私有文件备份和明确恢复点，或发布向前修复版本，不依赖未经演练的回滚。恢复必须同时匹配应用版本、数据库、私有文件和队列处理状态，不能只切回旧镜像。
- Web 请求不能通过 `actorId=null`、登录 HTTP 参数或无登录上下文取得系统权限。自动月结只能由受限的 `SystemOperation`/调度入口执行；提醒、预约同步等其他自动副作用也使用显式受限入口。人工发起的队列任务只能以发起人身份重新检查当前状态、权限、范围和指纹。

本节只描述当前实施边界；实际 UAT/Production 操作仍须遵循本手册后续已有的 RC、备份、晋级和恢复章节，并在验收记录中明确哪些项目尚未验证。

## 2026-11-03 v0.8.1 已正式发布，UAT RC1 验收完成，Production 未部署

annotated 标签 `v0.8.1-rc.1` 指向 `93b394d4b231f6ba80f444598abaa6d79bc9de47`；
[RC 发布工作流](https://github.com/Moh114514/GN-System/actions/runs/41474699540)门禁及 app/web 镜像构建成功。
app/web manifest digest 分别为
`sha256:1962dfaed3d74afd4ef828443af7d87da05d989fa4f856e201d3911da119bc2d`、
`sha256:4a0f0431b46d26dc8f9cf501b8009889afb30e70888d0c9f6d8801bc82f02be4`。
用户于 2026-11-03 指示创建正式版，确认 RC1 UAT 验收完成。annotated 标签 `v0.8.1` 与 RC1 指向同一提交；
[正式镜像晋级工作流](https://github.com/Moh114514/GN-System/actions/runs/41550188872)成功，并核对正式 app/web
manifest digest 与 RC1 完全一致，没有重新构建镜像。

已按[局域网离线镜像部署](offline-deployment.md)下载、校验并导入 `linux/amd64` 镜像。
本机忽略目录中的包 `docker-images/gn-system-v0.8.1-rc.1.tar` 为 369,918,464 bytes，
SHA-256 `9ec9595f3c7c855347de0001cb5cdc980eb28ec4826add05c249d948297bdad7`；服务器
`/tmp/gn-system-v0.8.1-rc.1.tar` 副本大小和 SHA-256 一致。导入后的 app/web 镜像 ID
与上述 digest 一致，架构均为 `linux/amd64`。

部署前备份 `/srv/gn-system/data/backups/GN-System UAT/2026-11-03-00-12-47.zip`
大小为 71,238,483 bytes，含 255 个文件/目录，备份完整性校验通过。UAT 仓库干净且
detached 于 `v0.8.1-rc.1`；`.env.uat` 权限为 `0600`，`COMPOSE_PROJECT_NAME=gn-system-uat`、
`DB_DATABASE=gn_system_uat`、`APP_URL=https://gncrm-uat.local:8443`，当前 `RELEASE_TAG`
为 `v0.8.1-rc.1`。迁移命令返回 `Nothing to migrate`，迁移状态均为 `Ran`。

app、web、PostgreSQL、Redis 健康，queue 和 scheduler 正在运行；app/queue/scheduler 使用 RC1 app 镜像，
web 使用 RC1 web 镜像。严格 TLS 下 `/up`、`/health`、`/health/operations` 均返回 HTTP 200，
queue/scheduler 运维状态为 `ok`；HTTP 入口返回 301 并跳转至 `https://gncrm-uat.local:8443/`。

部署前只读检查发现 `.env.uat` 和运行中的 app/web/queue/scheduler 都是 `v0.8.0-rc.4`，
而 `current`/`history.tsv` 仍记录 RC3；本次将候选升级至 RC1，未改写旧发布台账。

UAT 仍运行已验收的 RC1 镜像；`.env.uat` 的 `RELEASE_TAG` 为 `v0.8.1-rc.1`，运行镜像与正式版内容相同。
验收后已按离线指南把 `/srv/gn-system/releases/current` 更新为 `v0.8.1-rc.1`，并在
`history.tsv` 追加从 `v0.8.0-rc.3` 升级的记录；核对 SHA-256 后删除服务器临时传输包
`/tmp/gn-system-v0.8.1-rc.1.tar`。部署前备份继续保留。Production 未修改或部署，仍须在独立生产发布流程中
完成备份、台账、证书、环境和维护窗口核验。以下 RC3/RC2 记录为历史状态，不代表当前 UAT 版本。


## 2026-10-31 v0.8.0-rc.3 已构建，UAT 部署待管理员认证

PR #67、#69 已合入 `develop`，PR #68 已合入 `main`。annotated `v0.8.0-rc.3` 指向
`ab1cb51eef90347c90d38ee4a6cb44b16e1da931`；[RC 发布工作流](https://github.com/Moh114514/GN-System/actions/runs/41083389896)
门禁与 app/web 镜像构建成功，manifest digest 分别为
`sha256:be51649457712b42030e8f707306c0f91d136fb35f43b8a5d083b96954fe3dc6`、
`sha256:416c3c73a9cee5cebfe326012d9ceeaa7f83d0b30fa9882772fd34d9f1f65298`。

已从 GHCR 下载并核对 `linux/amd64` 镜像。离线包位于本机仓库忽略目录
`docker-images/gn-system-v0.8.0-rc.3.tar`，369,907,200 bytes，SHA-256
`43bd4157c777353b8fa6b1aa9f101ac850567722b45176f866746208c6acdba7`；服务器 `/tmp/gn-system-v0.8.0-rc.3.tar`
副本哈希和大小一致。只读核验 UAT 仓库干净且 detached 于 RC2 提交
`ce411b7700509a4322752c40c786f94b6adc9ddb`。管理员命令 `sudo -n` 要求密码，因此本轮未在服务器导入镜像、
创建部署备份、切换 RC3、修改 `.env.uat`、停服或迁移；UAT 仍待部署和 RC3 业务验收。安全恢复管理员认证后，
从本文“更新 UAT”与[局域网离线镜像部署](offline-deployment.md)继续，先完成目标环境预检和部署前备份。

Production 未修改。用户已于 2026-10-31 确认规范 `APP_URL=https://192.168.0.141`，与当前环境文件一致。只读 TLS 核验发现
证书 `CN=gncrm.local`，SAN 含 `IP:192.168.0.141` 与 `DNS:gncrm.local`，有效期至 2027-08-11；启用 Windows 系统 CA 后验证通过。
当前服务 `/up`、`/health`、`/health/operations` 均返回 200，队列和调度状态为 ok。Production 备份完整性及缺失的
`current/history.tsv` 仍待管理员权限核实。正式升级前必须验证部署前备份并通过发布脚本建立正确发布记录；正式标签须与验收通过的 RC3
指向同一提交，镜像按 RC3 原 digest 晋级。

## 2026-10-30 v0.8.0-rc.2 UAT 验收通过；Production 晋级暂缓

PR #63 将联合验收修复合入 `develop`，PR #65 同步 main 发布历史，PR #64 合入 `main`。
不可变 annotated tag `v0.8.0-rc.2` 指向 `ce411b7700509a4322752c40c786f94b6adc9ddb`；
[RC 发布工作流](https://github.com/Moh114514/GN-System/actions/runs/41039604852)通过应用检查及 app/web 镜像构建。
app/web manifest digest 分别为 `sha256:8f1aa5c898f64d69d37edd71156ae51dd218e4c2d55709dbee7524a57531640c`、
`sha256:681d417d1f08d02204185df105cb8202a975d9d481d47fc2fe0767d467b4d5b4`。

按[局域网离线部署指南](offline-deployment.md)下载、核对并传输 `linux/amd64` 镜像包：本机
`D:\GN-System-Deployment\gn-system-v0.8.0-rc.2.tar`，369,906,176 bytes，SHA-256
`434064174a257b0979334384a17674da96580f1b85fd7d7f092bb5df3539628c`。服务器副本
`/tmp/gn-system-v0.8.0-rc.2.tar` 已核对相同并通过 `docker load` 导入，验收后按离线指南清理。
部署前全量备份为 `/srv/gn-system/data/backups/GN-System UAT/2026-10-30-18-41-50.zip`，
71,325,256 bytes（68.02 MB）、257 个文件/目录，归档完整性校验通过；未做还原演练，不据此承诺恢复结果。

服务器 `.env.uat` 的 `RELEASE_TAG=v0.8.0-rc.2`，权限为 `0600`，实际数据库为 `gn_system_uat`。
部署期间所有 Compose 操作使用 `--pull never`；迁移命令返回 `Nothing to migrate`，全部迁移状态均为 `Ran`。
六个服务运行，app/web/queue/scheduler 使用 RC2；app/web 健康。严格 TLS 下 `/up`、`/health`、
`/health/operations` 均返回 HTTP 200，队列和调度状态为 ok；部署后最近 200 行应用日志未发现
`ERROR`、`CRITICAL`、`FATAL`、`Unhandled` 或 `panic`。2026-10-30 22:28（Asia/Shanghai）用户确认 RC2
业务验收通过；`/srv/gn-system/releases/current` 和 `history.tsv` 已记录 `v0.8.0-rc.2`，服务器传输包已按离线指南清理，旧镜像保留。

Production 预检只读确认现有服务健康，app/web/queue/scheduler 当前镜像为 `v0.6.2`，`.env.production` 的
`RELEASE_TAG=v0.6.2`。Production 仓库 HEAD 为 `290a36809ac2ccdc236a3177fb6b6689bdfeace9`
（`v0.6.0-rc.1`），工作区有 3 个未提交文件。客户看板翻译和相应测试已包含在 RC2；
`AppServiceProvider` 的 `URL::useOrigin(config('app.url'))` 生产修正不在 RC2，已在
`feature/production-origin-url` 纳入代码评审并新增回归测试，修正已包含在 `v0.8.0-rc.3`。
RC3 当前待 UAT 部署和重新验收；正式标签 `v0.8.0` 尚未创建，Production 未修改或部署。

预检时发现环境文件使用 `https://192.168.0.141`、而文档仍写 `https://gncrm.local`；用户已于 2026-10-31 确认前者为
Production 规范地址。Production `/srv/gn-system/production/releases/current` 与 `history.tsv` 缺失。已从本机通过系统 CA 核验
当前证书 SAN、有效期及信任，但管理员账户仍无法读取 root 所有的发布目录和生产备份（`sudo` 需要密码），所以备份完整性未验证。
正式升级前须完成数据库/私有文件备份并通过发布脚本建立正确发布记录；不得覆盖现有源码改动或猜改生产配置。

## 2026-10-30 v0.8.0-rc.1 部署与业务验收记录（RC2 部署前）

以下内容记录 RC1 阶段的联合验收和离线部署；其中“尚未部署”的描述是 RC1 时点状态，当前候选状态以上方 RC2 记录为准。

后续历史与新增业务服务验收见[联合验收报告](business-flow-uat-review.md)：原表预检 94 行中 84 行错误并拒绝提交；
独立样本通过入账预演，跨月月结、快照幂等与负余额结转符合预期。后续经用户授权重绑临时超管 TOTP，
网页通过独立历史样本导入、10 月消费/11 月登记、已付款连续更正、重复保存和锁定/回滚保护。
优先问题为当期历史月结遗漏追加消费、原表“已完成”静默归草稿、终止合作页面 JS 故障。
服务探针已回滚，网页样本和审计保留；最终 22 笔订单、23 位客户、9 批次，两名测试代理暂停。
真实时间已恢复、后台重启、临时超管停用；未写全部验收通过记录，详细 ID 和边界见联合报告。
后续修复已在本地 `feature/uat-business-flow-review-fixes` 编码并补测试，包含历史导入草稿审计刷新、未知结算状态拒绝、终止日期输入渲染，
以及客户来源占比环图、来源下钻和客户总列表。后续通过授权执行环境访问 Docker，定向测试通过 31 项 / 321 条断言，
完整本地门禁通过 601 项 / 4315 条断言，前端构建通过 597 个模块；本机浏览器已核对按 demo 重做的布局。
Vite 开发服务重启后已刷新此前未生效的旧样式。未部署或创建 RC，因此 UAT 仍是 `v0.8.0-rc.1`，新改动须随候选版本重新验收。

`v0.8.0-rc.1` 已通过[完整 RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/40855469756)
（596 项测试、4261 条断言），固定提交为 `3e0d9f935c4756b845fe4e931fe53b591c0bb14c`。
app/web 镜像摘要分别为
`sha256:7c86fa42b70410868d789cb8bb985ff9e4152cec5405358eaa11b5f804b76a10` 和
`sha256:87f1cd9e91b1e697cbaf38d7e0b6a2f0f74f7034051c53fded073ab592d03dbf`。

2026-10-29 标准部署在 GHCR 下载阶段连接重置、未执行迁移，当时已恢复旧版。2026-10-30 按
[离线指南](offline-deployment.md)在本机拉取并核对两个 `linux/amd64` 镜像，导出到
`D:\GN-System-Deployment\gn-system-v0.8.0-rc.1.tar`（369904128 bytes），通过局域网传输后核对 SHA-256
`411edb6419f306e4804cdbc8c2c65f089febb2a2001484ce978d59ab7eea5fdc`，服务器导入后的镜像 ID 和架构均一致。

因旧服务已经恢复，本次在切换前重新全量备份：
`/srv/gn-system/data/backups/GN-System UAT/2026-10-30-00-09-42.zip`，71455203 bytes（68.14 MB）、
227 个文件和目录，归档完整性校验通过；未执行还原演练，不据此承诺恢复结果。随后进入维护模式、停止
web/queue/scheduler，将 `.env.uat` 的 `RELEASE_TAG` 改为候选并保留 `0600`，全部 Compose 启动使用
`--pull never`。三项 migration 均成功且 `migrate:status` 全部为 Ran，本轮 batch 12：

- `2026_10_20_000100_add_order_registration_lifecycle`；
- `2026_10_25_000001_extend_customer_followups_for_reminders`；
- `2026_10_28_000100_add_operations_director_role`。

00:17（Asia/Shanghai）核验：app/web/queue/scheduler 均使用 `v0.8.0-rc.1`，六个服务运行，app/web/数据库/Redis
健康；`/up`、`/health`、`/health/operations` 严格 TLS 均返回 200，Queue/Scheduler 心跳正常，启动及任务日志
未见连续应用异常。实际数据库为 `gn_system_uat`，时区为 `Asia/Shanghai`，BusinessClock 未模拟。
订单仍为 13 笔完成、2 笔取消，完成订单缺业务日期或登记时间均为 0。

Windows 客户端严格 HTTPS 访问 `/up` 为 200，未登录访问 `/orders` 正常跳转 `/login`；这只验证网络、TLS 和
登录保护。本轮文档同步后，本机 `docker compose exec -T app composer ci:check` 通过（596 项测试、4261 条
断言；文档检查 49 Markdown / 11 ADR、格式、静态分析和模块边界通过），`docker compose exec -T vite npm run build`
通过（597 个模块），`git diff --check` 通过。Composer 的容器 Git ownership 提示、PHPUnit 结果缓存写权限、
Vite 插件耗时和大包体积提示为非阻断项，不代表 UAT 页面业务验收已完成。

`app:business-anomalies` 是只读检查，本次没有推算回写历史事实：

| 历史检查项 | 数量 | 后续处理 |
|---|---:|---|
| 完成订单缺项目明细 / 金额与明细合计不符 | 各 11 | 核对原始订单项目与金额依据 |
| 完成订单未关联到院记录 | 2（订单 29、30） | 核对来源和到院依据 |
| 完成到院记录缺实际到院时间 | 11 | 依据原始凭据受控补录，不猜测时间 |
| 月结缺付款截止日 | 35 | 核对原始付款依据，历史账单不自动推算 |
| 代理商订单缺推广费快照 | 0 | 继续验收费率与历史快照 |
| 已到可结算期未分配差额 / 负余额缺结转 | 均为 0 | 继续验收更正与结转流程 |

后续在独立隔离的 Edge 无头浏览器完成以下 UAT 实测（正常证书校验，未复用用户浏览器会话）：

- 交互式 `app:create-admin` 创建专用超管 #9（`codex-uat-20261030@example.invalid`），正常页面绑定 TOTP；
  新会话经密码和 `/two-factor-challenge` 成功进入 Dashboard，未绕过认证。
- 超管侧栏 19 个独立页面均返回 200，覆盖两类客户/订单、团队、提成、机构、报表、提醒、月结和配置。
  此项是页面加载检查，不代表全部写入流程或全部角色均通过。
- 客户 #29 / `YY-KR-0002`（`【验收】Codex20261030凭证二选一`）经正常建档、到院和登记流程测试：
  两类凭证都为空时明确拒绝；仅沟通截图生成订单 #31，仅结算小票生成 #32，各 100 KRW。
  两张订单消费日期均为 2026-10-30；#31 首次登记时间为 08:36，账期为 2026-10，匹配 15% 费率、15 KRW 推广费。
- 登录后凭证下载为 200 / 68 bytes；匿名浏览器下载转到登录页。使用 UAT 已启用的角色切换功能抽查：
  BD A 可访问客户列表，配置/机构报表为 403、测试客户为 404；客服 A1（负责人）可查看测试客户，客服 A2 为 404，
  两者配置/机构报表均为 403。这不替代各角色独立登录及老板/运营总监验收。
- 测试后通过正常页面受控回退并取消 #31/#32，保留原因和审计；只读查询确认二者为 `cancelled`，
  关联 `order_commissions` 为 0，看板营收恢复验收前金额。测试客户、预约、附件和审计保留，客户总数因此增加 1。
  通过 `app:disable-admin` 停用临时超管 #9，operator 为 `Codex-user-request-20261030`；原登录会话访问 Dashboard 转到登录页。
- 1280px 浏览器截图中顶栏“订单详情”出现逐字换行，作为布局待改项记录；未扩展本次功能范围。

老板/运营总监、Excel 回传、导入及月结完整流程仍待验收。按离线指南第 8 节，`releases/current` 和
`history.tsv` 暂保留原发布标记 `v0.6.0-rc.1`；运行镜像与该标记不同是待验阶段的明确状态，不得提前追加
候选验收成功记录。服务器传输包和旧镜像保留，完成业务验收后再写记录、清理传输包。

Production 未操作。服务器历史记录截止 2026-10-12 `v0.6.0-rc.1`，与 10 月 22 日历史验收说明有差异，原因
仍待核对。回退时保留已扩展 schema；业务事实写入后不得直接 down migration，恢复须使用匹配的备份与应用版本。

## 2026-10-28 角色视角验收修复（当日状态：本地 PR，尚未合入）

截至 10 月 28 日的本地 PR 按客户需求文档新增 `operations_director` 角色：登录需启用 TOTP；可全局只读查看 Dashboard、线上直客、线下渠道、机构及报表，并可使用业务配置中心。客户/订单编辑、敏感字段解密和财务更正仍由原有角色控制；运营总监不能创建、修改或停用超级管理员，数据维护、时间模拟和审计日志也仍仅限超级管理员。

同时按需求角色矩阵限制机构月报和导出为老板/运营总监，修复客户所属 BD 过滤、团队月报 BD 过滤以及机构 PDF 订单来源列。新增 `2026_10_28_000100_add_operations_director_role` migration，将新角色加入 `users_role_check`；无依赖或环境变量变更。该 PR 在 10 月 28 日尚未合入，也未操作 UAT/Production；当前发布和验收情况见本手册顶部当前状态。目标环境按标准发布或离线指南执行 migration，并在 RC 中用老板、运营总监、线上负责人和 BD 经理账号逐一核对菜单、直达 URL、只读边界和报表来源。若要回滚代码，数据库约束的 down migration 会在仍存在运营总监账号时拒绝执行；应先按经批准的账号处置流程移除该角色，再评估回滚，不得直接删除账号或绕过约束。

团队月报 BD 筛选只依据当前业务日期有效的业务组成员关系生成，避免历史 BD 被错误纳入筛选或覆盖当前负责人。当前本地 `gn_system` 没有有效且已接受的 BD 经理归属，因此页面按设计隐藏筛选器；Feature 测试在存在有效 BD 时验证筛选器和结果范围。回归测试及本轮 `docker compose exec app composer ci:check` 通过（595 项测试、4192 条断言；Pint、PHPStan、架构和文档检查通过）；`docker compose exec vite npm run build` 成功转换 597 个模块。Codex 浏览器只读检查了 Dashboard、机构月报、客户列表和团队月报；角色 Feature 测试覆盖路由与操作边界。没有提交表单或写入业务数据。浏览器未使用老板、运营总监、线上负责人或 BD 经理的独立账号，因此这些角色的真实账号页面验收仍须在 RC 完成。PHPUnit 缓存权限和 Vite 大包体积有非阻断告警。

已核对小白运维指南同步记录该角色、未发布状态、门禁结果和目标环境验收要求。机构属性分类、合作状态取值及订单状态可配置规则仍需业务确认，不得在目标环境手工补字段或改权限以绕过本次定义。

## 2026-10-25 剩余业务模块改造（本地工作区，尚未发布）

本地 `develop` 工作区按剩余业务模块方案增加五类侧栏入口、线上/线下月度报表、跟进提醒闭环、订单卡片、
机构来源筛选与明细导出，以及配置中心分组。新增 migration
`2026_10_25_000001_extend_customer_followups_for_reminders`，为跟进记录增加可空结果文本和可空、唯一的提醒外键。
Codex 内置浏览器已对总览、提醒中心、客户/订单详情、团队与提成、机构明细及配置中心完成只读验收，未提交表单或写入业务数据。

已通过 `docker compose exec app composer ci:check`（589 项测试、4130 条断言；Pint、PHPStan、架构和文档检查通过）及
`docker compose exec vite npm run build`（597 个模块）。PHPUnit 结果缓存权限与 Vite 大包体积有非阻断警告。
运行时已核实为 `APP_ENV=local`、PostgreSQL 数据库 `gn_system`；新增 migration 已在该本地开发库应用并复核状态为 `Ran`（batch 31）。
测试只连接隔离的 `gn_system_test`。UAT/Production 未操作，浏览器和本机门禁结果不代表目标环境已验收。

未来版本发布必须遵循 feature PR、develop、main、RC、UAT 验收和制品晋级流程。目标环境发布前分别核验并备份数据库及私有文件，
再由标准发布脚本执行 migration；旧代码不使用新增列，代码回退时保留已扩展的 schema。新增跟进结果或 reminder 关联事实后，
不得直接回滚此 migration，因为 down migration 会移除这些事实；恢复必须使用事先核验的数据库备份及匹配应用版本。
UAT/Production 的角色权限、双语页面、跟进闭环与提醒通知仍需在对应 RC 部署后验收。运营总监角色在 10 月 28 日按需求矩阵新增，
尚未在目标环境验收；外部平台账号编号、机构属性分类和合作状态定义、跟进结果选项及提醒天数仍待业务确认，未对这些事项猜测性建模。

已检查小白运维指南并同步相同的本地 migration、浏览器验收和自动化门禁结果。下方正式制品与服务器状态记录保持原意，
本地工作区改动不代表 UAT 或 Production 已更新。

## 2026-10-22 v0.7.0 正式制品与生产升级交接

用户确认服务器 UAT 已验收通过后，已推送不可变 annotated `v0.7.0`，与 `v0.7.0-rc.1` 均指向
`4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4`，与发布时的 `origin/main` 一致。
[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/39776845868)和
[正式工作流](https://github.com/Moh114514/GN-System/actions/runs/39781680735)均成功；正式工作流只晋级
已验收 RC 的镜像，未重新构建。已独立读取正式与 RC 的 manifest，核对类型及摘要均一致：

| 镜像 | 正式引用 | 与已验收 RC 相同的 digest |
|---|---|---|
| app | `ghcr.io/moh114514/gn-system-app:v0.7.0` | `sha256:cac6bded34ef2bb2d0444b73261a6e5492730790c01d75ef70755c6edbaa5a82` |
| web | `ghcr.io/moh114514/gn-system-web:v0.7.0` | `sha256:0df337f5806dd04cf208b73b369200c17bd11b719dade4ea4bc4c841f38cd073` |

正式标签共享 hook 完整通过 `composer ci:check`（579 项测试/3928 断言）和前端构建（597 个模块）；
本次没有新增 migration、依赖或配置。发布记录继续经功能分支 PR 更新 `develop`，不移动现有标签或发布提交。
UAT 通过是用户确认的服务器验收结果；Agent 本轮没有连接服务器复核，也未执行生产部署、迁移或健康检查。

生产升级前在目标环境核对当前版本，分别核验数据库与私有文件备份，按本手册部署流程在
`/srv/gn-system/production/repository` 获取标签并切换 detached `v0.7.0`，将独立 `.env.production`
的 `RELEASE_TAG` 设置为 `v0.7.0`、权限保持 `0600`，核对拉取镜像摘要后运行仓库发布脚本。
UAT 继续使用 `/srv/gn-system` 下独立目录、配置、数据和发布历史；不得共用生产凭据、卷或持久化目录。
本版包含 2026-10-20 的订单登记 migration，升级时须核对异常与历史到院资料，并按目标环境完成登记幂等、
同次追加、付款截止日、已付款更正、终止合作差额和负余额结转验收，以及三个健康接口、队列/调度和文件授权检查。
写入新业务事实后不得直接回滚 migration；需要恢复时使用事先核验的数据库、私有文件备份和匹配应用版本，
不能仅切回旧镜像就宣称数据已恢复。生产实际版本、迁移与健康检查结果仍待部署后记录。

下方日期记录保留对应阶段当时状态，当前正式制品以上述工作流与镜像核对结果为准。

## 2026-10-22 UAT 候选版本 v0.7.0-rc.1

订单登记与月结改造经 PR #52、#53 依次合入 `develop`、`main`，两个 PR 的应用与生产镜像门禁均成功。
annotated `v0.7.0-rc.1` 固定指向 `4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4`，创建和推送前已核对与
`origin/main` 一致；本机及标签共享 hook 完整通过 579 项测试/3928 断言和前端构建，PHP/npm 安全审计通过。

[RC 发布流水线](https://github.com/Moh114514/GN-System/actions/runs/39776845868)记录候选制品的构建与发布结果。
部署前确认该运行成功，再分别读取 `ghcr.io/moh114514/gn-system-app:v0.7.0-rc.1` 和
`ghcr.io/moh114514/gn-system-web:v0.7.0-rc.1` 的 manifest digest；可使用
`docker buildx imagetools inspect <镜像引用>` 核对，并与对应 `sha-4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4` 镜像标签一致。
不要把创建 RC 标签当作镜像已可用或 UAT 已验收；可用性以该运行和 GHCR 实际结果为准。

本轮未连接服务器执行部署、迁移、旧到院补录或人工业务验收，服务器实际版本和备份需现场核对。UAT 继续使用
`/srv/gn-system/repository`、独立 `.env.uat` 和 Compose 项目；Production 使用
`/srv/gn-system/production/repository` 及独立配置、数据和发布历史。UAT 更新前分别备份数据库和私有文件，
将 `RELEASE_TAG` 设置为 `v0.7.0-rc.1`，保持环境文件权限 `0600`，按发布手册切换明确 detached tag 并运行仓库脚本。
此版本新增 2026-10-20 的 migration；迁移后、开放业务前执行异常检查并核对旧到院资料，再验收登记幂等、
多项目、同次追加、付款截止日、已付款更正、终止合作差额和负余额结转。写入业务事实后禁止直接回滚迁移；
恢复必须使用事先核验的备份、匹配应用版本与私有文件，并保留 UAT/Production 隔离。

文档发布记录可在后续 `develop` 提交更新，`main` 保持 RC 发布提交。正式 `v0.7.0` 必须指向本 RC 的确切提交，
并按已验收镜像的原 digest 晋级；不能把后续文档提交误作正式标签目标，也不得移动或复用 RC 标签。
下方记录保留对应阶段当时状态，当前候选制品信息以上述流水线与镜像核对结果为准。

## 2026-10-22 新 UAT 候选发布准备

计划通过 `feature/order-registration-settlement-review` → `develop` → `main` 发布 `v0.7.0-rc.1`。
标签提交必须等于 `origin/main`，等待完整 RC 门禁与 app/web 镜像构建成功后再核对 digest；当前尚未创建标签、
迁移或部署目标环境。UAT 仍为 `/srv/gn-system`，Production 为 `/srv/gn-system/production`，各自独立备份和持久化。

发布前定向修复 Vite 安全公告，将 `8.1.5` 升至 `8.1.6`，依赖约束提高到 `^8.1.6`，其他包版本不变；PHP/npm
安全审计均通过。开发容器按锁文件安装，UAT/Production 继续在 CI 镜像构建中安装，不在服务器安装依赖。
不新增环境变量、Node 主版本约束或 migration。回退旧镜像也会回退该安全补丁；订单事实写入后仍须遵守下述备份恢复要求。

## 2026-10-22 订单与月结审查修复（尚未发布）

本地基线提交 `47968a0` 已通过完整门禁（574 项测试/3840 断言）及容器内前端构建；审查修复最终完整门禁通过
579 项测试/3928 断言，容器内前端构建通过（597 个模块，保留既有大包提示）。修复没有新增 migration、依赖或环境变量，继续使用 2026-10-20 的 migration。UAT/Production 尚未
应用本轮代码或完成数据、备份、迁移及业务验收；本机结果不能替代目标环境检查。

三套环境统一按 Asia/Shanghai 解释到院时间，分别使用各自环境文件、凭据及持久化目录。目标环境发布前独立备份
数据库和私有文件；通过正常 RC 发布脚本迁移后，在业务开放前运行 `php artisan app:business-anomalies`，重点核对
“已到院记录缺少实际到院时间”及“已完成到院记录缺少实际到院时间”。先保留异常清单并由管理员查验原始凭据，
不能把客户当前的到院日期自动分配给多个旧预约。

在对应环境 app 容器内运行 `php artisan app:backfill-appointment-arrival <预约ID> --arrived-at="YYYY-MM-DD HH:MM:SS"`
只预览预约、客户、机构及新旧时间；管理员确认后追加 `--apply --actor=<启用的超级管理员ID> --reason="凭据及核对原因"`
写入并审计。仅允许填补已到院或已完成预约的 NULL 时间，拒绝未来时间、缺原因、非管理员及覆盖已有时间。
补录后复跑异常检查，验收到院客户能登记、预约机构绑定、同次追加不重复随访；另验收已付款账单不可回退、
差额预览等于生成结果、终止合作后的负余额逐月结转。测试时使用环境内的业务时钟配置，生产按真实时间验收。

补录、新登记或差额写入后，migration 的直接回滚保护继续生效。恢复必须使用事先核验的备份和完整恢复流程，
同时恢复匹配的应用版本与私有文件，并保持 UAT/Production 目录和数据隔离；没有核验可用备份前不能承诺恢复。

## 2026-10-20 本地未发布业务闭环变更

当前仓库工作区包含订单登记/到院/月结差额 migration `2026_10_20_000100_add_order_registration_lifecycle.php`，
代码位于本地功能分支，尚未合入、创建 RC 或部署；不要在 UAT/Production 手工应用这份未发布 migration。Docker 已恢复，
测试实际连接已核对为 `testing` / `pgsql` / `gn_system_test`，定向测试及容器内前端构建已通过；完整门禁结果以本轮交付记录为准。
目标环境版本、数据和备份状态均未因本地代码改变。

进入正式发布流程前，先完成安全测试入口、完整本机门禁和 RC/UAT 流程；每套目标环境分别备份数据库及私有文件，
核验应用版本与数据规模，再按发布手册运行 migration。迁移后先只读执行
`php artisan app:business-anomalies`，把异常类别、数量和样本 ID 留给管理员裁定；该命令不修改数据。
本 migration 的 `down()` 在相关订单登记、到院、月结截止日、草稿或差额事实存在时会拒绝回滚，恢复时必须使用
备份恢复方案并按完整手册核对 UAT/Production 隔离。
迁移不会推算历史已付款账单的付款截止日，历史导入也保持该字段为空；异常清单中的缺失项须核对原始付款凭据后再决定处理。

## 2026-10-15 v0.6.2 正式制品与部署交接

客户档案及审查修复经 PR #47、#48 合入 `develop`、`main`。annotated `v0.6.2-rc.1` 与 `v0.6.2`
均固定到 `20275f605b5a5e9629bc9b295e237566b0e6f0df`。[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/38745069895)
和[正式工作流](https://github.com/Moh114514/GN-System/actions/runs/38749794915)成功；正式镜像按原 digest 晋级，
已独立读取两组 manifest，类型与 digest 均一致：

| 镜像（ghcr.io/moh114514） | v0.6.2 / v0.6.2-rc.1 digest |
|---|---|
| gn-system-app | `sha256:9fa723576f8b7729e9632b789556a2e9500cd88830e459afa9c8499b653ed069` |
| gn-system-web | `sha256:c0075336d6a3ff325f309d6b84d9dbf4c2c98efdf31afcd361d86e7484c6f523` |

确切发布提交的本地完整门禁、两次标签共享推送门禁及 RC 工作流均通过 558 项测试/3747 断言，前端构建和
PHP/前端依赖审计通过。用户确认业务 UAT 已验收通过；Agent SSH 连接超时，未独立复核目标环境，生产部署由用户执行。
先前截图显示拉取 `v0.6.1` 失败后部分生产服务停止，不能据此认定服务已恢复；须检查实际服务、维护状态及发布历史。

旧 `v0.6.1-rc.1` 在 `develop` 合并提交，`v0.6.1` 在 `main` 合并提交，正式工作流因 SHA 不一致而失败，
对应正式镜像缺失。保留旧标签，使用新的 `v0.6.2`；新旧 RC 的 Git tree 相同，正式版只晋级新 RC 的镜像。
生产在 `/srv/gn-system/production/repository` 获取标签并 detached 切换 `v0.6.2`，仅修改被忽略的
`.env.production` 中 `RELEASE_TAG=v0.6.2`，保持 `0600`。先运行
`sudo docker compose --env-file .env.production -f compose.production.yaml pull`，确认全部镜像拉取成功后，
再按标准 `sudo ./deploy/deploy.sh .env.production` 备份、发布和检查健康；预拉取不替代脚本内部的再次拉取。
核对 app/web 版本、queue/scheduler、三个健康接口及 `sudo cat /srv/gn-system/production/releases/current`。
`v0.6.0` 到本版无新增 migration 或配置变化；如需回退，先确认实际旧版本与备份，再依第 13 节执行，
保留客户、凭证及提醒数据，并注意旧表单必填规则和旧依赖公告会恢复。UAT 使用独立目录、RC 和环境文件，不能套用生产路径。
下方日期记录保留当时状态；当前制品和部署核验边界以本节为准。

## 2026-10-15 客户档案调整说明

代理商客户与直客的新建、编辑允许意向、联系方式和出生日期留空；填写后仍校验。管理员/BD 可保存待分配客户，
客服与直客负责人自动归属本人。待分配代理商客户由对应 BD/管理员分配，待分配直客仅管理员可见、可分配；
分配同步未来预约和未完成提醒。未分配直客须先分配再成交，不能把管理员操作当成提成归属。清空联系方式仍需
敏感修改确认；生日变更取消旧的未完成生日提醒，保留已发送通知和已完成记录，补回生日后可恢复有效待办。

本轮无 migration、依赖和环境变量变更；本机、UAT、Production 共用规则，但本地测试不能替代目标环境验收。
本轮及前轮审查修复已按功能 PR → `develop` → `main` 交付并发布 `v0.6.2` 制品，服务器部署核验状态见顶部。
本机门禁 558 项测试/3747 断言及前端构建通过；浏览器
已验证管理员、BD、客服的空字段建档、编辑和分配，但本机无直客负责人账号，该角色仍需目标环境人工验收。
超长输入虽被拒绝，界面仍显示 `validation.max.string`，该提示文案问题尚未修复。
合并前依赖审计发现既有 Symfony 安全公告，锁文件定向升级 `http-foundation 7.4.19` 和 `yaml 7.4.18`，
不新增包或改变 PHP 约束。本机按新锁文件安装后重新审计和验证；开发依赖卷由 root 持有时可在本机容器内
以 root 执行 `composer install`，不放宽目录权限。UAT/Production 通过标准镜像构建及 RC 流程取得修复，
禁止在服务器源码目录运行 Composer；本地依赖已更新不代表两套服务器已升级。回退仍使用已验证镜像并保留数据，
同时核对旧镜像是否重新带入上述公告版本。
发布前分别备份数据库与私有文件，按 PR/不可变 RC 流程发布同一 app/web 版本。在 UAT 验收两种来源的可选字段
创建/清空/补填、四种角色归属、非法日期/长度/负责人拒绝、待分配权限、分配联动、生日待办和三个订单登记入口，
通过后再晋级生产。现有姓名、证件、来源、机构和预约时间等规则继续有效。
回退按标准脚本使用上一已验证镜像；本轮没有 schema 变更，保留空字段、待分配客户与提醒历史。旧版必填表单可能
无法编辑这些不完整档案，应优先回到本修复版本，不能为通过旧校验而填造出生日期或强行分配管理员。

## 2026-10-14 审查修复说明

本地修复将三个订单登记入口的凭证规则统一为沟通截图或结算小票合计至少一份；支持单类和多文件，
保留类型、大小、私有加密及权限校验。团队增加全组客户入口，客服下钻同时限定业务组和负责人；
管理员业务组详情链接到客户概览与客户列表，BD 入口仍在团队管理。看板中文标题为“最近结算进度”。
本轮无新增 migration、依赖、环境变量或公共接口，已纳入 `v0.6.2`；服务器部署核验状态见顶部。开发、UAT、Production 使用同一规则，
本机自动化结果不能替代目标环境验收。发布须走正常 PR、不可变 RC 和镜像晋级流程；部署前分别确认实际
版本并备份数据库及私有文件。在 UAT 的三个入口各验收仅截图、仅小票、两类、多文件通过，空凭证、非法
类型及超限文件拒绝；核对 BD 全组、客服及未分配客户列表和跨组拒绝，再安排生产验收。
回退使用上一已验证标签的镜像并按标准脚本执行；本轮无 schema 变化，已有单类凭证订单和文件必须保留，
旧版会重新要求新登记订单上传两类凭证。不要为回退删除凭证或重置数据库。

邮件问题尚未确定为代码缺陷。目标环境须分别核对实际生效的 `mail.default`、SMTP 主机/端口/TLS、
用户名是否配置、发件地址及应用异常和服务商投递日志；不得打印密码、完整配置 URL 或邀请 Token。
邀请同步发送，应先检查 app 容器；`sent` 仅表示应用未捕获发送异常。UAT 环境文件变更后使用
`./deploy/reload-config.sh uat` 重建容器并刷新配置；此脚本禁止用于 Production。生产配置变更按本手册的
标准部署流程使用 `./deploy/deploy.sh .env.production`，重新加载该环境配置并执行健康验收。
失败用户使用“重新发送邀请”，避免重复创建账号。

## 2026-10-12 正式制品状态

用户在知悉项目的 UAT 前置要求后明确要求晋级正式版。本次发布 annotated `v0.6.0`，
与 `v0.6.0-rc.1` 均指向 `290a36809ac2ccdc236a3177fb6b6689bdfeace9`；
[正式工作流 38236014809](https://github.com/Moh114514/GN-System/actions/runs/38236014809) 成功，
按原 digest 晋级、未重建镜像。正式和 RC 的 manifest 均已独立读取并确认一致：

| 镜像（ghcr.io/moh114514） | v0.6.0 / v0.6.0-rc.1 digest |
|---|---|
| gn-system-app | `sha256:966748d43236c710dd14553e63aad931b506713c92c6ca24012e624ff6e3dc96` |
| gn-system-web | `sha256:5ad7b6913f266d7af98fc604b72548fbd716b50fec2ba4d27175a5fdc21183ab` |

本地确切 RC 提交完整门禁 503 项测试/3284 断言、前端构建及共享推送 hook 均通过。
服务器 `192.168.0.141:22` 仍超时，UAT 验收未核实；用户的晋级指示不作为验收证据。
UAT/Production 均未部署本次版本，实际版本、schema 和备份待核验。恢复连接后先只读
检查并分别备份数据库和私有文件，按标准脚本部署明确标签，完成服务、健康及四角色
业务验收，再安排生产部署。UAT 仓库仍为 `/srv/gn-system/repository`，生产仍为
`/srv/gn-system/production/repository`。保留已有数据，不执行 reset 或 `down -v`；
回退按 schema 兼容性使用旧镜像或验证过的备份恢复，不直接回滚已有直客数据的迁移。
以下旧日期记录只说明当时状态，通用发布流程的 UAT 要求不变。

## 2026-10-09 候选版本与本机恢复核验

直客方案、审查修复和管理员渠道维护已通过 PR #41 合入 `develop`，通过 PR #42 合入
`main`。annotated `v0.6.0-rc.1` 已推送，固定指向发布提交
`290a36809ac2ccdc236a3177fb6b6689bdfeace9`；app/web 制品状态和 digest 以
[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/37924051352)与 GHCR 为准。
正式 `v0.6.0` 尚未创建，UAT/Production 未部署本次候选版本，实际运行版本、备份与
schema 仍待核验。后续文档提交不移动 RC；UAT 通过后按原提交和 digest 晋级。

最终发布提交本地 `composer ci:check` 通过 503 项测试/3284 断言，Pint 630 文件、
PHPStan 529 文件、47 Markdown/10 ADR及模块边界通过，Vite 597 模块构建成功。
共享 hook 再次完整验证通过；新增渠道最终回归 8 项/104 断言通过。同秒审计按事件和
前后快照定位，不能假设仅按时间排序的记录在同秒时具有固定顺序。10 月 9 日本机额外
联网审计因 TLS/DNS 失败；同一 `develop` 提交的远端 CI 已通过最新安全审计。

本机 Windows Docker Desktop 曾在引擎启动前因无法访问残留的 `dockerInference` 和
`engine.sock` AF_UNIX socket 崩溃。只对已核对的 runtime-only 目录保存改名，未重置或
删除镜像、数据卷、WSL 数据盘和配置；备份保留为 `Docker/run.stale-20261009`、
`Docker/run.stale-20261009-2` 和 `docker-secrets-engine.stale-20261009`。修复时须退出
Docker，并在同一次启动前处理两处旧 socket；顺序重启会重新留下第一个 socket。
此宿主机问题不作为 Linux UAT/Production 的修复步骤，不应在服务器套用 Windows 路径。
当前七个开发服务运行、四项健康检查通过，开发库仍有 10 用户/200 客户/250 订单；
测试连接明确为 `gn_system_test`。这些是 10 月 7 日新模拟数据，不是找回的旧开发数据。

## 2026-10-07 发布准备核验

直客方案 PR1–PR6 与审查修复集中在 PR #41。本次发布目标为 `v0.6.0-rc.1`，通过本地
门禁后依次合入 `develop`、`main`；RC 工作流通过后记录提交和 app/web 镜像 digest。
UAT 验收通过后才创建同一提交的 `v0.6.0`，按原 digest 晋级，不重新构建。

发布准备时已核实远程 `main` 为 `9001f7b`、`develop` 为 `4c57559`，最新正式标签
`v0.5.3` 及最近 RC `v0.5.3-rc.1` 均指向 `9001f7b`。这些是仓库事实，服务器
`192.168.0.141:22` 本次连接超时，实际 UAT/Production 版本、服务、备份和 migration
状态待核验。本轮先发布 RC 制品，暂缓服务器部署；不执行 reset，不覆盖已有凭据或数据。
后续合并和制品状态以 GitHub PR、标签及发布工作流为准。下方开发及版本表是历史记录。

本次补齐超级管理员直客渠道维护入口，沿用已有渠道表，不新增 migration、依赖或环境变量。
新增/编辑/排序/启停由 Customer 服务重新授权并记录审计；渠道代码保存后稳定，停用保留
客户引用与订单快照，既有客户可以保留原停用渠道继续编辑。三套环境使用相同业务语义，
UAT 要核对管理员维护权限、非管理员直达拒绝、停用后的新增/编辑边界和历史快照不变。
本机 Docker 简查未找到旧容器或卷，用户授权重建后七个开发服务已启动；旧开发数据未恢复，
验证使用独立 `gn_system_test`，不得把本机重建表述为服务器数据恢复。

发布前审计还修复了已有依赖：`league/commonmark 2.10.2`、`source-map-js 1.2.2`、
`shell-quote 1.11.0`。concurrently 仍固定旧版 shell-quote，因此 package.json 对其使用
定向 override，不升级 concurrently 主版本；上游支持安全版本后可移除此 override。
开发环境按锁文件安装并重新验证；UAT/Production 仅使用带修复的 RC 镜像，不在服务器
安装依赖。无额外 migration 或环境配置，回退镜像时仍需评估旧版本的已知安全公告。

## 当前开发分支状态（2026-09-30）

`codex/direct-customer-follow-up` 已完成 PR #41 审查修复，新增 migration
`2026_09_24_000100_constrain_direct_commission_rate_periods`，用于限制直客费率历史区间重叠。
修复将客户当前负责人用于直客业务访问范围，订单完成负责人快照仍用于历史提成；订单详情和客户订单摘要的直客提成只向提成负责人和超级管理员返回；代理商客户列表及顶部概览限定代理商来源。直客页面只向管理员返回负责人候选项。订单卡片按来源展示，历史 `date` 精度不显示午夜时间，推广费负数使用 CRM 费用颜色。所有完成订单入口以 `BusinessClock` 记录真实完成时间。费率 migration 不再创建额外 PostgreSQL 扩展。
PR #41 当前处于 open 状态、未合入 `develop`；2026-09-30 本轮定向测试通过 101 项/886 断言；完整门禁通过（495 项测试/3178 断言、PHPStan 527 文件、Pint 627 文件、47 个 Markdown/10 个 ADR），Vite 构建成功（597 个模块；主 JS chunk 1,124.64 kB，超过 500 kB 提示）。UAT/Production 尚未运行 migration 或人工验收，服务器不得直接获取或切换到开发分支。
本轮导航与权限收尾统一客户管理、团队管理和配置中心的整行展开/收起及样式；直客详情使用独立命名路由，旧共享链接经权限检查转到直客详情。代理商客户页面和选项限制为超级管理员、BD、客服，客服列表筛选只提供本人客户涉及的有效代理商；直客状态筛选对可访问角色开放，负责人筛选仅向超级管理员开放。Dashboard 新增客户按角色进入对应列表，超级管理员的双来源合计卡不下钻到单一来源。订单卡片使用最小高度 230px。

本轮不新增 migration、依赖、环境变量或发布步骤，开发、UAT 与 Production 使用相同导航和权限语义。已在本机浏览器验证三个菜单分组的鼠标/键盘操作、桌面/窄屏及页面切换后的高亮；本机没有直客样例，直客详情与负责人权限由独立测试数据库验证。UAT/Production 均未执行本轮验收；目标环境须用实际角色账号检查直达 URL、筛选选项、详情返回/高亮、Dashboard 日期下钻及长内容卡片。正式发布前必须按发布手册备份、执行全部未发布 migration，并核对费率区间、客户转移后的订单和提成可见性、两个订单登记入口的完成时间与费率，以及角色权限；恢复仍使用已验证镜像和发布前备份。

> 发布准备基线：2026-10-07
>
> 适用仓库：`Moh114514/GN-System`
>
> 适用服务器：Ubuntu Server 24.04 LTS x86-64，地址 `192.168.0.141`
>
> 发布准备时最近已创建的 RC：`v0.5.3-rc.1`（提交 `9001f7b`）；不代表已部署或验收
>
> 发布准备时 `main`：`9001f7b`，对应正式标签 `v0.5.3`；本次下一版本目标 `v0.6.0`
>
> 服务器状态：待核验；历史记录为 UAT 已运行、Production 仅初始化，不能作为本次实际状态

本文是 GN-System 环境、发布、部署和日常运维的统一入口。第一次接触服务器时，先读
[小白运维指南](beginner-operations-guide.md)。版本标签与镜像晋级的细节见
[发布管理手册](release-management.md)，生产首次部署和灾难恢复的原则见
[生产部署与恢复](production-deployment.md)，Phase 5 业务验收见
[Phase 5 UAT 验收手册](phase-five-uat-acceptance.md)；新规划 PR1–PR6 的角色映射、迁移预检和
恢复收尾见 [PR7 UAT 迁移与发布收尾手册](pr7-uat-migration-runbook.md)。GHCR 访问不稳定时，按
[局域网离线镜像部署](offline-deployment.md)执行。

出现冲突时，按以下顺序确认事实：

1. 目标服务器的只读检查结果；
2. 当前标签对应的代码、Compose、环境模板、脚本和自动化测试；
3. 本手册及其他当前态文档；
4. 早期部署记录和历史规划。

服务器上不得为了匹配旧文档而移动当前 UAT 数据。历史方案
“生产位于 `/srv/gn-system`、UAT 位于 `/srv/gn-system/uat`”已经废弃。

## 1. 系统运行架构

GN-System 是 Laravel 模块化单体，不是微服务。UAT 和生产使用相同的不可变生产
镜像及 `compose.production.yaml`，每套环境包含六个服务：

| Compose 服务 | 职责 | 是否发布宿主端口 |
|---|---|---|
| `web` | Nginx、HTTP 跳转、HTTPS 终止、静态资源 | 是 |
| `app` | PHP-FPM 和 Laravel Web 请求 | 否 |
| `queue` | Redis 队列任务 | 否 |
| `scheduler` | Laravel Scheduler | 否 |
| `postgres` | PostgreSQL 16 主数据库 | 否 |
| `redis` | 缓存、Session 和队列 | 否 |

UAT 当前报告的容器为 `gn-system-uat-web`、`gn-system-uat-app`、
`gn-system-uat-queue`、`gn-system-uat-scheduler`、
`gn-system-uat-postgres` 和 `gn-system-uat-redis`。实际运维应使用 Compose
服务名，不依赖 Docker 自动生成的完整容器名；不同 Compose 版本可能给实例名附加
`-1`。

生产环境不运行 Vite、不挂载仓库源码，不在容器启动时生成 `APP_KEY`，也不自动执行
数据库迁移。app/web 镜像由 GitHub Actions 构建并存入 GHCR；服务器只拉取明确的
不可变版本。

## 2. 环境总览

### 2.1 环境矩阵

| 环境 | 用途 | 代码/制品来源 | 数据要求 | 当前状态 |
|---|---|---|---|---|
| 本地开发 | 编码、调试、自动化测试 | `feature/*` 源码与开发 Compose | 本地模拟或脱敏数据 | 可用 |
| GitHub CI | PR、`develop`、`main` 和标签门禁 | GitHub checkout | 独立 `gn_system_test` | 可用 |
| UAT | 业务验收和 RC 验证 | `vX.Y.Z-rc.N` 对应 GHCR 镜像 | 专用、脱敏验收数据 | 2026-12-29 用户确认服务器运行 `v0.10.0`；UAT 分环境台账/镜像 digest/健康接口本轮未单独核验 |
| Production | 正式业务运行 | `vX.Y.Z` 对应已晋级镜像 | 正式业务数据，升级时保留 | 2026-12-29 用户确认服务器运行 `v0.10.0`；分环境发布台账/备份/健康接口本轮未单独核验 |
| GHCR | 保存 app/web 不可变镜像 | 标签发布工作流 | 不保存业务数据 | 可用 |

GitHub CI 和 GHCR 是发布基础设施，不是可登录的业务环境。

### 2.2 当前服务器目录

```text
/srv/gn-system/                       UAT 根目录
├── repository/                       UAT 独立 Git checkout
├── data/
│   ├── private/                      UAT 私有业务文件
│   └── backups/                      UAT 加密备份
├── releases/                         UAT 当前版本与历史
├── tls/
│   ├── uat-fullchain.pem             UAT 证书
│   └── uat-privkey.pem               UAT 私钥
└── production/                       Production 根目录
    ├── repository/                   Production 独立 Git checkout
    ├── data/
    │   ├── private/                  Production 私有业务文件
    │   └── backups/                  Production 加密备份
    ├── releases/                     Production 当前版本与历史
    └── tls/                           Production 证书和私钥
```

同机部署不代表可以共享资源。两套环境必须保持以下内容全部独立：

- Git checkout 和 detached tag；
- `.env.uat` / `.env.production`；
- Compose project；
- HTTP/HTTPS 端口；
- PostgreSQL、Redis 命名卷；
- `APP_KEY`、数据库密码、Redis 密码、备份密码；
- 私有文件、备份和发布历史；
- TLS 证书、管理员和普通用户；
- SMTP、Sentry、钉钉等外部服务凭据。

### 2.5 历史版本记录与运维影响

以下日期记录保留各阶段当时的分支与版本状态；最新发布准备基线见本页顶部。提交和标签不能替代 UAT
或 Production 的部署、验收和数据库核对。

| 日期/版本 | 提交 | 主要变更 | 运维影响 |
|---|---|---|---|
| 2026-08-03，`v0.5.0-rc.8` | `8ab9498` | 前端界面、实时汇率查看、订单中心和受控状态回退进入最近一个 RC | 这是当前最近的已创建 RC；只能按该 annotated tag 部署，不要用后续 `main` 覆盖其验收范围 |
| 2026-08-03 | `278da6c` | 订单回收站独立为超级管理员页面，支持已删除订单查看与恢复 | 验收时确认普通用户不可读、恢复操作有权限限制和审计，不要用删除代替业务取消 |
| 2026-08-03 | `d405781`、`9c4ef4f` | 增加往期月结周期选择和历史月结入口 | UAT 必须验证历史周期边界、重复生成和不覆盖已有月结 |
| 2026-08-04 | `0971130`、`b2ab309` | 汇率失败保留旧值、历史合作资格、周期边界重建、零订单月结、批次幂等和持久化生成状态 | 涉及审核、历史月结和结算数据；UAT 需准备历史暂停/终止代理商、零订单和报价失败场景 |
| 2026-08-04 | `884f874`、`4aa35d4` | 既有月结状态回填、`unverified` 审计恢复、`not_applicable` 只读门禁 | 必须备份数据库；检查 `000100` 与独立 `000200` migration，核对回填分布和异常记录 |
| 2026-08-04，当前 `main` | `2fe5d13` | 将上述月结治理和恢复流程合入 `main` | 不得直接部署 `main`；应创建下一个递增 RC，完成 CI、镜像、UAT 和 migration 审计后再发布 |
| 2026-08-07，当前 `develop` | 工作区未发布 | 国际化 PR-A 基础设施、PR-B 日常界面、PR-C 页面及 PR-D 深层输出支持 `zh_CN`/`ko_KR` | 含 `2026_08_07_000100_add_preferred_locale_to_users_table` 至 `2026_08_07_000500_add_localized_content_to_reminders` 五个 migration；查询/看板/结算文档与失败报告、导出文件名、导入问题报告固定标签、解析任务和通知任务已完成 Locale 接入；代理商、客户、配置、审计和提醒的固定文案、默认系统名称及业务异常已完成 Locale 接入；月结、汇率报价与报表导出失败使用结构化消息，提醒模板与实例支持按当前 Locale 投影，看板缓存保存语言无关标识；未知历史自由文本保留或安全降级，语言设置页已开放韩文入口；发布前备份数据库并核对既有用户均为 `zh_CN` |
| 2026-08-14，当前 `develop` | 工作区未发布 | PR1 收敛客户与订单为代理商归属，移除直销来源、渠道分支及七工作表以外的直销配置内容 | 包含不可逆的 `2026_08_14_000100_remove_direct_sales_business` forward migration；UAT/Production 发布前必须备份，并只读核对直销记录和缺少代理商归属的记录均为 0；迁移发现异常会中止，不能用旧镜像回退替代数据恢复 |
| 2026-08-14，当前 `develop` | 工作区未发布 | PR1–PR6 已加入：客户/订单归属收敛、客户状态树、提醒 UI 紧凑化、指定节假日客服提醒、Dashboard 数据下钻及自然月月结生成 | PR1 含不可逆 migration，PR6 新增 `2026_08_14_000200_add_generation_day_to_settlement_configurations`；发布前按完整门禁执行，备份并核对 PR1/PR6 数据前置条件；UAT/Production 需人工验收状态树、提醒页面、指定日期规则、Dashboard 日期范围跳转和月结生成时间 |
| 2026-08-17，当前 `develop` | 工作区未发布 | PR7 让月结中心默认展示最新已生成周期并支持周期切换，历史归档改用业务日期重叠查询；已结清详情保留文档下载，历史 `paid`/`reconciled` 月结可在只读详情按需生成并下载 Word/PDF | 不新增 migration；UAT 需核对周期下拉、业务日期边界、已结清详情文档下载及历史文档生成后状态不变；本机结果不能替代目标环境验证 |
| 2026-08-30，`feature/business-groups-and-roles` 工作区 | 工作区未发布 | 修复财务单据 BD 调整金额重复计算；PDF 改用构建时合并的 CJK TrueType 字体、`truetype` 声明和 table 布局；规则配置 UI 改为响应式 12 栏；新增金额回归与 `pdftotext` 文本 smoke test | 不新增 migration、Composer 依赖或环境变量；Docker app 镜像新增字体构建包和 `poppler-utils`，UAT/Production 发布前必须重建并核对镜像中的字体路径、字符 smoke test 及月结/BD 中韩文输出；本机结果不能替代目标环境验证 |
| 2026-09-07，`feature/institution-sales-drilldown` 工作区 | 工作区未发布 | 机构月度销售额总表补全零订单启用机构，并新增机构销售详情下钻、代理商贡献和订单明细 | 不新增 migration、依赖或环境变量；仅完成本地定向测试，未合入 `develop`，未创建 RC、部署或执行 UAT/Production 人工验收；发布前仍按完整门禁和正常 RC 流程核对 |
| 2026-09-28，`codex/direct-customer-follow-up`，PR #41 | Open，未合入 `develop` | 两轮审查修复：订单财务按来源标记；直客历史提成只向历史负责人和超级管理员显示；两个订单完成入口统一使用 `BusinessClock`；费率 migration 移除 `btree_gist` 扩展创建 | 本地完整门禁通过（486 项测试/3022 断言、PHPStan 527 文件、Pint 627 文件、47 个 Markdown/10 个 ADR）且 Vite 构建成功（597 模块）；UAT/Production migration、备份、抽样与人工验收仍待执行 |
| 2026-09-10，`feature/pr1-order-registration` 工作区 | 工作区未发布 | 方案 PR1 增加客户已到院后的订单一单多项目手工登记、沟通截图/结算小票私有凭证及按客户权限下载；机构 Excel 回传继续保留 | 新增 `2026_09_10_000100_create_order_evidence_files.php` migration 和私有加密文件；发布前必须备份数据库与 `storage/app/private`，按 RC 流程执行 migration，并在 UAT 核对凭证权限、日期/到院校验、事务回滚和订单明细；本机结果不能替代 UAT/Production 验收 |
| 2026-09-10，`feature/pr1-order-registration` 工作区 | 工作区未发布 | 方案 PR2 将机构 Excel 模板升级为 v2，保留隐藏客户元数据，预填 `arrived_at` 日期，并在回传时强制校验客户已到院及日期一致 | 不新增 migration、依赖或环境变量；仅完成本地自动化验证，未合入 `develop`、创建 RC 或部署；UAT 需核对 v2 可见字段、隐藏元数据签名、日期篡改拒绝、数量/金额解析和旧字段不再出现在模板中 |
| 2026-09-10，`feature/pr1-order-registration` 工作区 | 工作区未发布 | 方案 PR3 完善机构月度销售额 PDF，读取订单项目明细并支持单机构/全部机构分组 | 不新增 migration、依赖或环境变量；仅完成本地自动化验证，未合入 `develop`、创建 RC 或部署；UAT 需核对机构主题标签、订单/客户/项目明细、机构分组、小计、权限范围和中韩文字体 |
| 2026-09-14，`feature/pr1-order-registration` 工作区 | 工作区未发布 | 方案 PR4 客户工作台迁移及 PR5 机构营收看板、客户移交通知与审查修复 | 不新增 migration、依赖或环境变量；PR5 机构营收复用机构月度销售正式口径并固定下钻当前自然月，Excel 回传与手工登记统一要求沟通截图和结算小票，审批完成通知不发送给操作 BD；仅完成本地自动化验证，未合入 `develop`、创建 RC 或部署；UAT 需核对机构范围、零营收活动机构、当前月下钻、BD/客服通知对象、钉钉队列投递、审批人不自收通知和凭证拒绝路径 |
| 2026-08-24，`feature/business-groups-and-roles` | 工作区未发布 | 新规划 PR1 增加用户角色兼容回填、业务组/成员有效期历史、代理商业务组有效期历史及配置管理；新增 `2026_08_21_000100_add_roles_business_groups_and_agent_assignments` migration；2026-08-26 补齐开放式成员/代理商归属结束操作、未来转组候选、BusinessClock 统一和排他约束冲突业务化 | 仅完成本地开发和自动化验证，未合入 `develop`，未部署 UAT/Production。正式发布前必须备份数据库，按 RC 流程运行 migration，并人工核对角色、业务组成员、归属结束/未来转组、代理商归属和未归属完整性；本机结果不能替代目标环境验收 |
| 2026-08-24，`feature/business-groups-and-roles` | 工作区未发布 | 新规划 PR7 完成 README、架构/模块文档、替代 ADR、UAT 角色映射、只读预检、备份迁移、抽样及回退/恢复手册；建议 `v0.6.0-rc.1` | 未处理 `develop`/`main` 分叉，未创建 RC，未推送、部署或执行 UAT/Production migration；发布前必须按 PR7 手册完成完整门禁、备份、映射、迁移和人工验收 |

实际运行版本必须用目标环境的 Compose 服务、容器镜像 ID 和目标制品共同核验。`releases/current` 和
`history.tsv` 记录上次发布流程写入的版本，不能单独证明运行镜像或业务验收结果；离线候选待验阶段可能与
运行版本不同。本地 Git 日志也不能证明目标环境已经升级。下方早期实施说明保留当时语境，最新状态见本文顶部。

新规划 PR1 的本地分支包含角色和归属历史 migration，当前只在开发 Compose 的隔离
测试数据库中验证。不得直接在 UAT/Production 手工建表或执行未审阅的 SQL；发布时
必须先完成备份、RC 门禁和 migration 预检查，再按本手册的不可变版本流程执行。该
migration 会启用 PostgreSQL `btree_gist` 扩展并创建日期重叠约束，目标环境需要确认
数据库账号具备相应扩展/约束权限。回退前必须备份，并确认可以接受删除 PR1 新增结构
及其归属历史数据。

国际化 PR-A、PR-B、PR-C 及 PR-D，以及规划 PR1–PR5 当前只在工作区完成，尚未发布到 UAT 或 Production。发布该变更时，
需先完成完整本地门禁，再按正常 RC 流程部署；migration 会为既有用户提供 `zh_CN` 默认值。
本机测试通过不代表 UAT 或 Production 已完成语言切换、缓存清理或数据库验收；发布前需执行至 `000500` 的全部 migration，并抽查导入失败批次、月结失败、报表导出失败、系统提醒模板/历史提醒的结构化消息及韩文语言设置入口。`000400` 和 `000500` 仅增加可空字段并保留旧文本列，旧镜像仍可读取旧字段；回退 migration 会删除新结构化元数据，因此回退前必须备份，并确认可以接受失去新增的韩文投影信息。

PR4 的指定节假日提醒复用现有 `reminder_rules` 表和每分钟 Scheduler，不需要数据库 migration、第三方节假日 API 或新的客服权限体系。发布前在 UAT 配置两条连续日期规则，核对 `date`/`time`、客户范围、客户负责人分配、重复扫描幂等和停用规则；生产发布仍需按 RC 流程执行，不能以本机测试替代人工验收。

## 方案 PR1 订单登记基础（2026-09-10）

当前 `feature/pr1-order-registration` 只在本机开发 Compose 测试数据库完成验证，尚未合入
`develop`、创建 RC、部署或执行 UAT/Production migration。该版本新增
`2026_09_10_000100_create_order_evidence_files.php`，建立订单凭证元数据表；凭证内容写入
`storage/app/private` 的加密文件，不得放入公开 Web 根目录或手工复制到服务器公开目录。

发布前必须按环境分别备份数据库和私有文件存储，使用不可变 RC 由发布脚本执行 migration、清理缓存、
启动应用并重启相关 Worker/Scheduler。UAT 至少核对：客户未到院或到院日期不一致时拒绝登记；一单多项目
金额与明细合计一致；沟通截图或结算小票合计至少一份且可多文件；客服只能下载本人客户凭证，BD/管理员遵循
现有范围；凭证重复、事务失败和下载权限失败不产生可见的半成品订单。不得手工建表、上传明文凭证或
直接删除 `order_evidence_files`；回退必须走标准版本回退并使用已验证备份，避免丢失凭证元数据与私有文件。

## 方案 PR2 机构表单 v2（2026-09-10）

当前工作区已将机构 Excel 模板升级为 v2。机构可见列只有客户姓名、消费日期、项目、数量、金额（KRW）
和业务备注；客户编号、客户 ID、机构、表单 UUID 等仍在隐藏的 `__GN_META` 中，并继续使用 HMAC
签名校验。模板下载时预填客户姓名和客户 `arrived_at` 日期，上传时要求客户处于“已到院”，且每条项目
消费日期与该日期一致；数量和金额会转换为订单明细的单价/金额快照并执行一致性校验。

本次不新增 migration、依赖或环境变量。当前只在本机开发 Compose 测试数据库通过自动化测试，未合入
`develop`、创建 RC、部署或执行 UAT/Production 验收。UAT 应使用新下载的 v2 模板检查旧的客户编号、
规格、单价列不存在，隐藏元数据不可见但仍可校验；修改客户、到院日期、表头或签名时必须拒绝，合法多行
项目应生成一张订单和多条明细。发布仍按标准 RC 流程升级 app、queue 和 scheduler，不能让机构继续使用
旧 v1 表单。

## 方案 PR3 机构月度销售额 PDF（2026-09-10）

当前工作区只调整机构月度销售额的 PDF 内容，页面、筛选、机构详情和 XLSX 汇总保持原有行为。PDF 的明细从
Order 报表契约读取 `order_items`，单机构文件展示消费日期、订单号、客户姓名、项目、数量、金额和业务备注；
全部机构文件按机构分段，并为每个机构展示客户数、有效订单数和机构小计。PDF 顶部主题标签为“机构”，不再出现
“机构筛选”，也不使用通用财务单据的“对象”标签。

本次只增加报表 DTO、读取契约和通用 PDF 可选分组能力，没有新增 migration、依赖或环境变量。发布到 UAT 前应按
标准 RC 流程升级 app，并抽查单机构、多机构、零订单机构、权限范围、订单多项目、客户姓名、金额合计、中文/韩文和
`pdftotext` 文本结果；本机结果不能替代 UAT/Production 验收。

## 方案 PR4 客户工作台迁移（2026-09-14）

当前工作区已把 Dashboard 的客户运营内容迁移到客户管理页顶部。页面通过独立的
`CustomerOverview` Livewire 子组件和 `CustomerOverviewService` 展示待跟进、今日待办、客户生命周期和最近客户；
客户筛选、批量移交和分页仍由 `CustomerList` 负责。Dashboard 不再返回
`pending_reminders`、`today_tasks`、`lifecycle` 和 `recent_customers`，并已停止对应的聚合查询；缓存键从 v4
升级为 v5。客户工作台的读取仍通过 Application Contract，并沿用 Customer Service 当前有效范围、BD 业务组范围和
超级管理员全局范围。

本次不新增 migration、Composer/NPM 依赖或环境变量。已在本机 Docker Compose 测试库通过客户生命周期、Dashboard、
报表配置、模块边界、本地化检查、完整 `composer ci:check` 和 `npm run build`。PR4 尚未合入 `develop`、创建 RC、部署
或执行 UAT/Production 验收。发布前应按标准 RC 流程同时升级 app、queue、scheduler，并用客服、BD、超级管理员三种
身份检查工作台数据范围、待跟进数量、今日待办、生命周期、最近客户和 Dashboard 客户面板确实消失；回退使用上一
个不可变 RC，不直接修改数据库。

## 方案 PR5 机构营收图与 BD 通知（2026-09-14）

Dashboard 现在显示业务时钟当前自然月的机构销售横向对比条，统计复用机构月度销售的 `completed`、`active`、`occurred_on` 正式口径，并显示占当月机构销售总额比例。机构条目链接到该自然月的现有机构月度销售总览和详情；超级管理员还会看到当月零营收的活动机构。机构销售详情仍由原有 `agent.read` 权限和报表范围控制，PR5 没有新增分析页面。

客户移交申请会通过客户当前有效的机构/业务归属找到对应 BD，并写入 BD 的站内通知；如果用户绑定有效 DingTalk `user_id` 或 `mobile`，同时创建现有 `notification_deliveries` 记录并通过 Queue after-commit 投递钉钉。BD 驳回时通知原客服，批准、直接移交和批量移交完成后通知原负责人及新负责人，不向执行审批的 BD 发送动态钉钉提醒。动态通知复用现有幂等事件键，不向无关业务组广播。客户详情和机构回传中心的 Excel 回传均要求沟通截图与结算小票合计至少一份。

本次不新增 migration、Composer/NPM 依赖或环境变量。当前已在本机 Docker Compose 测试库通过 Dashboard、机构销售、客户移交、通知配置定向测试；PR5 尚未合入 `develop`、创建 RC、部署或执行 UAT/Production 验收。发布前应按标准 RC 流程同时升级 app、queue、scheduler，并在 UAT 使用客服、BD、超级管理员分别核对机构营收范围、零营收活动机构、总览/详情下钻、BD 申请通知、客服审批结果通知、DingTalk 绑定与失败重试；本机结果不能替代真实钉钉凭据和目标环境验收。

### 2.3 UAT 当前状态

| 项目 | 当前值 |
|---|---|
| 根目录 | `/srv/gn-system` |
| 仓库目录 | `/srv/gn-system/repository` |
| 环境文件 | `/srv/gn-system/repository/.env.uat` |
| Compose project | `gn-system-uat` |
| 数据库 | `gn_system_uat` |
| PostgreSQL volume | `gn-system-uat_postgres-data` |
| Redis volume | `gn-system-uat_redis-data` |
| HTTPS | `https://gncrm-uat.local:8443` |
| HTTP | `http://gncrm-uat.local:8080` |
| 监听 | `192.168.0.141:8080`、`192.168.0.141:8443` |
| 证书 | `/srv/gn-system/tls/uat-fullchain.pem` |
| 私钥 | `/srv/gn-system/tls/uat-privkey.pem` |
| 备份 | `/srv/gn-system/data/backups` |
| 当前服务状态 | 2026-12-29 用户确认服务器运行 `v0.10.0`；UAT 仓库 detached 标签、`.env.uat` `RELEASE_TAG`、发布台账 `current`、镜像 digest 与健康接口本轮未单独核验。此前 2026-12-16 只读核验为 `v0.9.1-rc.1`（历史记录） |

Windows 客户端的 hosts 记录为：

```text
192.168.0.141 gncrm-uat.local
```

### 2.4 Production 计划状态

| 项目 | 计划值 |
|---|---|
| 根目录 | `/srv/gn-system/production` |
| 仓库目录 | `/srv/gn-system/production/repository` |
| 环境文件 | `/srv/gn-system/production/repository/.env.production` |
| Compose project | `gn-system-production` |
| 数据库 | `gn_system` |
| PostgreSQL volume | `gn-system-production_postgres-data` |
| Redis volume | `gn-system-production_redis-data` |
| HTTPS | `https://192.168.0.141` |
| HTTP/HTTPS 端口 | `80` / `443` |
| 监听地址 | `192.168.0.141` |
| 备份 | `/srv/gn-system/production/data/backups` |
| 当前状态 | 2026-12-29 用户确认服务器运行 `v0.10.0`；Production 镜像 digest、仓库 detached 标签、`.env.production` `RELEASE_TAG`、发布台账、备份与健康接口本轮未单独核验。此前 2026-12-16 只读核验为 `v0.9.1`（历史记录） |

Production 规范地址使用 IP `192.168.0.141`，因此 TLS 证书必须包含
`IP:192.168.0.141` SAN。若客户端还要使用 `gncrm.local` 别名，证书还须包含
`DNS:gncrm.local`，并配置相应内网解析。首次部署前应将证书和私钥安装到
`/srv/gn-system/production/tls/fullchain.pem` 和
`/srv/gn-system/production/tls/privkey.pem`，然后核对证书 SAN、有效期和客户端
信任。Production 必须全新初始化数据库，不复制或迁移 UAT 数据，首个管理员也要
重新创建。

## 3. 环境变量规范

`.env.uat` 和 `.env.production` 被 Git 忽略，只存在于各自仓库目录。权限必须是
`0600`；真实值还要保存在密码管理器或离线恢复材料中。

### 3.1 UAT 必须值

```dotenv
COMPOSE_PROJECT_NAME=gn-system-uat
PRODUCTION_ENV_FILE=.env.uat
RELEASE_STATE_PATH=/srv/gn-system/releases

APP_NAME="GN-System CRM UAT"
APP_ENV=production
APP_DEPLOYMENT_ENV=uat
APP_TIME_TRAVEL_ENABLED=true
APP_DEBUG=false
APP_URL=https://gncrm-uat.local:8443

DB_DATABASE=gn_system_uat
DB_USERNAME=gn_system_uat

PRIVATE_DATA_PATH=/srv/gn-system/data/private
BACKUP_DATA_PATH=/srv/gn-system/data/backups
TLS_CERT_PATH=/srv/gn-system/tls/uat-fullchain.pem
TLS_KEY_PATH=/srv/gn-system/tls/uat-privkey.pem

LAN_BIND_ADDRESS=192.168.0.141
HTTP_PORT=8080
HTTPS_PORT=8443
EXTERNAL_HTTPS_PORT_SUFFIX=:8443

OFFSITE_BACKUP_MONITOR_ENABLED=false
SENTRY_ENVIRONMENT=uat
DINGTALK_ENABLED=false
```

UAT 的 `APP_ENV=production` 表示 Laravel 使用生产运行模式，不表示该环境是正式
业务 Production。业务环境由目录、Compose project、URL、数据、凭据和版本类型共同
区分。

### 3.2 Production 必须值

```dotenv
COMPOSE_PROJECT_NAME=gn-system-production
PRODUCTION_ENV_FILE=.env.production
RELEASE_STATE_PATH=/srv/gn-system/production/releases

APP_NAME="GN-System CRM"
APP_ENV=production
APP_DEPLOYMENT_ENV=production
APP_TIME_TRAVEL_ENABLED=false
APP_DEBUG=false
APP_URL=https://192.168.0.141

DB_DATABASE=gn_system
DB_USERNAME=gn_system

PRIVATE_DATA_PATH=/srv/gn-system/production/data/private
BACKUP_DATA_PATH=/srv/gn-system/production/data/backups
TLS_CERT_PATH=/srv/gn-system/production/tls/fullchain.pem
TLS_KEY_PATH=/srv/gn-system/production/tls/privkey.pem

LAN_BIND_ADDRESS=192.168.0.141
HTTP_PORT=80
HTTPS_PORT=443
EXTERNAL_HTTPS_PORT_SUFFIX=

OFFSITE_BACKUP_MONITOR_ENABLED=true
```

### 3.3 开发和 UAT 业务时间模拟

部署包含 `2026_08_20_000200_create_business_clock_states_table` migration；UAT 和
Production 发布前都必须确认该 migration 已由标准发布流程执行。Production 即使存在历史
状态行，也会因部署角色禁用而不读取。

业务时间模拟只允许在本地开发、开发环境和 UAT 使用。正式生产必须设置
`APP_DEPLOYMENT_ENV=production` 和 `APP_TIME_TRAVEL_ENABLED=false`；代码还会按
`APP_DEPLOYMENT_ENV` 再次阻断生产，即使误把开关改为 `true` 也不会注册入口或读取
模拟时间。UAT 虽然保留 `APP_ENV=production` 的 Laravel 运行模式，但必须使用独立的
`APP_DEPLOYMENT_ENV=uat`，不能用 `APP_ENV` 判断是否为正式生产。

启用后，超级管理员可从“配置中心 → 系统测试 → 时间模拟”设置时间、使用快捷调整或
恢复真实时间。模拟值保存在 PostgreSQL 的 `business_clock_states` 单行状态表，供 Web、Queue 和 Scheduler 共享；页面顶部会持续显示
警告。不要修改 Ubuntu 或 Docker 的系统时间，也不要使用 `Carbon::setTestNow()` 改变全局
时间。该功能只影响月结、提醒、客户生命周期和其他已接入的业务日期判断；备份、心跳、日志、
审计、Session、登录、文件清理、健康检查和 TTL 等运维时间仍使用真实时间。

“设置并立即执行”会按选择触发 `app:generate-settlements`、
`app:materialize-reminders` 和 `app:dispatch-reminder-notifications`。其中月结明细和
通知可能通过队列异步完成，操作后应检查 Queue/Scheduler 状态和业务结果。部署、回退或
验收结束前应确认状态已恢复为“真实时间”；若非生产环境发现遗留模拟状态，优先通过页面
恢复；不要清空 PostgreSQL/Redis 或修改生产数据来处理状态。

### 3.4 开发和 UAT 用户身份模拟

用户身份模拟是 Auth 模块的请求级测试能力，只允许部署角色为 `local`、`development`、`testing`
或 `uat` 且 `APP_IMPERSONATION_ENABLED=true` 时使用。UAT 保持 `APP_ENV=production` 的强化运行模式，
必须依赖 `APP_DEPLOYMENT_ENV=uat` 判断可用性；Production 即使误把开关设为 `true`，代码仍按
`APP_DEPLOYMENT_ENV=production` 硬关闭。三套环境的模板值分别由 `.env.example`、`.env.uat.example`
和 `.env.production.example` 提供，服务器环境文件仍只能按发布手册在目标目录维护。

超级管理员从顶部“测试身份”菜单选择启用且已接受邀请的 BD/客服用户后，系统在当前请求中用
`Auth::setUser()` 设置有效身份；浏览器会话仍保留真实超级管理员，业务范围继续由目标用户的
`UserRole`、业务组成员关系和代理商归属解析。页面顶部持续显示红色模拟告警，退出模拟会清除会话键并恢复
真实账号。目标账号停用、邀请未完成、目标为超级管理员、真实管理员失效或登出时，模拟状态不能继续使用。

开始和结束模拟会写入 `auth-impersonation` 审计记录，其中 `causer_id` 和 `real_user_id` 是真实管理员，
`target_user_id`/`target_role` 是有效测试身份。该功能不修改 `users.role`、`users.is_super_admin` 或业务组
数据，也不需要 migration。发布到 UAT 后，需人工核验 BD/客服菜单、业务组数据范围、配置中心拒绝访问、退出
恢复和登出清理；本机测试结果不能表述为 UAT 或 Production 已验证。发生异常时先退出模拟或重新登录，
不要直接修改用户表或清空 Session/数据库。

### 3.5 月结自动汇率

月结详情页会按 `SETTLEMENT_EXCHANGE_RATE_PROVIDER` 调用接口盒子汇率服务，成功后预填六位
小数的 CNY → KRW 汇率；审核人仍可手工覆盖。该服务按文章说明每日更新，并非严格实时，页面
应展示报价时间。报价不可用时必须明确提示；已有旧汇率时刷新失败必须标记为“保留旧汇率”，不得显示为成功报价，人工汇率仍可继续审核。UAT 和 Production 必须
分别确认网络出口、服务配额和报价方向。

```dotenv
SETTLEMENT_EXCHANGE_RATE_ENABLED=true
SETTLEMENT_EXCHANGE_RATE_PROVIDER=api_hz
SETTLEMENT_EXCHANGE_RATE_URL=https://cn.apihz.cn/api/jinrong/huilv.php
SETTLEMENT_EXCHANGE_RATE_ID=<接口盒子个人ID>
SETTLEMENT_EXCHANGE_RATE_KEY=<接口盒子个人Key>
SETTLEMENT_EXCHANGE_RATE_TIMEOUT=10
```

请求固定使用 `from=CNY`、`to=KRW`、`money=1`，成功响应需包含 `code=200` 和 `rate`；
`uptime` 作为报价时间保存。ID/Key 只能写入各环境未提交的 `.env`，不得放入仓库。服务不可用时
不要把旧值伪装成实时值；应在页面人工输入并在月结审计中保留人工覆盖标记。

月结中心的“往期月结”可选择最近已关闭的历史周期生成批次。节点按相邻历史配置边界计算，配置切换期间的过渡周期不得被跳过或重叠；参与代理商按周期内合作起止日期判断，不能用当前状态替代历史资格。
如果该周期已有批次，系统保持幂等并返回原批次，同时明确区分新建、处理中、已完成和部分失败，不覆盖已有明细、审核状态或结算文档。

PR6 的新配置使用 `settlement_configurations.generation_day=5`，统计周期固定为自然月，
每月 5 日指定时间生成上一个自然月。Scheduler 仍每分钟运行，但生成日和时间之前不生成；
生成窗口内恢复时补偿缺失周期。旧配置的 `generation_day` 为空，仍使用 `boundary_day`
重建历史周期；不得直接把旧 `boundary_day` 改成 5。

PR7 的月结中心默认展示最新已生成周期，顶部下拉可切换其他已生成周期，避免首页同时堆叠所有批次。
历史月结归档使用业务日期起止，并按 `period_start <= businessTo AND period_end >= businessFrom` 判断周期重叠，
不读取 `created_at`、`generated_at` 或 `reviewed_at` 作为查询依据。已结清详情必须继续显示并允许下载审核时生成的 Word/PDF 文档；历史 `paid`/`reconciled` 月结在 `generation_status=not_applicable` 时可从只读详情按需生成并下载相同格式文档，生成不改变历史状态。

当前正式财务单据导出使用统一模板：月结结算单可下载 Word/XLSX/PDF，BD 季度提成在选择具体 BD 后可下载
XLSX/PDF。导出模板固定标题、元数据、主金额、明细、汇总、备注、货币符号、A4 打印属性和重复表头；
月结和季度导出均复用已保存服务结果，不在导出层重新计算金额。BD 下载接口再次执行角色与 BD 范围校验，
不能以修改前端参数绕过授权。季度导出不虚构现有服务未提供的“未分配金额”字段。

失败批次详情只读取代理商基础身份信息，即使当月资格或政策等级异常，也必须能够打开详情并生成报告；代理商已删除时保留原始 ID 并显示“未知/代理商不存在或已删除”。每次 XLSX 报告使用独立临时文件，下载完成后由响应清理，避免并发下载互相覆盖。一次操作产生的业务规则错误使用红色 Toast，持续阻断状态仍使用页面顶部横幅。

2026-08-04 修复分支已核对本手册涉及的服务器目录、Compose 项目、环境文件、数据库结构、migration、发布、回退和备份流程：本次只改变应用代码与前端交互，不新增 migration、依赖、环境变量或服务器操作；UAT 发布前仍须按第 12 节完成完整门禁，并补验失败详情降级、连续下载和 Toast/横幅行为。

#### 3.3.1 既有月结生成状态迁移

`2026_08_04_000100_add_settlement_generation_state` 不只是新增字段，还会为既有
`settlements` 回填生成状态和真实明细数量：

- 能从系统生成快照、明细、结算文档或有效已完成批次确认的记录标记为 `generated`；零订单但有系统生成快照的记录保留 `item_count=0`，仍可审核；
- `historical_import`/`demo_data` 或带导入批次的历史记录标记为 `not_applicable`，不把导入数据误当成新月结生成；
- 无法可靠确认来源的记录标记为 `unverified`，详情页禁止直接审核。超级管理员必须填写核验依据后选择“核验为历史导入”或“创建恢复批次并重新生成”；两种操作都会记录操作人、修改前后状态和 IP。普通用户和直接调用生成器都不能把 `unverified` 静默改成 `generated`；
- 只有 `pending`/`unverified` 且有有效批次的待审核/已驳回记录可以按生成流程重新生成；已生成且状态为 `pending_review`/`rejected` 的月结如果检测到订单源数据变化，可由管理员填写原因后刷新明细，刷新会同步原批次汇总并记录新增/移除订单审计；`approved`/`settled` 必须先受控回退，`paid`/`reconciled`/`not_applicable` 不允许更正、刷新或重新生成月结明细，但历史 `paid`/`reconciled` 且 `generation_status=not_applicable` 的记录允许单独生成 Word/PDF 文档。

月结中心不再直接展示未关联批次的历史月结；历史归档入口支持周期、代理商、状态、关键词筛选和分页。历史明细只保留快照展示，存在的订单可跳转详情，已删除订单显示为已归档订单。月结明细中的消费、项目名、日期、费率和推广费仍以 `settlement_items.rule_snapshot` 为准。

该功能由 `2026_08_04_000200_backfill_settlement_generation_state` 独立执行回填。
部署前必须在 UAT 和 Production 分别核对：

```sql
select migration, batch
from migrations
where migration = '2026_08_04_000100_add_settlement_generation_state';
```

如果 `000100` 已经执行，仍必须确认 `000200` 已执行；不能通过重新部署同一个 migration 文件期待旧代码重新运行回填。

在 UAT 或 Production 执行该版本前，必须先完成目标数据库备份并记录备份文件、数据库名、版本、执行人和时间；迁移后核对 `generation_status` 分布、`item_count` 与
`settlement_items` 实际数量一致，并抽查待审核、已驳回、已通过、已结清、零订单和历史导入记录。
如果存在 `unverified`，不得以“迁移成功”作为业务验收通过，必须完成逐条核验或按批准的恢复方案处理。

#### 3.3.2 PR1 客户与订单归属收敛迁移

`2026_08_14_000100_remove_direct_sales_business` 会从当前业务模型移除直销来源和订单渠道字段，
删除 `direct_sales_sources` 表，并将客户 `source_agent_id` 与订单 `agent_id` 设为非空。该迁移只允许
通过明确版本的发布脚本执行，不得在服务器直接修改表或手工删除直销数据。

在 UAT 和 Production 执行该历史迁移前，必须完成数据库备份并记录数据库名、备份文件、版本、执行人
和时间。只有 `migrations` 中尚无该迁移且旧 schema 仍包含原始直销列时，才执行前两项旧 schema 检查；
迁移已记录为 `Ran` 后，这些列会被删除，禁止再运行旧列查询或把“列不存在”记为 0。当前 schema 应按
现有 `source_type` 区分代理商和直客数据；仅代理商客户/订单需要代理商外键。不要用全表 `source_agent_id`
或 `agent_id` 非空作为当前业务模型的通用校验：

```sql
select count(*) from customers
where original_channel = 'direct' or source_direct_sales_id is not null;

select count(*) from orders
where channel = 'direct' or direct_sales_source_id is not null;

select count(*) from customers where source_agent_id is null;
select count(*) from orders where agent_id is null;
```

该 SQL 仅适用于迁移前 schema。当前 schema 的代理商归属检查应限定 `source_type = 'agent'`；在迁移后的
数据库中先确认对应约束和 migration 状态，再执行适用于当前版本的订单和客户预检。迁移会再次校验旧 schema
的直销残留；不要为已迁移的数据库重复执行过期 SQL。

任一计数不为 0 时必须停止发布，先完成经过批准的数据核验与处理；迁移本身会再次检查并中止，不能通过
删除测试、绕过迁移或写入默认代理商掩盖问题。迁移成功后核对 `migrations` 记录、客户/订单页面、导入
模板和报表看板；该迁移的 `down()` 明确不可用，若新版本已执行且必须恢复，只能停止写入并按第 13.3 节
从发布前备份恢复，不能只切回旧镜像。

### 3.6 密钥与外部服务

以下值必须在两套环境分别生成，不能从 UAT 复制到 Production：

- `APP_KEY`；
- `DB_PASSWORD`；
- `REDIS_PASSWORD`；
- `BACKUP_ARCHIVE_PASSWORD`；
- SMTP 凭据；
- Sentry DSN；
- 钉钉 Webhook 和 Secret。

生成 Laravel 所需的 32 字节 base64 密钥时，可以在安全终端执行：

```bash
printf 'base64:%s\n' "$(openssl rand -base64 32)"
```

将整行结果写入 `APP_KEY`。不能只给已有的随机字符串手工添加 `base64:` 前缀。
随机密码可使用：

```bash
openssl rand -base64 48
```

命令输出是敏感信息，不能粘贴到 Issue、PR、聊天记录或 shell 脚本中。

## 4. 从开发到生产的唯一工作流

```text
feature/*
  → PR 和完整 CI
develop
  → 发布 PR 和完整 CI
main
  → annotated RC 标签 vX.Y.Z-rc.N
GitHub Actions
  → 构建并推送 app/web RC 镜像
UAT
  → 人工验收并记录证据
同一提交的正式标签 vX.Y.Z
  → 按原 digest 晋级已验收 RC 镜像
Production
```

### 4.1 分支职责

- `feature/<topic>`：从最新 `develop` 建立的一项独立变更；
- `develop`：日常集成基线；
- `main`：可创建发布标签的稳定代码基线；
- `vX.Y.Z-rc.N`：不可变 UAT 候选；
- `vX.Y.Z`：与已验收 RC 指向同一提交的正式版本。

不得把未完成的活动分支直接合入发布；不得从 `develop` 直接创建 RC；不得把
`latest` 部署到任何服务器。

### 4.2 为什么正式版本不重新构建

RC 标签会执行完整质量门禁并构建 app/web 镜像。UAT 验收的是这些确定的镜像。
正式标签只把同一提交上最新、已验收 RC 的镜像按原 digest 晋级为稳定标签。如果
重新构建，即使源码相同，依赖或构建环境也可能变化，生产运行的就不再是 UAT 验收
过的制品。

## 5. 本地开发与合并

### 5.1 建立功能分支

```bash
git fetch --prune origin
git switch develop
git pull --ff-only origin develop
git status --short
git switch -c feature/<topic>
```

开始前必须确认工作区中没有其他任务的改动。开发环境使用 `compose.yaml` 和 `.env`，
不能拿服务器 `.env.uat` 或 `.env.production` 运行。

### 5.2 启动与验证

Windows PowerShell：

```powershell
Copy-Item .env.example .env
Copy-Item .env.testing.example .env.testing
docker compose build app
docker compose up -d postgres redis
docker compose run --rm app php artisan migrate --force --no-interaction
docker compose run --rm app php artisan optimize:clear --no-interaction
docker compose up -d --remove-orphans
docker compose ps
docker compose exec app composer ci:check
docker compose exec vite npm run build
```

每次拉取新的代码或镜像都必须先完成 migration 和 `optimize:clear`，再打开业务页面或进行
验收。不能只执行 `docker compose up` 就假设数据库已经同步；如果 migration 失败，必须停止
验收并先处理数据库问题。开发环境的 Queue 使用 `queue:listen`，让修改后的 Provider 和依赖
在下一次任务执行时重新加载；UAT/Production 的 Queue 使用 `queue:work`，因此
`deploy/deploy.sh` 在 migration、`optimize:clear` 和启动服务后还会执行 `queue:restart`。
完整顺序是“更新 Git/镜像 → migration → optimize:clear → 启动应用 → 重启 Worker → 健康检查”，
禁止直接替换正在运行的代码。

只修改文档时至少运行：

```powershell
docker compose exec app composer docs:check
```

如果容器不可用但本机已有 PHP 和 Composer，可以运行等价命令：

```bash
composer docs:check
```

交付时必须写明实际运行了哪条命令，不能把本地检查表述为 UAT 或 Production 已验证。

### 5.3 提交和 PR

```bash
git status --short
git diff
git add <本次任务的明确文件>
git diff --cached
git commit -m "<简短变更说明>"
git push -u origin feature/<topic>
```

功能 PR 目标为 `develop`。准备发布时另建 `develop → main` PR。两个阶段都要等待
GitHub Actions 完整通过；CI 失败必须在分支修复，不能跳过检查或降低规则。

## 6. 创建和晋级版本

以下命令在开发电脑执行，不在服务器执行。示例版本只是格式示范，使用前必须替换为
本次真实版本。

### 6.1 创建 RC

以下演示的版本仅作示例，请以实际版本为准
```bash
git fetch --tags --prune origin
git switch main
git pull --ff-only origin main
test -z "$(git status --porcelain)"
test "$(git rev-parse HEAD)" = "$(git rev-parse origin/main)"

$RC_TAG="v0.5.0-rc.11"
test -z "$(git tag --list "${RC_TAG}")"
git tag -a "${RC_TAG}" -m "GN-System ${RC_TAG} UAT"
git push origin "${RC_TAG}"
```

等待 `release production images` 成功，再检查：

```bash
docker buildx imagetools inspect \
  "ghcr.io/moh114514/gn-system-app:${RC_TAG}"
docker buildx imagetools inspect \
  "ghcr.io/moh114514/gn-system-web:${RC_TAG}"
```

失败的 RC 标签不能删除、移动或复用。修复代码后发布下一个递增 RC。

### 6.2 UAT 通过后创建正式版本

```bash
git fetch --tags --prune origin
git switch main
git pull --ff-only origin main

RC_TAG=v0.5.0-rc.11
STABLE_TAG=v0.5.0
test "$(git rev-parse HEAD)" = "$(git rev-list -n 1 "${RC_TAG}")"
test -z "$(git tag --list "${STABLE_TAG}")"
git tag -a "${STABLE_TAG}" -m "GN-System ${STABLE_TAG}"
git push origin "${STABLE_TAG}"
```

正式标签工作流成功后，检查正式 app/web 镜像 digest 与已验收 RC 一致，再安排
Production 维护窗口。

## 7. 服务器通用准备

### 7.1 必需软件和主机状态

```bash
timedatectl
git --version
docker --version
docker compose version
curl --version
rsync --version
mountpoint --version
sudo systemctl is-enabled docker
sudo systemctl is-active docker
```

服务器时区应为 `Asia/Shanghai`：

```bash
sudo timedatectl set-timezone Asia/Shanghai
```

Docker 应开机自动启动，生产服务由 Compose 的 `restart: unless-stopped` 恢复。主机
重启后仍要人工检查六个服务和三个健康接口。

### 7.2 域名解析

部署脚本会在服务器本机请求 `APP_URL`，因此 Ubuntu 服务器自己也必须能访问 UAT 和
Production 地址。UAT 使用主机名，Production 规范地址使用 IP；优先为 UAT 配置内网 DNS，
尚无内网 DNS 时，在服务器 `/etc/hosts` 中保留：

```text
192.168.0.141 gncrm-uat.local
```

检查：

```bash
getent hosts gncrm-uat.local
```

Production 规范地址直接使用 IP，无需 `gncrm.local` 解析；只有启用该可选别名时，才额外检查
`getent hosts gncrm.local`。

Windows 客户端当前至少需要：

```text
192.168.0.141 gncrm-uat.local
```

Production 的规范 `APP_URL` 是 `https://192.168.0.141`，不需要 Production 域名 hosts 项；
若客户端继续使用 `gncrm.local` 别名，再加入 `192.168.0.141 gncrm.local`，并确保证书含对应 DNS SAN。
hosts 只负责名称解析，不会让证书自动受信任。

### 7.3 GHCR 登录

如果镜像不是公开包，使用只有 `read:packages` 权限的令牌：

```bash
sudo docker login ghcr.io -u Moh114514
```

在交互式密码提示中输入令牌，不要把令牌写进命令行。服务器不需要 GitHub 写权限。

### 7.4 TLS 信任

证书必须覆盖实际访问域名。检查 UAT：

```bash
openssl x509 \
  -in /srv/gn-system/tls/uat-fullchain.pem \
  -noout -subject -issuer -dates -ext subjectAltName
```

检查 Production：

```bash
sudo openssl x509 \
  -in /srv/gn-system/production/tls/fullchain.pem \
  -noout -subject -issuer -dates -ext subjectAltName
```

自建 CA 必须分别加入 Ubuntu 服务器和 Windows 客户端的受信任根证书。部署脚本使用
严格 TLS `curl`，如果服务器本身不信任证书，健康检查会失败。`curl -k` 只能用于
判断“是否仅为证书信任问题”，不能作为部署成功标准。

## 8. UAT 部署

### 8.1 当前 UAT 不要重新初始化

当前 UAT 已在 `/srv/gn-system` 正常运行。不要再次运行主机准备脚本覆盖所有权，
不要重新创建数据库卷，也不要把它移动到 `/srv/gn-system/uat`。更新版本只执行
第 8.2 节。

如未来在一台全新主机重建 UAT，可显式准备根目录：

```bash
sudo /path/to/GN-System/deploy/prepare-host.sh /srv/gn-system
```

随后把独立仓库放在 `/srv/gn-system/repository`，创建 `.env.uat`，安装 UAT
专用证书，并确认第 3.1 节中的路径全部指向 UAT 根目录。

### 8.2 部署新的 RC

先在 GitHub 确认目标 RC 流水线全绿、两个镜像存在。然后登录服务器：

```bash
cd /srv/gn-system/repository
test -z "$(git status --porcelain --untracked-files=no)"
git fetch --tags --prune origin

TARGET_TAG=v0.5.0-rc.11
test "$(git cat-file -t "${TARGET_TAG}")" = tag
git show --no-patch --decorate "${TARGET_TAG}"
git switch --detach "${TARGET_TAG}"
```

`git cat-file` 返回 `tag` 表示它是 annotated tag。确认提交正确后编辑环境文件：

```bash
sudo nano .env.uat
sudo chmod 0600 .env.uat
sudo stat -c '%a %n' .env.uat
```

只把 `RELEASE_TAG` 改为目标 RC，并复核第 3.1 节的固定值。不要重新生成 `APP_KEY`，
否则已有加密数据和 2FA 信息可能无法解密。

部署前只读校验：

```bash
sudo docker compose \
  --env-file .env.uat \
  -f compose.production.yaml \
  config --quiet
```

正式部署：

```bash
sudo ./deploy/deploy.sh .env.uat
```

如果服务器访问 GHCR 不稳定，不要反复运行上面的脚本。当前脚本固定执行
`docker compose pull`，离线镜像导入、失败阶段判断、`--pull never` 迁移/启动和部署后
验收见[局域网离线镜像部署](offline-deployment.md)。

脚本会依次：

1. 拒绝权限不是 `0600` 的环境文件；
2. 拒绝空版本或 `latest`；
3. 校验 Compose；
4. 读取 `releases/current` 中的旧版本；
5. 若 app 正在运行，执行部署前全量备份；
6. 进入维护模式并停止 web、queue、scheduler；
7. 拉取明确版本镜像；
8. 执行 `migrate --force --isolated`；
9. 启动六个服务、优化 Laravel 缓存并退出维护模式；
10. 在 210 秒内等待三个健康接口；
11. 三个健康接口成功后，脚本自动更新 `releases/current` 和 `history.tsv`。

标准脚本的该记录表示技术发布及健康检查成功，不表示人工业务验收已经完成。离线流程没有调用该脚本，
按离线指南第 8 节在健康和业务验收均通过后再手工写入记录；两条路径的实际验收结果都须另行记录。

`Nothing to migrate` 表示目标版本没有新的 migration，通常是正常结果；仍需完成健康
和业务验收。

### 8.3 UAT 部署后核对

```bash
cd /srv/gn-system/repository
cat /srv/gn-system/releases/current
tail -n 10 /srv/gn-system/releases/history.tsv

sudo docker compose \
  --env-file .env.uat \
  -f compose.production.yaml ps

curl --fail --show-error --silent \
  https://gncrm-uat.local:8443/up
curl --fail --show-error --silent \
  https://gncrm-uat.local:8443/health
curl --fail --show-error --silent \
  https://gncrm-uat.local:8443/health/operations

curl --head http://gncrm-uat.local:8080
```

HTTP 应跳转到 `https://gncrm-uat.local:8443`。然后至少验收：

- 登录和 TOTP；
- 仪表盘；
- 本次变更涉及的业务页面；
- 创建一个可回收的异步任务，确认 Queue 正常；
- Scheduler 心跳和定时任务；
- 私有下载权限；
- 浏览器控制台和 Network 无新的 5xx。

## 9. Production 部署

### 9.1 首次部署前置条件

以下条件缺一不可：

- UAT 已对目标 RC 验收通过；
- 正式标签与 RC 指向同一提交；
- 正式 app/web 镜像已按相同 digest 晋级；
- `/srv/gn-system/production` 四个子目录已准备；
- 独立 Production 证书、环境文件和密码已就绪；
- SMTP 至少完成一次真实邀请或测试邮件验证；
- 已确定维护窗口、验收负责人和回退负责人；
- Production 数据库保持全新，不导入 UAT 数据。

如果需要重新准备权限：

```bash
cd /srv/gn-system/production/repository
sudo ./deploy/prepare-host.sh /srv/gn-system/production
```

确认不会覆盖已有文件后，再准备独立仓库和环境文件：

```bash
cd /srv/gn-system/production/repository
cp .env.production.example .env.production
sudo chmod 0600 .env.production
sudo nano .env.production
```

### 9.2 首次部署

```bash
cd /srv/gn-system/production/repository
test -z "$(git status --porcelain --untracked-files=no)"
git fetch --tags --prune origin

TARGET_TAG=v0.5.0
test "$(git cat-file -t "${TARGET_TAG}")" = tag
git show --no-patch --decorate "${TARGET_TAG}"
git switch --detach "${TARGET_TAG}"

sudo docker compose \
  --env-file .env.production \
  -f compose.production.yaml \
  config --quiet

sudo ./deploy/deploy.sh .env.production
```

首次启动会在全新的 Production 数据库执行 migration，但不会复制 UAT 数据。完成
后交互式创建 Production 首个超级管理员：

```bash
sudo docker compose \
  --env-file .env.production \
  -f compose.production.yaml \
  exec app php artisan app:create-admin
```

首次登录后立即配置并验证 TOTP。Production 的管理员、密码和 TOTP 不能复用 UAT。

### 9.3 后续正式版本更新

流程与首次部署相同，但不重新复制环境文件、不生成新密钥、不创建管理员。只切换到
目标稳定标签、更新 `.env.production` 的 `RELEASE_TAG`，校验并运行：

```bash
cd /srv/gn-system/production/repository
sudo ./deploy/deploy.sh .env.production
```

生产变更窗口结束前必须完成第 10 节检查，并记录版本、执行人、时间、备份、migration
输出、健康结果和业务冒烟结果。

## 10. 部署验收

### 10.1 Compose 与镜像

UAT：

```bash
cd /srv/gn-system/repository
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml ps
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml images
```

Production：

```bash
cd /srv/gn-system/production/repository
sudo docker compose --env-file .env.production \
  -f compose.production.yaml ps
sudo docker compose --env-file .env.production \
  -f compose.production.yaml images
```

六个服务都应为运行状态，web、app、postgres、redis 的健康检查应通过。Queue 和
Scheduler 是否工作以 `/health/operations` 以及日志为准。

### 10.2 健康接口含义

| 接口 | 验证内容 | 异常含义 |
|---|---|---|
| `/up` | Laravel/PHP 进程存活 | app、PHP-FPM 或 Web 转发异常 |
| `/health` | PostgreSQL 和 Redis 可用 | 数据库、Redis、网络或凭据异常 |
| `/health/operations` | Queue/Scheduler 心跳不超过三分钟 | 队列未消费或调度器未运行 |

Production 检查：

```bash
curl --fail --show-error --silent https://192.168.0.141/up
curl --fail --show-error --silent https://192.168.0.141/health
curl --fail --show-error --silent https://192.168.0.141/health/operations
```

### 10.3 业务冒烟

每次更新至少检查：

1. 超级管理员登录及 TOTP；
2. 首页和本次变更页面；
3. PostgreSQL 读写；
4. Redis Session；
5. 一个队列任务；
6. Scheduler 心跳；
7. 私有报告或文件的授权下载；
8. SMTP/钉钉等本次涉及的外部服务；
9. 应用日志没有连续异常；
10. 备份列表仍可读取。

## 11. 日常运维命令

以下命令不改变业务数据，但 `restart`、`stop`、`up` 会改变服务状态。先进入对应
仓库，并确保环境文件正确。

### 11.1 状态和日志

UAT：

```bash
cd /srv/gn-system/repository
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml ps
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml logs --tail 200
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml logs --tail 200 app web
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml logs --tail 200 queue scheduler
```

Production 只需把目录和环境文件替换为：

```text
/srv/gn-system/production/repository
.env.production
```

持续跟踪日志时使用 `logs --follow --tail 200`，结束查看按 `Ctrl+C`；这不会停止容器。

### 11.2 重启服务

只重启队列和调度：

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml restart queue scheduler
```

重启应用与 Web：

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml restart app web
```

不要用 `docker compose down -v`。`-v` 会删除 PostgreSQL 和 Redis 命名卷。

### 11.3 Laravel 检查

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec app php artisan about
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec app php artisan migrate:status
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec app php artisan schedule:list
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec app php artisan backup:list
```

只在明确需要时进入交互 shell：

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec app sh
```

不得在容器内安装 Composer/npm 依赖或修改业务代码。

### 11.4 主机资源

```bash
df -h
free -h
uptime
sudo docker system df
sudo docker stats --no-stream
sudo journalctl -u docker --since "1 hour ago"
```

磁盘不足时先判断占用来源。不得直接运行 `docker system prune -a --volumes`。

### 11.5 安全关机

```bash
sudo shutdown -h now
```

计划重启：

```bash
sudo reboot
```

重启后执行 Compose、三个健康接口、Queue/Scheduler 和备份检查。

## 12. 备份与异机同步

### 12.1 自动策略

Scheduler 按 `Asia/Shanghai` 执行：

| 时间 | 任务 |
|---|---|
| 每小时整点，02:00 除外 | PostgreSQL 数据库备份 |
| 每日 02:00 | PostgreSQL + `storage/app/private` 全量备份 |
| 每日 03:00 | 清理过期备份 |
| 每日 04:00 | 备份健康监控 |
| 每小时 15 分 | Production 异机同步标记监控 |

备份 ZIP 使用 `BACKUP_ARCHIVE_PASSWORD` 加密，并在生成后验证 ZIP 可以打开且包含
文件。保留 7 天内全部备份、30 天内每日最新备份，备份总量上限为 5000 MB；策略
始终保留最新备份。

### 12.2 手工备份与检查

UAT：

```bash
cd /srv/gn-system/repository
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec -T app \
  php artisan backup:run --no-interaction
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec -T app \
  php artisan backup:list --no-interaction
find /srv/gn-system/data/backups -maxdepth 3 -type f -printf '%TY-%Tm-%Td %TH:%TM %s %p\n'
```

Production：

```bash
cd /srv/gn-system/production/repository
sudo docker compose --env-file .env.production \
  -f compose.production.yaml exec -T app \
  php artisan backup:run --no-interaction
sudo docker compose --env-file .env.production \
  -f compose.production.yaml exec -T app \
  php artisan backup:list --no-interaction
sudo find /srv/gn-system/production/data/backups \
  -maxdepth 3 -type f -printf '%TY-%Tm-%Td %TH:%TM %s %p\n'
```

需要为某个备份生成独立校验记录时：

```bash
sha256sum /完整路径/backup.zip
```

校验值只能证明文件未变化，不能证明数据库和私有文件可以恢复。每月至少在第二套空
环境完成一次实际恢复演练。

### 12.3 Production 异机同步

默认异机挂载点是 `/mnt/gn-system-offsite`。同步脚本先用 `mountpoint` 确认它是
真实挂载文件系统，再验证可写并通过 `rsync --checksum` 同步；挂载失效时会失败，
不会静默写入本机空目录。

安装 Production timer：

```bash
cd /srv/gn-system/production/repository
sudo cp deploy/systemd/gn-system-offsite-backup.* /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now gn-system-offsite-backup.timer
sudo systemctl start gn-system-offsite-backup.service
systemctl list-timers gn-system-offsite-backup.timer
sudo systemctl status gn-system-offsite-backup.service
```

还应将 service 失败状态接入主机监控。UAT 当前
`OFFSITE_BACKUP_MONITOR_ENABLED=false`，不会冒充 Production 异机备份。

## 13. 回退与恢复

### 13.1 判断使用哪种方式

| 情况 | 处理 |
|---|---|
| 新版本健康失败，migration 向后兼容 | 回退旧镜像版本 |
| 新版本健康，业务小缺陷，可等待修复 | 发布下一个版本，不回退数据 |
| 已执行破坏性或不兼容 migration | 停止写入，从部署前备份恢复 |
| 数据误删、损坏或 APP_KEY 丢失 | 灾难恢复；不要只换镜像 |

不能仅凭“页面打不开”直接恢复数据库。先保存日志、容器状态、版本和健康接口证据。

### 13.2 只回退应用版本

查看版本历史：

```bash
cat /srv/gn-system/releases/current
tail -n 20 /srv/gn-system/releases/history.tsv
```

Production 对应路径为 `/srv/gn-system/production/releases`。人工确认一个确实存在的
旧标签后：

1. 把环境文件的 `RELEASE_TAG` 改为旧标签；
2. 将仓库 detached checkout 切换到同一标签；
3. 确认 migration 向后兼容；
4. 再运行 `deploy/deploy.sh`；
5. 完成全部健康和业务验收。

不要自动取历史文件最后一列后立即部署；必须先确认标签、镜像和数据库兼容性。

### 13.3 从备份恢复

`deploy/restore.sh` 只允许恢复到没有任何 public 表的空数据库，并要求人工输入
`RESTORE`。它不是在现有生产库上覆盖恢复的快捷命令。

Production 空环境示例：

```bash
cd /srv/gn-system/production/repository
sudo ./deploy/restore.sh \
  .env.production \
  /srv/gn-system/production/data/backups/<backup>.zip
```

脚本会：

1. 验证备份存在；
2. 拒绝非空目标数据库；
3. 交互读取备份密码；
4. 解密并提取 ZIP；
5. 查找 PostgreSQL SQL dump；
6. 停止 web、queue、scheduler、app；
7. 导入数据库；
8. 用备份私有目录同步目标目录；
9. 启动服务并检查 migration 状态。

恢复后必须验证：

- 三个健康接口；
- 标签和镜像版本；
- 关键表记录数量及抽样业务数据；
- 私有报告/导入文件；
- 使用加密数据的客户字段；
- 已配置 TOTP 的用户能登录；
- Queue、Scheduler 和备份计划。

初始目标为 RTO 4 小时、数据库 RPO 1 小时。当前没有 WAL/PITR。

## 14. 常见故障排查

### 14.1 浏览器打不开或 `curl` 无输出

按层次检查：

```bash
getent hosts gncrm-uat.local
ip addr show
sudo ss -lntp | grep -E ':(8080|8443)\b'
curl --verbose https://gncrm-uat.local:8443/up
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml ps
```

Windows 先检查：

```powershell
ping gncrm-uat.local
Test-NetConnection gncrm-uat.local -Port 8443
```

如果 `curl -k` 成功而严格 `curl` 失败，问题是证书信任或证书名称，不是应用健康。

### 14.2 证书报警

检查：

- 浏览器访问的域名是否在 SAN 中；
- 证书是否过期；
- UAT 是否误用了 `gncrm.local` 证书；
- Windows 和 Ubuntu 是否信任签发 CA；
- 服务器日期时间是否正确；
- Nginx 实际挂载的证书路径是否与环境文件一致。

不能长期让用户忽略浏览器警告，也不能把私钥发送给客户端。

### 14.3 端口或环境冲突

```bash
sudo ss -lntp | grep -E ':(80|443|8080|8443)\b'
sudo docker ps --format 'table {{.Names}}\t{{.Ports}}\t{{.Image}}'
```

UAT 只能占用 8080/8443，Production 只能占用 80/443。若 Compose project 名错误，
可能生成第三套意外的 PostgreSQL/Redis volume；发现后先停止操作并核对数据归属，
不要直接删除 volume。

### 14.4 `.env` 被拒绝

部署脚本要求权限恰好为 `0600`：

```bash
sudo chmod 0600 .env.uat
sudo stat -c '%a %U:%G %n' .env.uat
```

同时检查 `PRODUCTION_ENV_FILE` 与实际文件名一致，变量行不要在 `=` 两侧加空格。

### 14.5 `APP_KEY` 错误

症状可能包括启动异常、Session 失效、加密字段或 TOTP 无法解密。检查是否是
`base64:` 加上有效 32 字节密钥。已运行环境不能随意更换 `APP_KEY`。如果密钥丢失，
备份数据库本身也不能恢复原有加密数据。

### 14.6 GHCR 拉取失败

```bash
sudo docker login ghcr.io -u Moh114514
sudo docker pull ghcr.io/moh114514/gn-system-app:<明确标签>
sudo docker pull ghcr.io/moh114514/gn-system-web:<明确标签>
```

检查标签是否由成功的发布工作流生成、令牌是否有 `read:packages`、服务器时间和 DNS
是否正常。不要改为 `latest` 绕过。若确认是 GHCR/CDN 网络不稳定，停止重复重试，按
[局域网离线镜像部署](offline-deployment.md)从办公电脑下载、传输和导入同一明确版本。

### 14.7 app、PostgreSQL 或 Redis unhealthy

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml logs --tail 200 app postgres redis
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec postgres \
  pg_isready -U gn_system_uat -d gn_system_uat
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml exec redis \
  sh -ec 'redis-cli --no-auth-warning -a "$REDIS_PASSWORD" ping'
```

不要把数据库或 Redis 端口暴露到宿主机作为排障手段。

### 14.8 `/health/operations` 返回 503

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml ps queue scheduler
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml logs --tail 200 queue scheduler
```

短暂启动后要等待心跳刷新；持续超过三分钟不健康才是实际故障。确认 Redis、队列和
Scheduler 都在运行，不要只重启 Web。

### 14.9 备份告警

```bash
sudo docker compose --env-file .env.production \
  -f compose.production.yaml exec -T app \
  php artisan backup:list --no-interaction
sudo systemctl status gn-system-offsite-backup.service
sudo journalctl -u gn-system-offsite-backup.service --since "24 hours ago"
mountpoint /mnt/gn-system-offsite
```

备份失败邮件需要处理，不能只删除邮件。若异机挂载失效，先恢复挂载，再手工触发同步
并检查 `.offsite-sync-success` 的更新时间。

### 14.10 PDF 中文字体或私有目录权限

生产镜像应包含已在 CI 验证的独立 `GNSystemSans-Regular.ttf` 和
`GNSystemSans-Bold.ttf` PDF 字体（构建阶段由 Noto Sans CJK SC/KR 的 Regular/Bold 字体面合并为
两份真正的 TrueType 字体，并校验
`简体中文`、`한글`、`₩` 和数字字符及 `glyf` 表，同时确认 Regular/Bold 字重与字形不同）。不能
只安装 TTC 集合后直接交给 Dompdf。若导出失败：

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml logs --tail 200 app queue
namei -l /srv/gn-system/data/private
```

同时确认 app 镜像内存在 `/usr/local/share/fonts/gn-system/GNSystemSans-Regular.ttf` 和
`/usr/local/share/fonts/gn-system/GNSystemSans-Bold.ttf`，并在验收环境抽取一份测试 PDF
的文本，确认中韩文、`₩` 和带逗号数字均可读；`pdftotext` 由 app 镜像提供。只重启旧
容器不会更新字体，必须按发布流程使用包含新字体的镜像。

确认 app、queue、scheduler 对 `PRIVATE_DATA_PATH` 可读写；不要把私有目录改为
`0777`，也不要挂载到 Nginx 公开目录。

## 15. 安全边界与禁止事项

- 禁止在服务器直接编辑 `app/`、`resources/`、`routes/` 等源码；
- 禁止服务器执行 `composer install`、`npm install` 或 `docker build`；
- 禁止运行 `git pull` 后直接部署，必须切换到明确 detached tag；
- 禁止部署 `latest`、分支名或未发布提交；
- 禁止删除、移动或复用已推送标签；
- 禁止 UAT 和 Production 共用数据库、Redis、volume、目录、凭据或管理员；
- 禁止把 UAT 数据迁入 Production；
- 禁止提交 `.env`、TLS 私钥、真实令牌和备份密码；
- 禁止执行 `docker compose down -v`；
- 禁止未经确认运行 `migrate:fresh`、`db:wipe` 或直接删表；
- 禁止只回退镜像而忽略不兼容 migration；
- 禁止使用 `curl -k` 作为上线验收；
- 禁止把普通用户随意加入 `docker` 组；Docker 权限等同于主机 root 权限；
- 禁止在没有实际恢复演练时宣称备份可用。

## 16. 检查清单

### 16.1 RC 发布

- [ ] 所有已完成业务分支已通过 PR 合入 `develop`
- [ ] 未验证的 Dependabot 或其他活动分支未混入
- [ ] `develop → main` 发布 PR 完整 CI 全绿
- [ ] 本地 `main` 与 `origin/main` 一致
- [ ] RC 是递增、未使用的 annotated tag
- [ ] 标签指向目标 `main` 提交
- [ ] 标签工作流全绿
- [ ] app/web RC 镜像均存在

### 16.2 UAT 更新

- [ ] 目标 RC 与已检查镜像一致
- [ ] UAT Git 工作区没有受跟踪改动
- [ ] `.env.uat` 权限为 `0600`
- [ ] 路径、端口、URL、证书仍为 UAT 值
- [ ] `RELEASE_TAG` 已改为目标 RC
- [ ] Compose `config --quiet` 通过
- [ ] 部署前备份成功
- [ ] 六个服务运行
- [ ] 三个健康接口成功
- [ ] HTTP 跳转到带 `:8443` 的 HTTPS
- [ ] 本次业务功能通过验收
- [ ] 记录 RC、提交、镜像摘要和证据

GHCR 网络不稳定时，另确认：

- [ ] 办公电脑使用 `linux/amd64` 拉取 app/web 目标镜像
- [ ] tar 文件通过局域网传输并在服务器 `docker load` 成功
- [ ] 服务器 app/web 镜像标签和架构与 `RELEASE_TAG` 一致
- [ ] 离线 Compose 操作使用 `--pull never`
- [ ] 离线路径的健康检查和业务验收均成功后才写入 `releases/current` 和 `history.tsv`

### 16.3 Production 首次部署或更新

- [ ] UAT 验收正式通过
- [ ] 正式标签与 RC 指向同一提交
- [ ] 正式镜像 digest 与 RC 一致
- [ ] Production 独立目录、环境文件、证书和密码已核对
- [ ] Production 数据库不含 UAT 数据
- [ ] 维护和回退负责人已到位
- [ ] 部署前备份或首次部署空库状态已确认
- [ ] migration 输出已记录
- [ ] 六个服务和三个健康接口成功
- [ ] 登录、TOTP、核心业务、Queue、Scheduler、私有下载通过
- [ ] SMTP、备份和异机同步按上线范围验证
- [ ] 发布结果已记录

### 16.4 每日/每周例行

- [ ] 六个服务正常
- [ ] 三个健康接口正常
- [ ] 最近备份时间和大小合理
- [ ] 磁盘、内存和 Docker 占用无异常
- [ ] 没有持续的 5xx、队列或 Scheduler 错误
- [ ] Production 异机同步标记未过期
- [ ] 证书到期时间仍有足够余量

## 17. 文档维护

系统状态发生变化时，必须同时核对并更新本手册和
[小白运维指南](beginner-operations-guide.md)。这里的“系统状态”包括当前阶段、已实现
能力、UAT/Production 部署状态、正在运行的版本、环境地址、已知运维问题和恢复结论等。
两份文档虽然面向不同读者，但相关事实必须保持一致；若某次状态变化不影响其中一份，
也要在 Pull Request 中写明已完成核对。

路径、域名、端口、Compose project、证书、环境文件或发布流程变化时，必须同时更新：

- 本手册；
- [小白运维指南](beginner-operations-guide.md)；
- `AGENTS.md`；
- `.env.uat.example` / `.env.production.example`；
- 发布和生产部署手册；
- 相关 Compose 校验；
- 涉及的 systemd 运维模板。

服务器现状与仓库文档不一致时，先只读核对实际状态，再通过正常开发分支修正文档和
模板。不得在服务器临时改脚本后把差异留在仓库之外。
## PR-C UAT operations

The UAT reset and configuration reload are host operations. Run them from the UAT repository `/srv/gn-system/repository` only after checking the target environment. The UAT root remains `/srv/gn-system`; reports and private data stay under that root:

```bash
cd /srv/gn-system/repository
./deploy/reset-uat.sh --business-data
./deploy/reload-config.sh uat
```

`--business-data` creates a database backup, stops queue and scheduler, invokes `app:reset-uat-data`, removes only the approved private `imports`, `reports`, and `settlements` directories, flushes only the UAT Redis container, restores services, and checks `/up`, `/health`, and `/health/operations`. The checks use `TLS_CERT_PATH`, seed queue/scheduler heartbeats, and retry for up to 180 seconds. It preserves users, institutions, saved queries, migrations, and other base reference configuration. The approved reset list includes `direct_order_commissions`, `direct_commission_rates`, and `direct_customer_channels`; the base seeder restores the default direct-customer channels, but direct commission rates are cleared and must be configured again before UAT commission acceptance. The application command verifies `APP_ENV`, UAT `APP_URL`, configured PostgreSQL, `current_database()`, and the private storage root before truncating the approved business tables.

UAT reset audit events are written by phase after the database transaction so they are not removed when `activity_log` is reset: `database_reset_completed`, `private_files_cleanup_completed`, and `reset_completed`. A failure records `reset_failed` with the failing phase when the audit backend remains available.

Use `./deploy/reset-uat.sh --full` only for explicit UAT initialization. It requires the exact interactive phrase `RESET gn_system_uat`, creates a full backup, rebuilds only the UAT database, migrates, restores reference data, and interactively creates an administrator. The script rejects the production directory, the `gn_system` database, a non-UAT URL, and a different Compose project. Never mount the Docker socket into the application container and never use `docker compose down -v`.

Administrator maintenance is non-destructive:

```bash
docker compose --env-file .env.uat -f compose.production.yaml exec app php artisan app:list-admins
docker compose --env-file .env.uat -f compose.production.yaml exec app php artisan app:disable-admin ADMIN --reason="reason" --operator="operator-or-ticket"
docker compose --env-file .env.uat -f compose.production.yaml exec app php artisan app:enable-admin ADMIN --reason="reason" --operator="operator-or-ticket"
docker compose --env-file .env.uat -f compose.production.yaml exec app php artisan app:reset-admin-password ADMIN --reason="reason" --operator="operator-or-ticket" --clear-2fa
```

`ADMIN` is an ID or email. `--operator` is a required operator or ticket identifier for audit traceability. Passwords are entered interactively, never passed as arguments. Disabling and password reset increment `session_version` and clear existing sessions; disabling the last active super administrator is rejected. There is intentionally no physical delete command.

`reload-config.sh uat` requires `.env.uat` mode `0600`, validates required variables and Compose configuration, force-recreates app/queue/scheduler, rebuilds Laravel configuration cache, verifies PostgreSQL/Redis and the three health endpoints, and prints only a sanitized summary. It never prints password, archive-password, mail, or webhook-secret values.

## PR2 access scope status (2026-08-24)

The `feature/business-groups-and-roles` worktree contains the PR2 authorization scope implementation. It resolves the authenticated role, effective business-group memberships, agent assignments, group users, and a permission fingerprint. Customer, Agent, Order, Reminder, Settlement, Report, dashboard, search, saved-query, export, and settlement-document paths apply that scope; BD settlement access is read-only, and mapped non-owner Customer Service users are denied sensitive exports/downloads.

This PR2 change adds no migration. Dashboard cache keys and queued export snapshots include the permission context, so app, queue, and scheduler workers must be upgraded from the same release before enabling the feature in a target environment. The feature branch is not merged or deployed. Before UAT/Production release, follow the normal immutable RC process and manually verify the four role identities, cross-group URLs, direct Livewire calls, document downloads, export denial, and cache separation. Local tests do not replace target-environment acceptance.

## Customer work-view PR1 (2026-08-29)

The current `feature/business-groups-and-roles` worktree also contains the first customer work-view increment. The Customer list adds an `ownerId` URL filter whose options are limited to active, accepted Customer Service users in the current `AccessContext`; the query applies the existing customer scope before the owner condition. Customer Service lists put their own customers first in SQL order and then sort by creation time; BD and super administrators retain the existing order.

This increment adds no migration, dependency, worker, or environment variable. It is locally tested only and is not merged or deployed. Before UAT/Production acceptance, use the normal immutable RC process and verify owner-filter URL persistence, scoped candidate options, own-first ordering, BD/admin visibility, cross-group URL attempts, and no-scope Customer Service behavior. Local tests do not replace target-environment acceptance.

## Team management PR2 (2026-08-29)

The current feature worktree also contains the Team Overview page at `/team-overview`. BD sees only active business groups in its effective membership scope; super administrators see the global group table and can drill into a selected group. Customer Service users do not receive the navigation entry and direct access is denied. The page composes read-only Customer, Reminder, and Order contracts for group totals, customer-service workload, lifecycle counts, reminders, and monthly completed-order totals, then links back to existing customer/reminder/group pages.

This increment adds no migration, dependency, worker, or environment variable. It is locally tested only and is not merged or deployed. Before UAT/Production acceptance, use the immutable RC process and verify BD versus super-admin visibility, cross-group URL rejection, group selector drill-down, paused/terminated-agent customer and reminder inclusion, invalid-owner counts and transfer filtering, occurred-date and attribution-snapshot order totals after agent/owner changes, the `unset` lifecycle bucket, the filtered attention links, and the existing-page links. Local tests do not replace target-environment acceptance. Before opening business pages, preview `app:backfill-order-attribution-snapshots`; apply it only with an approved actor and reason after all rows resolve uniquely.

## PR3 customer transfer and rollback status (2026-08-24)

The current feature worktree contains the PR3 Customer transfer and lifecycle approval implementation and the later PR6 BD quarterly commission implementation. It adds the `2026_08_24_000100_add_customer_transfer_and_status_approval.php` and `2026_08_24_000400_create_bd_quarterly_commission_tables.php` migrations, so any UAT/Production release must take the normal pre-migration backup, run migrations through the release process, and verify the schema before opening business pages. No UAT/Production migration or business acceptance was run from this workstation.

Before release, manually verify owner Customer Service request/withdrawal, BD approval/rejection/direct/batch transfer, super-admin cross-group transfer, future appointment and unfinished reminder reassignment, historical follow-up creator preservation, repeated arrival timestamp/history behavior, rollback approval, stale/duplicate request rejection, batch atomicity, and the no-order rollback rule. Upgrade app, queue, and scheduler from the same immutable RC because transfer notifications and reminder updates are part of the application release. Rollback follows the normal release rollback procedure; do not manually delete the new tables or edit production data.

## 直客方案 PR2：直客 CRUD 与负责人转移（2026-09-20）

当前 `codex/direct-customer-pr2` 工作区已包含直客列表、建档、编辑、`DC` 编号序列、owner 范围过滤及负责人转移审批。新增 `2026_09_20_000100_allow_direct_customer_owner_transfer.php` migration 仅扩展负责人历史来源约束，允许 `admin_direct`；正式发布前必须按环境分别备份数据库，再由不可变 RC 发布流程执行 migration，不能在 UAT/Production 手工改表或业务代码。

本次只完成本机定向验证，尚未合入 `develop`、创建 RC、部署或完成人工验收。发布前应使用直客负责人、超级管理员、客服和 BD 账号检查直客渠道必填、`DC-000001` 序列、owner 隔离、直接 Livewire 调用拒绝、转移申请/审批、未来预约和未完成提醒换负责人、历史记录保留及通知；本机结果不能替代 UAT/Production 验收。升级时 app、queue、scheduler 必须来自同一 RC，回退使用标准发布回退与已验证备份。

## PR4 institution return and order facts status (2026-08-24)

The current local `feature/business-groups-and-roles` worktree also contains the institution
return flow. It adds `2026_08_24_000200_add_institution_return_order_facts.php`, versioned fixed
institution templates, encrypted private original files, `order_items`, and the `occurred_on`
business-date/attribution facts. The migration performs a preflight for pending orders,
completed orders without dates, agents, or commission snapshots, and unmappable statuses. It
backfills `occurred_on` from `completed_on` only after the preflight succeeds. Its `down()` refuses
to remove schema once order facts, item snapshots, or original return files exist.

Release requirements for this PR4 are:

1. Take the normal environment-specific database and private-file backup before migration.
2. Run the release migration through the immutable RC deployment process; do not create the new
   tables manually or execute ad-hoc SQL on UAT/Production.
3. Record the migration preflight output and stop if any blocker is reported. Repair and audit
   legacy data through the approved migration plan before retrying with a new RC.
4. Confirm that the configured private storage root is persistent, access-controlled, and not
   served by Nginx as a public directory. Verify encrypted original-file download through the
   application with both an authorized customer scope and an unauthorized scope.
5. Manually verify template download, hidden metadata preservation, XLSX/WPS date variants,
   customer and amount rejection, duplicate upload, cross-month `occurred_on` reporting,
   commission failure rollback, exactly one 7-day and one 30-day reminder, and order/audit
   attribution snapshots.

The local branch has automated coverage for the flow and has not run this migration or any
business acceptance in UAT/Production. The local result must not be reported as target-environment
verification. Rollback requires the normal release rollback procedure and a verified backup;
never delete `institution_return_files`, `order_items`, or order fact columns manually.

## PR5 order editing and settlement status (2026-08-24)

The local feature branch now contains scoped order editing, occurred-date commission snapshot
rebuilds, read-only settlement preview, the default monthly generation day 5, and manual agent
grade configuration without automatic monthly grade evaluation or grade notifications. It adds
`2026_08_24_000300_add_pr5_settlement_generation_day.php`; the migration preserves historical
effective configuration and must be run only by the immutable RC release process after the normal
environment-specific backup and preflight.

No UAT or Production migration, restart, preview, generation, or business acceptance was run from
this workstation. Before release, verify BD agent scope, optimistic-lock and settled-order locks,
preview/formal amount equality, the monthly day-5 scheduler window, historical configuration
boundaries, and that commission generation creates no automatic grade records or notifications.
Upgrade app, queue, and scheduler together, clear configuration cache, and use the normal rollback
procedure with a verified backup if the release is rejected.
# PR6 BD季度提成运行说明

PR6 新增 `2026_08_24_000400_create_bd_quarterly_commission_tables` migration，正式环境发布前
必须先备份数据库并确认迁移目标库。当前不需要新增环境变量、Redis 键或外部服务。迁移完成后，
超级管理员在 `/bd-commissions` 创建已确认的规则版本，再按季度执行预览、正式生成、审核和确认；
BD 仅能查看自身业务归属快照对应的记录。已确认周期不可重算，订单更正会在后续季度生成调整记录。

季度详情页的超级管理员必须先选择 BD，随后才能导出该 BD 的 XLSX 或 PDF；BD 只能导出自己的季度记录，
客服和其他无权限角色的服务端下载请求返回拒绝。月结详情页的导出下拉提供 Word、XLSX、PDF，历史文档
下载继续读取已归档文档或按既有只读规则生成。所有正式导出使用统一财务模板，金额和汇总只取月结/季度服务
已保存的结果。

本机已覆盖 PR6 定向 Feature、PR4 订单推广费、PR5 月结、Dashboard、模块边界和中韩本地化检查；
UAT/Production 迁移、规则配置、历史快照质量、季度抽样、导出文件内容和人工权限验收仍未执行。目标环境
验收需检查季度边界、季度中途代理商/BD 转移、重复订单、草稿重算、确认不可变、调整审计、越权访问、
XLSX/PDF 下载及 MIME/文件名、月结 Word/XLSX/PDF 内容、长明细分页和更正差额。
