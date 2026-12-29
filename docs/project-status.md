# GN-System 项目状态

## 2026-12-29 服务器运行 v0.10.0 与最新分支 PR #90 状态同步

- **服务器状态（用户 2026-12-29 确认）**：服务器当前运行 `v0.10.0`；本机未连接服务器，未单独核验 UAT/Production 的镜像 digest、发布台账、备份与健康接口。此前 2026-12-16 只读核验记录（UAT `v0.9.1-rc.1`、Production `v0.9.1`）仅保留为历史记录。
- **云端标签与分支**：`main` 为 `fdaabe4`，`v0.10.0-rc.1` 与 `v0.10.0` 均指向该提交；`develop` 为 `2838a4f`；`v0.9.2`/`v0.9.2-rc.1` 指向 `8b4b043`。`v0.9.2` 正式发布文档仍在打开的 PR #87 中，`v0.10.0` 尚无独立发布文档记录。
- **最新分支**：`feature/settlement-reconciliation-late-settlement` 最新提交 `becad9d`（2026-12-29，`fix(settlement): harden reconciliation, late revisions and posting progress`），基于 `main` `fdaabe4` 开发，已推送并更新草稿 PR #90（base `develop`，未合并、未创建 RC）；`mergeable=MERGEABLE`、`mergeStateStatus=CLEAN`。
- **验证与 CI**：提交前本地 pre-push 门禁通过：`composer ci:check` **1075 passed / 19,995 assertions**，`vite build` 通过；GitHub Actions run [52521919539](https://github.com/Moh114514/GN-System/actions/runs/52521919539) 的 `ci` 与 `production-images` 均成功（`ci` 复核 1075 passed / 19,995 assertions 并通过全部检查）。本机结果不代表目标环境已验证。
- **未生效范围**：本次月结修复（含 2026-12-28 两份迁移与 2026-12-29 一份迁移）**未合入 `develop`/`main`，未发布 RC**；按当前发布记录，UAT/Production 未执行这些迁移或部署该分支（本轮未连接服务器核验），服务器当前运行的 `v0.10.0` 不包含该分支改动。第二期写入开关 `SETTLEMENT_LATE_WRITE_ENABLED=false` 保持默认关闭。

## 2026-12-29 月结修复方案 R01–R16（已推送 PR #90 草稿，未发布）

- 基线：本分支基于 `0a5fbab`，修复前工作区与方案基线一致；按第一阶段（A/B/C）与第二阶段（D/E/F）分开实施、分开验收。
  **本机实现与自动化验收已完成；最新提交已推送并更新草稿 PR #90（`becad9d`，2026-12-29），CI `ci`/`production-images` 通过；尚未合并、未创建 RC、未部署，UAT/Production 未执行本轮迁移或验收。**
- 第一阶段：`SettlementRowInspector::FINGERPRINT_VERSION=2` 批次指纹白名单与旧预览失效；`SettlementHeaderConsistency`
  共享主表一致性；`SettlementWorkflow::assertReadyForFinalization` 与排序上游期间锁覆盖审核/结算/纠正结算；
  操作结果/重放/重试/提交按当前范围整批拒绝并清理 Livewire 状态；`retryFailedItems` 服务端映射与旧单项兼容校验。
- 第二阶段：`previewRevision`/`previewReversal` 与 `preview_version=2`；`SettlementRefreshService::captureLateRefreshFacts` /
  `refreshLockedForLateAdjustment` 逐项差异守卫（兼容旧目标仅 target 的预留补全）；`settlement_late_requests` 请求幂等与
  结果快照重放；`SettlementLateProgressService` 批量进度/负余额结转证明/多目标与退回处理；只读 `settlements/late/export` CSV。
- **数据库迁移**：新增 `2026_12_29_000100_create_settlement_late_requests_table.php`（`down()` 在存在请求行时拒绝回滚）；
  不修改旧迁移、不自动修账；三套环境迁移语义一致，UAT/Production 未执行。`SETTLEMENT_LATE_WRITE_ENABLED=false` 保持默认。
- **定向验证（2026-12-29）**：`SettlementFixPhaseOneTest`（15 tests）、`SettlementFixPhaseTwoTest`（41 tests）、
  `SettlementLateSettlementTest`（8 tests）、既有 `SettlementReconciliationTest`、`SettlementOrderConcurrencyTest`（含 R06/R08/R09
  真实 PostgreSQL 并发）、`OrderSettlementConcurrencyTest`、`PhaseFiveSettlementTest`、`OrderDetail*`/`OrderLifecycleFinanceTest`、
  `LocalizationCompletenessTest`、`ModuleBoundaryTest`、`PermissionCatalogTest` 通过；Pint/PHPStan/docs 检查通过。
- **完整门禁（2026-12-29）**：`docker compose exec -T app composer ci:check` → **exit 0**（日志 `.local-artifacts/fix-ci-final3.log`，本地忽略）：
  测试数据库配置检查通过；docs `Documentation checks passed (61 Markdown files, 18 ADRs)`；Pint **789 files PASS**；PHPStan
  **[OK] No errors**；ModuleBoundary **1 passed (1 assertion)**；全量 PHPUnit **1075 passed / 19,995 assertions**（992.66s，
  无失败/跳过）。`docker compose exec -T vite npm run build` → **exit 0**（597 modules transformed，`✓ built in 1m 14s`，
  保留既有 >500 kB 提示）；`git diff --check` exit 0。因新增回归用例使累计测试进程内存超过原 `512M`，`phpunit.xml`
  测试 CLI 内存上限调整为 `1024M`（Web/PHP-FPM 仍为 `docker/php/php.ini` 的 `256M`，同步更新
  `UploadLimitConfigurationTest` 与 `docs/development/testing.md`）；不放宽任何断言或跳过测试。
- **R01–R16 覆盖**：R01–R06、R11–R12（含 R15 旧预览）见 `tests/Feature/SettlementFixPhaseOneTest.php`（15 tests）与
  `SettlementOrderConcurrencyTest.php` 上游锁并发用例；R07–R10、R13–R16（含修订/冲正预览、请求幂等与真实双进程并发、
  失败回滚、目标保护、进度及导出）见 `tests/Feature/SettlementFixPhaseTwoTest.php`（41 tests）；既有
  `SettlementReconciliationTest`（11）、`SettlementLateSettlementTest`（8）继续通过。新增/调整用例未删除或弱化原断言。
- **本机环境**：本机 `gn_system` 已应用 2026-12-29 迁移；UAT/Production 未连接、未操作；第二期写入默认关闭；
  上线前须按操作手册在 UAT 完成两阶段业务验收及旧 worker 排空/迁移顺序确认。


## 2026-12-28 月结核对批量更新与已结清漏单核查/受控补结（本机分支，未发布）

- 本机分支 `feature/settlement-reconciliation-late-settlement` 基于 `main` / `fdaabe4`；**本机实现与本机自动化/浏览器验收已完成，尚未合入 `develop`/`main`、未创建 RC、未部署 UAT/Production，也未完成目标环境验收**。
- 决策与边界见 [ADR-0018](adr/0018-settlement-reconciliation-batch-updates-and-late-settlement.md)；模块文档见
  [Phase 5 月结](modules/phase-five-settlement-reminder.md) 与 [模块边界](architecture/module-boundaries.md)。
- **第一期**：新增 `SettlementReconciliationService`/`SettlementRowInspector`/`SettlementInspectionDataLoader` 只读核对与差异向量；
  月结中心“检查并更新”页面、详情区分权限/锁定/缺推广费/已结清核查、已结清漏单核查只读列表与 CSV 导出；
  `settlement_update_previews/operations/items` 短期凭证、持久化操作项、队列 `ExecuteSettlementUpdateItem`、
  `app:reconcile-settlement-updates` 恢复命令；共享 `SettlementRefreshService`/`SettlementWriteSupport`/`SettlementSupplementService`
  支持批量刷新、补生成、补关联、历史草稿确认刷新，保留导入/批次标识并同步所有引用批次汇总且不重复通知；
  `SettlementAdjustmentEligibility` 统一目标/预留资格；已审核回退校验可再生成成员、保留原文档标识和差额预留、
  下游已锁负余额结转阻断；审批/结清校验上游待处理依赖；订单/账单/补结占用与导入回滚接入检查。
- **第二期**：`SettlementCoverageReader` 已结清覆盖分类；`settlement_late_cases`/`settlement_late_case_events` 个案与不可变历史；
  `settlement_adjustments` 新增 `kind`/`late_case_id`/`revision`/`reserved_target_settlement_id`，迁移仅分类可证明旧记录，
  其余保留 `unknown`；个案提交/退回/重新提交、禁止自审、线下全额已付结案（部分付款/收款方不一致/缺凭据阻断）、
  批准待选目标、明确选择与目标预览、`late_order` 入账、按修订号追加差额、撤销/冲正、目标已结清后续调整；
  `OrderFinancialReader` 暴露 `late_locked`/`late_cases` 并锁定批准/线下已付/已入账订单，Order 状态守卫/更新/提成/导入回滚识别占用；
  `app:business-anomalies` 增加周期重叠、成员错链、跨账单重复订单、待处理个案与未分配补结调整只读盘点。
- **配置与数据库**：新增 migration `2026_12_28_000100_create_settlement_update_operation_tables.php`、
  `2026_12_28_000200_extend_settlement_adjustments_and_create_late_case_tables.php`（存在业务数据时 `down()` 拒绝回滚）；
  四套环境模板新增 `SETTLEMENT_LATE_WRITE_ENABLED=false`，可选 `SETTLEMENT_PREVIEW_TTL_MINUTES=30`、
  `SETTLEMENT_OPERATION_ITEM_TIMEOUT_MINUTES=15`；新增 7 个权限键（`settlements.refresh.batch`、`settlements.runs.supplement`、
  `settlements.reconciliation.export`、`settlements.late.submit/review/post/reverse`），不自动授予旧普通角色；中韩文案同步。
- **本机验证记录**：
  - **完整门禁（2026-12-28）**：`docker compose exec -T app composer ci:check` → **exit 0**（日志 `.local-artifacts/settlement-ci-final3.log`，本地忽略）：
    测试数据库配置检查通过；docs `Documentation checks passed (61 Markdown files, 18 ADRs)`；Pint PASS **781 files**；
    PHPStan **631/631 [OK] No errors**；ModuleBoundary **1 passed (1 assertion)**；全量 PHPUnit **1018 passed / 18,781 assertions**
    （684.62s；无失败/跳过）。`docker compose exec -T vite npm run build` → **exit 0**（597 modules transformed，`✓ built in 1m 10s`，
    JS 1,118.59 kB / gzip 370.71 kB，CSS 303.79 kB / gzip 43.11 kB，保留既有 >500 kB 提示）；`git diff --check` exit 0。
  - 定向测试：`SettlementReconciliationTest`、`SettlementLateSettlementTest`、`SettlementOrderConcurrencyTest`（新增批量预览等待
    在途订单写入并判过期的真实 PostgreSQL 并发测试）、`PhaseFiveSettlementTest`（81 passed / 564 assertions）、
    `OrderLifecycleFinanceTest`/`OrderDetailActionsTest`/`DataImportCommitTest`/`DataImportRollbackTest`/`DataImportConcurrencyTest`/
    `OrderRecoveryInspectorTest`、`SettlementOrderConcurrencyTest`、`OrderSettlementConcurrencyTest`、`LocalizationCompletenessTest`、
    `PermissionCatalogTest`、`ModuleBoundaryTest` 均通过；期间修复受控回退误清汇率状态与生命周期锁定事实多余字段两处回归。
  - 本机浏览器验收（仅本机 dev `gn_system`，隔离验收数据 `ACC-SET-*`（临时本地验收前缀），使用临时本地验收账号/角色与临时同步队列配置，
    验收后已恢复本地 `.env` 开关与队列连接）：`node .local-artifacts/settlement-browser/run.mjs` → **51/51 检查通过**，
    覆盖 A–F 算例检查/确认/刷新/补生成、双窗口并发（一成功一“无变化”）、已审核受控回退与再生、只读权限角色、
    已结清覆盖清单、提交核查、复核、目标预览与补结入账、目标账单溯源、线下全额已付结案、CSV 导出、
    0 console/page error / 0 失败请求 / 0 4xx/5xx；13 张截图位于被忽略的 `.local-artifacts/settlement-browser/shots/`（不提交）。
- **本机开发环境状态**：本机 `gn_system` 已执行两份新 migration；为本地浏览器验收创建了 `ACC-SET-*` 前缀临时代理商/订单/账单/个案及临时验收账号角色（仅本机开发库，不提交、不代表目标环境）；验收后已恢复本地 `.env` 的 `QUEUE_CONNECTION=redis` 并移除临时 `SETTLEMENT_LATE_WRITE_ENABLED=true`，新开关恢复默认 `false`。UAT/Production 未连接、未迁移、未操作。
- **残余/限制**：UAT/Production 未迁移、未部署、未验收；第二期写入默认关闭，线下付款证据/目标选择/撤销冲正/自审规则
  仍待业务确认后再由 UAT 显式开启；已审核更正仍需逐单受控回退，不提供批量回退；下游已锁定负余额结转会阻断源账单；
  本机浏览器验收使用隔离本地数据与临时同步队列，不代表目标环境异步队列/真实历史数据/性能已验证；历史 `unknown` 调整和
  疑似重复导入只转人工核查，不自动归类。

## 2026-12-26 订单操作异常重试与财务预览一致性修复（第七轮，本机分支，未发布）

- 本机分支 `feature/order-lifecycle-date-consistency` 工作区在第六轮（下方 2026-12-25 记录，保留不删）之后继续第七轮。
  **当前状态：本机实现、定向回归、完整本地门禁、前端构建、依赖审计、浏览器与视觉验收均已完成并通过；本轮将提交并推送至既有 PR #88（不新建 PR）；最新提交 head、PR 与远端 CI 状态以 PR #88 最新运行和最终交付说明为准，本文不预写新 CI 已通过；尚未合入 `develop`/`main`、未创建 RC、未部署或验收 UAT/Production。**
  本轮为缺陷修复：**无新增 ADR、migration、环境变量、权限键、Composer/npm 依赖或缓存键**；两个生命周期开关默认值不变；`.env.testing.example` 与本地 `.env.testing` 保持两开关 `false`。
- 决策补充见 [ADR-0017](adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md) 第七轮补充；文档同步更新
  [ADR-0017](adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md)、[文档导航](README.md)、[生命周期与恢复](modules/order-lifecycle-recovery.md)、
  [订单中心](modules/order-management.md)、[上线手册](operations/order-lifecycle-date-rollout.md)（第 15 节与验收项 35–38）、
  [完整运维手册](operations/operations-manual.md)、[小白运维指南](operations/beginner-operations-guide.md)与根目录 README。
- **R7-01 页面层合法重试与状态变化提示**：`OrderStatusTransitionService::recordedOperationAction()`（按 `(order_id, operation_id)`，UUID 校验）经 `OrderManagementWorkspace::recordedOperationAction()` 暴露给页面；`OrderDetail::deleteOrder()`、`changeOrderStatus()`、`restoreOrder()`、`restoreOriginal()` 在面板/表单预检前识别已记录操作并直达 workspace/gateway 重放（摘要、目标、操作人、权限仍由 `replayFor()`/`authorizeReplay()` 校验）；`deletePanel()` 使用 `withTrashed()` 并返回 `trashed`/`state_changed`，`restorePanel()` 返回 `trashed`/`state_changed` 并补齐 view 鉴权，`changeStatus()` 对 trashed 订单抛状态变化提示而非 404；订单已被其他页面/用户删除、状态已变化或删除后恢复再收到旧删除请求时清理旧弹窗/临时输入、刷新或跳转订单中心并提示 `orders.detail.state_changed_refresh_required`（中韩成对）；旧页面 `render()` 检测已删除订单时显示 `data-test="state-changed-notice"`、隐藏过期操作入口与过期状态弹窗；无回收站权限删除后跳转订单中心，失去删除权限后重放被拒绝（403）。
- **R7-02 编辑页删除收费明细财务预览**：`OrderEdit` 提取 `refreshFinancialPreviews()` 统一调用直客与代理预览，`mount`/`updatedOccurredOn`/`updatedItems`/`removeItem(int, OrderManagementWorkspace)` 使用；删除非零明细后立即显示直客提示/更新代理预计提成与差额，金额恢复原值且消费日期未变时提示消失；零金额明细、仅改备注、连续删除、只剩一条、删除后不保存不改数据库均覆盖；金额仍为各行 `amount_krw` 合计，未改计算与保存事务规则。
- **R7-03 历史请求目标状态重放**：`REPLAY_ACTION_MAP` 集中保存 `action`+`target`；`changeStatus()` 在 `target===from`/`plan()` 前优先识别历史请求，目标不一致或映射缺失（含 `restore_original` 被复用为 `restore_completion`）返回 `idempotency_conflict`；后续流转后重放原始请求不重新执行副作用；网关 `completeExisting()` 对已记录首次完成无原因请求在回退留有快照后仍按首次完成重放解析；网关合法重放不再触发额外 `ReportDataVersion::bumpAfterCommit()`。
- **R7-04 自动化测试**：新增 `OrderDetailStateConsistencyTest`（12 tests/77 assertions，旧页面删除/状态/恢复重试、同请求改载荷冲突、两页面先后删除、删除恢复后重放、旧页面渲染提示、无回收站权限、失权、状态后续流转）、`OrderLifecycleReplayTest`（8/92，I01–I08 含跨语言与缓存版本）、`OrderEditFinancialPreviewTest`（8/122，F01–F08）；全量 PHPUnit 从第六轮 970 passed/18,022 assertions 增至 **998 passed / 18,313 assertions**（+28 tests / +291 assertions）。
- **R7-05 文档与发布前检查**：上述文档已同步；README 保持第七轮简要状态，详细记录集中在本文；UAT/Production 验收项已补入上线手册第 15 节与第 6 节 35–38。
- **R7-06 已知限制（暂缓）**：`OrderReasonPolicy::hashText()` 将任一受支持语言下与标准原因标签相同的用户手动输入归一为空，导致手动填写“信息误录”与未填写说明使用相同摘要；影响低，本轮仅记录，不修改历史快照/摘要格式或新增数据库字段，后续如需严格区分用户原始说明与自动审计说明再独立规划。
- **验证记录（本机，2026-12-26）**：
  - **定向回归**：`OrderDetailStateConsistencyTest` 12/77、`OrderLifecycleReplayTest` 8/92、`OrderEditFinancialPreviewTest` 8/122；`OrderStatusTransitionTest` 45/6,990、`OrderStatusTransitionUiTest` 19/599、`OrderDetailRound5Test` 7/379、`OrderDetailActionsTest` 7/197、`OrderManagementTest` 23/198、`OrderLifecycleAccessTest` 3/115、`OrderRecoveryTest` 9/157、`OrderReasonPolicyTest` 9/103、`LocalizationCompletenessTest` 4/259、`OrderLifecycleConfigTest` 2/14 均通过。
  - **完整门禁（显式 false 开关）**：`docker compose exec -T -e ORDER_LIFECYCLE_RECOVERY_ENABLED=false -e ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false app composer ci:check` → **CI_CHECK_EXIT=0**（日志 `.local-artifacts/round7-ci-final.log`，本地忽略）：测试数据库配置检查通过；docs `Documentation checks passed (60 Markdown files, 17 ADRs)`；Pint PASS **754 files**；PHPStan **606/606 [OK] No errors**；ModuleBoundary **1 passed (1 assertion)**；全量 PHPUnit **998 passed / 18,313 assertions**（565.87s；无失败/跳过）。
  - **前端构建**：`docker compose exec -T vite … npm run build` → **BUILD_EXIT=0**（`✓ built in 1m 2s`；**597 modules transformed**；`public/build/assets/app-D2eQgep6.css` 303.26 kB/gzip 43.05 kB、`app-CjKT760K.js` 1,118.59 kB/gzip 370.71 kB；保留既有 >500 kB 提示）。
  - **依赖安全审计**：`docker compose exec -T app composer audit` → `No security vulnerability advisories found.`；`docker compose exec -T vite npm audit --audit-level=high` → `found 0 vulnerabilities`。
  - **本机浏览器与视觉验收**（仅本机 dev 临时数据，不提交、不代表 UAT/Production 验收）：
    - 阶段 2（`/orders/{id}` 主应用，组合删除）：`node .local-artifacts/round7/browser/smoke-main.mjs` → **17/17 检查通过**：三浏览器（A/B/C）打开同一已完成直客订单；A 删除成功后 B 旧页面提交不 404 并刷新为已删除页且弹出“订单已被删除或状态已变化…”提示；C 旧页面交互渲染 `state-changed-notice` 并隐藏过期操作入口与状态弹窗；删除后恢复原完成弹窗显示 `direct-payment-gap-hint`（恢复专用文案）；随后恢复订单回到已取消；既有直客完成单 `#337` 编辑页删除明细后出现直客提示、改回原金额后提示消失；临时代理完成单编辑页删除明细后预览刷新为 6,000/9,000/-6,000 且不显示直客提示；0 console/page error、0 failed request、0 HTTP≥400、0 raw key。
    - 阶段 0（`ORDER_LIFECYCLE_RECOVERY_ENABLED=false`、`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false`，临时 8081 应用容器）：`node .local-artifacts/round7/browser/smoke-stage0.mjs` → **13/13 检查通过**：已取消订单显示“移入回收站”入口与旧软删除弹窗标题/描述、无直客提示、允许空原因删除、toast“订单已移入回收站”、已删除页徽标与原状态、恢复订单回已取消；0 console/page error 与网络异常。
    - 视觉审查：已逐张查看关键截图（删除弹窗直客提示、旧页面状态变化提示、恢复原完成提示、直客编辑删除明细/金额恢复、代理编辑预览、阶段 0 软删除弹窗/已删除页/恢复页），布局、提示文案与按钮状态正常，无重叠/截断；截图位于忽略目录 `.local-artifacts/round7/browser/shots/`（不提交）。
    - 本机 dev 临时数据：`acceptance.round6@example.invalid`（用户 46、角色 5）与 `【验收R7】` 前缀临时客户/订单（`#367`–`#372` 等）由本地脚本创建，仅存在于本机 `gn_system`，不提交、不涉及 UAT/Production。
- **残余/限制**：**UAT/Production 未部署、未迁移、未验收**；本轮无新 migration/环境变量/依赖，沿用既有发布流程与阶段开关；目标环境的旧页面重试/状态变化提示、跨动作/跨语言目标重放、编辑页预览刷新、无回收站权限/失权、真实浏览器与移动端表现、备份恢复均未验证；直客付款缺口仍在（`active`/`voided` 不代表已付款/已追回，完整付款状态机/对账另立 ADR）；旧只读 `previewAction` 无 UI 提示；无到院历史单撤销后恢复仍要求真实到院与凭证；旧审计无快照只能只读核查、不自动恢复；`soft_delete` 仍只支持已取消订单；BD 跨季度更正、advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在；R7-06 摘要歧义为已知限制；本机结果不代表 UAT/Production 已验证。

## 2026-12-25 订单生命周期兼容性与一致性修复（第六轮，本机分支，未发布）

- 本机分支 `feature/order-lifecycle-date-consistency` 工作区在第五轮（下方 2026-12-24 记录，保留不删）之后继续第六轮。
  **当前状态：本机实现与完整本地门禁、前端构建、安全审计及本机只读浏览器冒烟均已完成并通过；本轮将提交并推送到既有 PR #88（不新建 PR）；最新提交 head、PR 与远端 CI 状态以 PR #88 最新运行和最终交付说明为准，本文不预写新 CI 已通过；尚未合入 `develop`/`main`、未创建 RC、未部署或验收 UAT/Production。**
  本轮**无新增 migration、环境变量、权限键、Composer/npm 依赖或缓存键**；两个生命周期开关默认值不变；`.env.testing.example` 与本地忽略的 `.env.testing` 显式补充两开关 `false`。
- 决策见 [ADR-0017](adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md)（修订 ADR-0015/0016 的删除动作开关矩阵、软删除财务保护、幂等动作识别/原因摘要、直客提示覆盖范围）；文档同步更新
  [ADR 目录](adr/README.md)、[文档导航](README.md)、[ADR-0015 修订提示](adr/0015-unsettled-order-status-transition.md)、
  [ADR-0016 修订提示](adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)、[生命周期与恢复](modules/order-lifecycle-recovery.md)、
  [订单中心](modules/order-management.md)、[上线手册](operations/order-lifecycle-date-rollout.md)、[完整运维手册](operations/operations-manual.md)、
  [小白运维指南](operations/beginner-operations-guide.md)、[测试与数据库隔离](development/testing.md) 与根目录 README。
- **R6-01 默认开关旧删除能力**：`OrderLifecycleActionEvaluator::resolveDeleteAction()` 统一解析删除动作；阶段 0/1（`combined_actions_enabled=false`）已取消订单经统一删除确认弹窗执行旧 `soft_delete`（原因 5 码非必选、说明选填、`other` 必填说明、不写完成快照、不改提成/提醒），待完成/已完成无删除入口；阶段 2 使用 `delete_with_effects`（已完成另需恢复开关；非标准 `false/true` 不会放行已完成删除）；`OrderManagementWorkspace::deleteOrder()` 为统一执行入口，按 `requestId` 已记录操作（`deleted`/`delete_with_effects`）路由重放，`softDelete` workspace 可见性允许 `withTrashed`；`deleteImpactRows()` 按 `summary.will_rollback/will_cancel` 生成真实影响行；不恢复旧分散按钮。
- **R6-02 跨动作幂等**：`replayFor()` 与并发 `persistOperation()` 校验落库动作必须属于本入口允许集合（`updated/corrected`、`cancelled`、`reopened`、`deleted`、`restored`、`rollback_completed`、`void_completed`、`delete_with_effects`、`complete_existing/reconfirmed`、`restore_completion/restore_original`），跨动作复用同一 `requestId` 返回 `idempotency_conflict`；继续校验订单、操作人、载荷摘要与重放权限。
- **R6-03 删除财务保护统一**：`OrderLifecycleActionEvaluator::addNonCompletedDeletionBlockers()` 同时用于 `delete_with_effects` 非完成分支与 `soft_delete`：直客 `active` 提成/代理 `order_commissions` → `commission_snapshot_invalid`；存在明细且合计≠订单金额 → `order_items_amount_mismatch`；空明细/零金额/仅 `voided` 提成允许；`DatabaseOrderLifecycleGateway::softDelete()` 在状态/版本校验后写入前复用评估器并 `throwIfBlocked()`，失败整事务回滚；`orders.errors.order_items_amount_mismatch` 中韩双语补齐。
- **R6-04 多语言幂等**：`OrderReasonPolicy::hashText()` 使摘要使用稳定 `reason_code` 与归一化说明；空说明或等于该码在 `zh_CN`/`ko_KR` 标准标签时摘要 `reason` 归一为空，用户显式说明仍参与摘要；审计/快照/订单展示仍保存首次请求 Locale 文本；历史旧摘要仅在“本次归一化说明为空 + 原因码一致 + 旧行 `reason` 为受支持 Locale 标准标签”时做 legacy 候选比较，不重写历史行。
- **R6-05 直客提示覆盖**：评估器摘要提供 `direct_commission_affected`（直客且 `commission.original.id` 非空或 `commission.expected` 非空）；`panel()` 各目标、`deletePanel()`、`restorePanel()`、只读 `previewAction()` 均携带。统一提示 partial `_direct-payment-gap.blade.php`（`data-test="direct-payment-gap-hint"`、`data-payment-gap-context="status|delete|restore|edit"`）；覆盖直客已完成回退/作废、删除已完成、重新确认重建提成、恢复原完成状态（状态弹窗与删除后恢复弹窗）及 `OrderEdit` 更正直客已完成订单财务字段（`OrderManagementWorkspace::previewOrderUpdate()` 按网关相同规则判定，含 `owner_changed`）；直客取消/重开、删除待完成/已取消、普通非财务字段编辑及代理商订单不显示；新增 `orders.detail.direct_payment_gap_restore_title/hint`、`orders.edit.direct_commission_gap_title/hint` 与 `orders.detail.delete_modal_soft_description`（中韩成对）；`OrderEdit` 页初始无提示、改金额/日期/项目合计后出现；不新增确认弹窗/勾选框/权限，不引入付款状态机。旧页面 `action-preview` 钩子已移除，旧只读 `previewAction` 不承担 UI 提示。
- **R6-06 测试与测试环境**：`OrderStatusTransitionTest` **45**（+6：默认开关旧删除、跨动作幂等、四组合删除矩阵、旧软删除财务保护、Locale 切换/历史摘要兼容、直客影响标记）；`OrderStatusTransitionUiTest` **19**（+3：默认开关删除弹窗、直客提示覆盖状态/删除/恢复弹窗与韩文文案、`OrderEdit` 财务字段提示）；`OrderLifecycleConfigTest` **2**（+1 环境模板开关默认关闭）；`OrderManagementTest` **23**（两条旧 UI 用例从强制 `true/true` 恢复为显式 `false/false` 默认路径）；全量 PHPUnit 从第五轮 960 passed/17,877 assertions 增至 **970 passed / 18,022 assertions**（+10 tests / +145 assertions）。`.env.testing.example` 显式加入两开关 `false`，测试显式 `config(['order_lifecycle.*' => ...])`，不依赖开发机 `.env`。
- **验证记录（本机，2026-12-25）**：
  - **完整门禁（显式 false 开关）**：`docker compose exec -T -e ORDER_LIFECYCLE_RECOVERY_ENABLED=false -e ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false app composer ci:check` → **CI_CHECK_EXIT=0**（日志 `.local-artifacts/round6/ci-check.log`，本地忽略目录）：测试数据库配置检查通过；docs `Documentation checks passed (60 Markdown files, 17 ADRs)`；Pint `lint:check` PASS **751 files**；PHPStan **606/606 [OK] No errors**；架构检查 `ModuleBoundaryTest` **1 passed (1 assertion)**；全量 PHPUnit **970 passed / 18,022 assertions**（510.28s；无失败/跳过）。另一次独立全量 PHPUnit（默认 `.env.testing` 同步为 false）同样 **970 passed / 18,022 assertions**（550.35s）。
  - **前端构建**：`docker compose exec -T vite sh -lc 'npm run build …'` → **BUILD_EXIT=0**（`✓ built in 43.80s`；**597 modules transformed**；`public/build/assets/app-D2eQgep6.css` 303.26 kB/gzip 43.05 kB、`app-CjKT760K.js` 1,118.59 kB/gzip 370.71 kB；保留既有 >500 kB 提示）。
  - **依赖安全审计**：`docker compose exec -T app composer audit` → `No security vulnerability advisories found.`；`docker compose exec -T vite npm audit --audit-level=high` → `found 0 vulnerabilities`。
  - **本机只读浏览器冒烟**（仅本机 dev，不提交、不代表 UAT/Production 验收）：针对本机开发库直客已完成订单 `#338`（`/orders/338` 与 `/orders/338/edit`，只打开弹窗/编辑页改变表单显示，不点击提交、不写业务数据）执行 `node .local-artifacts/round6/browser/smoke.mjs` → **16/16 检查通过**（0 console error / 0 page error / 0 failed request / 0 HTTP≥400）：详情页与编辑页加载；状态弹窗未选目标无提示、选择回退/作废目标显示 `direct-payment-gap-hint` 且仅 1 处、取消关闭无提交；`OrderEdit` 初始无提示、改金额后出现编辑页提示；无 raw key。截图在忽略目录 `.local-artifacts/round6/browser/`。为只读访问本机 dev 数据，临时创建了本机 dev 专用角色/账号（`business_roles.key=acceptance_round6_browser`、`users.id=46`、`acceptance.round6@example.invalid`，代码与截图均不提交）；未操作 UAT/Production 数据库。
- **残余/限制**：**UAT/Production 未部署、未迁移、未验收**（本轮无新 migration/环境变量，沿用现有发布流程与阶段开关）；目标环境的四组合删除矩阵与默认关闭旧删除行为、旧软删除财务保护与中韩阻断提示、跨动作/跨语言幂等及历史摘要兼容、直客提示覆盖与编辑页提示、真实 Redis/浏览器/移动端表现、备份恢复均未验证；本机浏览器仅做只读冒烟。
  直客付款缺口仍在（`active`/`voided` 不代表已付款/已追回，完整付款状态机/对账另立 ADR）；旧只读 `previewAction` 无 UI 提示；无到院历史单撤销后恢复仍要求真实到院与凭证；旧审计无快照只能只读核查、不自动恢复；`soft_delete` 仍只支持已取消订单；BD 跨季度更正、advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在；本机结果不代表 UAT/Production 已验证。

## 2026-12-24 订单详情弹窗化、原因策略与无到院历史单撤销（第五轮，本机分支，未发布）

- 本机分支 `feature/order-lifecycle-date-consistency` 工作区在第四轮（下方 2026-12-23 记录，保留不删）之后继续第五轮。
  **当前状态：本机实现、完整自动化门禁（docs/Pint/PHPStan/ModuleBoundary/PHPUnit）与浏览器验收均已完成并通过；本轮已推送并更新既有 PR #88（不新建 PR）：PR #88 open、未合并、mergeable=true（base `develop`）；首次推送 head `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`，依赖修复提交 `b8d5020` 已推送，测试修复提交（`tests/Feature/OrderManagementTest.php` + 本轮文档）本次推送后 head 继续前移（最新 head/状态以 PR #88 最新状态与 lead 交付说明为准）。CI 两轮失败均已定位并修复：run 51708784095 审计公告失败（`spomky-labs/pki-framework` 1.6.4 → 1.7.0，已在 run 51713543585 的 audit step 验证通过）；run 51713543585 两个 `OrderManagementTest` 用例失败（测试环境开关假设问题，非产品回归；已显式置开关修复，定向复跑 2 passed/27 assertions，随本次提交推送）；最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准；尚未合入 `develop`/`main`、未创建 RC、未部署或验收 UAT/Production**；当前目标环境运行状态仍以 2026-12-16 只读核验记录为准。
  本轮新增 1 个 migration，**无新增环境变量、Composer/npm 依赖、权限键或缓存键**；两个生命周期开关未改（默认 `false`）。
- 决策见 [ADR-0016](adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)（修订 ADR-0015 的 UI 入口/原因规则/回退到院前提/删除校验范围）；文档同步更新
  [ADR 目录](adr/README.md)、[文档导航](README.md)、[ADR-0015 修订标注](adr/0015-unsettled-order-status-transition.md)、
  [生命周期与恢复](modules/order-lifecycle-recovery.md)、[订单中心](modules/order-management.md)、[上线手册](operations/order-lifecycle-date-rollout.md)、
  [完整运维手册](operations/operations-manual.md)、[小白运维指南](operations/beginner-operations-guide.md)与根目录 README。
- **详情页 UI 重构**：标题右侧仅保留「更正订单」（`can_edit`）/「更改状态」/「更多操作」；标题附近显示订单状态、结算状态（`settlement_state`：直客提成已固化/未结算；代理商月结状态/待结算/未结算；已删除订单数据为 `not_applicable`，页面改显示“已删除”与原状态徽标）
  与财务锁定徽标及具体锁定原因（`lock_facts`：结算引用、结算差额、BD reviewed/confirmed 明细、BD 调整）。首屏移除大面积操作卡片、旧常驻按钮、旧原因区、旧完成面板、旧预览、重复说明与全局阻断聚合；
  未选目标不加载/渲染原因、到院候选、消费日期、凭证与影响，也不显示硬性业务阻断；可补充输入（到院/凭证/消费日期）显示为输入区而非全局不可执行；硬阻断只在选定目标后展示；硬阻断时只展示目标、阻断与历史核查摘要并禁用确认（不渲染可编辑输入），可执行时才渲染输入与影响。
  「更改状态」统一弹窗按目标动态渲染；切换目标清空无关临时输入；已有有效预约/消费日期/凭证直接复用，已有凭证默认折叠、补充上传收起，无 `order_evidence.upload` 隐藏上传；提交 `expectedVersion`/`requestId`，失败不保留乐观状态。
  删除移入「更多操作」并打开独立确认弹窗（取消/关闭无写入、重置字段）；已删除订单从「更多操作」恢复订单（恢复为已取消）或恢复原完成状态；锁定/无权限/开关关闭时隐藏相应入口；
  直客付款锁定提示显示在「更改状态」与删除确认弹窗内（`data-test="direct-payment-gap-hint"`，文案键 `orders.detail.direct_payment_gap_title/hint`）；第四轮 `status-direct-warning` 钩子随旧面板移除；旧 `action-preview`/`OrderEdit` 仍未显示同一提示。
  旧按动作按钮/预览/完成面板/原因区不再渲染，旧后端 gateway/workspace 接口保留兼容；旧详情页 Livewire 动作（旧 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等）已随重构移除。
- **原因策略 `OrderReasonPolicy`**：8 码 `duplicate/misentry/test/wrong_link/no_arrival/customer_cancel/customer_request/other`；普通非首次动作必选原因类型、说明选填；
  选 `other`、提交真实到院补录（`appointmentArrivedAt`）、重新确认财务字段变化（`financial_fields_changed`）或重新确认时显式更换消费日期（按财务更正处理，需 `orders.correct`，缺权限时面板即显示 `forbidden` 硬阻断）必须说明；正常首次完成无需原因（`reason_code=NULL`、`reason=""`，不默认 `other`）；
  说明为空时以当前 Locale 标准原因标签（`order_lifecycle.reasons.{code}`）写审计/操作行/快照并保留 `reason_code`；空说明/缺类型分别抛 `orders.errors.reason_description_required`/`orders.errors.reason_code_required`；
  非法/不适用码抛 `order_lifecycle.errors.invalid_reason_code`；`cancel` 含 `customer_cancel`、`reopen`/恢复/重新确认含 `customer_request`、回退/作废/删除含 `no_arrival`；`restore`（回收站恢复为已取消）不记录原因、`soft_delete` 可选类型；`OrderEdit` 仍必填类型+说明但默认改为空占位。
  首次完成成功后的幂等重放仍按首次完成接受原无原因请求；`payload_hash` 纳入规范化 `reason_code`/`reason`，同键同载荷同操作人重放、异载荷/异操作人/异订单 `idempotency_conflict`。
- **无到院历史订单撤销边界**：`rollback_completed`/`void_completed`/`delete_with_effects`（completed）不再要求有效到院（已从回退前校验移除 `appointment_missing`）；不自动关联/新建预约，不使用客户档案最近 `arrived_at`/当前时间/推测时间补造事实；
  统一入口不回传到院字段（旧网关 `rollbackCompleted`/`voidCompleted` 的可选到院参数仅保留给显式兼容调用）。三条路径继续校验未结算/BD 锁、`first_registration_time_missing`、`commission_snapshot_invalid`/`duplicate_active_commission`、`order_items_amount_mismatch`、权限/开关/版本/幂等/期间锁/到院行锁。
  **恢复/重新确认仍要求真实到院与凭证**：`restore_completion`/`restore_original`/`complete_existing`（重新确认）继续校验 `appointment_missing`/`evidence_required`/首次登记时间/提成与金额快照/历史分类；
  无到院历史单作废/删除后，「恢复原完成状态」弹窗缺到院/凭证时只展示硬阻断并禁用提交、**不提供到院/凭证补录**；页面已删除提示“恢复后需重新打开才能继续使用”，推荐操作路径为先「恢复订单」→重新打开→在「更改状态」弹窗重新确认完成（可补录真实到院+上传凭证；恢复为已取消后直接选「已完成」也走同一重新确认/补录校验），已有真实到院/凭证的快照可直接经恢复弹窗填写原因恢复；已删除锁定单的“恢复订单”也由服务端未结算守卫拒绝。
- **删除统一财务保护**：`delete_with_effects` 完成态纳入与回退/作废相同的回退前校验（首次登记时间、提成快照、金额明细、重复 active、未结算/BD 锁），通过后先写快照再撤销完成效果/取消提醒/移入回收站；
  待完成/已取消删除不写完成快照，但保留未结算/BD 锁、提成异常（直客已有 active 或代理商已有提成 → `commission_snapshot_invalid`）与金额明细一致性检查（存在明细时合计须等于订单金额；无明细/零金额不因该检查阻断）；
  失败整事务回滚、无部分快照/半清理；删除不能绕开财务/快照保护；`ReportDataVersion::bumpAfterCommit()` 保持提交后失效。
- **原因码 migration**：新增 `database/migrations/2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`：`up()` 重建 `order_lifecycle_snapshots_reason_code_check` 为 8 码且保留 `NULL`；`down()` 在存在 `no_arrival`/`customer_cancel`/`customer_request` 快照记录时抛 `RuntimeException` 拒绝自动回滚，无新码时恢复旧五码 CHECK；`up()` 可重复执行；不改表/列/索引/既有行。
  **本机开发库 `gn_system` 已执行 `php artisan migrate`，迁移状态为 `Ran`；UAT 与 Production 未执行、未操作、未部署**；须按上线手册第 12–13 节分别备份后由标准发布流程执行并核对 `migrate:status` 与约束定义。
- **查询与缓存**：详情页渲染改用 `OrderManagementWorkspace::detail($orderId, withActions: false)`，跳过旧 `describeActions` 与旧 `complete_existing` 预览；未选目标只计算目标可见性/可补充输入标志与全局锁事实，不加载原因选项/到院候选/当前预约/凭证列表/影响预览；
  `deletePanel()`/`restorePanel()` 仅在打开对应弹窗时计算；`candidates()` 仅在 `requires_appointment` 时查询；面板/删除/恢复/候选按请求缓存，唯一候选/已有日期自动复用；不新增缓存键、不改看板 `v14` 与失效时机。
- **验证记录（本机，2026-12-24）**：
  - **完整本地门禁**：`docker compose exec -T app composer ci:check` 全部子步骤通过（日志 `.codex-temp-php/round5-ci2.log`）：测试数据库配置检查通过；docs：`Documentation checks passed (61 Markdown files, 16 ADRs)`；Pint `lint:check` PASS **751 files**；PHPStan **606/606 [OK] No errors**；架构检查（`ModuleBoundaryTest`）**1 passed (1 assertion)**；全量 PHPUnit **960 passed / 17,877 assertions**（Duration 565.53s；无失败/跳过）。说明：PowerShell 直接包装因 docker stderr 的 git dubious ownership 与 PHPUnit result cache 权限警告显示 exit 1，但 composer 链日志无任何 `Script ... returned with error code`，各子步骤均 PASS（result cache 权限警告不影响测试通过）；**push 时 pre-push hook 已运行并通过**（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions，562.08s；npm build 597 modules，55.60s）。
  - **前端构建**：`docker compose exec -T vite sh -lc 'npm run build …; echo BUILD_EXIT=$?'` → **BUILD_EXIT=0**；构建成功（`✓ built in 52.82s`；第二次运行同样成功；**597 modules transformed**）；`public/build/assets/app-BPyOkR_C.css` 307.83 kB（gzip 43.54 kB）、`app-CjKT760K.js` 1,118.59 kB（gzip 370.71 kB），产物为 22:05 版本（manifest 22:05:48 更新；日志 `.codex-temp-php/round5-build.log`）。直接 PowerShell 包装因 docker stderr 插件提示显示 exit 1，属包装层提示。
  - **文档门禁**：`docker compose exec -T app composer docs:check` → **exit 0**，`Documentation checks passed (61 Markdown files, 16 ADRs)`（与完整 ci 输出一致；61 含未跟踪 `docs/manuals/business-user-manual.md`、本机验收记录 `.codex-temp-php/round5-browser/acceptance-report.md` 与 `.workbuddy` 记忆文件；仓库跟踪文档含新增 ADR-0016 共 56 篇/16 ADRs）。
  - **测试变更（最终）**：新增 `OrderReasonPolicyTest` 9、`OrderLifecycleReasonMigrationTest` 6、`OrderDetailRound5Test` 7；重写 `OrderStatusTransitionTest` 39、`OrderStatusTransitionUiTest` 16、`OrderDetailActionsTest` 7；更新 `OrderManagementTest` 23、`DirectCustomerOrderCommissionTest` 14；`LocalizationCompletenessTest` 4（含数据提供器）随中韩新增键通过；其余既有测试回归通过。全量 PHPUnit 从第四轮基线 916 passed/10,702 assertions 增至 **960 passed/17,877 assertions**（+44 tests / +7,175 assertions；逐类计数按最终测试文件与 `round5-ci2.log` 核对）。
  - **本机浏览器验收**（2026-12-24，仅本机 dev；临时账号/订单）：12 张截图在未跟踪 `docs/manuals/round5-screenshots/`（`01-order-detail-initial.png`、`02-status-modal-empty.png`、`03-status-modal-rollback.png`、`03b-status-modal-pending-rollback.png`、`04-status-modal-other-required.png`、`05-more-actions-menu.png`、`06-delete-modal.png`、`07-locked-order.png`、`07b-locked-bd-order.png`、`08-void-success.png`、`09-deleted-restore.png`、`09b-deleted-restore-modal.png`）；只读检查 45/45、写流程 38 项 37 通过（1 项为验收脚本误断言：代理单首次完成不生成术后提醒，属既有设计）、服务层 16/16、最终探针 5/5；0 console error / 0 失败请求 / 0 HTTP>=400；`#340`/`#343` 只读未改动；无到院 `#350`/`#361` 类可作废/删除，恢复/重新确认仍要求真实到院+凭证；已删除恢复走官方路径；截图不提交、不代表 UAT/Production 已验收。
    详细记录见未跟踪 `.codex-temp-php/round5-browser/acceptance-report.md`（**不提交**）。
  - **本机开发库迁移**：`php artisan migrate:status` 显示 `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes` = `Ran`（batch 38，2026-12-24，本地开发环境 `gn_system`）；UAT/Production 未执行、未操作、未部署。
  - **提交/推送/PR/CI（2026-12-25 更新；两轮失败与修复）**：已推送并更新既有 PR #88（不新建 PR）；PR #88 open、未合并、mergeable=true（base `develop`；首次推送时 updated 2026-12-25T02:22:31Z，此后 head 随修复提交前移）。首次推送 head 为 `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`（`d27ef02` 代码/迁移/语言/Blade/测试等 + `8e18b38` 文档 + `f6ab0cf` 最终验证文档）；push 时 pre-push hook 已运行并通过（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions，562.08s；npm build 597 modules，55.60s）。**run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）结论 failure**：`production-images` success；`ci` job 在 step 13 `Audit PHP dependencies` 失败、step 15 `Run CI Checks` skipped。原因：上次成功 run 51331755489（2026-12-23 12:41Z）之后新披露的安全公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，2026-12-23T19:58Z 发布，affected `>=1.6.2,<1.6.5`；经 `laravel/passkeys`→`web-auth/webauthn-lib`→`web-auth/cose-lib` 传递）；**非代码/测试失败**。**修复 1（依赖，已生效）**：定向更新锁文件 `spomky-labs/pki-framework` 1.6.4 → 1.7.0（仅 `composer.lock` 1 个包；无 `composer.json` 变更；0 installs / 1 update，无新增包）；`composer audit` → `No security vulnerability advisories found.`；`SecurityTest`/`AuthenticationTest`/`TwoFactorChallengeTest` 13 passed/40 assertions；随提交 `b8d5020 fix(deps): update pki-framework for composer audit and record CI state` 推送，**在 run 2 的 `Audit PHP dependencies` step 验证通过（composer audit 通过）**。**run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）结论 failure**：`production-images` success；`ci` step 13 `Audit PHP dependencies` success；但 step 15 `Run CI Checks` failure：**958 passed / 17,860 assertions，2 failed 均在 `OrderManagementTest`**（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）。根因：这两个重写的旧 UI 用例依赖 `deleteOrder` 新入口但未显式设置生命周期开关；本机 `.env` 为 true 而 CI 隔离 `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除；**属测试环境假设问题，不是产品回归**。**修复 2（测试）**：在 `tests/Feature/OrderManagementTest.php` 这两个方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`；已用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 复现 CI 环境定向跑两用例 → **2 passed / 27 assertions**；测试修复（`tests/Feature/OrderManagementTest.php` + 本轮文档更新）已随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；**最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准，不预写新 run 已通过**。未合入 `develop`/`main`、未创建 RC、未部署/验收 UAT/Production。
- **未验证项与残余风险**：**UAT/Production 未部署、未迁移、未验收**；目标环境的 migration/`down()` 保护、8 码原因矩阵与标准审计文本、无到院历史单撤销与恢复引导、删除完成态统一校验/待完成与已取消删除保护、锁定订单任意入口拒绝、取消/关闭弹窗无写入、已删除恢复入口、
  中韩新增文案、查询性能与真实历史数据上的清单表现、备份恢复均未验证。直客付款缺口仍在（`active`/`voided` 不代表已付款/已追回，完整付款状态机/对账另立 ADR）；`action-preview`/`OrderEdit` 仍未显示统一面板的直客付款提示；
  无到院历史单撤销后无真实到院/凭证无法恢复；`delete_with_effects` 更严格（缺首次登记时间、提成/金额明细不自洽的完成单，以及金额明细不一致/提成异常的待完成/已取消单需先更正或人工核查）；
  旧审计无快照回退不自动恢复；旧详情页 Livewire 旧动作方法已移除、旧后端与 workspace 兼容调用保留；BD 跨季度更正、advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在；本机结果不代表 UAT/Production 已验证。

## 2026-12-23 未结算订单状态自由更正（第四轮，本机分支，未发布）

- 本机分支 `feature/order-lifecycle-date-consistency` 在第三轮（下方 2026-12-22 记录，保留不删）之后继续第四轮；
  **已完成本机实现与完整本地门禁；未合入 `develop`/`main`、未创建 RC、未部署或验收 UAT/Production**；当前目标环境运行状态仍以
  2026-12-16 只读核验记录为准。本轮无新增 migration/表/列、环境变量、Composer/npm 依赖或权限键；`.env` 两个开关未改（默认 `false`）。
- 决策见 [ADR-0015](adr/0015-unsettled-order-status-transition.md)；文档同步更新[生命周期与恢复](modules/order-lifecycle-recovery.md)、
  [订单中心](modules/order-management.md)、[月结/提醒](modules/phase-five-settlement-reminder.md)、
  [BD 季度提成](modules/phase-six-bd-quarterly-commission.md)、[报表口径](modules/phase-six-reporting-configuration.md)、
  [上线手册](operations/order-lifecycle-date-rollout.md)、[完整运维手册](operations/operations-manual.md)、
  [小白运维指南](operations/beginner-operations-guide.md)与根目录 README。
- **六方向统一入口与动作复用**：订单详情页新增统一“更改订单状态”面板（`OrderStatusTransitionService`/`OrderStatusChangeData`，
  `OrderManagementWorkspace::statusTransitionPanel`/`changeStatus`）作为六方向主入口；未选目标时旧按动作按钮/预览保留兼容，选择目标后旧按钮区隐藏，
  由统一面板预览并一次提交。六方向复用 `complete_existing`、`cancel`、`rollback_completed`、`void_completed`、`reopen`、`restore_completion`；
  `cancelled → completed` 在同一事务一步完成，按历史分类与快照差异/凭证自动选首次确认/快照恢复/重新确认，不暴露 `pending` 中间态，版本只推进一次。
  权限按路径：首次确认（无快照）需 `orders.complete`；有快照重新确认或快照恢复需 `orders.restore_completion`（重新确认不要求 `orders.complete`）；
  来自 `cancelled` 的完成路径均需 `orders.reopen`；重新确认财务字段变化加 `orders.correct`，缺/补凭证加 `order_evidence.upload`。旧动作接口与
  `changeStatus` 保留兼容但走同一服务/网关/守卫。
- **严格未结算守卫覆盖所有方向**：任意状态 `settlement_items`（含草稿月结明细/待审核/已生成/已付款/已对账等）、
  `settlement_adjustments`、BD `reviewed/confirmed` 明细或 `bd_commission_adjustments` 均阻断六方向及删除/恢复，
  返回 `order_in_settlement`/`bd_locked`，超级管理员不能绕过；不能通过先取消/重开再改状态绕过；关闭开关不关闭守卫；
  关闭恢复/组合开关只停新动作，旧 `cancel`/`reopen`/`soft_delete`/`restore` 仍受守卫约束。
- **回退前可恢复性校验**：`rollback_completed`/`void_completed` 写快照前校验 `appointment_missing`、
  `first_registration_time_missing`、`commission_snapshot_invalid`（直客恰一条 active 且负责人/费率/金额/规则自洽；代理订单提成存在且自洽）、
  `order_items_amount_mismatch`；失败不写快照/不改账；保留 `duplicate_active_commission`、`order_in_settlement`、`bd_locked` 等既有阻断；
  通过后快照保留原首次登记时间/原费率/原负责人/原消费日与金额/明细。
- **历史完成事实三类**：新增 `OrderCompletionHistoryClassifier`（`never_completed`/`snapshot`/`legacy_audit_no_snapshot`）。
  有未消费快照且无业务字段差异（仅预约关联修复不算差异）且已有凭证→`restore_completion` 快照恢复；有差异/缺凭证→`complete_existing` 重新确认；
  无快照且无历史完成事实→首次确认；仅历史审计无快照的旧回退以 `legacy_completion_manual_review` 阻断，引导只读
  `orders:inspect-recovery --order=<ID> [--json]` 人工核查，不套用当前日期/当前费率/`created_at`/客户档案 `arrived_at`，不自动恢复存量。
- **无预约历史订单到院关联**：新增 `OrderStatusAppointmentService`；候选限同客户、同机构、`arrived/completed` 且 `arrived_at` 非空，
  消费日非空时上海自然日到院日=消费日；唯一候选自动带入并需确认、多候选必须显式单选。无候选由有权限人员提交真实到院时间补录（非空、不晚于业务时间、
  消费日一致），按以下顺序处理：显式 `appointmentId` 时校验并关联（无效/不匹配才 `appointment_not_found`），`arrived_at` 为空则写入真实时间、已有到院时间永不覆盖；
  未显式 `appointmentId` 时先尝试当前关联或唯一一条同客户/同机构、`arrived/completed` 且缺 `arrived_at` 的既有预约；若没有可用既有记录（无记录或
  多条缺时间记录无法唯一确定），则**新建 `status=arrived` 预约**（`arrived_at`/`scheduled_at`=真实到院时间上海墙钟，`owner` 取订单负责人或操作人，
  `notes`=原因）并关联订单，不再因无记录/多条缺时间记录拒绝。禁止用客户档案最新 `arrived_at` 猜测；关联/补录与动作同事务，既有预约补录/关联写
  `appointment_associated` 审计、新建预约补录写 `appointment_backfilled` 审计，不推进 `orders.updated_at`、失败回滚；`OrderActionData`/`OrderStatusChangeData`
  含 `appointmentId`/`appointmentArrivedAt` 并纳入幂等载荷；快照缺预约时允许当前/新关联满足且仅预约修复不算业务差异；新登记/首次完成规则不放宽。
- **直客付款锁定缺口与最小保护**：直客无完整付款/退款/对账/结算锁定模型，`active`/`voided` 不代表已付款/已追回，系统无法判断是否已线下发放。
  本轮最小保护：回退前提成快照校验；快照保留原费率/负责人/首次登记时间；旧提成置 `voided` 留存、恢复新增 `active`，不物理删除、不产生多条 active；
  存在结算/差额/BD 引用仍统一阻断；高风险权限+必填原因码/原因+审计；**统一状态面板顶部对直客订单显示 `data-test="status-direct-warning"` 与
  `orders.detail.direct_payment_gap_title/hint`（zh/ko：无法判断是否已线下发放、先与财务确认、旧记录置 `voided`/恢复按原快照重建 `active`、已发放需人工追回或核对），
  已由 UI 测试断言**；只读直客台账盘点 SQL。**残余**：旧 `action-preview`/`OrderEdit` 尚未显示同一提示，后续统一或引导使用统一面板。
  **完整付款状态机、对账与自动追回不在本轮，须另立 ADR；不得把本轮保护表述为已实现直客付款锁定。**
- **权限方案 A + 快捷组合**：不新增权限键；角色权限页在“未结算订单状态管理”下新增“线下订单（offline）”与“直客订单（direct）”两组快捷勾选
  （`RolePermissions::toggleStatusCombo`），批量选中/移除对应 prefix 的 `orders.complete`/`rollback_completed`/`cancel`/`reopen`/`restore_completion`
  （取消同时清理其待保存 scope 草稿），不改变其它权限；仅当前账号可编辑范围覆盖全部五键时启用（高风险键通常仅超级管理员可批量选择），
  不可用/只读时禁用并提示、服务端再校验；已选键在允许内保留原 scope、其余复用同 prefix 订单 scope、无可复用取最低允许范围（优先 `own`，
  不默认扩大 `group`/`organization_read`）；仍走既有预览/保存/高风险校验与审计，非管理员不可操作；新增 zh_CN/ko_KR 文案；组合不替代开关、不自动授权。
- **变更边界**：本轮**无新增 migration/表/列、环境变量、Composer/npm 依赖或权限键**；沿用 `ORDER_LIFECYCLE_RECOVERY_ENABLED` 与
  `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（默认 `false`）及既有阶段顺序；不修改历史 `completed_at`、`occurred_on` 统计、直客按首次登记时间选费率规则、
  既有结算/BD/提成事实与报表缓存 `v14` 键；状态转换写成功后继续 `ReportDataVersion::bumpAfterCommit()`。
- **实现与测试状态（2026-12-23 本机，最终）**：`OrderStatusTransitionService`/`OrderStatusGuard`/`OrderStatusChangeData`、
  `OrderStatusAppointmentService`（含无可用记录时新建 `arrived` 预约补录及 `appointment_backfilled` 审计）、`OrderCompletionHistoryClassifier`、
  评估器/快照/检查器、网关接线（新预约参数、`assertUnsettled`、一步完成/恢复路径）、工作区、统一面板与权限页快捷组合、中韩文案、
  直客面板提示（`status-direct-warning` + `direct_payment_gap_title/hint`）均已落地；第四轮专项测试、旧测试调整与完整本机门禁已通过，详见下条。
- **本机验证记录（2026-12-23）**：
  - `docker compose exec -T app composer ci:check`：**exit 0**，耗时 **624.73s**；docs check **59 Markdown / 15 ADRs**；Pint **745 files PASS**；
    PHPStan **604/604 paths, 0 errors**；PHPUnit **916 passed / 10,702 assertions**（第三轮基线 875/9,825 → 新增 **41 tests / +877 assertions**）；
    ModuleBoundary **1 passed**。
  - `docker compose exec -T vite npm run build`：**exit 0**，转换 **597 modules**；app JS **1,118.59 kB（gzip 370.71 kB）**、CSS **304.93 kB（gzip 43.20 kB）**，
    保留既有 >500kB 提示。
  - 第四轮新增测试：`OrderStatusTransitionTest` **23 tests / 482 assertions**；`OrderStatusTransitionUiTest` **7 tests / 91 assertions**；
    `RolePermissionStatusComboTest` **11 tests / 304 assertions**（合计 41 tests / 877 assertions）。
  - 旧测试调整（3 个）：`OrderManagementTest::test_super_admin_can_rollback_completed_order_with_reason`（补 appointment/order_commission/rule_snapshot
    夹具保留成功回退回归；8 assertions）；`OrderRecoveryTest::test_first_completion_requires_arrival_evidence_and_rate_without_partial_writes`
    （有效预约下缺 occurred_on 改为从到院日推导、缺凭证报 `evidence_required`；成功步骤省略 occurred_on 验证推导）；
    `DirectCustomerOrderCommissionTest::test_direct_commission_is_voided_when_completed_order_is_rolled_back`（register 传 appointmentId 保留作废回归）。
    其余 `OrderDetailActionsTest` 11/426、`OrderLifecycleAccessTest` 3、`OrderRecoveryTest` 9、`OrderRecoveryInspectorTest` 4、
    `OrderAppointmentConcurrencyTest` 2、`OrderSettlementConcurrencyTest` 2、`RolePermissionSelectionTest` 等 53 项回归均通过。
  - 失败基线复现（实现前）：`OrderManagementTest` 1 failed（裸 completed 无预约/提成被新可恢复性校验阻断）；`RolePermissionStatusComboTest`
    首版 2 failed（Livewire 403 后二次调用快照失效，测试改为独立组件调用后修复）；`OrderStatusTransitionTest` 首版 11 failed
    （提醒过期窗口/action 预期/inspector 分类/夹具约束等，均测试夹具修正；唯一实现缺口为统一入口幂等重放，通过 `REPLAY_ACTION_MAP` 修复，
    重放/冲突测试通过）。
  - 第四轮无新 migration，部署步骤、只读盘点 SQL（含草稿月结/BD 占用、无预约候选、历史无快照、直客提成台账）与回退说明见
    [上线手册](operations/order-lifecycle-date-rollout.md)第 10–11 节。
- **未验证项/残余风险**：**UAT/Production 未部署、未迁移、未验收**；目标环境的权限页快捷组合预览/保存/高风险校验与 scope 兼容、中韩界面、
  真实历史数据的三类分类/候选补录/直客台账、六方向与财务/BD 守卫在真实数据上的表现、目标环境回归与备份恢复均未验证；直客付款缺口仍在（需后续 ADR）；
  旧审计无快照只能人工核查且不自动恢复；无候选补录依赖有权限人员提供真实到院时间与原因，可能新建 `arrived` 预约并写 `appointment_backfilled` 审计；
  旧 `action-preview`/`OrderEdit` 未显示直客付款提示（残余，后续统一）；
  `delete_with_effects` 删除已完成不在回退前可恢复性前置校验范围（仅回退/作废），恢复阶段仍按快照完整性/人工核查失败关闭；
  BD 跨季度更正、应用层 advisory lock 仅同一 PostgreSQL 实例等既有残余风险继续存在；本机结果不代表 UAT/Production 已验证。

## 2026-12-22 订单日期口径、生命周期快照与原单恢复（本机分支，未发布）

- 本机分支 `feature/order-lifecycle-date-consistency` 基于 `develop` / `5ff0150`（与 `main` / `8b4b043`
  代码相同，仅差 2 个文档提交）实现并完成本地验证；第三轮专项修复基于 `d9024b0`。**未合入 `develop`/`main`、未创建 RC、未部署或验收
  UAT/Production**。当前 UAT/Production 运行状态仍以 2026-12-16 只读核验记录为准。
- 经营日期合同：多维查询/全局搜索/保存查询/导出增加 `date_field`（`occurred_on | created_at | completed_at`，
  默认 `occurred_on`）；看板营收、成交、趋势、代理商排名、推广费月份、复购和生命周期累计改按 `occurred_on`；
  机构销售保持 `occurred_on`。历史 `completed_at` 不改库、不重写：`completion_precision=date` 按登记日期解释并只显示日期，
  `datetime` 按上海墙钟解释且展示/导出不二次 `+8`。旧 URL/旧保存查询/旧排队导出按登记口径兼容并提示；
  新导出写 `_export_meta`（日期字段/版本 2/时区/Locale）与 `_authorization_manifest`。详细口径见
  [字段字典](modules/order-date-field-dictionary.md)。
- 看板缓存键升级为 `report:dashboard:v14:{ReportDataVersion}:{sha256(range|asOf|fingerprint)}`，TTL 为配置刷新秒数（最低 30 秒）；
  缓存值语言无关，`ReportDataVersion` 在订单、提成、结算写成功后递增；`config/cache.php` 增加 Redis 快照 DTO 反序列化白名单，
  修复既有 Redis 缓存读回不完整对象的问题。
- 生命周期操作账本/快照：新增 `order_lifecycle_snapshots` 表（`operation_id` 唯一、`payload_hash`、`restored_from_snapshot_id` 唯一、
  `down()` 有记录拒绝）；旧 `rollbackCompleted/restore/cancel/reopen/softDelete` 扩展幂等/版本/操作人/快照；新增 `previewAction`、
  `completeExisting`、`restoreCompletion`（含回收站恢复原状态）、`voidCompleted`、`deleteWithEffects`；详情/回收站页面按动作展示并先预览，
  移除通用状态下拉；回收站 `restore` 默认仍恢复为已取消。财务锁定（任意结算引用/调整、BD reviewed/confirmed/已有调整）阻断破坏性动作；
  已付款更正同时要求 `settlements.paid_orders.correct` 与超级管理员；直客恢复保留原费率/首登墙钟并新增 active、留存 voided，
  新直客提成统一 `HALF_UP`，部分唯一索引在有重复 active 时迁移阻断。
- 提醒：人工取消不复活；仅回退来源且未来到期可恢复；`sent` 保留不重推、`completed` 不重开、过期不补发、`snoozed` 不重排、`transferred` 保留；
  无到院改按订单键去重并兼容旧日期键；同到院消费日冲突/旧键多候选跳过并记录警告；提醒中心/历史/订单详情显示真实状态。
- 新增 migration：`2026_12_22_000100_add_order_lifecycle_snapshots.php`、`2026_12_22_000200_add_direct_order_commission_active_unique_index.php`；
  新环境变量 `ORDER_LIFECYCLE_RECOVERY_ENABLED`、`ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`（三套模板默认 `false`）。
  新权限 `*.orders.complete`、`*.orders.restore_completion`。未新增语言（仓库仅 `zh_CN`/`ko_KR`），未新增 Composer/npm 依赖。
- 只读核查：`php artisan orders:inspect-recovery --order=<ID> [--json]`；`app:business-anomalies` 新增缺消费日、回退无快照、
  直客重复 active、同到院日期冲突、已进入月结/BD 锁定占用等只读项。存量恢复写操作不在本次自动执行。
- 文档：新增 [ADR-0013](adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)、
  [字段字典](modules/order-date-field-dictionary.md)、[生命周期与恢复](modules/order-lifecycle-recovery.md)、
  [上线手册](operations/order-lifecycle-date-rollout.md)，并同步订单、报表、月结/提醒、权限、模块边界与两份运维文档。
- 第三轮专项修复（2026-12-22，基于 `d9024b0`；无新增 migration/环境变量/依赖）：
  - FIX-01：`updatePending` 对已审核/已确认 BD 季度或已有 BD 调整的 completed 代理商订单在金额/消费日等财务字段变化时抛 `bd_locked`，
    非财务字段仍可改；`BdQuarterlyCommissionService` 事务内锁季度并重读，拒绝已有调整订单再次自动更正（`order_already_adjusted`）、
    拒绝多 confirmed 或 confirmed/reviewed 混合来源（`correction_source_ambiguous`），目标季度跳过 reviewed/confirmed，人工调整拒绝 reviewed/confirmed。
  - FIX-02：历史导入回滚在预检与实际删除前共享同一 blockers 实现，覆盖非 draft 结算状态（含导入即 paid/reconciled）、月结批次/明细/差额、BD 明细/调整、
    生命周期快照、提醒、直客提成、外部引用等；`ImportBatchRollback` 事务内批次行 `lockForUpdate` 重读，提交/回滚使用排序的代理商+消费月锁；
    并发回滚同一批次仅一次成功；提交/回滚后失效报表缓存。
  - FIX-03：新增 `SettlementPeriodLock`（`gn:settlement-period:agent:{id}:month:{YYYY-MM}` 事务级 advisory lock）与 `OrderPeriodLock`；
    月结生成/刷新/regenerate/审批/结清/状态更正/驳回/恢复读取/写入先按排序键持锁再取行业务行锁并重读；期间键覆盖期间各月+次月（负余额结转）；
    订单登记/更正/回退/恢复/作废/删除/首次完成/原单恢复/导入/回滚接入同一锁键，跨月改期/恢复锁旧+新（+快照/当前业务月）；已付款差额的当前业务月亦纳入。
  - FIX-04：`DatabaseReportOrderReader` 的登记时间日期边界/时段改用 `(completed_at AT TIME ZONE 'UTC')` 表达式，展示/排序/筛选/导出在 UTC 与 Asia/Shanghai 会话下一致。
  - FIX-05：`CompletedOrderRegistrar`、`DatabaseOrderLifecycleGateway` 及到院相关入口在有效完成订单集合/提醒决策前统一锁到院记录行，覆盖登记/回退/作废/删除/首次完成/原单恢复/消费日更正重排。
  - FIX-06：`ReportDataVersion::bumpAfterCommit()` 只在最外层事务提交后失效报表缓存；全部写路径改用它，历史导入提交/回滚也递增；回滚/嵌套 savepoint 回滚不失效，Redis 异常只记录 warning 不阻断业务。
  - 决策与边界见 [ADR-0014](adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)；上线前只读盘点见[上线手册](operations/order-lifecycle-date-rollout.md)第 9 节。
- **本机验证记录（2026-12-22）**：
  - `docker compose exec -T app composer ci:check` 通过：测试预检、文档检查（58 Markdown / 14 ADR）、Pint（737 文件）、
    PHPStan（0 errors）、模块边界检查及完整 PHPUnit **875 tests / 9,825 assertions**（第三轮新增 50 个测试函数/数据组，共 +53 例）。
  - `docker compose exec -T vite npm run build` 成功转换 **597 个模块**（保留既有大包体积提示）。
  - 第三轮专项测试：`BdQuarterlyCommissionTest`（20）、`OrderRecoveryTest`（9）、`DataImportCommitTest`（10）、`DataImportRollbackTest`（18）、
    `DataImportConcurrencyTest`（3）、`SettlementOrderConcurrencyTest`（12）、`OrderSettlementConcurrencyTest`（2）、`OrderAppointmentConcurrencyTest`（2）、
    `ReportRegistrationTimezoneTest`（2）、`ReportDataVersionTransactionTest`（6）；相关回归批次定位到测试夹具误改并修复后，由完整门禁复核通过。
  - 基线失败复现：FIX-01 回退服务/网关至 `d9024b0` 后 `BdQuarterlyCommissionTest` 5 failed、`OrderRecoveryTest` 新增 BD 阻断用例 1 failed；
    FIX-02 回退导入 4 个实现文件后导入三文件 19 failed；FIX-03 回退 4 个 Settlement 实现文件后 `SettlementOrderConcurrencyTest` 12 failed；
    FIX-04 回退 reader 后时区测试 2 failed；FIX-05 回退 Registrar/Gateway 后到院并发测试 1 failed；修复后均通过。
  - CI 复核（PR #88 首次运行）：GitHub Actions 在 `composer audit` / `npm audit` 步骤失败，原因是 2026-12-16～22 新披露的
    依赖安全公告（Composer：38 条公告 / 11 个包，含 Symfony、Guzzle、Fortify、CommonMark；npm：Vite critical 公告），与本次业务代码无关。
    已升级安全补丁版本（Symfony 7.4.27、Guzzle 7.19.1、Fortify 1.45.0、CommonMark 2.11.1、Vite 8.4.5 等，仅 `composer.lock` / `package-lock.json` 变化），
    `composer audit` 与 `npm audit --audit-level=high` 均为 0 漏洞；升级后重新执行完整本机门禁通过（822 tests / 9,366 assertions）与前端构建。
  - 新增/更新专项覆盖（前两轮）：`ReportDateConsistencyTest`（9）、`ReportCacheInvalidationTest`（3）、`OrderRecoveryTest`（8）、
    `OrderLifecycleAccessTest`（3）、`OrderRecoveryInspectorTest`（4）、`OrderLifecycleFinanceTest`（16）、`OrderDetailActionsTest`（11）、
    `OrderManagementTest`（23）、`PhaseFiveReminderTest`（69，含新增 13 个提醒状态/旧键/冲突用例），以及 Dashboard、Phase Six 配置、
    直接/代理提成、月结、BD 季度、导入、客户生命周期/转交、本地化、权限与模块边界等既有回归测试。
  - CI 复核（PR #88 第二次运行 `51065090151`）：`ci` 与 `production-images` 均成功；第三轮专项修复推送后由同一 PR 工作流再次复核，结果以 PR #88 最新运行记录和最终交付说明为准。
  - 说明：容器内 `git` 报 `detected dubious ownership in repository at '/var/www/html'` 是非阻断 stderr 提示，不影响任何检查结果；
    `.codex-temp-php/` 与 `docs/manuals/` 为既有未跟踪本机文件，不属于本次改动。
- **未验证项**：UAT/Production 的 migration、环境变量与分阶段开关、真实 Redis 持久化/历史 `completed_at` 查询性能、
  真实备份恢复、真实账号权限与中韩页面、真实多实例下的 advisory lock、第三轮 BD/导入回滚保护在历史数据上的表现和业务验收均未在目标环境执行；
  不得把本机结果表述为目标环境已验证。

## 2026-12-16 v0.9.2-rc.1 候选构建、离线包传输与 UAT/Production 只读核验（UAT 待部署）

- 修复合入：看板机构销售额跟随统计区间与直客消费日期更正后重排术后提醒（PR #84，内容见下节）
  在 CI 成功后于 2026-12-16 合入 `develop`（`542a914`），再经 PR #85 合入 `main`（`8b4b043`）。
  annotated `v0.9.2-rc.1` 指向 `8b4b043`，[RC 工作流 49742557228](https://github.com/Moh114514/GN-System/actions/runs/49742557228)
  门禁、依赖审计与 app/web 镜像构建成功；manifest digest 为 app
  `sha256:0fbf76bc80e574a17c5856afab9c9b13eca215a637976fc5b86a44d06903246e`、web
  `sha256:77ce4d1e1c9636db56dfb8a9771e719e55887f8da46c2dc77e7efc6b286f48a2`。
- 离线镜像：本机导出 `D:\GN-System-Deployment\gn-system-v0.9.2-rc.1.tar`（369,653,248 bytes，
  SHA-256 `a677c93126c7537936613a08514064bfe49ee76c73b720019bf15d6ce615a7d0`），已传至服务器
  `/tmp/gn-system-v0.9.2-rc.1.tar`，服务器端大小与 SHA-256 核对一致；`docker load` 导入后 app/web
  镜像 ID 与本机及 manifest digest 一致，均为 `linux/amd64`。
- 只读核验（2026-12-16）：UAT 六个服务运行 `v0.9.1-rc.1`，仓库 detached 于 `v0.9.1-rc.1`、
  `.env.uat` `RELEASE_TAG=v0.9.1-rc.1`、`releases/current` 为 `v0.9.1-rc.1`；Production 六个服务
  运行 `v0.9.1`，仓库 detached 于 `v0.9.1`、`.env.production` `RELEASE_TAG=v0.9.1`，三个严格 TLS
  健康接口均为 200；Production `releases` 台账本轮无权限核验。`v0.9.2-rc.1` 尚未部署或验收，本轮未操作
  UAT/Production 运行服务。
- 无新 migration、依赖或环境变量。下一步由管理员按[离线镜像部署](operations/offline-deployment.md)
  在 UAT 部署 `v0.9.2-rc.1` 并验收（重点：看板切换统计区间后机构销售额变化、直客订单消费日期更正后
  术后 7/30 天提醒重排/关闭）；验收通过后才能以同一提交和原 digest 创建正式标签 `v0.9.2`。

## 2026-12-15 看板机构销售额跟随统计区间、消费日期更正重排术后提醒（本机，未发布）

- 修复 Dashboard 总览「各机构销售额」：面板改为按看板所选统计区间、以订单 `occurred_on` 汇总各机构
  销售额，复用机构月度销售的 `completed`、`active` 正式口径；区间为单一自然月时保留机构月度总览/详情
  下钻，跨月区间不提供单月下钻。原实现固定业务时钟当前自然月，导致用户切换看板区间后仍显示 0。
  快照缓存键升级为 `v13`，面板文案改为「各机构销售额」并同步 zh_CN/ko_KR。
- 修复线上直客跟进日期：直客已完成订单更正消费日期后，Order 生命周期网关立即按新日期重排术后
  7/30 天提醒；提醒网关对既有活动实例重算到期日，未来实例记录 `rescheduled`，更正后已过期的实例
  取消并记录 `cancelled`；无预约订单的日期型幂等键产生的旧实例也会关闭。每分钟的
  `app:materialize-reminders` 会对既有数据自动重算，无需手工修改提醒数据。
- 无 migration、依赖、环境变量或权限变更。改动位于本机分支
  `feature/dashboard-institution-revenue-followup-date`，未合入 `develop`、未创建 RC、未部署，
  UAT/Production 业务验收未执行。只读核验（2026-12-15 16:52）Production 容器已运行 `v0.9.1`、
  UAT 运行 `v0.9.1-rc.1`；发布台账、备份完整性与业务验收本轮未核验。
- 本机完整门禁：`docker compose exec -T app composer ci:check` 通过 755 项测试 / 8,110 条断言
  （含文档检查 53 Markdown / 12 ADR、Pint 708 文件、PHPStan 0 errors、模块边界检查）；
  `docker compose exec -T vite npm run build` 成功转换 597 个模块（保留既有大包提示）。

## 2026-12-15 v0.9.0 因安全公告被取代、v0.9.1 正式发布与生产离线包交付（Production 待部署）

- UAT 验收与 v0.9.0：用户于 2026-12-15 确认 `v0.9.0-rc.2` UAT 验收通过，UAT 发布台账
  `current`/`history.tsv` 于 09:52 记录 `v0.9.0-rc.2`（前值 `v0.8.1-rc.1`）。按发布手册在已验收 RC
  同一提交 `75304ee` 创建 annotated `v0.9.0`；[晋级工作流 49443294684](https://github.com/Moh114514/GN-System/actions/runs/49443294684)
  成功，app/web digest 为 `sha256:c661301d59afb182bde87859258fcc6598e66551e914db6a88927737de100394`、
  `sha256:d2cf819f10da3fcdaa2499235d44e6c8ffd7f955c21be7fa97110544e62bc5fb`。
- 安全公告与修复：PR #81（`develop`→`main`）CI 在 `composer audit` 失败：新发布的
  [GHSA-vw9g-2c4c-g767](https://github.com/livewire/livewire/security/advisories/GHSA-vw9g-2c4c-g767)
  （medium，Changing the Host can bypass Livewire persistent middleware）影响
  `livewire/livewire >=4.4.0,<4.4.9`。本应用在 `AuthServiceProvider` 注册了 `EnsurePermission`、
  `EnsureConfigurationAccess`、`EnsureSuperAdmin`、`RequireTwoFactorForSuperAdmin` 持久中间件，因此该公告
  与本应用相关。PR #82 将依赖升级为 `livewire/livewire v4.4.13`（composer 约束 `^4.4.9`，symfony 补丁版本
  随之到 7.4.26），`composer audit` 通过。`v0.9.0` 标签不可删除或移动，但**未部署到 Production**，
  由安全修复版本取代；Production 始终运行 `v0.8.1`。
- v0.9.1 发布：PR #82、#81 合入后 `main` 为 `81854a4`；annotated `v0.9.1-rc.1` 指向该提交，
  [RC 工作流 49452126875](https://github.com/Moh114514/GN-System/actions/runs/49452126875) 通过，
  app/web digest 为 `sha256:3f8b5e70f5ae442e6f1242cb70ca20a36923bac125c35ce1c581aa40e2b78e0d`、
  `sha256:7222d21e32f061a8d6899599bdc4576391e6bd4512d9851b9184717a03513d7d`。UAT 已离线部署
  `v0.9.1-rc.1` 并通过健康检查，用户于 14:47 确认验收；UAT 台账 `current` 更新为 `v0.9.1-rc.1`
  （前值 `v0.9.0-rc.2`）。annotated `v0.9.1` 指向同一提交，
  [晋级工作流 49483437483](https://github.com/Moh114514/GN-System/actions/runs/49483437483) 按原 digest
  晋级成功（digest 与 rc.1 一致，未重新构建）。
- 生产离线包：本机导出 `D:\GN-System-Deployment\gn-system-v0.9.1.tar`（369,649,664 bytes，
  SHA-256 `af6430b080bd7e917f99909cb6d9a4c2e92e6f55894c8ecfcaba7d74d83c1308`），已传输到服务器
  `/tmp/gn-system-v0.9.1.tar` 并核对一致；`docker load` 后 app/web 镜像 ID 为
  `sha256:3f8b5e70...`、`sha256:7222d21e...`，均为 `linux/amd64`。
- 目标环境只读核验（2026-12-15）：UAT 六个服务运行 `v0.9.1-rc.1`，三个健康接口 200；Production 六个服务
  运行 `v0.8.1`（仓库 `93b394d`、`.env.production` `RELEASE_TAG=v0.8.1`），三个健康接口 200，
  `releases` 台账为 root `750` 本轮未核验。Production 尚未执行 `v0.9.1` 部署；该升级包含 5 个数据库
  migration（权限与业务组相关），部署前必须完成数据库与私有文件备份，并做业务冒烟验收。

## 2026-12-14 v0.9.0-rc.2 候选构建、离线镜像传输与 UAT/Production 只读核验（UAT 待部署）

- 发布准备：数据看板客户口径调整（PR #78）与 rc.1 文档记录经 PR #79 合入 `main`；annotated
  `v0.9.0-rc.2` 于 2026-12-14 推送，指向 `75304ee7a692d9af19b0c7b9b31530508a302eb6`。
  [RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/49247024788) 门禁、依赖审计与
  app/web 镜像构建成功，manifest digest 为 app
  `sha256:c661301d59afb182bde87859258fcc6598e66551e914db6a88927737de100394`、
  web `sha256:d2cf819f10da3fcdaa2499235d44e6c8ffd7f955c21be7fa97110544e62bc5fb`。
- 离线镜像：本机导出 `D:\GN-System-Deployment\gn-system-v0.9.0-rc.2.tar`（369,644,032 bytes，
  SHA-256 `c50905a152438dbb8681cc545c4b2ca50ffec3409836071b854433d877868561`），已传输到 UAT
  `/tmp/gn-system-v0.9.0-rc.2.tar` 并核对一致；`docker load` 后 app/web 镜像 ID 与本机一致
  （app `sha256:c661301d...`、web `sha256:d2cf819f...`），架构均为 `linux/amd64`。
- 只读核验（2026-12-14）：UAT 六个服务运行 `v0.9.0-rc.1`，仓库 detached 于 `v0.9.0-rc.1`，
  `.env.uat` 的 `RELEASE_TAG=v0.9.0-rc.1`，`releases/current` 仍为 `v0.8.1-rc.1`，三个健康接口
  （自签名证书用 `-k` 诊断）均为 200；`v0.9.0-rc.2` 尚未部署，待管理员执行离线部署命令并完成
  业务验收。Production 运行 `v0.8.1` 镜像，仓库 detached 于 `v0.8.1`、`RELEASE_TAG=v0.8.1`，
  三个健康接口 200；`releases` 台账为 root `750`，本轮未核验；本轮未操作 Production。

## 2026-12-14 数据看板客户口径调整：来源占比改为区间新增、总客户数卡补充线上/线下小字（已随 v0.9.0-rc.2 发布）

- 客户来源占比环图与来源行统一使用所选区间内、当前权限范围内的新建客户档案数（`customers.created_at`）；
  环图中心由“截至区间结束日累计总客户数”改为“区间新增客户数”，中心与来源行合计一致，中心下钻改为与
  来源行一样携带 `createdFrom`/`createdTo`。
- 「总客户数」指标卡保持截至区间结束日的累计口径不变，并在卡片内新增“线上 :direct 位 · 线下 :agent 位”
  小字。Customer 报表契约新增 `total_customer_source_counts`（同一权限范围、`created_at` 不晚于区间结束日的
  按来源计数），Dashboard 仅在同时具备直客与代理商客户查看权限时返回并展示该明细，避免单一渠道角色出现
  误导性的 0 值。
- Dashboard 快照缓存键由 `v11` 升级为 `v12`，包含统计区间、业务日期与权限指纹；未新增 migration、依赖、
  环境变量或跨模块写接口。同步更新 [Phase 6 报表与配置模块文档](modules/phase-six-reporting-configuration.md)。
- 本机完整门禁通过：`docker compose exec -T app composer ci:check` 为 751 项测试 / 8,081 条断言
  （含文档检查 12 ADR、Pint 708 文件、PHPStan 0 errors 及模块边界检查），
  `docker compose exec -T vite npm run build` 成功转换 597 个模块。改动经 PR #78 合入并包含在
  `v0.9.0-rc.2` 候选镜像中；UAT 尚未部署该候选，也未进行目标环境验收。

## 2026-12-14 v0.9.0-rc.1 候选准备、发布事实补记与文档校准（本机，待 CI/UAT）

- 发布事实补记：`v0.8.0` 正式标签（2026-10-31，指向 `ab1cb51` = `v0.8.0-rc.3` 提交）的
  [正式镜像晋级工作流](https://github.com/Moh114514/GN-System/actions/runs/41204128646)成功；
  `v0.8.1` 于 2026-11-03 与 `v0.8.1-rc.1` 同提交并按原 digest 晋级成功
  （[工作流](https://github.com/Moh114514/GN-System/actions/runs/41550188872)）。README 与两份运维
  文档此前漏记 `v0.8.0` 正式发布，本轮已补齐。`v0.8.0-rc.4` 与 `v0.8.1-rc.1` 指向同一提交
  `93b394d`，RC4 工作流成功但未对应正式版本；标签不可变，保留待负责人确认历史语义。
- 文档校准：修正“v0.8.0 尚未创建”“UAT 仍停在 RC3 之前”等过期描述；`ADR-0012` 改为 Accepted，
  模块边界、架构概览及 ADR/文档索引同步为已落地状态；运维手册 §2.1、§2.3、§2.4 更新为最新
  UAT/Production 事实。
- 本机环境：开发库 `gn_system` 已应用 `2026_12_13_000100_update_customer_service_group_view_template.php`，
  app/queue/scheduler/nginx 已恢复健康。核对发现开发库仍保留早期 WIP 迁移的漂移：
  `permission_delegations` 为旧结构（`permission_keys`/`scope_keys`）、部分外键删除语义为
  RESTRICT、`gn_check_system_business_roles` 为旧函数体、预置角色模板为 38/29/35 条（当前代码为
  52/42/45）且缺 `business_roles_system_key_reserved` 约束。测试库与 UAT/Production 从 migration
  全新建库，不受该漂移影响；开发库完整对齐或重建需另行确认，本次未清空任何数据。
- 发布准备：`develop` 的 11 个未发布提交（含本页校准提交）经 PR #75、#76 合入 `main`，并创建 annotated `v0.9.0-rc.1`。本机完整门禁：`docker compose exec -T app composer ci:check` 通过
  750 项测试 / 8,061 条断言（文档检查 52 Markdown / 12 ADR、Pint 708 文件、PHPStan 585 路径
  0 errors），`docker compose exec -T vite npm run build` 成功转换 597 个模块。annotated `v0.9.0-rc.1` 于 2026-12-14 推送，指向 `1ee4b5075029c1ff5bd21eaeedb2b940d5232dfb`；
  [RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/49210478855) 门禁、依赖审计与 app/web 镜像构建成功，
  app/web manifest digest 为 `sha256:82f9449a9cae73658c56c25544cba2ce535d492f43145154457d7028601ebdee`、
  `sha256:379f0b7e0a5437a90ecd3fed3ab00eb172ffb4e81949e69868cad1ec578e49f8`。UAT 尚未部署该候选，
  Production 未操作；本机与 CI 通过不等于目标环境已验证。

## 2026-12-13 权限配置中心整合、用户确认基线调整与前端/文档收口（本机，未发布）

- 导航与入口整合：侧栏将「角色与权限」纳入「配置中心」（与「员工与业务组」同级子导航），并与「配置中心」卡片、「员工与业务组」列表的 per-user `授权管理`（`?tab=users&userId=X`）及 `RolePermissions` 页内 `调整业务归属` 形成双向联动。
- 纯单语权限字典与前端重构：清除 `PermissionCatalog`、语言包及网关提示中的中韩混排硬编码，`AccessContext` 指纹与界面语种完全解耦；重构 `RolePermissions` 与 `员工授权` 界面（角色卡片、`role="tablist"`、员工摘要卡+有效业务组、角色/个人覆盖+动态作用域与一键继承、有效权限+单点只读诊断、超管委托矩阵、结构化中文审计记录表格）。
- 业务规则与安全收口：
  - `customer_service` 的 `offline.customers.view` 改为 `['own', 'group']`（同组可见、本人优先排序、非负责人联系/证件字段、详情敏感卡片及编辑页 `CustomerForm`/`DirectCustomerForm` 按 `update` 范围限制与脱敏），新增幂等迁移 `2026_12_13_000100_update_customer_service_group_view_template.php`；
  - 固定系统身份（`super_admin`、`operations_director`）的创建、修改与停用收紧为仅 `super_admin` 可执行；
  - `/_test/impersonation` 在 `production` 或未启用时不再注册，`PermissionManagementGateway` 全写入口在模拟态拒绝写操作，`UserImpersonationService` 排除已软撤销成员归属；
  - `CustomerSourceList` 支持 `createdFrom` 区间筛选与看板来源下钻联动（双渠道权限下总览「新客户数」直达 `customers.all`）；机构月销售时间轴切换为固定 1–12 月日历年及年度切换；订单管理页按 `institutions.returns.view` 控制机构回传按钮并同步详情页结算日红色高亮；提醒调度对术后提醒优先使用 `occurred_on` 且不再补发已过期规则实例。
- 新增 `RolePermissionsFrontendTest` 并同步更新受影响测试与模块文档；本机完整门禁通过：`docker-compose exec -T app composer ci:check`（750 项测试 / 8,061 条断言通过，含文档检查 52 Markdown / 12 ADRs、Pint 708 文件、PHPStan 585 路径 0 errors 及模块边界检查），`docker-compose exec -T vite npm run build` 成功（597 个模块）；迁移尚未应用到开发库 `gn_system` 或任何目标服务器，UAT 与 Production 均未部署或验收。

## 2026-12-12 权限与业务归属 V2.0：S0 基线与 S05/S06 专项（本机，未发布）

- `feature/crm-optimization-plan` 的既有提交已推送至 `33a12b7`。其后本机新增[权限矩阵和归属检查](modules/auth-assignment-baseline.md)，不更改实际鉴权、归属、快照或数据库结构。
- 开发库 `gn_system` 只读核验：2026-11-13 两项权限/岗位迁移和 2026-12-10 软撤销迁移均已应用，无待执行迁移。下方“未应用”仅为当时状态。本次未在开发库执行迁移。
- 本机 190 个权限键、3 个预置业务角色与初始模板无差异、12 类归属异常均为 0。客服查看本人或本组、交接日期、停用责任及旧组访问等仍待确认。未在 UAT 或 Production 部署、迁移或验收。
- S0 之后本机单独加固[授权管理](modules/auth-permissions.md)：解除个人禁止、授权、分配角色及编辑共享模板须核对由此重新生效的权限和数据范围；角色保存/停用/删除核对角色版本，权限页角色分配、个人覆盖和委托变更核对员工版本。过期写入提示重新加载，不覆盖先提交的更改。复用现有表和版本列，不变更任何预置模板。S05/S06 是验收用例编号，不表示整个 S5/S6 阶段完成。
- §9.3 角色模板全选和取消仅处理当前可编辑的普通权限，单项和范围控件同步限制。超出委托的已有授权只读，预览和保存均拒绝越权缩小或移除。本机未发布，无新迁移。
- §5.3 角色模板新增/编辑页增加权限与范围差异、影响账号统计及风险提示。预览和提交均检查委托，保存时重新计算；更换持有人即使人数不变也要求重做预览。不含全量员工诊断、个人授权预览或目标环境验收。

## 2026-12-10 客户管理系统综合优化改造本机实现完成（未发布）

- 分支 `feature/crm-optimization-plan` 已完成客户管理系统综合优化改造：
  - 订单详情隐藏直客提成卡片（保留底层 `direct_order_commissions` 与直客提成管理页）、移除「首次登记时间」展示并保留「创建时间」；订单卡片调整消费日期至机构同行右侧、来源移至机构下方、右下角以红色展示结算日期（已联账单取 `settlements.payment_due_on`、历史空值显示「待核实」、未联账单及直客按消费月次月 10 日标注预计），订单管理页日期筛选移除 `completed_at`；
  - 修复历史导入路径缺口：`CustomerFollowup` 与 `MonthlyDetail` 正式已完成代理商订单均须提供独立「实际消费日期」及原始推广费比例/金额，缺失或异常记为行级错误并阻断提交（不以当前费率反推历史金额、不以预约日期替代消费日期）；只读诊断 `app:business-anomalies` 的缺快照检查收归 Settlement 模块并排除已软删订单；
  - 客户看板拆分区间新建（`period_total`）与截至区间结束日累计总客户数（`total_customers`），客户来源占比随选定月份/时间轴变化、环形中心显示累计总客户数，移除基于系统自然日期的「本月新增/本季度新增」误导行，「客户数」更名为「总客户数」，缓存键升级至 `v11`（注：`customers.all` 下钻列表目前仅支持 `createdTo`，历史月份来源下钻明细与区间占比的口径对齐留作后续批次）；
  - 直客术后提醒过期判断收紧为完整时刻比较（`isBefore(now())`），核实所有正式完成入口均传递真实消费日期并补齐回归测试；机构月销售报表原生月份输入框替换为支持跨年的 12 个月滑动时间轴；移除侧栏「合作机构 → 机构回传」子菜单并收紧分组权限至 `institutions.sales.view`（保留路由、后端能力及订单管理页/客户订单页快捷入口）；
  - 业务组生命周期与成员归属管理新增迁移 `2026_12_10_000100_add_business_group_assignment_cancellation.php`（为 `business_group_memberships`、`business_group_membership_roles`、`agent_business_group_assignments` 增加软撤销字段及索引，重建 4 条带 `WHERE (cancelled_at IS NULL)` 的 PostgreSQL 排他约束并更新 `gn_check_membership_role_period()` 触发器），实现立即停用（此前生效截断至昨天、当天生效软撤销、未来成员预览确认后软撤销、当前/未来代理商归属阻断停用）、成员归属有效期编辑、未来归属软撤销、一键跨组转移与事务回滚、停用影响预览（含 `blockers`）和冲突详情提示，并通过新增只读契约 `Order\Application\Contracts\BusinessGroupOrderHistoryReader` 保护涉及历史订单归属快照的已变更历史区间，不改写历史快照。
- 本机完整门禁通过：`docker-compose exec -T app composer ci:check` 通过 689 项测试 / 5,923 条断言，含文档检查、Pint（695 文件）、PHPStan（0 errors）和模块边界检查；`docker-compose exec -T vite npm run build` 构建成功。
- 迁移 `2026_12_10_000100_add_business_group_assignment_cancellation.php` 尚未应用到开发数据库 `gn_system`（自动化测试仅连接独立测试库 `gn_system_test`）；UAT 与 Production 未操作、未迁移、未部署，也未进行目标环境验收。产生已撤销归属记录后该迁移拒绝直接回滚，恢复须依赖已验证备份或向前修复版本；历史导入模板旧预检结果需按新必填列重新解析。

## 2026-11-19 按模块权限改造本机实现完成（未发布）

- 本机实现已覆盖权限目录、多业务角色和角色模板、个人 grant/deny、逐权限数据范围、有限委托、业务组多岗位历史，以及客户、订单、代理商、报表、月结、提醒、配置、导入、审计、文件和异步任务入口。权限目录仍由代码维护，未知权限默认拒绝；无登录普通上下文拒绝访问，自动任务使用受限系统入口。
- 本机完整门禁通过：`docker compose exec app composer ci:check`，660 项测试 / 5,715 条断言；包含文档检查（51 Markdown / 12 ADR）、Pint（687 个文件）、PHPStan（573 个路径）和模块边界测试。`docker compose exec vite npm run build` 成功，转换 597 个模块。
- 迁移 `2026_11_13_000100_add_scoped_business_permissions.php` 和
  `2026_11_13_000200_add_business_group_membership_roles.php` 尚未应用到开发数据库 `gn_system`；本轮自动化测试使用项目安全入口连接独立测试数据库。UAT 与 Production 未操作、未迁移、未部署，也未进行环境验收。
- 发布前仍须在隔离环境演练用户/角色/覆盖/岗位迁移，核对直客负责人、当前及未来岗位和 BD 唯一性，备份数据库及私有文件，并按不可变 RC 流程验收队列、调度、导出下载、撤权和通知。
- 新权限数据产生后不得直接回到旧单值 `users.role` 授权模型；迁移拒绝回滚是设计约束。恢复采用已验证备份并明确恢复点，或发布向前修复版本。设计边界见 [ADR-0012](adr/0012-scoped-rbac-and-system-execution.md)。

## 2026-11-03 v0.8.1 正式发布，UAT 验收通过（2026-12-14 补记）

- `v0.8.0` annotated 标签创建于 2026-10-31，指向 `ab1cb51`（= `v0.8.0-rc.3` 提交），
  [正式镜像晋级工作流](https://github.com/Moh114514/GN-System/actions/runs/41204128646)成功。
  README 与运维手册此前未记录该正式发布；文档没有 v0.8.0 的 UAT 部署验收记录，Production 未升级。
- `v0.8.0-rc.4`（2026-11-02）与 `v0.8.1-rc.1` 均指向 `93b394d`；RC4 工作流
  [41454415068](https://github.com/Moh114514/GN-System/actions/runs/41454415068)成功但未对应正式版本，
  标签按不可变规则保留，历史语义待负责人确认。
- `v0.8.1-rc.1` 推送后由 [RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/41474699540)
  完成门禁与 app/web 镜像构建；2026-11-03 UAT 验收通过后，`v0.8.1` 按原 digest 晋级成功
  （[工作流](https://github.com/Moh114514/GN-System/actions/runs/41550188872)）。UAT 仍运行
  `v0.8.1-rc.1`，Production 未升级。详见[完整运维手册](operations/operations-manual.md)。

## 2026-10-31 v0.8.0-rc.3 已构建，UAT 部署待管理员认证

- PR #67、#69 已合入 `develop`，PR #68 已合入 `main`。annotated `v0.8.0-rc.3` 指向
  `ab1cb51eef90347c90d38ee4a6cb44b16e1da931`；[RC 发布工作流](https://github.com/Moh114514/GN-System/actions/runs/41083389896)
  门禁与镜像构建成功，app/web digest 为 `sha256:be51649457712b42030e8f707306c0f91d136fb35f43b8a5d083b96954fe3dc6`、
  `sha256:416c3c73a9cee5cebfe326012d9ceeaa7f83d0b30fa9882772fd34d9f1f65298`。
- RC3 离线包为 369,907,200 bytes，SHA-256 `43bd4157c777353b8fa6b1aa9f101ac850567722b45176f866746208c6acdba7`；
  已传至 UAT `/tmp` 并通过服务器端哈希/大小核对。UAT 仓库仍是干净 detached RC2 提交
  `ce411b7700509a4322752c40c786f94b6adc9ddb`。`sudo -n` 要求管理员密码，本轮尚未导入镜像、备份、切换标签、停服或迁移；
  RC3 部署和重新业务验收待完成。Production 未操作。
- 用户已确认 Production 规范 `APP_URL=https://192.168.0.141`，与服务器当前配置一致。证书 IP SAN、有效期及 Windows 系统 CA 信任已核验；
  `/up`、`/health`、`/health/operations` 均返回 200。生产备份和发布台账仍待管理员权限核实；
  正式版本只能从验收通过的 RC3 按原 digest 晋级。

## 2026-10-30 v0.8.0-rc.2 UAT 验收通过；Production 晋级暂缓

- PR #63 将 UAT 联合验收修复合入 `develop`；PR #65 同步 main 发布历史；PR #64 合入 `main`。
  annotated `v0.8.0-rc.2` 固定指向 `ce411b7700509a4322752c40c786f94b6adc9ddb`；
  [RC 发布工作流](https://github.com/Moh114514/GN-System/actions/runs/41039604852)通过应用检查和 app/web 镜像构建。
  app/web digest 分别为 `sha256:8f1aa5c898f64d69d37edd71156ae51dd218e4c2d55709dbee7524a57531640c`、
  `sha256:681d417d1f08d02204185df105cb8202a975d9d481d47fc2fe0767d467b4d5b4`。
- 已按离线流程将 `linux/amd64` 镜像导入 UAT，所有 Compose 操作使用 `--pull never`。
  本机归档 `D:\GN-System-Deployment\gn-system-v0.8.0-rc.2.tar` 为 369,906,176 bytes，SHA-256
  `434064174a257b0979334384a17674da96580f1b85fd7d7f092bb5df3539628c`；服务器副本曾在
  `/tmp/gn-system-v0.8.0-rc.2.tar` 完成校验和导入，并在验收后清理。部署前全量备份
  `/srv/gn-system/data/backups/GN-System UAT/2026-10-30-18-41-50.zip` 为 71,325,256 bytes、257 个文件/目录，完整性验证通过。
- `.env.uat` 的 `RELEASE_TAG` 为 `v0.8.0-rc.2`、权限 `0600`；实际库为 `gn_system_uat`。
  迁移命令返回 `Nothing to migrate`，所有 migration 均为 `Ran`。六个服务运行，app/web/queue/scheduler 使用 RC2；
  `/up`、`/health`、`/health/operations` 严格 TLS 均为 HTTP 200，队列/调度健康为 ok，最近服务日志抽查未发现错误关键字。
- 2026-10-30 22:28（Asia/Shanghai）用户确认 RC2 业务验收通过；`/srv/gn-system/releases/current` 和
  `history.tsv` 已记录 `v0.8.0-rc.2`，服务器传输包已清理，旧镜像保留。
- Production 当前容器运行 `v0.6.2` 且健康，但独立仓库停在 `v0.6.0-rc.1` 并有 3 个未提交文件。
  两个翻译/测试改动已存在于 RC2；生产 URL origin 修正不在 RC2，现已按正常流程合入并包含在 RC3。
  RC3 等待 UAT 部署和重新验收；正式标签 `v0.8.0` 尚未创建，Production 未修改或部署。
- `.env.production` 的 `APP_URL=https://192.168.0.141` 已由用户确认为规范地址；证书 IP SAN、有效期及 Windows 系统 CA 信任已核验，
  Production `/up`、`/health`、`/health/operations` 均返回 200。Production `current/history.tsv` 缺失、备份完整性尚未验证；
  部署前须核验这些状态，不能覆盖现有源码改动。

## 2026-10-30 v0.8.0-rc.1 离线部署与待验状态（RC2 部署前）

本节保留 RC1 的部署与联合验收记录；当前运行候选和 RC2 待验范围以上方状态为准。

- 后续[历史与新增联合验收](operations/business-flow-uat-review.md)：原表预检 94 行中 84 行错误，拒绝提交；独立样本 6 行通过。
  事务内模拟 11/12 月，混合月结、费率快照不重算、负余额幂等结转符合预期；确认历史入账缺真实明细/到院/归属快照，
  新增业务费率也需另行配置。后续网页通过独立样本导入、跨月登记和已付款连续更正/保护验证，发现当期历史月结遗漏追加消费、
  “已完成”静默归草稿和终止合作前端故障。服务探针回滚，网页样本和审计保留；最终 22 单/23 客户/9 批次，
  测试代理暂停、真实时间恢复、后台正常、临时超管停用，仍未全部 UAT 验收通过。
- 本地 `feature/uat-business-flow-review-fixes` 已实现历史导入草稿的原因必填刷新、未知月结状态拒绝及终止日期字段稳定渲染，
  并补充对应回归测试；另完成客户来源占比环图、可筛选的客户总列表和来源下钻。PHP 语法、Pint、PHPStan、文档检查和前端构建已通过；
  后续使用授权执行环境访问 Docker，Dashboard 与 Phase Six 定向测试通过 31 项 / 321 条断言，完整 `composer ci:check`
  通过 601 项 / 4315 条断言，容器前端构建通过 597 个模块。本机浏览器已核对按 demo 重做的环图和两行明细；
  此前页面未生效的 Vite 旧样式已通过重启本机开发服务刷新。当前仅为代码分支，未部署 UAT、未创建 RC，Production 未操作。

- PR #57、#58 已依次合入 `develop`、`main`；annotated `v0.8.0-rc.1` 固定指向
  `3e0d9f935c4756b845fe4e931fe53b591c0bb14c`。[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/40855469756)
  通过 596 项测试、4261 条断言及 app/web 镜像构建；两个摘要已在本机拉取和服务器导入时核对，
  完整值见运维手册。
- UAT `/srv/gn-system` 已运行该候选。本机在 D 盘导出镜像，经局域网传输和 SHA-256 核对后导入；
  重新生成 68.14 MB / 227 个文件的全量备份并验证归档完整性，执行三项 migration，均为 batch 12 / Ran。
  六个服务运行，app/web/queue/scheduler 使用同一 RC；三个严格 TLS 健康接口均为 200，队列/调度心跳正常。
  `.env.uat` 的版本为候选、权限 `0600`；实际库为 `gn_system_uat`，时区 `Asia/Shanghai`，BusinessClock 未模拟。
- 后续通过独立隔离浏览器和专用超管完成 TOTP 绑定及全新会话登录，19 个主要页面均为 200；凭证为空拒绝，
  仅截图生成 #31、仅小票生成 #32，下载授权通过。现有 BD/客服 A1/客服 A2 经 UAT 角色切换验证权限边界。
  客户 #29 和审计证据保留；两笔各 100 KRW 的测试订单已受控取消，推广费记录为 0；临时超管 #9 已停用并验证会话失效。
  老板/运营总监、Excel 回传、导入和月结完整流程仍待验。按离线指南第 8 节，发布标记暂保留 `v0.6.0-rc.1`，
  未写入本候选验收成功记录；服务器传输包和旧镜像保留。Production 未操作。
- 升级前后订单均为 15 笔（13 笔完成、2 笔取消），完成订单缺 `occurred_on` 或 `completed_at` 均为 0。
  迁移前业务归属、代理商关联、推广费快照和可映射状态检查无缺失；代理商费率/特批区间无重叠、等级月份无重复。
  1 条历史初始等级月份与合作开始月不一致，其错位窗口没有完成订单，等待来源依据，不推断回写。
- 升级后只读异常清单列出：11 笔完成订单缺项目明细且金额与明细合计不符、2 笔未关联到院记录、11 条完成
  到院记录缺实际时间、35 张月结缺付款截止日。缺推广费快照、到期未分配差额、负余额缺结转均为 0。
  历史缺口保留待凭据裁定，不能用本机或 CI 通过替代目标环境业务验收。
- 服务器发布历史仍截止 2026-10-12 的 `v0.6.0-rc.1`，与 10 月 22 日用户确认 `v0.7.0` 验收的历史说明
  有差异，原因待查。2026-10-29 发布时本机 hook 因 Docker 访问限制失败，曾经授权一次性 bypass；远程 CI 通过。
- 本轮 Docker 已恢复，本机完整 `composer ci:check` 通过 596 项测试 / 4261 条断言，前端构建通过 597 个模块；
  文档检查为 49 Markdown / 11 ADR，`git diff --check` 通过。Windows 客户端严格 TLS 的 `/up` 为 200，
  未登录订单页跳转登录页。非阻断告警及业务验收边界见运维手册。

## 2026-10-28 角色视角验收修复（当日状态：本地 PR，尚未合入）

- 按需求文档角色矩阵新增 `operations_director`。运营总监需启用 TOTP，可查看全公司 Dashboard、线上直客、线下渠道、机构和报表，并使用业务配置中心；不能管理超级管理员账户，不能访问数据维护、时间模拟及审计日志。全局只读权限没有开放客户/订单编辑、敏感字段解密或财务更正。
- 修复 BD 筛选团队月报、客户列表所属 BD 筛选、机构月报 PDF 逐单来源，以及运营总监的业务数据范围；将机构报表页面和导出收紧到老板/运营总监，并隐藏角色无权访问的导航和配置入口。
- 新增 `2026_10_28_000100_add_operations_director_role` migration，将该角色加入 `users_role_check`；回滚时若仍有运营总监账号会明确拒绝。没有依赖或环境变量变更。改动仍在 `codex/remaining-business-modules` 的未合并 PR 中；UAT/Production 未操作，须在 RC 中用真实角色账号复验。
- 团队月报 BD 筛选现在只按当前业务日期有效的成员关系生成，避免历史 BD 被显示或覆盖当前负责人。本地 `gn_system` 当前没有有效且已接受的 BD 经理归属，所以浏览器中的团队页按设计隐藏该筛选器；组编码 `001` 位于业务组单元格，BD 列显示“未设置”。Feature 用例用有效 BD 归属验证筛选器出现和结果范围。回归测试和完整本地门禁通过（595 项测试、4192 条断言；Pint、PHPStan、架构和文档检查通过）；前端构建成功转换 597 个模块。Codex 浏览器只读检查了 Dashboard、机构月报、客户列表和团队月报；其他角色的路由与操作边界由 Feature 测试验证。没有提交表单或写入业务数据；浏览器未使用各角色独立账号，RC 仍需逐角色复验。PHPUnit 缓存权限和 Vite 大包体积为非阻断告警。
- 机构属性分类、合作状态取值/影响、订单状态可配置规则仍待业务确认，未增加字段或猜测状态逻辑。

## 2026-10-25 剩余业务模块改造基线（本地实施，尚未发布）

## 2026-10-25 剩余业务模块改造（本地实施，尚未发布）

- 依据独立实施方案完成现有角色下的五类侧栏入口、线上团队月报与客服提成汇总、客户跟进任务闭环和站内通知、线下团队代理商业绩/月度 BD 提成视图、订单卡片与来源默认筛选、机构来源明细及 Excel 订单表、配置中心四组入口。
- 新增 `2026_10_25_000001_extend_customer_followups_for_reminders`：跟进结果文本与提醒关联为可空列；迁移已在核验过的本地 `APP_ENV=local` PostgreSQL `gn_system` 执行，状态 `Ran`（batch 31）。自动化测试只连接独立 `gn_system_test`；UAT/Production 未迁移。
- 月度 BD 提成按已固化逐单快照汇总；季度人工调整不按比例拆到月份。转组代理商仍按订单的业务归属快照计入历史团队，当前客户池按当前归属统计。跟进“即将到期”当前采用 3 天阈值。
- 截至 10 月 25 日，运营总监角色仍待确认；10 月 28 日已按需求文档角色矩阵新增该角色，见本页最新记录。外部平台账号编号、机构分类/合作状态仍需业务确认，未新增相关字段。完整变更说明见 `docs/modules/phase-six-reporting-configuration.md`。
- 本地业务实现和 Codex 内置浏览器只读验收已完成：已检查总览、线上/线下团队与提成、提醒中心、客户详情、订单详情、机构月报明细和配置中心；未提交表单或写入业务数据。仍未合入、创建 RC 或部署。
- 完整本地门禁已通过：`docker compose exec app composer ci:check` 为 589 项测试、4130 条断言通过；Pint、PHPStan、架构和文档检查均通过。`docker compose exec vite npm run build` 转换 597 个模块并成功。PHPUnit 结果缓存权限和 Vite 大包体积各有非阻断警告。
- Codex 内置浏览器只读验收已检查总览、线上/线下团队与提成、提醒中心、关联提醒客户详情、订单详情与窄屏订单卡片、机构月报明细和配置中心；页面均可加载，未提交表单或写入业务数据。UAT/Production 未操作，仍未合入、创建 RC 或部署；后续环境发布须走标准 RC 流程。完整运维手册和小白指南已同步记录本地迁移和目标环境边界。

## 2026-10-25 总览、业务导航与线上报表（本地实施，尚未发布）

- Dashboard 按直客/代理商 `source_type` 展示线上/线下销售额，增加自然月/季度新增客户和管理员可见的客户来源占比；Reader、快照、导出和中韩本地化沿用现有模块与权限边界。
- 侧栏已按五个一级菜单分组现有入口；订单卡片按客户编号、姓名、机构置顶的设计调整，并保留订单操作；线上团队概览和客服绩效月报使用现有查询契约及逐单提成快照。
- 线上团队业绩按消费日期及有效已完成直客订单统计，负责人数据下钻保留负责人和日期条件；客服提成月报不重算历史费率，作废快照只在明细展示、不计入有效汇总。
- 月/季度新增使用 `BusinessClock` 与 `customers.created_at`。历史导入未保存可靠原始建档日期，本次不推断、回写历史日期或新增 migration；界面把销售额分类标明为直客/代理商业务线。
- 本阶段线上团队与提成报表定向测试已通过；后续剩余模块与 Codex 浏览器验收已完成，完整门禁状态见上方最新记录。尚未合入、创建 RC 或部署。UAT/Production 状态未变化；已同步核对完整运维手册和小白指南。

## 2026-10-22 v0.7.0 正式制品

- 用户确认服务器 UAT 已验收通过并授权正式发布；Agent 本轮未独立连接服务器复核，也未执行生产部署、迁移或健康检查。
- annotated `v0.7.0` 已推送，与已验收 `v0.7.0-rc.1` 均固定指向 `4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4`，与发布时的 `origin/main` 一致。
- [正式发布流水线](https://github.com/Moh114514/GN-System/actions/runs/39781680735)成功，按原 manifest/digest 晋级 app/web，未重新构建；已分别读取 RC 与正式 manifest，核对类型和摘要一致。
- app digest：`sha256:cac6bded34ef2bb2d0444b73261a6e5492730790c01d75ef70755c6edbaa5a82`；web digest：`sha256:0df337f5806dd04cf208b73b369200c17bd11b719dade4ea4bc4c841f38cd073`。
- 正式标签共享 pre-push hook 再次完整通过 `composer ci:check`（579 项测试/3928 断言）和前端构建（597 个模块）。本次只晋级制品及更新文档，没有新增 migration、依赖、环境变量或模块接口。
- 两份运维指南同步 UAT 确认、正式镜像和生产备份/迁移/验收/恢复要求。发布记录在后续 `develop` 提交更新，不改变 `main` 的已验收发布提交或现有标签；生产实际版本与检查结果待目标环境验证。

以下日期记录保留对应阶段当时状态，当前正式制品以上述流水线和镜像核对结果为准。

## 2026-10-22 UAT 候选版本 v0.7.0-rc.1

- 功能 PR #52 已合入 `develop`，发布 PR #53 已合入 `main`；两项 PR 的 `ci` 与 `production-images` 均成功。
- annotated `v0.7.0-rc.1` 固定指向 `4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4`，创建及推送时与 `origin/main` 一致，且文件树与已验证功能版本相同。
- [RC 发布流水线](https://github.com/Moh114514/GN-System/actions/runs/39776845868)为镜像可用性与构建结果的依据；部署前须确认成功并逐一核对 app/web 摘要。本机及标签共享 hook 通过 579 项测试/3928 断言和前端构建，Vite 8.1.6 与 PHP/npm 审计通过。
- 本轮未连接服务器执行 UAT/Production 部署、迁移、资料补录或人工验收。两份运维指南已同步版本、前置条件和备份恢复边界。后续文档提交不改变 RC；正式晋级须使用本 RC 的确切提交和原镜像 digest。

以下日期记录描述对应阶段当时的状态，当前候选版本信息以本节及对应流水线为准。

## 2026-10-22 UAT 候选版本准备

- 本轮候选目标为 `v0.7.0-rc.1`，按功能分支 PR → `develop` → `main` 合入后，在与 `origin/main` 一致的提交创建不可变 annotated RC。
- 发布前审计发现 `vite 8.1.5` 命中高危 `GHSA-587h-7wmj-h5pm` 及相关公告，定向升级到 `8.1.6` 并提高现有依赖最低版本；只改变 Vite 锁定版本，不新增依赖或修改其他包版本。PHP 审计与修复后的 npm 审计通过。
- 开发环境按锁文件安装；UAT/Production 由 RC 镜像构建安装，服务器不运行 npm。沿用 Node 22、现有配置和迁移边界；回退到旧版本会同时回退安全补丁，需要重新核对。
- 当前尚未创建 RC 或部署 UAT/Production。发布结果、镜像摘要和目标环境验收状态将在流水线结束后更新两份运维指南。

## 2026-10-22 订单与月结审查修复（本地验证通过，尚未发布）

- 现有改造已保存为本地提交 `47968a0`；提交前完整门禁通过 574 项测试/3840 断言，容器内前端构建通过。
- 审查修复锁定已付款账单状态，统一月结预览/生成/刷新的差额口径，支持终止合作代理商的后续差额与负余额结转。
- 新增默认只预览的 `app:backfill-appointment-arrival`，由启用的超级管理员凭原始依据补录缺失到院时间并审计；异常清单补充已到院未登记记录。
- 修复相关测试文件通过 145 项/953 断言；最终 `docker compose exec app composer ci:check` 通过 579 项/3928 断言，`docker compose exec vite npm run build` 通过（597 个模块，保留既有大包提示）。没有新增 migration、依赖或环境变量。UAT/Production 数据核对、补录、迁移及人工验收未执行。

## 2026-10-20 订单登记与月结闭环（本地实施中，尚未发布）

- 按 ADR-0011 落地订单消费日期/首次登记时点分离、多项目编辑保留、代理商合作资格与费率预览、登记草稿/提交幂等、预约绑定与同次追加/再次到院、月结付款截止日、已付款更正差额及负余额结转。
- 新增 migration `2026_10_20_000100_add_order_registration_lifecycle.php`。执行前须备份并完成业务异常只读核对；写入到院/订单登记/付款日期/差额事实后，迁移拒绝直接回滚。
- 新增只读命令 `php artisan app:business-anomalies`，按类别输出数量及最多 100 个样本 ID，不修复或更改业务数据。
- 付款截止日只由新生成月结写入次月 10 日；迁移和历史账单导入不猜测已付款历史账单的截止日，缺失记录交由异常清单及管理员核对。
- 代码位于本地 `feature/order-registration-settlement-review`，尚未合入、创建 RC 或部署；Docker Engine 已恢复，测试连接已核对为 `testing` / `pgsql` / `gn_system_test`，定向测试及容器内前端构建已通过（597 个模块，存在大包体积提示）。完整门禁结果以本轮交付记录为准。UAT/Production migration、数据预检、恢复演练和人工验收均未执行。
- 两份运维指南已同步本地验证状态和目标环境前置条件；发布仍须完成本机完整门禁、RC 和目标环境业务验收。

## 2026-10-15 v0.6.2 正式制品

- 客户档案及审查修复经 PR #47 合入 `develop`，PR #48 合入 `main`。annotated `v0.6.2-rc.1` 与 `v0.6.2` 固定指向 `20275f605b5a5e9629bc9b295e237566b0e6f0df`；[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/38745069895)与[正式工作流](https://github.com/Moh114514/GN-System/actions/runs/38749794915)均成功。
- 正式 app digest 为 `sha256:9fa723576f8b7729e9632b789556a2e9500cd88830e459afa9c8499b653ed069`，web 为 `sha256:c0075336d6a3ff325f309d6b84d9dbf4c2c98efdf31afcd361d86e7484c6f523`；已分别读取 RC/正式 manifest，类型与 digest 均一致，未重新构建正式镜像。
- 确切发布提交本地 `composer ci:check` 通过 558 项测试/3747 断言，前端构建成功；RC、正式标签的共享 pre-push hook 均完整通过，RC 工作流亦通过 558 项/3747 断言及依赖审计。
- 用户确认业务 UAT 已验收通过并要求继续正式发布；Agent 的 SSH 连接超时，未独立核验目标环境。生产部署与服务恢复由用户执行，尚无本轮生产健康检查或版本历史证据；两份运维指南同步记录上述边界。
- 旧 `v0.6.1-rc.1` 指向 `develop` 合并提交 `2afdfb3`，`v0.6.1` 指向 `main` 合并提交 `20275f6`，正式工作流因提交不一致失败，正式 app/web 镜像缺失。旧标签未删除、移动或复用；新 RC 与旧 RC 的 Git tree 相同。

## 2026-10-15 客户档案可选字段（已纳入 v0.6.2）

- 代理商客户和直客的新建、编辑同步允许意向、联系方式和出生日期为空；保留填写后的格式/长度校验、查重、敏感修改确认及审计。
- 管理员/BD 可留空待分配；客服和直客负责人自动归属本人，无须手选。未分配直客仅管理员可分配，代理商客户继续按业务组授权；分配同步未来预约与未完成提醒。
- 出生日期变更会通过 Reminder 契约取消旧生日待办并保留已发送/已完成历史；补回日期可恢复有效生日待办。未分配直客须先分配再成交，避免把操作者计入提成归属。
- 无新增 migration、依赖或环境变量；仅调整可空数据契约并扩展既有 Reminder 契约，理由及边界见模块文档。代码已按功能分支 PR → `develop` → `main` 交付，发布及目标环境核验状态见本页顶部。两份运维指南同步了验收和回退要求。
- 本机完整门禁通过 558 项测试/3747 断言，前端构建通过。内置浏览器已验证管理员两种来源四项留空保存、BD 待分配建档与分配联动、客服自动归属本人、档案补填/清空及未分配客户访问隔离；创建了 4 个带“【界面验证】”标记的本机客户及首次预约，未写入仓库。当前本机缺少直客负责人账号，该角色仅有自动化覆盖；超长输入正确拒绝，但界面显示 `validation.max.string` 的提示文案问题尚未修复。
- 合并前补核 `composer audit` 发现既有锁文件命中 `CVE-2026-108082` 和 `CVE-2026-109413`；定向更新 `symfony/http-foundation 7.4.18 → 7.4.19`、`symfony/yaml 7.4.14 → 7.4.18`，不新增包、不改变 PHP 约束。已按新锁文件安装，本机审计、完整门禁和远端 main/RC 检查均通过。

## 2026-10-14 审查修复（已纳入 v0.6.2）

- 三个订单登记入口统一为沟通截图或结算小票合计至少一份，保留多文件、类型、大小、私有加密和下载权限校验；业务层继续拒绝空凭证。
- 团队管理增加全组客户入口，客服下钻联合筛选业务组与负责人；管理员业务组详情链接到客户概览和客户列表，BD 沿用团队管理入口。
- 中文看板标题改为“最近结算进度”。邀请邮件的实际 SMTP 配置与投递日志仍待目标环境核验，未将应用的 `sent` 状态作为邮件送达证据。
- 本轮不新增 migration、依赖、环境变量或跨模块公共接口，已纳入本页顶部的正式制品；服务器部署结果仍待用户核验。两份运维指南同步验收及回退要求。

## 2026-10-12 v0.6.0 正式制品

- 用户在知悉“UAT 通过后才能发布正式标签”的项目要求后明确指示晋级正式版；本次据此发布正式制品，不将该指示记录为 UAT 验收通过。
- annotated `v0.6.0` 已推送，固定指向 RC 提交 `290a36809ac2ccdc236a3177fb6b6689bdfeace9`。[工作流 38236014809](https://github.com/Moh114514/GN-System/actions/runs/38236014809) 成功，按原 manifest/digest 晋级 app/web，未重新构建。
- app digest：`sha256:966748d43236c710dd14553e63aad931b506713c92c6ca24012e624ff6e3dc96`；web digest：`sha256:5ad7b6913f266d7af98fc604b72548fbd716b50fec2ba4d27175a5fdc21183ab`。已分别读取正式及 RC 标签核对一致。
- 确切 RC 提交本地完整门禁再次通过：503 项测试/3284 断言（170.20 秒）；前端构建成功（45.46 秒）。推送共享 hook 再次通过 503 项/3284 断言（173.42 秒）及构建（42.88 秒），未跳过检查。
- `192.168.0.141:22` 本次 TCP 检查仍超时；UAT 验收未核实，UAT/Production 未部署、未核验实际版本/迁移/备份。恢复连接后仍须保留数据、分别备份并完成 UAT 和生产验收，不能把正式标签存在视为部署完成。两份运维指南已同步上述状态。

## 2026-10-09 直客候选版本与本机恢复

- PR #41 最新功能 head `4133994` 的两项 CI 通过，已以 merge commit `1670077` 合入 `develop`；发布 PR #42 两项 CI 通过，并以 `290a36809ac2ccdc236a3177fb6b6689bdfeace9` 合入 `main`。方案 PR1–PR6、审查修复及管理员渠道维护均已进入发布历史。
- 不可变 annotated 标签 `v0.6.0-rc.1` 已推送，指向发布提交 `290a368`；制品状态及 app/web digest 以[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/37924051352)和 GHCR 标签为准。后续文档同步不移动 RC 标签，也不重建已验收镜像。
- 最终发布提交的本地完整门禁通过：503 项测试/3284 断言、Pint 630 文件、PHPStan 529 文件、47 Markdown/10 ADR及模块边界；Vite 597 模块构建成功，既有主 JS 体积提示保留。渠道测试固定同秒时间，以事件及前后快照核对审计，最终 8 项/104 断言通过；共享 pre-push hook 再次完整验证通过。
- 2026-10-09 本机 Docker 因无法访问残留 AF_UNIX socket 启动失败。退出后保存改名两处 runtime-only 目录，再同时确保旧 socket 不在原路径后启动成功；没有重置、删除数据卷或修改 Docker 配置。七个服务运行、四项健康检查通过；新开发模拟数据 10 用户/200 客户/250 订单仍保留，独立测试库仍为 `gn_system_test`。这不改变 10 月 7 日旧开发数据未恢复的事实。
- 当天本机额外联网审计因 TLS/DNS 失败，不能记为通过；同一 `develop` 提交的远端 push CI 已通过最新安全审计。GitHub 连接器短暂网络失败后恢复；Git 命令使用可用直连，不修改全局代理或关闭证书验证。
- UAT/Production 未部署本次候选版本，实际版本、备份、schema 及业务验收仍待核验；正式 `v0.6.0` 尚未创建。恢复连接后保留现有数据，分别备份、部署、迁移和验收，通过 UAT 后才以同一提交、同一 digest 晋级生产。完整运维手册与小白指南已同步上述事实。

## 2026-10-07 直客发布准备

- 直客实施方案 PR1–PR6 已集中在 PR #41，代码与测试覆盖双来源及角色权限、直客 CRUD/移交、完成时提成快照、提醒、Dashboard/机构销售/导出和导航。发布准备时 PR head 为 `e8c8903`，CI 通过，尚未合并；本轮重新执行本地验收后，按 PR 合入 `develop`、`main` 并发布 RC，不直接部署开发分支。
- 已只读核实远程最新正式标签 `v0.5.3` 及 `v0.5.3-rc.1` 均对应 `main` `9001f7b`；`develop` 为 `4c57559`。本次版本采用 `v0.6.0-rc.1`，正式 `v0.6.0` 必须等待 UAT 验收，并晋级同一提交、同一 app/web 镜像 digest。后续合并及制品结果以 GitHub PR、标签和发布工作流记录为准。
- `192.168.0.141:22` 连接超时，服务器实际 UAT/Production 版本、待执行 migration、备份及业务验收均待核验；当前阶段仅处理本地验收、合并及 RC 制品。保留现有数据，不执行 UAT reset；恢复连接后按独立环境备份、迁移与验收流程部署。
- README、完整运维手册、小白指南及生产部署文档已同步版本基线和未核验状态；下方日期记录保留当时事实，不作为当前远程版本或服务器部署证据。
- 方案核对发现第 18 节渠道维护入口缺失，用户确认在本次发布前补齐。已在现有直客配置页嵌入 Customer 自有渠道管理组件，支持新增、编辑名称/排序和启停；代码稳定、服务端重新授权和本地化审计受测试保护。停用渠道不影响既有客户编辑和历史订单快照，且不允许新增选择或换入其他停用渠道；无新增迁移或跨模块契约。新增单文件测试 8 项/100 断言、定向验收 165 项/1417 断言、补齐后的完整门禁 503 项/3280 断言通过，前端构建成功。
- 发布审计发现历史锁文件中的安全公告，修复锁定 `league/commonmark 2.10.2`、`source-map-js 1.2.2` 和 `shell-quote 1.11.0`。`concurrently` 上游仍固定旧版 shell-quote，使用定向 npm override，保持其主版本和正常命令行为；不新增应用依赖、迁移或环境变量。依赖修复后重新验证，并由 RC 工作流独立复核。

## PR-C 运维工具

已实现 UAT 宿主机双层重置、配置重载脚本和非破坏性管理员维护命令。UAT 重置与配置重载均已加入目录、Compose 项目、环境文件权限、UAT URL、数据库名称和 PostgreSQL `current_database()` 防护；真实 UAT/Production 执行结果仍须在目标服务器按运维手册验收，不能由本机静态检查替代。

> 最后核验：2026-09-30
> 核验依据：当前 `codex/direct-customer-follow-up` 分支和 GitHub PR #41；本轮本地完整门禁及前端构建通过
> 当前阶段：Phase 6、订单中心、Phase 5 月结运行关系/历史数据闭环及 PR1–PR7 规划能力继续保持；直客方案 PR1–PR6 及后续审查修复在 open PR #41 中，尚未合入 `develop`、发布或完成 UAT/Production 验收；直客 migration 的目标环境备份、迁移、抽样核验和人工业务验收仍未完成。

## 2026-09-24 PR #41 首轮审查修复

- 直客订单中心、多维查询和机构销售范围改按客户当前负责人解析；订单完成时负责人及直客提成记录仍保留历史快照。代理商客户不再生成通用自动 Reminder Rule，仅保留独立预约到院提醒；手工提醒入口不变。
- 新登记订单以 `BusinessClock` 记录真实 `completed_at` 并标记 `completion_precision=datetime`；`occurred_on` 仍是业务消费日期，直客费率依据真实完成时点选取。
- 侧栏增加“直客管理”，直客负责人不显示普通客户管理入口；订单中心和多维查询不向直客负责人返回代理商筛选项。
- 直客提成规则支持安全插入历史生效日并截断相邻区间；新增数据库唯一及排斥约束防止同日起始和重叠区间。Auth 在离开直客负责人角色前检查名下直客数量，必须先转移客户。
- 后续审查修复见下方 2026-09-28 记录。

## 2026-09-28 PR #41 第二轮审查修复

- 订单详情仅向直客提成记录的历史负责人和超级管理员返回直客提成金额与费率。客户转移后的新负责人仍可访问客户及其历史订单，但看不到旧负责人的提成信息；超级管理员可查看全部财务快照。订单详情按来源区分“代理商推广费”和“直客提成”，直客不展示代理商月结状态。
- `DatabaseDailyOrderGateway` 创建已完成订单和补完待完成订单时，继续按 `occurred_on` 保存消费日期，改用 `BusinessClock` 记录真实 `completed_at`，直客费率按实际完成时间选择。费率区间 migration 移除不需要的 `btree_gist` 扩展创建权限依赖。
- PR #41 仍为 open，未合入 `develop`；本地完整门禁通过（486 项测试/3022 断言、PHPStan 527 文件、Pint 627 文件、47 个 Markdown/10 个 ADR）且 Vite 构建成功（597 个模块；主 JS chunk 超过 500 kB）。本次审查修复与 PR 描述已同步到 PR #41。UAT/Production migration 及人工验收仍未执行。

## 2026-09-29 PR #41 第三轮审查修复

- 客户订单摘要在 Application 数据出口按直客提成快照负责人过滤金额与费率；新负责人保留历史订单读取权但不读取前负责人的财务数据，超级管理员仍可查看。代理商客户列表和顶部概览只统计/展示 `source_type=agent`，详情返回按钮按客户来源回到对应列表。
- 直客列表和表单使用专用字典选项；普通直客负责人不再接收负责人候选人数据，管理员选项保留。推广费指标使用 CRM 语义费用样式显示负数。订单中心卡片仍为五列、整卡可打开详情，来源标签按订单来源展示；历史 `date` 精度不显示虚构的午夜时间。
- 本轮定向测试通过：`DirectCustomerOrderCommissionTest`（9 项/57 断言）、`DirectCustomerCrudAndTransferTest`（6 项/43 断言）、`OrderManagementTest`（15 项/88 断言）、`ConfigurationNavigationTest`（12 项/151 断言）。本地完整门禁通过（489 项测试/3055 断言、PHPStan 527 文件、Pint 627 文件、47 个 Markdown/10 个 ADR）；Vite 构建成功（597 个模块，主 JS chunk 为 1,124.64 kB 并提示超过 500 kB）。UAT/Production 仍未运行 migration 或人工验收。

## 2026-09-30 PR #41 导航与权限收尾

- 客户管理、团队管理和配置中心统一为父菜单整行展开/收起、子菜单进入页面；统一箭头、间距、选中样式和键盘焦点。客户菜单补齐动态展开样式及初始化前的 `inert`；直客详情新增 `direct-customers.show`，旧共享链接经权限检查转到直客地址，返回与高亮遵循客户来源。
- 代理商客户列表/表单及选项读取限定超级管理员、BD 和客服；直客详情使用直客专用选项。客服列表的代理商筛选只提供本人客户涉及的有效范围内活动代理商，新建表单仍按有效业务范围提供候选。直客状态筛选对所有可访问角色显示，负责人筛选仅向超级管理员显示。
- Dashboard 新增客户按角色进入对应来源列表；超级管理员保留两种来源合计，取消单一来源下钻。订单卡片改为最小高度 230px，长内容可撑开。
- 本机已登录管理员的浏览器验证覆盖三个分组的点击、键盘操作、桌面/窄屏侧栏、页面切换后的自动展开与高亮；本机没有直客样例，直客详情及直客负责人权限通过独立测试数据库回归验证。UAT/Production 验收仍未执行，本轮无新增 migration、依赖或环境变量；发布前按现有手册发布不可变标签及镜像，回退沿用镜像与备份恢复流程。
- 定向测试 7 个文件共 101 项/886 断言通过；本地完整门禁通过（495 项测试/3178 断言、PHPStan 527 文件、Pint 627 文件、47 个 Markdown/10 个 ADR），Vite 构建成功（597 个模块；主 JS chunk 1,124.64 kB，超过 500 kB 提示）。两份运维指南已核对并同步，PR #41 仍未合入 `develop` 或发布。

本页只描述仓库中可以验证的状态。未来规划见 `docs/source/`，不能据此页之外的
规划内容推断某项能力已经存在。

## 2026-09-21 直客方案 PR3：订单登记与直客提成

- 当前分支 `codex/direct-customer-follow-up` 已实现直客订单登记、订单来源与渠道快照、负责人和完成时提成比例快照；代理商订单继续使用原有推广费路径。
- 新增直客提成规则和订单提成表、管理员配置页面、直客负责人个人提成页面；订单完成回退会作废原直客提成，重新完成时按新规则生成新的有效记录。
- 已补充负责人转移后历史订单保留原负责人、新订单使用新负责人、提成比例历史快照和回退作废验收测试；已通过 PR3 定向测试、模块边界检查和既有代理商提成回归测试。
- 当前仅完成本机开发分支验证，尚未合入 `develop`、创建 RC、部署或完成 UAT/Production migration、备份、抽样核验和人工业务验收。新增 migration 为 `2026_09_21_000100_create_direct_customer_commissions`。

## 2026-09-21 直客方案 PR4：提醒体系

- 预约提醒现在为独立的到店前一天 18:00 与到店当天 09:00 两条记录；代理商客户和直客均生成，过期时按当前业务时间补偿生成，并分别使用独立去重键。
- 订单完成和客户状态完成只为 `source_type=direct` 生成术后 7 天、30 天提醒；代理商客户不会生成术后提醒。主动提醒规则在 `all_customers` 范围下也会硬过滤代理商客户的 `completed_on` 术后类规则。
- 来源类型已通过提醒客户/订单 Application Data 传递到调度器和网关，并补充代理商/直客到店与术后提醒的幂等、来源隔离回归测试。本 PR 未新增 migration、依赖或环境变量。
- 当前仅完成本机开发分支验证，尚未合入 `develop`、创建 RC、部署或完成 UAT/Production 人工验收。

## 2026-09-23 直客方案 PR5：Dashboard、机构销售与报表范围

- Dashboard 按角色生成服务端隔离快照：客服和直客负责人只获取本人 owner 范围的客户、有效成交订单、成交额、机构销售与提醒；直客负责人另外获取本人有效直客提成。代理商推广费和结算/代理商图表仅在超级管理员及 BD 快照中出现，推广费 UI 显示为红色负数。
- 代理商业绩排行现按完成、有效的代理商订单成交额汇总；快照字段统一为 `agent_sales_ranking`，缓存升级为 `v8`。Dashboard 导出按当前用户权限和服务端日期区间重建数据，不信任客户端快照。
- 机构销售及详情页对超级管理员、有效范围 BD 和直客负责人开放；客服仍拒绝。直客负责人只看到本人 `source_type=direct` 且订单负责人快照为本人的机构销售，详情页隐藏代理商拆分。
- 多维查询、机构筛选项、订单/提醒聚合及搜索导出按同一角色范围过滤。无 scope 的 BD 不会回退为全量记录；不跨 Customer 模块读取 Model/table，订单历史范围依据完成时 owner/source 快照。
- 无新增 migration、依赖或环境变量；新增机构销售读取 middleware 和 Reminder Customer ID Contract。定向测试通过：`InstitutionMonthlySalesTest` 10 项/111 断言、`PhaseSixReportingConfigurationTest` 18 项/193 断言；另有客服空范围导出拒绝回归通过。完整 `composer ci:check` 通过（476 项测试/2944 断言，含 PHPStan、Pint、模块边界与文档检查）；`docker compose exec vite npm run build` 通过，包含现有 bundle size 提示。
- 当前仅本机开发分支验证，尚未合入 `develop`、创建 RC、部署或在 UAT/Production 执行人工验收。

## 2026-09-23 直客方案 PR6：订单 UI、导航与 UAT reset

- 订单中心增加来源筛选及按创建/完成时间筛选，按应用时区覆盖开始日和结束日；桌面卡片最多五列，分别标明业务消费日期和系统完成时间。
- 团队概览及 BD 季度提成收纳进团队管理父菜单，多维查询移动到月结中心之后，路由不变；新增中文/韩文标签。
- UAT reset 显式清理直客订单提成、费率规则和渠道字典；PhaseTwoReferenceDataSeeder 会恢复默认渠道，费率规则不会自动重建。此 PR 不执行 UAT reset，不新增 migration。
- 定向测试通过：`OrderManagementTest` 14 项/79 断言、`ConfigurationNavigationTest` 12 项/151 断言、`DirectCustomerBusinessFoundationTest` 5 项/24 断言、`DeployScriptSafetyTest` 5 项/80 断言。完整 `composer ci:check` 通过（479 项测试/2976 断言，含 docs check、Pint、PHPStan 与模块边界）；`docker compose exec vite npm run build` 通过，存在现有 bundle size 提示。
- 无新增 migration、依赖或环境变量；未执行 UAT reset。仅本机代码验证，不代表 UAT/Production 已验收；PR6 已提交至当前开发分支，尚未合入 `develop`。

## 2026-09-20 直客方案 PR1：数据模型、角色与 AccessContext

- 新增 `direct_customer_channels` 渠道字典及来源枚举；新增客户 `source_type`、`direct_channel_id`，
  允许客户来源从代理商或直客二选一，并保留数据库检查约束；订单新增 `source_type`，允许直客订单不关联代理商。
  既有数据按 `agent` 兼容回填，历史 migration 未修改。
- 新增 `direct_customer_manager` 角色。该角色不参与现有 BD/客服业务组，配置中心用户邀请和角色调整已支持该角色。
- `AccessContext` 已区分代理客户、直客、客服负责人和 BD 的基础可见性规则；直客负责人上下文不生成代理业务组范围，
  只能按本人 owner 查看直客客户/订单。直客 CRUD、负责人转移、提成、提醒和报表页面仍属于后续 PR。
- 已通过 PR1 定向测试、权限/角色/模拟身份/客户生命周期回归测试、Pint 和 PHPStan；尚未合入 `develop`、部署或完成 UAT/Production 验收。

## 2026-09-20 直客方案 PR2：直客 CRUD 与负责人转移

- 新增直客管理列表、建档和编辑页面；直客建档要求有效直客渠道，编号使用独立 `DC-000001` 序列，直客负责人默认本人，超级管理员可选择其他有效直客负责人。
- 直客列表、详情、跟进、状态、订单客户引用和提醒客户范围均按当前直客负责人的 owner 过滤；客服、BD 不能通过页面或 Livewire 直接打开直客管理页面。
- 直客负责人可发起转移申请，只有超级管理员可以审批或直接调整负责人；转移复用未来预约、未完成提醒、负责人历史和通知链路，并保留 `admin_direct` 历史来源约束。
- 已通过直客 CRUD/转移、客户生命周期、负责人移交、访问范围和角色回归测试；当前仅完成本机工作区验证，未合入 `develop`、部署或完成 UAT/Production 验收。

## 2026-09-10 PR1 订单登记基础

- 当前分支 `feature/pr1-order-registration` 已完成 PR1：客户详情登记 Modal 支持一单多项目手工
  登记，订单金额由项目明细合计，消费日期由已到院客户的 `arrived_at` 固化；服务端拒绝未到院客户。
- 新增 `order_evidence_files` 私有凭证表、加密存储和按客户权限下载；沟通截图与结算小票均至少
  上传一份，支持多文件。机构 Excel 流程继续保留，Excel v2 改造见下方 PR2 状态。
- 手工登记和机构回传已统一复用 `CompletedOrderRegistrar`，并已补充订单、凭证、权限、事务和回归测试。
  本地后端完整门禁和 Vite 构建已通过；尚未合入 `develop`、部署或完成 UAT/Production 人工验收。

## 2026-09-10 PR2 机构表单 v2

- 机构模板升级为 v2：可见字段收敛为客户姓名、消费日期、项目、数量、金额（KRW）和业务备注；
  客户编号、客户 ID、机构、表单 UUID 等继续保留在签名保护的隐藏元数据中。
- 模板会预填客户姓名和 `arrived_at` 日期；回传端要求客户当前为“已到院”，并拒绝与实际到院日期
  不一致的 Excel 消费日期。数量/金额会转换为订单明细需要的整数韩元单价快照并校验金额一致性。
- 已补充模板结构、隐藏元数据、到院日期篡改、解析兼容性和完整回归测试；本地后端门禁和 Vite
  构建通过。PR2 尚未合入 `develop`、部署或完成 UAT/Production 人工验收。

## 2026-09-10 PR3 机构月度销售额 PDF

- 页面、筛选和机构详情保持不变；PDF 明细改为从 Order 报表契约读取 `order_items`，展示消费日期、订单号、客户姓名、项目、数量、金额和业务备注。
- 单机构 PDF 使用“机构”作为主题标签，不再输出“机构筛选”；全部机构 PDF 按机构分段，并分别展示客户数、有效订单数和机构小计，顶部保留全部机构月销售额。
- 通用财务文档 DTO 增加可选主题标签和分组区块能力，默认行为不变；本 PR 不新增 migration、依赖、环境变量或页面结构。
- 已补充单机构/全部机构 PDF 的 `pdftotext` 回归测试；本地后端门禁和 Vite 构建通过。PR3 尚未合入 `develop`、部署或完成 UAT/Production 人工验收。

## 2026-09-14 PR4 客户工作台迁移

- 客户管理页顶部新增独立 Livewire `CustomerOverview` 子组件和 `CustomerOverviewService`，集中展示待跟进、今日待办、客户生命周期和最近客户记录；原有筛选、批量移交和分页仍由 `CustomerList` 负责。
- 客户工作台通过 Customer、Reminder、Agent 和 User 的 Application Contract 读取，并继续沿用当前有效 `AccessContext`：客服只看自身有效范围，BD 只看业务组范围，超级管理员看全局。
- Dashboard 已移除 `pending_reminders`、`today_tasks`、`lifecycle` 和 `recent_customers` 面板及对应聚合查询；Dashboard 缓存键已升级，避免复用迁移前快照。未新增 migration、依赖或环境变量。
- 已通过客户生命周期、Dashboard、报表、模块边界、本地化定向测试，以及完整后端门禁和 Vite 构建；PR4 尚未合入 `develop`、部署或完成 UAT/Production 人工验收。

## 2026-09-14 PR5 机构营收图与 BD 通知

- Dashboard 新增机构营收横向对比条，沿用当前订单报表口径，显示金额和占总营收比例；超级管理员可看到零营收的活动机构，并可跳转现有机构月度销售总览和机构详情。
- NotificationRecipientGateway 新增动态用户站内与钉钉通知能力。客服提交客户移交申请时，系统按客户当前业务归属通知对应 BD；BD 驳回申请通知原客服，批准/直接移交后通知原负责人和新负责人。钉钉投递仍通过现有异步投递记录和 after-commit 队列执行。
- 本 PR 不新增 migration、依赖或环境变量；已通过 Dashboard、机构销售、客户移交、通知配置等定向测试。PR5 尚未合入 `develop`、部署或完成 UAT/Production 人工验收。

## 2026-09-14 PR5 审查修复

- Dashboard 机构营收改为复用机构月度销售额的正式订单口径：`status=completed`、`record_status=active`、非空 `occurred_on` 和当前权限范围；机构卡片固定展示业务时钟当前自然月，并只下钻到该月，避免季度/年度区间伪装成单月明细。
- 客户详情和机构回传中心的 Excel 回传均要求沟通截图与结算小票各至少一份，并通过 `CompletedOrderRegistrar` 的 `requireEvidence` 统一强制校验；审批完成通知只发送给原负责人和新负责人，不向执行审批的 BD 发送动态钉钉提醒；Dashboard 底部无对应图表的客户状态图例已移除。
- 本轮不新增 migration、依赖或环境变量；已补充订单回传、机构销售、Dashboard 和客户移交通知回归测试。仍未合入 `develop`、部署或完成 UAT/Production 人工验收。

## 2026-09-01 客户详情订单登记 Modal

- 当前工作区已将客户详情的“登记订单”改为同页 Modal 入口：客户信息与最近有效预约机构
  自动带入，无预约机构时才允许选择活动机构；机构模板下载、Excel 回传校验和成功结果均在
  同一 Modal 内完成。成功回传继续复用既有 Order Processor，直接生成 `completed` 订单并
  触发客户详情刷新；旧客户订单页和机构回传中心暂时保留。新增流程已完成本地相关 Feature
  测试，尚未合入 `develop`、部署或在 UAT/Production 做人工验收。

## 2026-09-01 预约到院与提醒链路修复

- 当前工作区已补齐预约生命周期：客户变更为“已到院”时，相关预约从 `scheduled` 推进为
  `arrived` 并取消未处理的到院提醒；机构回传成功生成 `completed` 订单时，相关预约推进为
  `completed`。订单登记 Modal 可继续使用 `scheduled` 或 `arrived` 的最近预约。
- 客户详情新增预计到院/实际到院展示和预计时间调整入口。预计时间改动会同步替换未发送的
  到院提醒，已发送提醒保留历史；预约提醒统一为预计到院前一天 18:00，并在站内/钉钉正文中
  显示预计到院时间。新建客户不再把预计到院时间默认填为当前时间，要求明确填写。
- 新增预约提醒归一化 migration；本轮已完成本地相关 Feature 测试，尚未合入 `develop`、
  部署或在 UAT/Production 做人工验收。两份运维手册已核对，本次不涉及环境或部署语义变化。

## 2026-09-01 预约时间与提醒历史审查修复

- 预约预计到院时间在 `scheduled`、`arrived` 和 `completed` 状态下均可由当前负责人客服、BD 或
  超级管理员更正；客户详情保留已完成预约历史，订单登记仍只使用可登记的预约。
- 预计到院前一天 18:00 已经过但预计到院仍在未来时，系统立即创建幂等补偿提醒。到院、完成或
  改期关闭提醒时，已发送钉钉通知保持 `notification_status=sent`，只关闭业务待办状态。
- 客户状态回退到已预约时同步恢复 Appointment 为 `scheduled` 并重排提醒；客户详情状态表单不再
  允许直接设置“施术结束”，该状态由有效机构回传订单流程产生，避免与订单完成形成双入口。
- 本轮已完成客户生命周期、提醒相关本地 Feature 测试和完整本地质量门禁；尚未合入 `develop`、
  部署或在 UAT/Production 做人工验收。两份运维手册已核对，本次不涉及环境或部署语义变化。

## 新规划 PR7 收尾状态（2026-08-24）

PR7 已补齐当前 feature worktree 的收尾文档：根 README、文档导航、架构概览、模块边界、
Customer/Agent/Order/Settlement/Report/Auth 模块说明、ADR-0010，以及角色/业务组/代理商映射、
只读迁移预检、备份、抽样、回退和恢复手册。建议大版本从 `v0.6.0-rc.1` 开始，但本机没有
处理 `develop` 与 `main` 的分叉、合并、推送、标签、镜像构建、UAT/Production migration 或
人工验收；这些仍是发布前置条件。完整执行顺序见
[PR7 UAT 迁移与发布收尾手册](operations/pr7-uat-migration-runbook.md)。

## 阶段结论

- 2026-08-30 在当前 `feature/business-groups-and-roles` 工作区完成正式财务单据导出收尾及审查修复：月结结算单统一提供 Word/XLSX/PDF 三种格式，BD 季度提成按选定 BD 提供 XLSX/PDF；统一模板包含标题、元数据、主金额、明细、汇总、备注、货币符号、A4 打印设置和跨页表头。导出复用已保存的月结/季度服务结果，不重新计算业务金额；页面和服务端均限制可见 BD 范围；修复调整金额重复计算、CJK TTF 字体、PDF table 布局、业务组/代理商快照展示和规则配置 UI，并增加金额及 PDF 文本 smoke test。本轮不新增 migration、Composer 依赖或环境变量，但 Docker app 镜像新增 CJK 字体构建包和 `poppler-utils`；未合入、部署或在 UAT/Production 人工验收。

- 2026-08-24 当前工作区完成最新规划 PR6：新增版本化 BD 提成规则、按 `occurred_on` 和不可变业务归属快照的季度预览/生成/审核/确认、人工调整审计、BD 自身范围查看、超级管理员全量审核，以及确认后订单更正差额转入后续季度；新增 Dashboard/报表入口和 PR6 Feature 测试。当前默认口径为订单金额 KRW × 基点费率，产品确认项通过新增规则版本承接；本 PR 新增 migration，UAT/Production 未验证。

- 2026-08-07 已完成国际化 PR-A 基础设施的第一部分：统一 `zh_CN`/`ko_KR` 白名单、请求级
  Locale 解析、用户 `preferred_locale` 增量字段、匿名 Session/加密 Cookie 持久化、登录同步、
  语言设置 POST 页面和基础语言文件。随后已完成 PR-B 日常页面及 PR-C 第一批配置中心、内部用户、
  结算、提醒、多维查询和导入页面的中韩文案、状态映射、动态标题与韩文 Feature 覆盖。PR-D 第一批已将
  查询/看板/结算文档及失败报告的固定输出文案、导出文件名、导入问题报告标签、解析任务和通知任务接入 Locale；
  结算/订单/配置中心/内部用户管理的业务异常码与结算/订单审计动作描述也已接入 Locale。PR-D 第三批已为导入问题增加
  `message_key`/参数字段、错误报告安全展示和已知审计消息键；PR-D 第四批已为已知固定审计描述增加中韩目录和历史兼容映射，
  未知历史自由文本保留原文并标记。导入批次失败原因已结构化存储并兼容旧原文，已知动态错误已保存消息键与命名参数，韩文入口已开放。
  当前工作区进一步完成代理商、客户、审计和配置页面的固定文案与业务异常；客户默认生命周期名称按稳定机器键投影，管理员自定义名称保持原文。
  月结失败、汇率报价失败和报表导出失败改为稳定消息键与命名参数，已知历史中文原因可兼容映射，未知异常仅显示安全参考信息。
  系统提醒模板使用稳定 `system_key`，系统生成提醒保存可按当前 Locale 投影的结构化内容；看板缓存只保存语言无关标识。
  新增中韩语言文件/键对称检查和 Presentation/Blade 固定中文扫描，防止后续回归。

- Phase 2 的代码交付已结束：核心数据模型、导入契约、加密上传、解析校验、事务
  预演、人工裁决、原子提交、回滚、清理和模拟数据均已实现并通过自动化验证。
- 2026-08-06 已补强历史导入正确性：XLSX 日期单元格保留原始元数据，代理商引用统一
  写入规范编号，月结汇总按代理商和结算周期核对；旧模板会复用结算日期推导的周期，合法
  全零月结允许无当月明细，非零无明细、当月明细全部无效、汇总差异和跨字段或规范化名称
  歧义仍会阻止导入。
- Phase 3 已完成客户建档、档案编辑、列表筛选、详情聚合、跟进登记、状态流转、
  生命周期时间轴、状态配置、敏感字段脱敏和操作审计。
- Phase 4 已完成代理商档案、类型代码、政策等级、机构费率、代理商特批、最小订单
  完成流程、推广费核算快照和相关审计。
- Phase 5 已完成版本化月结、按历史合作期间选取代理商、真实周期边界重建、按代理商异步批次、
  零订单生成、审核结清、结算文档、等级建议、主动提醒规则与生命周期、站内任务和可选钉钉通知。
- Phase 6 已完成 9 维 AND 查询、私有 Excel 导出、真实数据看板及 PDF/HTML 导出，
  并补齐机构/定向字典/用户管理、配置分类快照与回滚。
- 2026-08-14 已完成最新规划 PR1 的代码交付：客户与订单统一为代理商归属模型，移除直销来源配置、
  渠道分支及相关导入/报表/页面契约；新增正向迁移会在发现直销数据或缺少代理商归属时中止，
  UAT/Production 的既有数据核验与迁移仍是上线前置条件。
- 当前 `develop` 已合入最新规划 PR1–PR3：客户与订单归属收敛、Customer 详情只读状态流转可视化及主动提醒 UI 紧凑化；
  这些变更不新增 PR2/PR3 migration，UAT/Production 未验证。
- 当前 `develop` 已完成最新规划 PR4：主动提醒保留预约前一天和当天的客服联系任务，新增复用
  `ReminderRule.trigger_config` 的 `holiday_date` 指定日期规则，支持现有客户范围、客户负责人分配、
  稳定去重、停用规则和跨日重复扫描保护；本 PR 不新增 migration，UAT/Production 未验证。
- 当前 `feature/dashboard-drilldown` 基于 `develop` 完成最新规划 PR5：总览营收、复购率和趋势入口
  携带当前成交日期范围进入多维查询；新增客户和最近客户入口携带建档日期范围进入客户管理；
  代理商排行保留稳定详情路由，普通用户不显示代理商/月结受限入口；客户列表新增建档日期筛选。
  本 PR 不新增 migration，UAT/Production 未验证。
- 当前 `develop` 已合入最新规划 PR6：新配置使用
  `generation_day=5`，月结统计周期固定为自然月，每月 5 日指定时间生成上一个自然月；
  Scheduler 仍每分钟检查并支持当月窗口补偿，同周期 Run、代理商月结和失败重试保持幂等；
  旧配置保留 `boundary_day` 并以空 `generation_day` 继续重建历史周期。新增
  `2026_08_14_000200_add_generation_day_to_settlement_configurations` migration；
  UAT/Production 未验证。
- 当前 `feature/settlement-period-navigation` 基于 `develop` 完成最新规划 PR7：月结中心默认展示最新已生成周期，
  支持从已生成周期下拉切换并在进入详情返回时保留选择；历史月结归档改为业务日期起止和周期重叠查询；月结中心代理商行支持直接下载或按需生成
  Word/PDF 文档；补齐已结清详情继续下载审核时生成的文档回归测试。本 PR 不新增 migration，UAT/Production 未验证。
- 当前 `feature/business-groups-and-roles` 完成新规划 PR1：增加 `UserRole` 与 `users.role` 兼容回填，落地业务组、成员有效期历史和代理商业务组有效期历史，配置中心支持角色、业务组、成员及代理商归属管理，并展示未归属用户/代理商完整性检查结果。数据库使用 PostgreSQL exclusion constraint 防止同一业务组多个有效 BD、同一用户重叠成员期和同一代理商重叠归属期；本 PR 不修改订单主流程或 PR2 数据范围执行。已通过 PR1 定向测试和相关回归测试，尚未合入 `develop`，UAT/Production 未验证。
- 2026-08-24 完成该 feature 的开发环境集成修复：业务组成员配置页不再编辑重复的“成员角色”，服务端从 `users.role` 推导并写入 `business_group_memberships.member_role` 历史快照；已创建、启用但尚未接受邀请的合法业务角色用户可以提前加入业务组，但其 `AccessContext` 仍为 deny-all，客户负责人、提醒负责人和转派目标等业务操作候选人继续要求启用且已接受邀请。开发库 migration 已全部执行，`/bd-commissions` 当前可正常打开；已用 `admin`、`ttt`、`zzz` 完成成员预配置流程核验。后端完整门禁为 403 个测试通过，前端构建通过，UAT/Production 未验证。
- 2026-08-26 完成业务组/代理商归属配置收尾：历史表新增开放式归属的结束日期和原因操作，成员候选改为全部启用的 BD/客服并显示业务日期下当前业务组，允许提前配置不重叠的未来转组；配置默认日期、当前归属和未归属检查统一使用 `BusinessClock`，并将 PostgreSQL 排他约束并发冲突转换为本地化业务错误。当前角色控件按用户要求保持移除。相关 Feature 测试和完整本地门禁已验证；UAT/Production 尚未进行人工页面验收。
- 历史 `feature/customer-status-tree` 分支曾完成 PR2：Customer 详情增加只读客户状态流转可视化，
  直接读取现有阶段、状态、流转和该客户的状态历史，区分已经过、当前、可继续、暂不可达及停用节点，
  并用箭头展示允许的流转关系；
  Agent 详情的中韩文案已将“来源客户”统一为“关联客户”。本 PR 不新增 migration，内容已合入 `develop`，
  UAT/Production 未验证。
- 历史 `feature/reminder-compact-ui` 分支曾完成最新规划 PR3：主动提醒中心默认只展示提醒摘要和操作，
  完成、延期、转交、关闭的输入区按动作展开，并通过 `activeReminderId` 与 `actionMode` 保证同一时间只有一张卡片进入操作状态；
  Reminder 的业务动作、权限、校验和审计保持不变。本 PR 不新增 migration，内容已合入 `develop`，UAT/Production 未验证。
- Phase 5/6 与订单中心已通过 PHP 测试、Pint、PHPStan、容器前端构建、生产镜像和
  UAT/Production Compose 门禁；真实规模性能和人工业务流程仍须在 UAT 验收。
- `v0.5.0-rc.8` 已在绿色 CI 后合入 `main`，包含最近一个 RC 发布与运维文档基线；当前 `main` 已
  提交结算工作流和前端易用性优化，覆盖历史参与范围、周期边界重建、月结生成状态持久化、
  零订单审核、批次启动结果和汇率失败反馈；新增迁移会回填既有月结并将无法确认的记录标记为
  `unverified`；超级管理员可通过受审计的历史核验或恢复批次处理无旧批次记录，`not_applicable`
  明确保持只读。相关 Feature 断言已同步，但既有数据升级后的审计和 UAT 仍是上线前置条件，
  不得据此宣称 UAT 或生产已验证。
- 同机 UAT 已在 `/srv/gn-system` 正常运行；Production 已在
  `/srv/gn-system/production` 初始化目录，但尚未首次部署。两者不共享数据。
- 真实历史文件全量迁移、错误处理和抽样核对是独立的上线验收工作；完成前不得宣称
  “生产历史数据迁移完成”，但不再阻塞 Phase 2 开发收尾。

## 已实现

| 能力 | 当前状态 | 最后核验 |
|---|---|---|
| 国际化 Locale、PR-B 日常界面、PR-C 页面与 PR-D 深层输出 | 已实现 Locale 基础设施、全局壳层/认证/设置、Dashboard、客户/订单/代理商日常页面、配置中心/内部用户、结算、提醒、多维查询和导入页面的 `zh_CN`/`ko_KR` 文案、状态映射与定向 Feature 覆盖；查询/看板/结算 Word/PDF/Excel/HTML/ZIP 固定文案、导出文件名、导入问题报告标签、解析任务和通知任务已按 Locale 处理；主要业务异常与已知审计消息按当前 Locale 渲染；导入、月结、汇率报价和报表导出失败保存结构化消息并兼容已知历史原文；默认客户状态、系统提醒模板/实例和语言无关看板缓存支持请求级 Locale 投影，管理员自定义内容保持原文；语言目录键对称与固定中文扫描已进入自动化测试，语言设置页已开放韩文入口 | 2026-08-07 |
| Laravel 13 / PHP 8.3 应用基础 | 已配置并锁定依赖 | 2026-07-27 |
| Livewire 4、Flux UI 2、Tailwind CSS 4 前端基础 | 已配置并可构建 | 2026-07-27 |
| 内部用户认证、关闭公开注册 | 已实现并有 Feature 测试 | 2026-07-27 |
| 超级管理员授权与强制 TOTP 2FA | 已实现并有 Feature 测试 | 2026-07-27 |
| Docker-first 本地运行环境 | 已提供应用、Nginx、PostgreSQL、Redis、Queue、Scheduler 和 Vite 服务 | 2026-07-27 |
| PostgreSQL 16 与 Redis 7 | 已作为当前数据库、缓存和队列基础设施 | 2026-07-27 |
| 存活、就绪及 Queue/Scheduler 心跳 | 已实现 | 2026-07-27 |
| 本地备份与清理调度 | 已实现；不等同于异地灾备 | 2026-07-27 |
| CI 质量门禁 | 已包含依赖校验、安全审计、格式、静态分析、测试和前端构建 | 2026-07-27 |
| 测试数据库隔离与破坏性命令保护 | 测试入口强制加载 `.env.testing` 并校验测试库名称；`migrate:fresh`、`migrate:reset`、`db:wipe` 执行前再次核对实际数据库 | 2026-07-27 |
| 单机局域网部署基线 | 已提供独立 Compose、TLS Web/App 镜像、版本发布、运维健康检查及恢复脚本；UAT 已部署在 `/srv/gn-system`，Production 目录已初始化在 `/srv/gn-system/production`，正式标签晋级已验收 RC 镜像摘要 | 2026-08-04 |
| 加密备份与异机同步基线 | 已提供小时数据库备份、每日全量备份、挂载校验同步和过期监控；仍需目标服务器与 NAS 验收 | 2026-07-27 |
| 模块命名空间隔离检查 | 已有自动化测试，仅允许 Application Contract/Data 的定向引用 | 2026-07-27 |
| Phase 2 核心关系数据模型 | 机构、代理商、客户、预约、订单、跟进、推广费及月结表已由 migration 落地 | 2026-07-27 |
| 跨模块导入契约 | Application 层可定向引用数据所有者的 Contract/Data，具体实现仍隔离 | 2026-07-27 |
| Excel/CSV 历史导入 | 已有加密上传、UTF-8/GB18030 与固定英文逗号 CSV 解析、基础数据就绪检查、文件预检元数据、明确的表头识别错误、结构/模拟双模板、staging、前 50 行预览、校验、原子提交和错误报告 | 2026-07-30 |
| XLSX 基础配置导入 | 已提供七工作表填写示例、加密上传、前 100 行预览、带工作表/源行号/字段值的明确错误提示及 XLSX 错误报告、格式及跨表引用校验、事务预演、管理员二次确认、依赖顺序原子写入和批次审计 | 2026-08-14 |
| 历史导入回滚与清理 | 已有 24 小时逆序回滚、后续修改阻断和源文件/staging 定期清理 | 2026-07-27 |
| 客户敏感数据保护 | 联系方式及证件加密保存，并以 HMAC 盲索引支持精确重复候选匹配 | 2026-07-27 |
| 本地开发场景模拟数据 | `DevelopmentScenarioSeeder` 可重复生成固定测试用户/业务组、15 个代理商、200 个客户、250 笔订单、推广费、5 个月月结、提醒、导入批次、季度 BD 提成和审计记录；覆盖权限、生命周期、日期/金额边界；生产环境禁止执行 | 2026-08-27 |
| Phase 3 客户全生命周期 | 已实现客户列表、建档、编辑、详情、跟进、状态流转、时间轴及超级管理员状态配置；基线状态由迁移幂等初始化 | 2026-07-30 |
| 客户与提醒负责人归属 | 新建客户可从有效内部用户中指定负责人，客户与首次预约共享该归属，操作人独立用于审计；新建提醒仅允许启用且已接受邀请的内部用户 | 2026-08-20 |
| 客户详情状态流转可视化及关联客户命名 | Customer 详情提供只读状态流转可视化，按该客户实际状态历史标记已经过、当前和可继续节点，并展示允许的流转关系；Agent 详情中韩文案统一使用“关联客户”；无新增 migration | 2026-08-14 |
| 主动提醒 UI 紧凑化 | 提醒卡片默认收起完成、延期、转交和关闭输入区；点击动作后只展开对应表单，且同一时间只保留一个活动提醒操作；业务动作、权限、校验和审计不变 | 2026-08-14 |
| 指定节假日客服提醒 | 保留预约前一天/当天客服联系提醒；新增 `holiday_date` 规则和 `date`/`time` 配置，支持多日多规则、现有客户范围、客户负责人分配、稳定去重、重复扫描和停用保护；不新增 migration | 2026-08-14 |
| 客户日常业务同步契约 | Agent/Config 提供引用查询，Order/Reminder/Audit 提供最小读写契约；建档与首次预约、审计原子提交 | 2026-07-27 |
| Phase 4 代理商档案与配置 | 已实现代理商列表、建档、编辑、详情，以及带字段说明和查看排序的类型、政策、等级、机构费率和代理商特批配置 | 2026-07-30 |
| 订单完成与推广费核算 | 已实现客户下最小订单登记/完成；订单必须归属有效代理商，并按有效等级和机构费率同步核算、固化推广费快照 | 2026-08-14 |
| 配置中心统一入口 | 已汇总客户生命周期状态、代理商与推广费、主动提醒规则和模板入口；开发环境和 UAT 新增共享 Redis 业务时间模拟入口、快捷调整、立即触发月结/提醒任务和顶部恢复提示，正式生产按部署环境角色永久关闭 | 2026-08-18 |
| Phase 5 月结闭环 | 已实现版本化连续月结周期、按历史合作区间选取代理商、自动/手动幂等批次、往期真实边界重建、零订单生成、按代理商队列进度、失败重试、审核、结清、受控状态更正及历史导入冲突保护；批次折叠、同批次连续审核、可降级失败详情/独立临时 XLSX 报告和统一临时通知已实现；月结源数据变化检测、待审核/已驳回人工刷新、批次汇总同步和刷新审计已实现；PR6 新配置按自然月统计并在每月 5 日指定时间生成上月，保留旧边界历史重建和 Scheduler 补偿；新增轻量失败记录器、Batch/member reconcile、队列异常状态和等待任务恢复 | 2026-08-24 |
| PR7 月结页面与查询闭环 | 月结中心默认最新已生成周期并支持周期切换；进入代理商详情返回时保留展示周期；代理商行可直接下载或按需生成 Word/PDF；历史归档使用业务日期起止和周期重叠查询；已结清及历史导入的 `paid`/`reconciled` 月结支持文档生成/下载；不新增 migration | 2026-08-17 |
| 统一财务正式单据导出 | 月结结算单提供统一模板的 Word/XLSX/PDF；BD 季度提成按选定 BD 提供 XLSX/PDF；导出沿用已保存服务结果并执行角色范围校验；不新增 migration、Composer 依赖或环境变量，Docker app 镜像包含 CJK TTF 构建包和 `poppler-utils` | 2026-08-30 |
| 结算文档与等级建议 | 已从同一内容快照生成私有 Word/PDF/ZIP；PDF 使用由 Noto Sans CJK SC/KR 构建、经字符集和 glyf 校验的 `GNSystemSans-Regular.ttf`/`GNSystemSans-Bold.ttf`，覆盖中韩文及 `₩`；等级建议仅经管理员复核后安排下月生效 | 2026-08-07 |
| 主动提醒中心 | 已实现内置术前/到院/术后提醒、白名单规则、系统/个人模板、一次性与周期任务、权限、去重和生命周期日志 | 2026-07-28 |
| 钉钉内部通知 | 已实现签名 Webhook 适配器、提醒/结算通知事务后队列发送、三次重试及失败/未启用状态；等级调整通知新增 `notification_deliveries` 投递记录、异步重试和 `sent`/`failed` 状态；真实凭据和生产实发待部署验收 | 2026-08-18 |
| 9 维多维查询 | 以已完成订单为事实，支持成交日期/时段、客户、代理商、项目、机构、翻译、金额和规范化护照精确匹配；顶部回车统一展示客户、订单项目及有权限查看的代理商结果，仍保留分类定向入口；固定白名单排序、分页、耗时及客户详情跳转 | 2026-07-30 |
| 查询与 Excel 导出 | 多维查询页面仅保留最近导出；小结果集直接下载，较大结果集进入队列，私有下载、SHA-256、失败重试及 24 小时清理已实现；历史常用查询表暂保留，待产品决定归档策略 | 2026-08-03 |
| 真实数据看板 | 已实现六项指标、八项图表、六种区间、等长环比、五分钟缓存降级、手动/自动刷新以及同一快照的 PDF/HTML 导出 | 2026-07-30 |
| 总览页面数据下钻 | Dashboard 的营收、复购率、趋势和新客户入口携带当前日期范围；代理商排行保留稳定详情路由并按超级管理员权限显示；客户列表支持建档日期起止筛选；不新增 migration | 2026-09-14 |
| 客户工作台迁移（方案 PR4） | 客户管理页顶部提供独立 CustomerOverview，展示待跟进、今日待办、生命周期和最近客户；Dashboard 删除对应客户运营面板与聚合读取；沿用客服/BD/超级管理员现有有效范围 | 2026-09-14 |
| 机构营收看板与 BD 移交通知（方案 PR5） | Dashboard 按机构月度销售正式口径展示包含零营收活动机构的横向营收对比，并固定下钻当前自然月；客户移交申请按业务归属通知 BD，审批结果通知相关客服，动态用户通知同时支持站内和钉钉；Excel 回传与手工登记统一要求两类凭证；不新增 migration | 2026-09-14 |
| 完整配置中心 | 已实现机构、项目/语种字典、白名单系统参数、内部用户邀请/角色/启停、全局审计日志入口，以及 Agent/Customer/Settlement 分类快照、差异和事务回滚 | 2026-08-14 |
| 角色、业务组与代理商历史归属底座（新规划 PR1） | 已合入本地 `develop`，实现角色兼容回填、业务组、成员有效期历史、代理商业务组有效期历史、配置管理和未归属完整性检查；UAT/Production 未验证 | 2026-08-31 |
| 订单成交时间兼容升级 | 新增 `completed_at` 与精度标识；历史日期按 Asia/Shanghai 零点回填，新写入双写保留的 `completed_on` | 2026-07-30 |
| 订单中心 | 已启用侧栏一级订单页面，支持全量列表与订单号/客户/项目、状态、机构、代理商筛选及分页；机构回传中心提供版本化固定模板、私有原始文件下载和原子入账；人工新建/人工完成入口已移除，回收站仍由独立二级页面提供超级管理员查看与恢复 | 2026-08-24 |
| Order 日常管理扩展 | 已实现待完成订单编辑、订单详情二级页和状态编辑入口；支持待完成/已完成/已取消状态流转、超级管理员填写原因后将已完成订单受控回退为待完成、已取消订单软删除与回收站恢复。回收站及已删除详情仅超级管理员可读，操作按角色限制并写入审计 | 2026-08-03 |
| 第一批前端易用性优化 | 已改善历史数据导入与基础配置导入的上传引导、中文状态、预览确认和撤销文案，并简化配置中心及月结中心的技术术语；相关 Feature 断言已同步 | 2026-08-03 |
| Phase 5 月结工作流优化 | 已实现历史合作期间选取、真实周期边界重建、零订单生成、持久化生成状态及独立回填迁移；`unverified` 支持超级管理员审计归档或恢复批次，`not_applicable` 禁止重新生成；已生成且处于待审核/已驳回的月结支持检测源数据变化后人工刷新，刷新会重建明细、同步批次金额并记录审计；未关联批次历史月结已移入独立归档查询，需在 UAT 升级前备份并完成审计 | 2026-08-10 |
| 开发/UAT 用户身份模拟 | 已实现请求级有效身份切换、真实用户会话保留、BD/客服业务范围复用、顶部告警、登出清理和开始/结束审计；本地自动化测试已通过，UAT/Production 尚未人工验收 | 2026-08-29 |
| 范围权限与业务归属 V2.0（scoped RBAC） | 已实现 190 键权限目录、多业务角色与模板、个人 grant/deny、逐权限数据范围、有限委托、业务组多岗位历史及受限系统执行；已合入 `develop` 并通过本机门禁，UAT/Production 未验收 | 2026-12-13 |
| CRM 综合优化与权限配置中心整合 | 订单/看板/导入/月报/业务组生命周期优化，权限页面与配置导航重构；已合入 `develop` 并通过本机门禁，未发布 | 2026-12-13 |

## 部分实现

以下模块仍未形成完整日常业务能力：

- Audit

Report 与 Config 的 Phase 6 范围已实现，但不等同于通用数据字典或通用报表平台。

## 尚未实现

- 真实历史文件全量导入、错误人工处理和抽样核对（上线验收项）；需在 UAT 用新增/暂停/终止代理商、零订单、边界切换和汇率失败数据完成验收
- Order 退款、已结算订单反结算；Settlement 的完整 CRUD 和日常业务流程
- UAT 真实规模 `EXPLAIN ANALYZE`、图表/响应式/导出、SMTP 邀请、队列和私有
  下载权限手工验收
- 领域事件或现有同步 Application 契约之外的跨模块协作机制
- CQRS 和看板预聚合表
- 钉钉真实机器人凭据配置和生产实发验收
- Production 首次部署、生产内网 DNS/客户端证书信任、主机防火墙、UPS、NAS
  挂载及首次恢复演练
- 双机高可用、对象存储、PostgreSQL 主从和 WAL/PITR

## 更新规则

### 2026-08-18 本轮业务规则收敛

本轮已在 `develop` 落地客户三状态与旧生命周期一次性清理迁移、锁定生命周期结构并保留显示名编辑、紧凑三步 Stepper、施术结束 7/30 天幂等提醒、邀请成功页 POST-Redirect-GET、Settlement 级 KRW/CNY 与汇率快照、通知负责人配置/钉钉 @、以及客户列表统一日期范围边界。相关本地 Feature/Unit 测试已验证；UAT/Production 迁移、真实钉钉凭据和人工业务验收仍未完成。

本轮新增开发环境/UAT 专用 Test Clock：模拟时间保存在 PostgreSQL 的 `business_clock_states` 单行状态表，由 Web、Queue 和 Scheduler 共享，并接入月结、提醒、客户生命周期和日期型业务；生产部署角色不会注册入口或读取模拟时间。配置中心提供快捷调整、立即触发和恢复真实时间，顶部提示用于避免遗留模拟状态。相关本地 Feature/Unit 测试已验证；UAT/Production 尚未进行人工页面验收。

本轮补齐发布后的数据库同步和 Worker 热更新流程：`deploy/deploy.sh` 在镜像更新后依次执行 migration、
`optimize:clear`、应用启动、`queue:restart` 和健康检查；开发 Compose 使用 `queue:listen`，
UAT/Production 使用 `queue:work`。本地开发与 UAT/Production 操作手册同步要求先完成
数据库结构升级再打开页面。通知负责人只允许选择已绑定 DingTalk `user_id` 或 `mobile` 的用户，等级调整钉钉通知
改为可重试投递并记录发送状态；降级连续失败只跨相邻结算周期累计。相关本地 Feature/Unit 测试已验证；
普通群手机号 @ 已完成人工验证；UAT/Production migration、生产钉钉凭据和正式环境人工验收仍未完成。

功能首次落地、能力移除或阶段变化时，必须在同一变更中更新本页。描述必须能由
代码、配置、迁移或测试验证；纯计划不得进入“已实现”。
2026-08-06: PR-B added the unified import issue table, persisted stage statuses, unified issue reports, and non-ignorable issue guards. Real historical-file migration and sampling remain pre-release acceptance work.

## 2026-08-24 PR4 institution return and order facts implementation

- `feature/business-groups-and-roles` now contains the PR4 institution return workflow: versioned
  fixed XLSX templates, very-hidden form metadata with HMAC integrity signing, private encrypted
  original-file storage, customer-scope downloads, and SHA-256/form-UUID duplicate protection.
- The new order facts migration adds `occurred_on`, `record_status`, attribution snapshots,
  order item snapshots, template records, and return-file records. It refuses to run when pending
  or otherwise unmappable legacy order facts remain, backfills `occurred_on` from `completed_on`,
  and refuses rollback after business facts or original files exist.
- A successful institution return atomically creates the order, items, commission snapshot,
  customer completion, exactly two postoperative reminders, and audit record. Manual order
  creation and manual completion are removed from the order pages. Excel serial dates, date
  objects, supported string dates, customer/amount validation, tamper rejection, duplicate
  upload, commission rollback, and scoped original-file download are covered by local tests.
- This is local feature-branch work only. It is not merged into `develop`, has not been deployed
  or migrated in UAT/Production, and still requires historical-data preflight, backup, RC release,
  and manual business acceptance in target environments.

## 2026-08-24 PR2 access scope implementation

- `feature/business-groups-and-roles` now includes the PR2 access context: authenticated role, effective business-group membership, agent assignment scope, group-user scope, and a permission fingerprint carried by dashboard caches and queued exports.
- Customer, Agent, Order, Reminder, Settlement, Report, global search, saved queries, dashboard drill-down, export, and settlement-document download paths now apply role and ownership/group scope. BD settlement pages are read-only; mapped non-owner Customer Service users cannot export or download sensitive returned data, and Customer Service responses omit agent contact, grade, contract, and financial fields.
- Direct Livewire write methods retain server-side authorization checks. The PR2 matrix test covers super administrator, BD, owner Customer Service, and non-owner Customer Service identities, cross-group URL access, sensitive fields, export denial, and cache/fingerprint separation.
- PR2 adds no migration. The implementation is locally tested on the feature branch only; it has not been merged into `develop` and has not been validated or deployed in UAT/Production.

## 2026-08-24 PR3 customer transfer and rollback implementation

- `feature/business-groups-and-roles` now contains the PR3 Customer application flow: same-group active Customer Service owner candidates, Customer Service transfer request/withdrawal, BD approval/rejection/direct/batch transfer, and super-admin cross-group transfer.
- Customer transfer is transactional across the customer owner, future scheduled appointments, unfinished reminders, owner history, audit, and internal notification records. Historical follow-up creators remain unchanged. Duplicate pending requests, stale owners, inactive targets, and batch failures are rejected atomically.
- Customer lifecycle now stores the latest `arrived_at`; repeated arrival creates another status history while updating the latest timestamp. The detail flow derives current/completed/available nodes from the current status, while status history and owner history remain on the timeline. Non-super rollback requires a status approval request, and any existing order blocks ordinary rollback.
- PR3 adds `2026_08_24_000100_add_customer_transfer_and_status_approval.php` for arrival time, transfer requests, owner history, and status rollback requests. Local tests cover the PR3 matrix and existing customer lifecycle/business-group regressions. The migration and feature branch have not been validated or deployed in UAT/Production; release must use the normal immutable RC process with a pre-migration backup and target-environment acceptance.

## 2026-08-24 PR5 order editing and settlement calculation implementation

- Order editing is available to super administrators and BD managers within their assigned-agent scope. Customer, source agent, institution, and original return-file references remain immutable. The editable business date, item snapshot, amount, translator fields, and notes require a reason, optimistic-lock token, validation, and an audit diff.
- Completed orders can be edited only before settlement references exist. The update transaction rolls back and rebuilds the unsettled commission snapshot and refreshes the historical business-group attribution using `occurred_on`; settled orders remain locked.
- Settlement preview and formal generation use `SettlementCalculationService`. Preview reads only and writes no run, settlement, item, grade, suggestion, or notification rows. The default generation day is now 5, while historical configuration boundaries remain effective by date.
- Agent grades are now manual business attributes: settlement generation no longer evaluates monthly thresholds, creates upgrade/downgrade suggestions, or sends grade notifications. The new `2026_08_27_000300_remove_agent_grade_thresholds.php` migration removes the obsolete threshold column while retaining historical grade-related tables for audit/migration compatibility. This is local feature-branch work only and has not been migrated, deployed, or accepted in UAT/Production.

## 2026-08-27 业务组管理与季度提成体验修正

- 配置中心支持业务组名称编辑、业务组详情查看、BD 原子更换和停用/解散。更换 BD 只结束旧 BD 的有效期并创建新 BD 记录，不移动客服；停用会保留历史并封存当日仍有效的业务组成员关系。
- 有当前代理商归属的业务组不能停用，必须先结束或转移代理商归属；更换 BD 使用含首尾日期的有效期边界并记录原因和审计事件。
- BD 季度提成明细支持展开/收起，操作按钮和确认操作保持对齐。相关变更仍仅在本地 feature 分支完成，未在 UAT/Production 部署或验收。

## 2026-08-29 客户视角 PR1 落地

- `feature/business-groups-and-roles` 完成客户管理列表的第一层视角优化：新增按当前 `AccessContext` 可见客服负责人筛选，筛选值通过 `ownerId` 保留在 URL；服务端查询继续先执行客户访问范围，再应用负责人条件，跨业务组负责人 ID 不会扩大结果集。
- 客服列表使用 SQL 本人优先排序，其次按建档时间倒序；BD 和超级管理员保留原有顺序。负责人筛选项复用有效且已接受邀请的当前业务范围客服候选人。
- 本轮不新增 migration、依赖或服务器配置。已完成 CustomerLifecycle 和 AccessScope 直接相关测试；仍未合入 `develop`，未部署或在 UAT/Production 做人工验收。

## 2026-08-29 团队管理 PR2 落地

- `feature/business-groups-and-roles` 增加 Report 一级“团队管理”页面：BD 只能查看当前有效业务组，超级管理员可查看全局业务组并下钻到组详情；客服不显示入口且直接访问返回 403。
- 页面通过 Customer、Reminder、Order 的只读 Application Contract 组合客服人数、客户/新增客户、代理商、待跟进/逾期提醒、月度成交及负责人工作量，并复用客户列表、提醒中心和业务组详情入口；未新增数据库表、migration、依赖或环境配置。
- 已完成 AccessScope、ConfigurationNavigation 直接测试；当前仅在本地 feature 分支验证，未合入 `develop`，未部署或在 UAT/Production 做人工验收。

## 2026-08-30 团队管理 PR2 审查修复

- 团队成交总额现在按 `occurred_on`、`record_status=active` 和订单保存时的业务组归属快照统计；当前客服/代理商后续转组或离组不会改写历史团队口径，负责人拆分仍按 `owner_id` 展示。
- 超级管理员选择业务组后顶部 KPI 与组详情一致；无有效 BD、无有效客服、逾期提醒、无负责人客户或待处理移交任一存在时标记“需关注”，三个卡片分别带逾期/未分配/待移交筛选下钻。
- 团队生命周期将空状态显示为“未设置”，客户列表分页增加 `created_at` 后的 `id` 倒序稳定键；测试身份模拟启动路由要求超级管理员已完成 2FA。上述修改已补充本地回归测试，仍未合入或在 UAT/Production 验收。

## 2026-08-30 团队管理第二轮审查修复

- 团队范围统计保留当前有效期内的全部代理商，包括暂停/终止代理商；有效代理商数仍单独按 `cooperation_status=active` 展示。停用、离组或邀请失效的客服负责人会计入“负责人异常客户”，可按业务组筛选并批量移交。
- 客户与提醒下钻携带 `businessGroupId`，服务端重新校验业务组访问权限；Order 团队读取器也在自身边界校验 BD/超级管理员授权，同时继续只按历史订单归属快照统计。
- 新增 `app:backfill-order-attribution-snapshots` 历史订单快照回填命令：默认只预览，必须显式 `--apply --actor --reason` 才写入，并逐单留下审计记录；无法唯一匹配的订单会阻止写入并输出异常清单。本轮仍未合入或在 UAT/Production 验收。

## 2026-09-01 机构月度销售额总览审查修复

- `feature/institution-monthly-sales` 新增 `/reports/institution-sales` 一级页面，支持月份选择、
  机构名称筛选、客户数、有效订单数、KRW 销售额和合计；仅超级管理员与 BD 可查看，客服直接访问
  返回 403，BD 复用 Auth 当前有效业务范围。机构销售额现支持 Excel/PDF 两种格式，二者复用同一份
  权限过滤后的销售额快照，PDF 使用统一正式财务单据模板。
- Order 报表读取器在数据库内按 `institution_id` 聚合，固定使用 `occurred_on` 自然月、
  `status=completed`、`record_status=active`、非软删除订单和 `amount_krw`；空业务日期不统计。
  页面与 XLSX/PDF 导出复用同一份汇总结果，Excel 金额保持数值单元格。
- 本 PR 不新增 migration、汇总表、预聚合或索引；新增 Regular/Bold PDF 字体构建产物及其镜像/CI
  配置，不新增 PHP/Composer 依赖；真实量级 UAT 仍需执行查询计划和 PDF 字形检查。当前仅完成本地
  feature 分支验证，未合入 `develop`、部署或在 UAT/Production 人工验收。

## 2026-09-03 报表与订单页面体验优化

- Dashboard 顶部移除 BD 季度提成快捷按钮，侧栏入口、路由、权限和 Settlement 业务逻辑保持不变。
- 订单中心保留现有筛选、查询和分页，仅将列表改为窄屏单列/宽屏两列响应式卡片，保留订单、客户、机构、代理商、金额、状态、业务日期和详情入口。
- 机构月度销售额改为按权限范围内的机构 ID 快速筛选；筛选条件下沉到 Order 报表读取器的数据库聚合查询，并由页面 KPI、明细表、Excel 和 PDF 共用同一份汇总结果。BD 的机构选项按当前可见有效订单范围限制，超级管理员可选择启用机构。
- 本轮不新增 migration、依赖或环境配置。修改仅在本地 feature 分支验证，未合入 `develop`，未部署或在 UAT/Production 做人工验收；两份运维手册已核对，未发现需要同步的环境或发布语义变化。

## 2026-09-07 机构月度销售额总表与详情下钻

- `feature/institution-sales-drilldown` 将机构月度销售额改为机构经营总表：当前启用机构在目标月份无订单时仍显示客户数、订单数和销售额 0；已停用机构仅在目标月份有有效销售时显示。页面、Excel 和 PDF 继续共用同一份汇总快照，合计不因补零机构改变。
- 新增 `/reports/institution-sales/{institution}` 详情页，展示机构 KPI、代理商贡献和可筛选分页的订单明细，并链接已有代理商/订单详情页；零订单机构可打开并显示空态。新增读取方法统一复用 `occurred_on`、完成状态、有效记录和权限范围口径。
- 本轮不新增 migration、依赖或环境配置；已通过 `InstitutionMonthlySalesTest` 定向测试（6 个测试、72 个断言）。仅完成本地 feature 分支验证，未合入 `develop`，未部署或在 UAT/Production 做人工验收。

## 2026-09-24 PR #41 审查修复（本机分支）

- 直客经理的客户、订单、报表范围跟随客户当前负责人；历史订单和提成负责人快照保持不变。代理商自动生成的通用提醒规则被停用，直客规则继续生效；登记完成订单时写入 `BusinessClock` 的实际 `completed_at`，提成按该完成时间确定费率。
- 直客导航与旧代理商客户入口隔离，直客经理看不到代理商筛选候选项；客服候选项仅来自其访问范围内的代理商客户。存在当前直客归属时，阻止将负责人角色改为其他角色。
- 新增 migration `2026_09_24_000100_constrain_direct_commission_rate_periods`，禁止直客提成费率有效期重叠并处理回填新规则时的相邻区间边界。本机完整门禁通过：485 项测试/3007 断言、PHPStan 527 文件、Pint 627 文件；`docker compose exec vite npm run build` 成功（597 个模块）。构建输出提示 JS chunk 超过 500 kB。
- 当前仅在 `codex/direct-customer-follow-up` 本地验证，未合入 `develop`、未创建 RC、未部署，也未在 UAT/Production 运行 migration 或人工验收。发布前必须依 PR7 手册检查迁移前置条件、备份，并按 A→B 客户转移、历史订单/提成、完成时间与费率、提醒、角色变更及各环境配置步骤执行验收。
