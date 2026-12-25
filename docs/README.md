# GN-System 文档导航

这里是仓库知识入口。项目当前事实以代码和测试为最高依据；阅读任何规划资料前，
请先查看[项目状态](project-status.md)。

## 当前事实

> 当前阶段（2026-12-24）：第五轮“订单详情弹窗化、原因策略与无到院历史单撤销”在本机 `feature/order-lifecycle-date-consistency`
> 分支工作区完成实现；本机完整门禁（`ci:check`：docs 61/16、Pint 751 files、PHPStan 606/606、PHPUnit 960 passed/17,877 assertions、ModuleBoundary 1）、
> 前端构建（597 modules）与浏览器验收（12 张截图；只读 45/45、写流程 37/38、服务层 16/16、探针 5/5）已完成；本机开发库 `gn_system` 已执行新 migration 并显示 `Ran`；
> 本轮已推送并更新既有 PR #88（不新建 PR）：PR #88 open、未合并、mergeable=true（base `develop`；首次推送时 updated 2026-12-25T02:22:31Z，此后 head 随修复提交前移）；首次推送 head 为 `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`（`d27ef02` + `8e18b38` + `f6ab0cf`），push 时 pre-push hook 已运行并通过（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions 562.08s；npm build 597 modules 55.60s）。
> **CI 两轮失败均已定位并修复**：**run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）failure**——`ci` step 13 `Audit PHP dependencies` 因新披露安全公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，affected `>=1.6.2,<1.6.5`；经 `laravel/passkeys`→`web-auth/webauthn-lib`→`web-auth/cose-lib` 传递）失败，step 15 skipped；**修复 1**：锁文件定向升 `spomky-labs/pki-framework` 1.6.4→1.7.0（仅 `composer.lock` 1 个包，无 `composer.json` 变更；`composer audit` 通过；`SecurityTest`/`AuthenticationTest`/`TwoFactorChallengeTest` 13 passed/40 assertions），随 `b8d5020` 推送并在 run 2 的 `Audit PHP dependencies` 验证通过。**run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）failure**——`production-images` success、audit step success，但 step 15 `Run CI Checks`：958 passed/17,860 assertions、2 failed 均在 `OrderManagementTest`（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）；根因为测试环境假设：这两个旧 UI 用例依赖 `deleteOrder` 新入口但未显式置生命周期开关，本机 `.env` 为 true 而 CI `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除，**非产品回归**；**修复 2**：两方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`，已用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 定向复跑 → 2 passed/27 assertions；测试修复（`tests/Feature/OrderManagementTest.php` + 本轮文档）已随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；**最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准，不预写新 run 已通过**。
> 尚未合入 `develop`/`main`、未创建 RC、未部署或验收 UAT/Production（UAT/Production 均未操作）。
> 决策见 [ADR-0016（Accepted）](adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)；完整验证记录见[项目状态](project-status.md)顶部。

| 文档 | 用途 | 权威程度与维护责任 |
|---|---|---|
| [根目录 README](../README.md) | 启动、运维、质量门禁和项目概览 | 必须与可运行仓库保持一致；相关实现变更时更新 |
| [项目状态](project-status.md) | 区分已实现、仅有骨架和未实现能力 | 当前状态摘要；功能落地或阶段变化时更新 |
| [当前架构概览](architecture/overview.md) | 已经采用的技术和部署结构 | 只描述当前实现；架构变化时更新 |
| [模块边界](architecture/module-boundaries.md) | 当前模块隔离规则及自动化保障 | 必须与边界测试一致 |

## 架构决策

当前共 16 份 Accepted ADR（`0001`–`0016`），索引与阅读顺序见 [ADR 目录与模板](adr/README.md)：

- [ADR 目录与模板](adr/README.md)
- [ADR-0001：Laravel 13 基础](adr/0001-laravel-13-foundation.md)
- [ADR-0002：模块边界与数据所有权](adr/0002-module-boundaries-and-data-ownership.md)
- [ADR-0003：单机局域网生产部署基线](adr/0003-single-host-production-baseline.md)
- [ADR-0004：导入场景的跨模块 Application 契约](adr/0004-application-import-contracts.md)
- [ADR-0005：日常业务的同步 Application 契约](adr/0005-daily-application-contracts.md)
- [ADR-0006：订单完成与推广费核算的同步 Application 契约](adr/0006-synchronous-order-commission-contract.md)
- [ADR-0007：月结批处理与员工提醒一致性](adr/0007-phase-five-settlement-reminder-processing.md)
- [ADR-0008：用户 Locale 偏好](adr/0008-localization-locale-preference.md)
- [ADR-0009：月结批次成员关系与历史月结来源](adr/0009-settlement-run-members-and-historical-sources.md)
- [ADR-0010：正式订单事实、业务日期与 BD 季度提成历史快照](adr/0010-formal-order-facts-and-bd-commission-history.md)
- [ADR-0011：订单登记与月结差额闭环](adr/0011-order-registration-and-monthly-settlement-closure.md)
- [ADR-0012：范围权限与系统执行（Accepted）](adr/0012-scoped-rbac-and-system-execution.md)
- [ADR-0013：经营日期合同、订单生命周期快照与原单恢复（Accepted）](adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)
- [ADR-0014：月结与订单并发互斥、更正/回滚失败关闭与报表缓存一致性（Accepted）](adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)
- [ADR-0015：未结算订单状态自由更正、回退前可恢复性与历史完成事实边界（Accepted）](adr/0015-unsettled-order-status-transition.md)
- [ADR-0016：订单详情弹窗化交互、原因类型策略与无到院历史订单撤销边界（Accepted）](adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)
- [ADR-0016：订单详情弹窗化交互、原因类型策略与无到院历史订单撤销边界（Accepted）](adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)

## 模块实现

- [Phase 2 核心数据与导入模块](modules/phase-two-core-data.md)
- [Phase 3 客户全生命周期](modules/phase-three-customer-lifecycle.md)
- [Phase 4 代理商与推广费核算](modules/phase-four-agent-commission.md)
- [Phase 5 月结、结算单与主动提醒](modules/phase-five-settlement-reminder.md)
- [Phase 6 多维查询、数据看板与配置中心](modules/phase-six-reporting-configuration.md)
- [Phase 6 BD 季度提成](modules/phase-six-bd-quarterly-commission.md)
- [订单中心](modules/order-management.md)
- [订单经营日期字段字典与查询口径](modules/order-date-field-dictionary.md)
- [订单生命周期动作、快照与原单恢复](modules/order-lifecycle-recovery.md)
- [Auth 与权限](modules/auth-permissions.md)
- [权限与业务归属 V2.0 · S0 核验基线](modules/auth-assignment-baseline.md)

Accepted ADR 记录已经生效的长期决策。若 ADR 与代码不一致，应把它作为需要处理的
偏差，而不是假装代码已经符合 ADR。

## 业务需求与设计来源

- [来源文档说明](source/README.md)
- [CRM 需求文档 v1.9](source/CRM-需求文档-v1.9.md)：业务需求上游
- [CRM 系统架构设计](source/CRM-系统架构设计.md)：历史设计与未来方案输入
- [CRM 开发技术路线](source/CRM-开发技术路线文档.md)：阶段规划
- [CRM 系统架构图](source/CRM-系统架构图.html)：规划视图

`docs/source/` 中的“已确认”表示需求或方案已经确认，不表示代码已经实现。
其中可能保留历史版本、备选技术和未来数据流；判断当前能力必须回到项目状态、
代码和测试。

## 开发规范

- [文档维护规则](development/documentation.md)
- [测试与数据库隔离](development/testing.md)
- [前端页面风格与格式](development/frontend-style-guide.md)
- [页面层级与返回导航](development/ui-navigation.md)
- [GN-System 小白运维指南](operations/beginner-operations-guide.md)
- [GN-System 完整运维手册](operations/operations-manual.md)
- [UAT 测试版本与正式发布流程](operations/release-management.md)
- [订单日期口径与生命周期恢复上线手册（UAT/Production）](operations/order-lifecycle-date-rollout.md)
- [PR7 UAT 迁移与发布收尾手册](operations/pr7-uat-migration-runbook.md)
- [局域网离线镜像部署](operations/offline-deployment.md)
- [Phase 5 UAT 验收手册](operations/phase-five-uat-acceptance.md)
- [局域网生产部署与恢复](operations/production-deployment.md)
- Agent 工作规则见根目录 [AGENTS.md](../AGENTS.md)

模块文档在模块进入实际业务开发时按需创建，不为空模块骨架预建占位文档。
普通变更历史由 Git 和 Pull Request 保存；数据库变化由 migration 保存。只有
真实生产事故才在未来按需建立 `docs/incidents/`。
