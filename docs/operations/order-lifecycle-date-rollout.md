# 订单日期口径与生命周期恢复上线手册（UAT/Production）

本文给出 2026-12-22/23/24/25/26 变更在目标环境的上线、分阶段启用、只读核查与回退步骤。
**第七轮更新（2026-12-26）**：第七轮“订单操作异常重试与财务预览一致性修复”在本机 `feature/order-lifecycle-date-consistency` 分支完成：本轮为缺陷修复，**无新增 ADR、migration、环境变量、权限键或依赖**；默认开关值不变；UAT/Production 未操作、未部署、未验收。变更、验收项与发布/回退说明见第 15 节；完整门禁与本机浏览器/视觉验收记录见[项目状态](../project-status.md)顶部。

**第六轮更新（2026-12-25）**：第六轮“订单生命周期兼容性与一致性修复”在本机 `feature/order-lifecycle-date-consistency` 分支完成：无新增 migration、环境变量、权限键或依赖；默认开关值不变；UAT/Production 未操作、未部署、未验收。变更、验收项与发布/回退说明见[第 14 节](#14-第六轮发布验收与回退2026-12-25)。完整门禁与本机浏览器记录见[项目状态](../project-status.md)顶部。

**第五轮历史状态（2026-12-25 更新，保留）：第五轮在本机 `feature/order-lifecycle-date-consistency` 分支完成实现；本机完整门禁与浏览器验收已完成并通过（`ci:check`：docs 61/16、Pint 751 files、PHPStan 606/606 0 errors、ModuleBoundary 1 passed、PHPUnit 960 passed/17,877 assertions 565.53s；`npm run build`：597 modules，`BUILD_EXIT=0`；完整记录见[项目状态](../project-status.md)顶部）；本机开发库 `gn_system` 已执行新 migration `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes` 且状态为 `Ran`（batch 38）；本轮已推送并更新既有 PR #88（不新建 PR）：PR #88 open、未合并、mergeable=true（base `develop`；首次推送时 updated 2026-12-25T02:22:31Z，此后 head 随修复提交前移）；首次推送 head 为 `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`（`d27ef02` + `8e18b38` + `f6ab0cf`），依赖修复提交 `b8d5020` 已推送，测试修复提交（`tests/Feature/OrderManagementTest.php` + 文档）本次推送后 head 继续前移（最新 head/PR 状态以 PR #88 为准）；push 时 pre-push hook 已运行并通过（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions 562.08s；npm build 597 modules 55.60s）。**CI 两轮失败均已定位并修复**：**run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）结论 failure**：`production-images` success；`ci` job 在 step 13 `Audit PHP dependencies` 失败、step 15 `Run CI Checks` skipped；原因非代码/测试失败，而是新披露安全公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，affected `>=1.6.2,<1.6.5`；经 laravel/passkeys→web-auth/webauthn-lib→web-auth/cose-lib 传递，为上次成功 run 51331755489 后新发）；**修复 1（依赖，已生效）**：定向更新锁文件 `spomky-labs/pki-framework` 1.6.4 → 1.7.0（仅 `composer.lock` 1 个包；无 `composer.json` 变更；0 installs/1 update，无新增包；`composer audit` → `No security vulnerability advisories found.`；`SecurityTest`/`AuthenticationTest`/`TwoFactorChallengeTest` 13 passed/40 assertions），随提交 `b8d5020` 推送，并在 run 2 的 `Audit PHP dependencies` step 验证通过。**run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）结论 failure**：`production-images` success；`ci` step 13 `Audit PHP dependencies` success；但 step 15 `Run CI Checks` failure：**958 passed / 17,860 assertions，2 failed 均在 `OrderManagementTest`**（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）；根因：这两个重写的旧 UI 用例依赖 `deleteOrder` 新入口但未显式设置生命周期开关，本机 `.env` 为 true 而 CI `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除；**属测试环境假设问题，不是产品回归**；**修复 2（测试）**：在 `tests/Feature/OrderManagementTest.php` 这两个方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`，已用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 定向复跑 → **2 passed / 27 assertions**；测试修复已随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；**最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准，不预写新 run 已通过**。分支未合入 `develop`/`main`、未创建 RC；UAT 与 Production 均未操作、未部署、未迁移、未验收。**
第四轮历史状态（2026-12-23 本机完整门禁已通过：`ci:check` exit 0、916 passed/10,702 assertions、`npm run build` exit 0、597 modules）保留在下文对应小节与[项目状态](../project-status.md)；
本机结果始终不代表目标环境已验证。目标环境操作必须由管理员按标准发布流程执行。

## 1. 变更范围

- 新增 migration：
  - `2026_12_22_000100_add_order_lifecycle_snapshots.php`
  - `2026_12_22_000200_add_direct_order_commission_active_unique_index.php`
- 新环境变量（默认 `false`）：
  - `ORDER_LIFECYCLE_RECOVERY_ENABLED`
  - `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`
- 业务行为：经营报表/看板默认按 `occurred_on`；看板缓存键 `v14` + 数据版本 + 权限指纹；旧保存查询/旧 URL/旧排队导出按登记口径兼容；订单生命周期动作/快照/恢复、财务锁定、提醒状态修正；详情页动作化；`config/cache.php` 的 Redis 可反序列化类白名单（修复看板快照在 Redis 上无法命中的既有问题）。
- 依赖/镜像：无新增 Composer 或 npm 依赖；app 镜像仍包含既有 CJK 字体；本次无需重建前端特殊资源，但仍按标准流程构建/晋级同一提交的 app/web 镜像。
- 第三轮专项修复（同分支 `d9024b0` 之后，2026-12-22）：**无新增 migration、无新增环境变量、无新增依赖**；新增代理商+消费月事务互斥（PostgreSQL advisory lock，需要同一 PostgreSQL 实例）、已审核/已确认 BD 与已有调整的更正阻断、历史导入回滚预检与删除双保护、到院记录并发锁、登记时间会话时区无关查询、报表缓存 `bumpAfterCommit` 与历史导入失效。决策见 [ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)。应用层锁不替代备份和只读盘点；回滚代码前仍必须先停止写入并核对在途事务。
- 第四轮（2026-12-23，基于第三轮之后）：**无新增 migration、无新增环境变量、无新增依赖、无新增权限键**；新增六方向“更改订单状态”统一面板与 `OrderStatusTransitionService`/`OrderStatusGuard` 编排、严格未结算守卫覆盖全部方向（含草稿月结明细/结算差额/BD 锁定）、回退/作废前可恢复性校验、历史完成事实三类分类与旧回退人工核查、无预约历史订单到院候选/显式选择/无候选时补录既有缺时间预约或新建 `arrived` 预约（`appointment_backfilled` 审计）、直客付款缺口最小保护与统一面板顶部 `status-direct-warning` 提示、角色权限页“未结算订单状态管理”下“线下订单（offline）/直客订单（direct）”快捷组合、订单详情统一面板与中韩文案。决策见 [ADR-0015](../adr/0015-unsettled-order-status-transition.md)；沿用第 5 节两个开关，权限组合不替代开关，直客完整付款/对账模型不在本轮范围。**本机实现与完整门禁已通过**（`ci:check` exit 0：916 passed/10,702 assertions、Pint 745 files、PHPStan 604/604 0 errors、docs 59/15、ModuleBoundary 1；`npm run build` exit 0：597 modules；详见[项目状态](../project-status.md)顶部）；UAT/Production 未部署、未迁移、未验收。
- 第五轮（2026-12-24，2026-12-25 更新推送/CI 状态）：**新增 migration `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`**（仅将 `order_lifecycle_snapshots_reason_code_check` 扩展为 8 码；`down()` 在存在 `no_arrival`/`customer_cancel`/`customer_request` 快照记录时抛异常拒绝自动回滚）；**无新增环境变量、权限键、依赖或缓存键**。业务变更：新增 `OrderReasonPolicy`（首次完成免原因；普通动作只要求原因类型、说明选填；选 `other`、补录真实到院、重新确认财务字段更正必须说明；空说明写入当前 Locale 标准原因标签并保留 `reason_code`；新增原因码 `no_arrival`/`customer_cancel`/`customer_request`）；订单详情改为标题右侧“更正订单/更改状态/更多操作”入口与按需弹窗，移除旧操作卡片/旧按钮/旧原因区/旧完成面板/旧预览/全局阻断聚合，删除移入“更多操作”并使用独立确认弹窗，已删除订单从“更多操作”恢复；`rollback_completed`/`void_completed`/`delete_with_effects` 不再要求有效到院（不自动关联/新建预约，不用客户档案最近到院），恢复/重新确认仍要求真实到院与凭证；`delete_with_effects` 完成态纳入与回退/作废相同的回退前可恢复性校验，待完成/已取消删除补齐金额明细与提成异常检查；查询按目标/弹窗加载并在同请求内缓存。决策见 [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)；沿用第 5 节两个开关与阶段顺序。**本机开发库 `gn_system` 已执行迁移（`Ran` batch 38）；本机完整门禁（docs 61/16、Pint 751 files、PHPStan 606/606、ModuleBoundary 1、PHPUnit 960 passed/17,877 assertions）、前端构建（597 modules，`BUILD_EXIT=0`）与浏览器验收（12 张截图；只读 45/45、写流程 37/38、服务层 16/16、探针 5/5）已完成；已推送并更新既有 PR #88（不新建 PR；PR #88 open、未合并、mergeable=true；首次 head `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`，依赖修复 `b8d5020` 已推送，测试修复提交本次推送后 head 前移，最新以 PR #88 为准；pre-push hook 通过：PHPUnit 960 passed/17,877 assertions 562.08s、npm build 597 modules 55.60s）。**CI 两轮失败均已定位并修复**：run 1 51708784095（head `f6ab0cf`）failure：production-images success；ci step 13 Audit PHP dependencies 因新披露公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，affected >=1.6.2,<1.6.5；经 laravel/passkeys→web-auth/webauthn-lib→web-auth/cose-lib 传递）失败、step 15 skipped；修复 1：锁文件定向升至 1.7.0（仅 composer.lock 1 个包，无 composer.json 变更；composer audit 通过；13 passed/40 assertions），随 `b8d5020` 推送并在 run 2 的 audit step 验证通过。run 2 51713543585（head `b8d5020`，2026-12-25T03:19Z 完成）failure：production-images success、audit step success，step 15 Run CI Checks 958 passed/17,860 assertions、2 failed 均在 `OrderManagementTest`（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）；根因为测试环境假设：两旧 UI 用例依赖 `deleteOrder` 新入口但未显式置生命周期开关，本机 `.env` true vs CI `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除，非产品回归；修复 2：两方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`，用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 定向复跑 2 passed/27 assertions，随本次提交推送；最新 CI 结果以 PR #88 最新运行/lead 交付说明为准，不预写新 run 已通过；UAT/Production 未执行迁移、未部署、未验收。**

## 2. 上线前只读预检（旧版本仍运行时执行）

在目标环境执行只读 SQL 与命令，**不要写库**。下面使用 UAT 的 Compose 项目/环境文件示例；
Production 使用 `/srv/gn-system/production` 下的独立仓库/Compose 项目、`compose.production.yaml`
与 `.env.production`。先在仓库目录确认 `docker compose ps` 的 `postgres` 服务名一致。

```bash
# 确认数据库会话时区
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SHOW timezone;"'

# 日期字段分布
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT completion_precision, COUNT(*) FROM orders GROUP BY completion_precision;"'
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT COUNT(*) FROM orders WHERE status='"'"'completed'"'"' AND record_status='"'"'active'"'"' AND deleted_at IS NULL AND occurred_on IS NULL;"'

# 直客 active 重复（迁移 000200 会在存在重复时阻断）
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT order_id, COUNT(*) FROM direct_order_commissions WHERE status='"'"'active'"'"' GROUP BY order_id HAVING COUNT(*)>1;"'

# 历史回退无快照候选
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT subject_id, COUNT(*) FROM activity_log WHERE log_name='"'"'order'"'"' AND event='"'"'completion_rolled_back'"'"' GROUP BY subject_id;"'

# 旧版异常清单
docker compose exec -T app php artisan app:business-anomalies
```

先记录输出并与业务核对。若直客 active 重复，禁止自行删改数据，联系业务确认处理方案；否则 migration `000200` 会按设计中止。
旧版本尚无 `order_lifecycle_snapshots` 表，因此“回退无快照”的新版只读项在迁移完成后、开启开关前再执行新版
`app:business-anomalies` 与 `orders:inspect-recovery` 核对。

## 3. 备份

按[完整运维手册](operations-manual.md)和[离线镜像部署](offline-deployment.md)执行：

1. 备份目标环境数据库并校验归档完整性/可还原性；
2. 备份私有持久化目录（凭证、导出、回传文件）；
3. 记录当前 `RELEASE_TAG`、镜像 digest、`migrate:status`、`releases/current` 和健康接口结果；
4. 备份 `.env.uat` / `.env.production`（保持 `0600`），确认其中不含本次两个开关（缺省即 `false`）或已显式设为 `false`。

## 4. 部署与迁移

按标准 RC 流程获取目标标签（`vX.Y.Z-rc.N`），使用仓库 `deploy/deploy.sh`，离线环境全程 `--pull never`：

```bash
cd /srv/gn-system            # UAT；Production 为 /srv/gn-system/production/repository
sudo ./deploy/deploy.sh .env.uat
```

部署后核对：

- `php artisan migrate:status` 显示新增两个 migration 为 `Ran`；
- `app:business-anomalies` 可运行，记录新增只读项（缺消费日、回退无快照、重复 active、同到院日期冲突、已进入月结/BD 锁定占用）；
- 三个严格 TLS 健康接口 `/up`、`/health`、`/health/operations` 为 200，queue/scheduler 正常；
- `php artisan optimize:clear` 已执行 / Worker 已 `queue:restart`（由发布脚本完成）；若生产启用配置缓存，确认 `config/cache.php` 新配置已重新缓存；
- 此时两个生命周期开关应仍为 `false`：页面不展示新组合动作，旧取消/重开/已取消删除/恢复仍可用。

## 5. 分阶段启用

修改目标环境 `.env` 中对应变量，然后**重新创建 app/queue/scheduler 容器**（仅 `restart` 不会重新加载 env_file），再执行 `php artisan optimize:clear` 和 `php artisan queue:restart`；可再次运行同一版本的 `deploy/deploy.sh`（不会重新构建镜像）完成重建。每阶段之间至少观察一个调度周期。

| 阶段 | `ORDER_LIFECYCLE_RECOVERY_ENABLED` | `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` | 开放能力 |
|---|---|---|---|
| 0 | `false` | `false` | 新报表日期口径、缓存版本、迁移、只读核查；旧订单动作 |
| 1 | `true` | `false` | 待完成首次确认、回退、原单恢复/重新确认、回收站恢复原状态（受权限与财务守卫约束）；无作废/任意状态删除 |
| 2 | `true` | `true` | 额外开放作废、任意未删状态一次删除（含已完成回收站恢复原状态） |

建议先在 UAT 完成阶段 1 验收，再开阶段 2；Production 在 UAT 阶段 2 验收通过后按同一顺序执行。每次变更记录操作人、时间、目标环境和值。
第五轮原因策略、无到院历史单作废/回退/删除、删除统一校验与新弹窗入口均作用于上述阶段 1/2 已开放的能力：阶段 0（两个开关均 `false`）下旧 `cancel`/`reopen`/已取消删除/恢复仍可用并受严格未结算守卫约束，新动作/新入口隐藏或被 `feature_disabled` 拒绝；阶段 1 开放完成/回退/恢复，阶段 2 再开放作废与任意未删状态删除。

第六轮补充（统一删除弹窗按开关解析动作，`OrderLifecycleActionEvaluator::resolveDeleteAction()`）：阶段 0/1（`combined=false`）下**已取消订单仍经统一删除确认弹窗执行旧 `soft_delete`**（原因类型 5 码非必选、说明选填、不写完成快照、不改提成/提醒），待完成/已完成无删除入口；阶段 2（`combined=true`）下待完成/已取消走 `delete_with_effects`、已完成需恢复开关开启（`recovery=false, combined=true` 非标准组合不会放行已完成删除）；旧 `soft_delete` 与 `delete_with_effects` 共用已取消/待完成财务异常与明细一致性阻断；旧 `cancel`/`reopen`/`restore` 保持无开关门槛。

## 6. UAT 验收清单

1. **报表日期**：跨月补录（消费日与登记日不同月）在总览营收、趋势、代理商排名、推广费月份和机构销售额中归入消费月；旧保存查询/旧导出仍按登记口径并显示提示；新导出 `_export_meta` 为 `date_field=occurred_on`、版本 2、`Asia/Shanghai`。
2. **历史 `completed_at`**：`date` 精度只显示日期、不可做小时筛选；`datetime` 显示原始墙钟且不再 +8；与旧页面抽样核对。
3. **看板缓存**：同用户/区间在数据版本未变时命中缓存；登记/更正/回退/恢复/提成/结算写入后新版本立即刷新；不同语言共用同一快照但文案按当前 Locale。
4. **生命周期**：直客跨费率回退→恢复保留同订单 ID、首次登记时间、原费率；删改后重新确认；作废/删除/回收站恢复原状态；待完成首次确认需凭证/到院/费率；旧取消/重开/删除/恢复保持可用。
5. **财务与 BD 守卫**：已进入月结、已付款、BD 已审核/确认季度或已有调整时，服务端阻断回退/作废/删除并显示阻断原因；已付款更正仍要求超管。
6. **提醒**：人工取消不复活；回退后未来到期可复活；已发送不重推；已完成不重开；提醒中心/历史/订单详情显示真实状态（含已延期/已转交）。
7. **权限**：无新权限的普通角色看不到/不可调用新动作；直接调服务返回 403；`restore_original`、组合动作权限分别验证；中韩界面无 raw key。
8. **只读核查**：`orders:inspect-recovery --order=<ID>` 对已快照回退单、历史无快照回退单、BD 锁定单分类正确且不写表；记录输出供业务逐单裁定。
9. **BD 锁定更正**：对 reviewed/confirmed BD 季度或已有 BD 调整的代理商订单，普通更正金额/消费日应返回 `bd_locked` 且订单/提成/BD 均不变化；仅改备注/翻译/项目描述应成功；服务层重复更正、已有调整、多 confirmed 来源分别返回明确错误；reviewed/confirmed 季度人工调整被拒绝且页面不显示调整表单。
10. **历史导入回滚**：导入时即为 paid/reconciled、reviewed/confirmed、已结清或被月结批次/明细/差额/BD/快照/提醒/直客提成引用的账单必须被阻断；未修改的 draft 历史账单仍可回滚；两个并发回滚同一批次只有一个成功。
11. **月结/订单并发**：在 UAT 用两个独立会话抽样验证：月结生成/刷新/审批/结清/状态更正与订单登记/更正/回退/恢复/导入/回滚不会同时读写同一代理商+消费月；订单更正（含已付款差额进入当前业务月）和跨月改期会锁旧月+新月+当前业务月；回滚锁定后月结读取一致结果。应用锁基于同一 PostgreSQL 实例，跨库/跨实例不共享。
12. **到院并发与报表缓存**：同一到院同时回退/恢复/追加/首次完成不残留过期提醒、不重复生成提醒；报表登记时间查询在 UTC 与 Asia/Shanghai 会话下展示/筛选/排序/导出结果一致；事务回滚不递增缓存版本，Redis 异常不阻断已提交业务，历史导入/回滚后缓存失效。

#### 第四轮补充验收（2026-12-23，未结算订单状态自由更正；本机门禁已通过，目标环境待验收）

13. **六方向统一入口与动作权限**（**第五轮已由 21/22 项替代页面入口形态：旧按钮/旧预览不再渲染，改为标题右侧「更改状态」统一弹窗；旧后端接口与 `changeStatus` 仍兼容。UAT 按 21/22 项核对当前页面，并保留本项动作/权限/不暴露中间态/一步完成/旧后端接口回归**）：订单详情页统一“更改订单状态”面板覆盖六个方向（待完成↔已完成↔已取消两两转换），按服务端可用性/阻断原因展示并可完成；未选择目标时旧动作按钮保留兼容、选择目标后旧按钮区隐藏；`cancelled → completed` 按历史三类自动选路径、不暴露 `pending` 中间态、只推进一次版本；旧动作接口/`changeStatus` 与面板走同一服务/守卫，不能绕过；同状态/未删除范围外的请求被拒绝。权限验收：首次确认（无快照）只要求 `orders.complete`；有快照重新确认/快照恢复要求 `orders.restore_completion`（**重新确认不要求 `orders.complete`**）；来自 `cancelled` 的完成路径均追加 `orders.reopen`；重新确认财务字段变化加 `orders.correct`、缺/补凭证加 `order_evidence.upload`。
14. **严格未结算守卫**：对存在草稿月结明细（`draft`）、任意状态 `settlement_items`、`settlement_adjustments`、BD `reviewed/confirmed` 明细或 BD 调整的订单，六个方向及删除/恢复全部被阻断，返回 `order_in_settlement`/`bd_locked` 且订单、提成、结算、BD、提醒、快照均无变化；先取消/重开再完成、取消→完成、待完成完成等路径同样阻断；超级管理员不能绕过；`forbidden` 不泄露财务摘要；关闭开关不关闭守卫。
15. **回退前可恢复性**（**第五轮修订：缺少有效到院不再阻断回退/作废/删除；`delete_with_effects` 完成态纳入同一校验；恢复/重新确认仍要求真实到院与凭证。UAT 按 24/25/26 项核对**）：对缺少有效到院、首次登记时间不可解释、直客无/多条 `active` 或费率/金额/负责人/规则不一致、代理缺少提成或规则/金额不一致、订单金额与明细合计不一致的已完成订单，回退/作废被对应 blocker 阻断且不写快照、不清理；补齐到院/资料后成功；快照保留原首次登记时间、原费率、原负责人、原消费日/金额/明细；直客旧 `voided` 与新 `active` 可追溯、不产生重复 `active`。
16. **历史三类与只读核查**：从未完成订单的 `cancelled → completed` 走首次确认；有未消费快照走恢复/重新确认并保留原事实；仅历史审计无快照旧回退以 `legacy_completion_manual_review` 阻断，提示 `orders:inspect-recovery --order=<ID>`；抽查 inspector 输出 A/B/C 分类与候选事实且命令只读（不写表/缓存/文件）；未自动恢复存量旧回退，未用当前日期/费率/客户档案 `arrived_at` 覆盖。
17. **无预约历史订单到院关联**（**第五轮修订：到院候选/补录只用于完成/恢复/重新确认的显式输入；回退/作废/删除不要求、不自动关联/新建预约。UAT 按 24/25 项核对**）：对缺有效到院关联的历史订单，候选只匹配同客户/同机构/到院或完成且 `arrived_at` 非空、消费日非空时上海自然日到院日=消费日；唯一候选自动带入并确认、多候选必须显式单选、无候选由有权限人员提交真实到院时间补录并关联：优先写入当前关联或唯一一条同客户/同机构、`arrived/completed` 且缺 `arrived_at` 的既有预约；无可用既有记录（无记录或多条缺时间记录无法唯一确定）时**新建 `status=arrived` 预约**（同客户/同机构，`arrived_at`/`scheduled_at`=真实到院时间上海墙钟，`owner` 取订单负责人/操作人，`notes`=原因）并关联——无记录/多条缺时间记录不再以 `appointment_not_found` 拒绝，仅显式 `appointmentId` 无效/不匹配才拒绝；已有到院时间永不覆盖；未来时间、到院日与消费日不一致、用客户档案最新 `arrived_at` 猜测均被拒绝；既有预约补录/关联写 `appointment_associated`、新建预约补录写 `appointment_backfilled` 审计；关联/补录与动作同事务、不推进 `orders.updated_at`，失败回滚（新建预约一并回滚）；新订单登记/首次完成仍要求有效预约与到院日=消费日。
18. **直客付款缺口与最小保护**（**第五轮 UI 已将直客付款提示显示在「更改状态」与删除确认弹窗内，`data-test="direct-payment-gap-hint"`，文案键仍为 `orders.detail.direct_payment_gap_title/hint`；第四轮 `status-direct-warning` 钩子不再渲染，旧 `action-preview`/`OrderEdit` 仍未显示同一提示；UAT 按 22/26 项核对**）：财务按第 10 节 SQL 台账逐笔核对直客 `active`/`voided` 提成是否已线下发放并留记录；统一状态面板顶部对直客订单显示直客付款提示（zh/ko：系统无法判断是否已线下发放、先与财务确认、旧记录置 `voided`/恢复按原快照重建 `active`、已发放需人工追回或核对，UI 测试断言）；回退/作废保留快照并把旧提成置 `voided`，恢复新增 `active`，没有物理删除/多条 `active`；操作者、原因码/原因、IP、前后状态和关联事实进入审计；验收记录明确“完整直客付款状态机/对账未实现，另立 ADR”。
19. **权限方案 A 与快捷组合**：角色权限页在“未结算订单状态管理”下分别勾选/取消“线下订单（offline）”“直客订单（direct）”（`toggleStatusCombo`），只批量加入/移除该 prefix 五个权限（取消同时清理其 scope 草稿），不改变其它权限；已选键允许内保留原 scope、其余复用同 prefix 订单 scope（如 `group` 不被改成 `own`、`own` 不被扩大为 `group`/`organization_read`），无则加最低允许范围（优先 `own`）；仅当前账号可编辑范围覆盖全部五键时启用、否则禁用并提示；预览/保存/高风险校验/审计正常，非管理员不可操作；中韩界面无 raw key；授权后开关关闭仍被拒、授权不自动开启开关。角色权限组合只授予五个键；动作路径权限按第 13 项核对（重新确认不要求 `orders.complete`）。
20. **回归与门禁（本机已通过）**：第四轮新增 `OrderStatusTransitionTest` 23/482、`OrderStatusTransitionUiTest` 7/91、`RolePermissionStatusComboTest` 11/304；3 个旧测试夹具/断言调整后回归通过；`OrderDetailActionsTest` 11/426、`OrderLifecycleAccessTest` 3、`OrderRecoveryTest` 9、`OrderRecoveryInspectorTest` 4、`OrderAppointmentConcurrencyTest` 2、`OrderSettlementConcurrencyTest` 2、`RolePermissionSelectionTest` 等 53 项回归通过；完整 `composer ci:check` exit 0（624.73s：docs 59/15、Pint 745 files、PHPStan 604/604 0 errors、PHPUnit 916 passed/10,702 assertions、ModuleBoundary 1）与 `npm run build` exit 0（597 modules）。详细记录与失败基线复现见[项目状态](../project-status.md)顶部与 [ADR-0015](../adr/0015-unsettled-order-status-transition.md) 验证节。**本机结果不等于 UAT/Production 已验证；UAT 按 13–19 逐项记录证据与差异。**

#### 第五轮补充验收（2026-12-24，本机分支，未发布；UAT/Production 待验收）

> 编号 21–30 对应第五轮验收 1–10。**第五轮本机实现/测试/门禁与提交状态见[项目状态](../project-status.md)顶部；本机开发库迁移已执行（`Ran`），UAT/Production 未执行迁移、未部署、未验收；以下各项须在目标环境逐项记录操作人、时间、订单号、前后状态、原因码/说明、审计/快照查询结果与截图，不能用本机结果代替。**

21. **第五轮 1：详情页初始状态无大面积操作卡片与全局阻断**：打开 `#340` 类无到院历史已完成订单（或 UAT 经批准的同类样例）及普通待完成/已完成/已取消订单详情：标题右侧仅见「更正订单」（可编辑时）、「更改状态」、「更多操作」；标题附近有订单状态、结算状态、财务锁定徽标；首屏无旧大面积操作卡片、旧常驻按动作按钮、旧原因区、旧完成面板、旧预览、重复说明，也不出现“不能完成/不能恢复/缺少到院”等全局阻断聚合；初始不出现常驻原因输入框。留存初始页截图（本机演练文件名见第 13 节证据清单）。
22. **第五轮 2：更改状态弹窗按目标加载与锁定订单**：打开「更改状态」弹窗，未选目标时不显示原因类型/说明、到院候选/补录、消费日期、凭证与影响预览，也不显示硬性业务阻断；选择目标后才出现对应内容与影响；切换目标清空无关的临时预约/日期/凭证/原因/错误；取消/关闭弹窗或按 Esc 不写入任何数据；无可见目标（`visible_targets` 为空）、无权限（`forbidden`）或功能未开启（`feature_disabled`）时「更改状态」入口隐藏；存在硬性业务阻断但目标可见时入口仍显示，选中目标后只展示目标、具体阻断与历史核查摘要（不显示原因/到院/日期/凭证/影响编辑区）并禁用提交；直客订单在「更改状态」与删除确认弹窗内显示直客付款锁定提示（`data-test="direct-payment-gap-hint"`）；对存在结算明细（含草稿月结）/结算差额/BD 已审核或确认明细/BD 调整的锁定订单，页面只展示具体锁定原因，不提供可提交的更改状态/删除入口，旧接口/直接服务调用仍被拒绝且超管不能绕过。留存未选目标、选择目标后、锁定订单截图（本机演练对应 02/03/03b/07/07b 截图，见第 13 节）。
23. **第五轮 3：原因类型与说明规则**：普通动作（取消/重新打开/回退/作废/删除/重新确认/恢复原完成状态）只选原因类型即可提交（说明选填）；原因类型默认“请选择”空占位；选择「其他」必须填写说明，留空提交被 `orders.errors.reason_description_required` 拒绝；到院补录（提交真实到院时间）、重新确认财务字段变化或重新确认时显式更换消费日期（按财务更正处理，需 `orders.correct` 权限）也必须填写说明；快照恢复路径（`restore_completion`）消费日期锁定原消费日不可改，重新确认路径可改日期；正常首次完成无需原因类型与说明即可完成，操作行/审计为 `reason_code=NULL`、`reason=""`，不写 `other`；原因列表含新增「未实际到院」「客户要求取消」「客户要求恢复」中韩文案；说明为空时审计/操作行/快照保留所选 `reason_code` 与当前语言标准原因标签；不适用/非法原因码被拒绝。留存「其他」必填校验、普通原因免说明、首次完成无原因截图与订单审计/快照查询结果。
24. **第五轮 4：`#340` 类无真实到院历史单作废/回退/删除**：在 UAT 选取/构造与 `#340` 同构的已完成、无有效预约、消费日/金额与明细合计一致、提成快照自洽、`completed_at` 非空的历史订单（对真实 `#340` 操作前须经业务批准并完成备份）。在未结算/BD 未锁定、权限与开关满足时，分别验证作废（`void_completed`）、回退（`rollback_completed`）、删除（`delete_with_effects`）成功：需选择原因类型（如「未实际到院」，说明可空）；成功后**不自动创建预约**、不改写客户档案 `arrived_at`/最近到院、不改写历史到院事实；作废/删除写完成快照；已取消/待完成删除不写完成快照。对缺 `completed_at`、提成快照不一致、金额明细不一致或已进入结算/BD 锁定的完成单，作废/回退/删除被对应阻断码拒绝且订单/提成/提醒/审计/快照无变化；待完成/已取消单在金额明细不一致或提成异常时删除被阻断。留存操作前后订单、预约、客户、提成、提醒、审计、快照核对与截图（本机演练对应 08 截图，见第 13 节；UAT 按实际环境留存）。
25. **第五轮 5：恢复/重新确认仍要求真实到院与凭证**：对无到院历史单作废/删除后：直接打开「更多操作 → 恢复原完成状态」应显示硬阻断（`appointment_missing`/`evidence_required` 等）、不显示原因/可编辑区且确认按钮禁用，弹窗不提供到院/凭证补录输入；直接调用恢复也返回错误且不写入。按页面已删除提示与推荐路径，先「恢复订单」（恢复为已取消）→ 重新打开（取消→待完成）→ 在「更改状态」弹窗选择「已完成」重新确认（恢复为已取消后直接选「已完成」也走同一重新确认/补录校验）：到院输入区可补录真实到院时间或选择候选、凭证区可上传；提交成功后保留原订单 ID、原首次登记时间、原费率与原负责人，旧 `voided` 提成留存并新增 `active`；未来到院时间、到院日与消费日不一致、使用客户档案最近到院或非法时间被拒绝；对已具备真实到院与凭证的快照，可直接经「恢复原完成状态」弹窗填写原因（及所需说明）恢复。留存阻断提示、补录成功页面与数据核对记录（本机演练对应 09/09b 截图，见第 13 节）。
26. **第五轮 6：删除独立确认与取消弹窗无写入**：确认删除入口仅在「更多操作」菜单内（首屏主按钮区无删除）；打开独立删除确认弹窗，展示状态/提成/提醒/快照后果与后续恢复提示、原因类型与说明；点取消、关闭或遮罩后核对订单状态/`deleted_at`/提成/提醒/审计/快照/预约均无新增或变化，临时字段重置；无权限、开关关闭或财务锁定时删除入口隐藏；待完成/已取消删除仍需原因类型（选「其他」需说明）；确认后已完成单写快照并移入回收站，可从「更多操作」执行恢复订单/恢复原完成状态。留存菜单、确认弹窗、取消后无写入核对（本机演练对应 05/06 截图，见第 13 节）。
27. **第五轮 7：幂等与版本**：同一 `requestId` + 同载荷 + 同操作人重复提交（含首次完成无原因、作废/回退/删除、补录到院+凭证、恢复/重新确认）返回原结果，不重复生成提成/提醒/审计/快照/预约；同键异载荷（原因码/说明/预约/日期/凭证不同）或异操作人/异订单返回 `idempotency_conflict`；旧 `expectedVersion` 返回 `stale_version` 且无部分写入。留存重复提交与冲突场景记录。
28. **第五轮 8：权限、开关与快捷组合回归**：无权限角色看不到入口且直接调用被拒；`forbidden` 不泄露财务摘要、`feature_disabled` 优先；首次完成（`orders.complete`）、有快照重新确认/快照恢复（`orders.restore_completion`，重新确认不要求 `orders.complete`）、来自已取消的完成路径追加 `orders.reopen`、重新确认财务字段变化追加 `orders.correct`、缺/补凭证追加 `order_evidence.upload` 均复核；角色权限页 offline/direct 快捷组合添加/取消/scope 不扩大/预览保存与高风险校验保持；授权不等于开开关；中韩界面无 raw key。留存不同角色/开关组合截图与拒绝记录。
29. **第五轮 9：查询性能观察**：记录详情页初始渲染、打开「更改状态」弹窗、切换目标、打开删除/恢复弹窗的查询次数与响应时间；本机自动化以查询计数断言约束（见[项目状态](../project-status.md)顶部）；UAT 在真实数据规模下用浏览器 Network/慢查询日志或只读 `DB::listen` 抽样，确认未选目标不加载原因选项/到院候选/当前预约/凭证列表/影响预览、无重复 panel/候选查询、无明显 N+1；不改变看板缓存键与 TTL。留存本机断言与 UAT 抽样记录。
30. **第五轮 10：迁移、回退与证据记录**：核对本机开发库 `gn_system` 中 `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes` 为 `Ran`；UAT/Production 按第 13 节分别备份后由发布流程执行迁移，`migrate:status` 显示 `Ran`，约束定义接受 8 码并继续拒绝未知码；存在新原因码快照时 `migration->down()` 抛 `RuntimeException` 且数据保留、扩展约束不变；仅在无新码的演练库验证回滚可恢复旧五码 CHECK（不得在生产/真实数据上试）；截图与验收记录按订单 ID、操作人、时间、前后状态、原因码/说明、审计/快照查询结果归档。**UAT/Production 未执行/未验收前不得写为通过。**

#### 第六轮补充验收（2026-12-25，本机分支，未发布；UAT/Production 待验收）

31. **第六轮 1：默认开关旧删除能力**：分别在 `false/false` 与 `true/false`（阶段 0/1）打开已取消订单详情，确认「更多操作 → 移入回收站」入口可见，弹出统一删除确认弹窗（标题/描述为普通删除、不影响提成/提醒）；原因类型可留空或选择 5 码之一、说明选填（选择「其他」需说明）；按原因类型+说明（或留空）提交后订单移入回收站、`order_lifecycle_snapshots` 写入 `action='deleted'` 且无 `delete_with_effects` 行、审计事件 `deleted`、未写完成快照、未改提成/提醒；再点「恢复订单」回到已取消且删除入口仍可用；待完成/已完成订单在阶段 0/1 无删除入口；阶段 2 下已取消订单删除走 `delete_with_effects`；`recovery=false, combined=true` 下已完成订单删除入口隐藏且直接调用被拒。验证用同一 `requestId` 重复提交的已删除请求返回原结果、不新增审计/快照。
32. **第六轮 2：旧 `soft_delete` 与新删除财务保护一致**：构造已取消订单分别存在金额明细合计不一致、直客 `active` 提成、代理 `order_commissions` 行（以及财务锁定/BD 锁定）时，统一删除弹窗展示对应硬阻断并禁用确认，直接调用 `softDelete`/`deleteWithEffects` 均被同一阻断消息拒绝，订单状态/`deleted_at`/提成/提醒/预约/审计/快照/缓存版本无变化；零金额、无明细、仅 `voided` 提成或常规已取消订单可正常删除；中韩界面阻断提示均为可读译文（含 `orders.errors.order_items_amount_mismatch`）。
33. **第六轮 3：跨动作幂等与跨语言重放**：作废成功后用同一 `requestId`、相同载荷/版本/操作人调用删除 → `idempotency_conflict` 且订单仍为已取消未软删；取消成功后同键重开、软删除成功后同键恢复、软删除成功后同键组合删除等跨动作复用均冲突且无新写入；相同动作同载荷重试仍返回原结果；中文环境下以空说明+标准原因码执行取消/回退/作废/删除/重新确认/恢复后切换韩文重试同一请求成功重放（反向亦然），显式说明变更或原因码变更仍冲突；历史旧格式摘要（空说明 + 首次 Locale 标准标签）在切换 Locale 后仍可重放；审计/快照展示的原因文本保持首次提交 Locale；并发同键仅一次实际写入。
34. **第六轮 4：直客付款提示覆盖与测试环境**：直客已完成订单的状态弹窗（回退/作废目标）、删除弹窗、删除后「恢复原完成状态」弹窗以及 `OrderEdit` 修改金额/消费日期/项目合计时显示 `data-test="direct-payment-gap-hint"`（恢复弹窗使用 `orders.detail.direct_payment_gap_restore_title/hint`，编辑页使用 `orders.edit.direct_commission_gap_title/hint`，均有中韩文案）；直客取消/重开、删除待完成/已取消直客订单、仅恢复为已取消、普通非财务字段编辑与代理商订单不显示；未选目标、弹窗关闭或金额/日期未改变时不显示；同一弹窗只出现一处；不新增确认弹窗/勾选框/权限，不改直客付款状态机。核对 `.env.testing.example` 与目标测试配置中两开关默认 `false`，测试显式设置所需阶段而非依赖开发机 `.env`。

## 7. 回退、恢复与禁止事项

- **优先关闭开关**：将两个开关设为 `false` 并重建 app/queue/scheduler，可立即停止新动作入口；旧动作与报表仍可用。
- **代码/镜像回退**：仅在尚未产生无法兼容的数据时按发布手册切回旧标签。旧镜像不读取 `order_lifecycle_snapshots`，新增列/表通常不影响旧代码，但旧镜像不会执行新报表口径，也不会识别新审计事件；旧镜像下已消费快照的恢复将不可见。回退前必须先确认没有依赖新快照的业务恢复需求，并保留数据库备份。
- **migration 回滚**：`000100` 在存在任何操作记录时拒绝回滚；`000200` 的 `down()` 只删除唯一索引。不要为了回滚迁移而删除操作/审计/提成数据。需要回到迁移前状态时，使用已验证备份恢复数据库并匹配旧镜像，而非手工删表。
- **恢复演练**：备份必须验证可还原；仅 `pg_dump` 成功不等于可恢复。UAT 至少演练一次备份恢复或由管理员确认既有恢复流程。
- **禁止**：直接改生产业务表、清空/重建数据库、删除既有账单或提成历史、关闭财务守卫、用 SQL 代替正常动作入口做存量恢复。
- **第四轮回退/止损补充**（无新增 migration）：
  - 优先把两个开关设为 `false` 并重建 app/queue/scheduler：新入口隐藏，新动作被 `feature_disabled` 拒绝；旧 `cancel`/`reopen`/已取消删除/恢复仍可用但继续受严格未结算守卫约束。已产生的快照、审计、直客 `voided`/`active` 记录保留，不手工删除。
  - 权限快捷组合只是既有权限的勾选快捷方式：撤回时在角色权限页取消对应五个权限并走预览/保存/高风险确认/审计；不要直接编辑权限表；撤回权限与关闭开关互相独立。
  - 代码/镜像回退前确认没有依赖 `cancelled → completed` 一步完成、历史分类阻断提示或新页面入口的在途业务/恢复需求；旧镜像可读取既有快照/审计/提成表，但不识别新阻断码/分类/入口；不得删快照/审计/提成历史或改表模拟回滚。
  - 第四轮不新增 migration，无第四轮迁移回滚步骤；禁止用 SQL 代替正常入口修改状态、首次登记时间、费率、提成或解除结算/BD 引用。
- **第五轮回退/止损补充（新增 migration `2026_12_24_000100`）**：
  - 优先把两个开关设为 `false` 并重建 app/queue/scheduler，停止新动作入口；旧 `cancel`/`reopen`/已取消删除/恢复仍可用并继续受严格未结算守卫约束；已产生的快照、审计、直客 `voided`/`active` 记录保留，不手工删除。
  - **migration 回滚**：存在任一新增原因码（`no_arrival`/`customer_cancel`/`customer_request`）的 `order_lifecycle_snapshots` 记录时，`down()` 抛 `RuntimeException` 拒绝自动回滚；不得为回滚而删除快照/审计/提成/结算数据或手工修改约束。仅在没有新码数据的环境（如演练库）才可回退到旧五码 CHECK；已有新码历史时需保留数据并使用部署前已验证备份或向前修复版本。`order_lifecycle_snapshots` 既有的“存在操作记录拒绝回滚”保护继续有效。
  - 代码/镜像回退前确认没有依赖新原因码、无到院撤销、新弹窗入口、删除完成态统一校验或旧 Livewire 移除的在途业务/恢复需求；旧镜像不会写新原因码，也不识别新原因码/新弹窗/恢复引导；回退后新原因码快照仍保留在库中（旧镜像读取快照/审计/提成不因新增原因码损坏，但业务含义与阻断提示不同）。
  - 恢复旧版本后如需重新使用第五轮能力，重新执行 `php artisan migrate`（新迁移 `up()` 可重复执行）并按第 13 节核对 `Ran` 与约束定义；禁止用 SQL 直接改订单状态、首次登记时间、费率、提成或解除结算/BD 引用。

## 8. 环境差异与未验证项

- 本机开发环境为 Docker Compose 本地卷；UAT/Production 使用独立目录、Compose 项目、`.env`、卷、持久化目录、证书和发布台账，必须分别执行备份、迁移、开关和验收。
- 本机仅验证了本地开发库 `gn_system` 的浏览器验收（临时账号/订单）、测试库 `gn_system_test` 上的自动化测试与本地构建；以下均未在目标环境验证：真实 Redis 持久化下的缓存版本/序列化、真实历史 `completed_at` 分布与查询性能、UAT 业务数据上的恢复分类、并发月结/BD 锁定、队列/调度在开关切换后的行为、生产备份恢复演练。
- 已知残余风险（详见[生命周期文档](../modules/order-lifecycle-recovery.md)与 [ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)）：BD 跨季度更正新归属仍依赖后续生成且多 confirmed/已有调整需人工核对、直客无付款/结算锁定、已存在引用的历史导入批次需人工解除后才能回滚、应用层 advisory lock 仅覆盖同一 PostgreSQL 实例且不替代行锁/唯一约束、P2 指定原单回传未实现、存量恢复写操作未自动执行。
- 第三轮并发/回滚保护的真实多实例部署、真实 Redis 故障切换、真实历史数据上的锁等待/超时和 UAT/Production 既有多 confirmed 来源、已付款导入账单盘点均未在目标环境验证；上线前按第 9 节只读核对，并在 UAT 按第 6 节第 9–12 项验收。
- 第四轮（2026-12-23）仍**无新增 migration/环境变量/依赖/权限键**；**本机实现与完整门禁已通过**（`ci:check` exit 0：916 passed/10,702 assertions；`npm run build` exit 0：597 modules；详见[项目状态](../project-status.md)顶部）。以下均未在 UAT/Production 验证：六方向统一入口与中韩文案、角色权限页快捷组合的预览/保存/高风险确认、旧角色权限与 scope 兼容、真实历史数据上的三类完成事实分类、无预约候选/补录审计、草稿月结/BD 占用阻断覆盖全部方向、直客线下发放核对的执行质量、目标环境回归与备份恢复。
- 第四轮已知限制：直客无完整付款/结算锁定模型，系统无法知道提成是否已线下发放，本轮只提供快照/`voided`/`active`/审计/高风险权限/统一面板提示/只读盘点等最小保护（完整付款状态机与对账需后续 ADR）；旧 `action-preview`/`OrderEdit` 未显示同一提示（后续统一或引导使用统一面板）；旧审计无快照回退只能人工核查，不自动恢复；无候选到院补录依赖有权限人员提供真实到院时间与原因，可能新建 `arrived` 预约并写 `appointment_backfilled` 审计；`delete_with_effects` 删除已完成不在回退前可恢复性前置校验范围（仅回退/作废），恢复阶段仍按快照完整性/人工核查失败关闭；BD 跨季度更正既有限制继续存在。
- 第五轮（2026-12-24，2026-12-25 更新推送/CI 状态）：**新增 migration `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`；无新增环境变量、权限键、依赖或缓存键**。**本机开发库 `gn_system` 已执行迁移且 `Ran`（batch 38）；UAT/Production 未执行、未操作**；本机完整门禁（docs 61/16、Pint 751 files、PHPStan 606/606 0 errors、ModuleBoundary 1 passed、PHPUnit 960 passed/17,877 assertions 565.53s）、前端构建（597 modules，`BUILD_EXIT=0`，`✓ built in 52.82s`）与浏览器验收（12 张截图；只读 45/45、写流程 38 项 37 通过、服务层 16/16、最终探针 5/5；0 console error/失败请求/HTTP>=400；1 项写流程差异为验收脚本误断言：代理单首次完成不生成术后提醒属既有设计；`#340`/`#343` 只读未动）已完成并通过；**已推送并更新既有 PR #88（不新建 PR；PR #88 open、未合并、mergeable=true，base `develop`；首次 head `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`，依赖修复 `b8d5020` 已推送，测试修复提交本次推送后 head 前移，最新以 PR #88 为准）；push 时 pre-push hook 已运行并通过（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions 562.08s；npm build 597 modules 55.60s）；CI 两轮失败均已定位并修复**：run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）failure：`production-images` success；`ci` step 13 `Audit PHP dependencies` 因新披露公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，affected `>=1.6.2,<1.6.5`；经 laravel/passkeys→web-auth/webauthn-lib→web-auth/cose-lib 传递）失败、step 15 skipped；修复 1：锁文件定向升至 1.7.0（仅 `composer.lock` 1 个包，无 `composer.json` 变更；`composer audit` 通过；13 passed/40 assertions），随 `b8d5020` 推送并在 run 2 的 audit step 验证通过。run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）failure：`production-images` success、audit step success；step 15 `Run CI Checks`：958 passed/17,860 assertions、2 failed 均在 `OrderManagementTest`（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）；根因为测试环境假设：两旧 UI 用例依赖 `deleteOrder` 新入口但未显式置生命周期开关，本机 `.env` true vs CI `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除，**非产品回归**；修复 2：两方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`，用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 定向复跑 2 passed/27 assertions；测试修复已随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；最新 CI 结果以 PR #88 最新运行/lead 交付说明为准，不预写新 run 已通过**。以下均未在 UAT/Production 验证：新 migration 与 `down()` 保护、8 码原因矩阵与标准审计文本、首次完成无原因/重放、无到院历史单作废/回退/删除及“恢复原完成状态”硬阻断、删除完成态统一校验与待完成/已取消删除保护、锁定订单任意入口拒绝、删除/取消弹窗无写入、已删除恢复入口、查询次数/响应、中韩新增文案与目标环境回归。
- 第五轮已知限制/残余：直客付款状态机/对账未实现（同上，须另立 ADR），`action-preview`/`OrderEdit` 仍未显示统一面板的直客付款提示；无到院历史单被撤销/删除后恢复仍需真实到院与凭证，无法提供凭据的订单只能保持已取消/回收站或人工核查；`delete_with_effects` 比第四轮更严格（缺首次登记时间、提成/金额明细不自洽的完成单，以及金额明细不一致/提成异常的待完成/已取消单不能直接删除，需先更正或人工核查）；旧审计无快照回退不自动恢复；旧详情页 Livewire 动作（旧 `cancel`/`reopen`/`preview`/`softDelete`/`completeExisting`/`changeStatus` 等）已移除，旧按动作后端接口与 workspace 兼容调用仍保留；BD 跨季度更正与 advisory lock 仅同一 PostgreSQL 实例等 ADR-0014 残余继续存在；本机结果不代表目标环境已验证。

## 9. 第三轮上线前只读盘点（目标环境执行，不写库）

```bash
# 1) 已付款/已对账/已审核/已结清的历史导入批次结算（回滚会被阻断，需业务确认）
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT b.id AS batch_id, s.id, s.status, s.settlement_run_id FROM import_batches b JOIN settlements s ON s.import_batch_id = b.id WHERE b.kind = '"'"'historical'"'"' AND b.status = '"'"'completed'"'"' AND (s.status <> '"'"'draft'"'"' OR s.settlement_run_id IS NOT NULL) ORDER BY b.id, s.id;"'

# 2) 同一订单被多个 confirmed BD 季度明细占用（服务层会 fail-closed）
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT i.order_id, COUNT(*) FROM bd_quarterly_commission_items i JOIN bd_quarterly_commissions p ON p.id = i.quarterly_commission_id WHERE p.status = '"'"'confirmed'"'"' GROUP BY i.order_id HAVING COUNT(*) > 1;"'

# 3) 已有 BD 调整的订单（再次更正会要求人工核对）
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT source_order_id, COUNT(*) FROM bd_commission_adjustments WHERE source_order_id IS NOT NULL GROUP BY source_order_id ORDER BY source_order_id;"'

# 4) 已付款/已对账代理商订单（更正将追加当前业务月差额，月结/更正串行执行）
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT status, COUNT(*) FROM settlements GROUP BY status ORDER BY status;"'
```

盘点结果先交业务/财务确认，不自动清洗、不删除历史调整或账单。第三轮没有数据库结构变更，因此无需新增 migration；上线重点是部署同一提交的 app/web 镜像并重启 queue/scheduler，使新的代码路径生效。

## 10. 第四轮上线前只读盘点（目标环境执行，不写库）

第四轮不新增 migration。若目标环境尚未部署第三轮，先按第 2–5 节完成备份、迁移并保持两个开关为 `false`，再执行本节；已运行第三轮的环境可直接在开启第四轮入口前执行。以下查询只输出候选/计数，**最终以服务端 `OrderCompletionHistoryClassifier`、`OrderRecoveryInspector` 与 `orders:inspect-recovery --order=<ID>` 为准**；不能根据 SQL 结果直接改表、删提成/结算/BD 数据。

```sql
-- 1) 状态分布与缺失/失效到院关联（未删除有效订单）
SELECT status, COUNT(*) AS orders,
       COUNT(*) FILTER (WHERE appointment_id IS NULL) AS missing_appointment,
       COUNT(*) FILTER (WHERE appointment_id IS NULL AND status IN ('pending','cancelled')) AS transition_candidates_missing_appointment
FROM orders
WHERE record_status = 'active' AND deleted_at IS NULL
GROUP BY status ORDER BY status;

-- 1b) 已关联 appointment_id 但预约不满足同客户/同机构/到达或完成/有实际到院时间
SELECT o.id AS order_id, o.status, o.appointment_id
FROM orders o LEFT JOIN appointments a ON a.id = o.appointment_id
WHERE o.record_status = 'active' AND o.deleted_at IS NULL AND o.appointment_id IS NOT NULL
  AND (a.id IS NULL OR a.customer_id <> o.customer_id OR a.institution_id <> o.institution_id
       OR a.status NOT IN ('arrived','completed') OR a.arrived_at IS NULL)
ORDER BY o.id;

-- 2) 无预约历史订单的到院候选数（同客户、同机构、到院/完成且 arrived_at 非空；消费日非空时到院日=消费日）
--    候选=0 且需要补录的订单需有权限人员提供真实到院时间；补录会优先用当前/唯一缺时间预约，否则新建 status=arrived 预约（appointment_backfilled）
--    禁止用客户档案最新 arrived_at 猜测
SELECT o.id AS order_id, o.status, o.occurred_on,
       (SELECT COUNT(*) FROM appointments a
         WHERE a.customer_id = o.customer_id AND a.institution_id = o.institution_id
           AND a.status IN ('arrived','completed') AND a.arrived_at IS NOT NULL
           AND (o.occurred_on IS NULL OR a.arrived_at::date = o.occurred_on)) AS candidate_count
FROM orders o
WHERE o.record_status = 'active' AND o.deleted_at IS NULL AND o.appointment_id IS NULL
  AND o.status IN ('pending','cancelled','completed')
ORDER BY o.id;

-- 2b) 到院/完成但缺实际到院时间的预约记录（补录优先写当前关联或唯一一条此类记录；无可用记录则新建 arrived 预约；已有 arrived_at 永不覆盖）
SELECT a.id AS appointment_id, a.customer_id, a.institution_id, a.status, a.scheduled_at
FROM appointments a
WHERE a.status IN ('arrived','completed') AND a.arrived_at IS NULL
ORDER BY a.id;

-- 3) 历史回退仅有审计、无快照的候选（旧无快照回退，需人工核查；不得自动完成/恢复）
SELECT a.subject_id AS order_id, COUNT(*) AS rollback_events, MAX(a.created_at) AS latest_rollback_at
FROM activity_log a
WHERE a.log_name = 'order' AND a.event = 'completion_rolled_back'
  AND NOT EXISTS (
      SELECT 1 FROM order_lifecycle_snapshots s
      WHERE s.order_id = a.subject_id AND s.snapshot IS NOT NULL
        AND s.action IN ('rollback_completed','void_completed','delete_with_effects')
  )
GROUP BY a.subject_id ORDER BY a.subject_id;

-- 4) 待完成/已取消订单的未消费完成快照候选（cancelled→completed 快照路径/待完成重新确认；最终以服务端分类为准）
SELECT o.id AS order_id, o.status, MAX(s.id) AS latest_unconsumed_snapshot_id
FROM orders o
JOIN order_lifecycle_snapshots s ON s.order_id = o.id
WHERE o.status IN ('pending','cancelled') AND o.record_status = 'active' AND o.deleted_at IS NULL
  AND s.action IN ('rollback_completed','void_completed','delete_with_effects')
  AND s.snapshot IS NOT NULL AND s.snapshot->>'original_status' = 'completed'
  AND NOT EXISTS (SELECT 1 FROM order_lifecycle_snapshots c WHERE c.restored_from_snapshot_id = s.id)
GROUP BY o.id, o.status ORDER BY o.status, o.id;

-- 5) 统一未结算守卫占用（含草稿月结明细；任一来源都会阻断六方向及删除/恢复）
SELECT x.order_id, x.source, COUNT(*) AS refs
FROM (
  SELECT c.order_id, 'settlement_items:' || s.status AS source
  FROM settlement_items i
  JOIN order_commissions c ON c.id = i.order_commission_id
  JOIN settlements s ON s.id = i.settlement_id
  UNION ALL
  SELECT COALESCE(sa.source_order_id, c.order_id) AS order_id, 'settlement_adjustments' AS source
  FROM settlement_adjustments sa LEFT JOIN order_commissions c ON c.id = sa.order_commission_id
  WHERE COALESCE(sa.source_order_id, c.order_id) IS NOT NULL
  UNION ALL
  SELECT bi.order_id, 'bd_items:' || p.status AS source
  FROM bd_quarterly_commission_items bi
  JOIN bd_quarterly_commissions p ON p.id = bi.quarterly_commission_id
  UNION ALL
  SELECT ba.source_order_id AS order_id, 'bd_adjustments' AS source
  FROM bd_commission_adjustments ba WHERE ba.source_order_id IS NOT NULL
) x
GROUP BY x.order_id, x.source ORDER BY x.order_id, x.source;

-- 6) 直客提成与线下付款核对台账（系统无付款字段；财务逐笔确认 active 是否已发放、voided 是否已追回）
SELECT o.status,
       COUNT(DISTINCT o.id) AS direct_orders,
       COUNT(d.id) FILTER (WHERE d.status = 'active') AS active_commission_rows,
       COUNT(d.id) FILTER (WHERE d.status = 'voided') AS voided_commission_rows
FROM orders o LEFT JOIN direct_order_commissions d ON d.order_id = o.id
WHERE o.source_type = 'direct' AND o.record_status = 'active' AND o.deleted_at IS NULL
GROUP BY o.status ORDER BY o.status;

-- 6b) 已完成直客订单的提成明细（与线下发放台账比对）
SELECT o.id AS order_id, o.occurred_on, o.completed_at,
       d.id AS commission_id, d.status, d.owner_id, d.rate_bps,
       d.order_amount_krw, d.commission_amount_krw, d.completed_at AS commission_first_registered_at,
       d.voided_at, d.void_reason
FROM orders o JOIN direct_order_commissions d ON d.order_id = o.id
WHERE o.source_type = 'direct' AND o.status = 'completed' AND o.record_status = 'active' AND o.deleted_at IS NULL
ORDER BY o.id, d.id;

-- 6c) 直客提成异常候选（多条 active，或没有 active 但存在 voided；核对后再决定是否人工处理）
SELECT order_id,
       COUNT(*) FILTER (WHERE status = 'active') AS active_rows,
       COUNT(*) FILTER (WHERE status = 'voided') AS voided_rows,
       COALESCE(SUM(commission_amount_krw) FILTER (WHERE status = 'active'), 0) AS active_commission_krw
FROM direct_order_commissions
GROUP BY order_id
HAVING COUNT(*) FILTER (WHERE status = 'active') > 1
    OR (COUNT(*) FILTER (WHERE status = 'active') = 0 AND COUNT(*) FILTER (WHERE status = 'voided') > 0)
ORDER BY order_id;
```

盘点输出由业务/财务签字确认：直客提成发放台账、月结/BD 占用清单、无预约历史订单及补录依据、旧无快照回退清单。不得用盘点结果直接改表或清洗历史。

## 11. 第四轮发布、权限组合与回滚（2026-12-23）

- **变更范围**：无新增 migration、环境变量、依赖或权限键；新增/调整 Application 服务（`OrderStatusTransitionService`/`OrderStatusGuard`/`OrderStatusAppointmentService`/`OrderCompletionHistoryClassifier`、评估器/快照/检查器/网关/工作区）、订单详情“更改订单状态”统一面板、角色权限页“未结算订单状态管理”下两组快捷组合与 zh_CN/ko_KR 文案、测试与文档。沿用第 5 节两个开关及“阶段 0 → 阶段 1 → 阶段 2”顺序。
- **发布步骤（UAT/Production 分别执行）**：
  1. 备份数据库与私有文件并验证可还原；按第 2/10 节完成只读盘点，财务确认直客提成发放台账，业务确认结算/BD 占用、旧无快照回退与无预约历史订单。
  2. 按标准不可变 RC 流程部署同一提交的 app/web 镜像；`migrate:status` 不应出现第四轮新 migration（第三轮两个迁移仍应为 `Ran`）；执行 `optimize:clear`、`queue:restart`；确认两个开关保持 `false`。
  3. 由管理员在角色权限页按需为角色勾选“未结算订单状态管理”下的“线下订单（offline）/直客订单（direct）”快捷组合，核对预览/保存/高风险确认/审计与 scope 未扩大（仅当前账号可编辑范围覆盖五键时控件可用）；确认非管理员不能操作、权限页中韩文案无 raw key、只有具备动作权限与作用域的用户看到面板动作。不要直接改权限表。
  4. 阶段 1：开启 `ORDER_LIFECYCLE_RECOVERY_ENABLED`，重建 app/queue/scheduler 容器，验收六方向中待完成→已完成、已完成→待完成、已取消→已完成一步完成及到院/历史分类场景。
  5. 阶段 2：开启 `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`，重建容器，验收已完成→已取消（作废）及组合动作；每阶段至少观察一个调度周期并记录操作人/时间/目标环境/开关值。
  6. 按第 6 节 13–20 逐项验收并留存证据；本机已经完整门禁（`ci:check` exit 0：916 passed/10,702 assertions；`npm run build` exit 0：597 modules），结果见[项目状态](../project-status.md)顶部。
  - **发布前实现核对（2026-12-23 本机，已通过本地门禁）**：统一面板/到院候选与补录（含无可用既有记录时新建 `arrived` 预约 + `appointment_backfilled` 审计）/历史分类/网关新参数与守卫接线/权限快捷组合/直客面板提示（`status-direct-warning` + `direct_payment_gap_title/hint`，UI 测试断言）均已落地；第四轮新增 `OrderStatusTransitionTest` 23/482、`OrderStatusTransitionUiTest` 7/91、`RolePermissionStatusComboTest` 11/304，旧测试 3 处调整与 53 项回归通过，失败基线复现记录见[项目状态](../project-status.md)顶部。**残余**：旧 `action-preview`/`OrderEdit` 未显示同一提示，UAT 培训与验收以统一面板为准；旧预览操作直客订单时需人工提醒财务核对。
- **回滚/止损**：优先关闭两个开关并重建容器；权限组合通过权限页撤回五项并走既有保存/审计；代码回退前确认无依赖 `cancelled→completed` 一步完成、历史分类阻断提示或新入口的在途业务；旧镜像可读取既有快照/审计/提成表但不识别新路径/阻断码；不删快照/审计/提成历史、不直接改表。第四轮无 migration 回滚步骤，禁止用 SQL 代替正常入口改状态/首次登记时间/费率或解除结算/BD 引用。

第五轮的发布、迁移、验收（第 6 节 21–30）、只读盘点与回退见第 12–13 节；第四轮记录保留不删。

## 12. 第五轮上线前只读盘点（目标环境执行，不写库）

第五轮仅新增一个约束类 migration（`2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`）。在 UAT/Production 执行迁移前后按以下只读查询核对；**结果只用于盘点，不得据此直接改表或清洗历史数据**。旧版本尚无新原因码时，第 1 项只应出现旧五码与 `NULL`；迁移后允许出现新增三码。

```sql
-- 1) 生命周期快照原因码分布（迁移前确认无未知码；迁移后确认新码分布）
SELECT COALESCE(reason_code, '(null)') AS reason_code, COUNT(*) AS snapshots
FROM order_lifecycle_snapshots
GROUP BY reason_code ORDER BY reason_code;

-- 2) 无有效到院关联的已完成历史订单（#340 类候选；第五轮允许在财务/快照保护下作废/回退/删除；恢复/重确认仍需真实到院+凭证）
SELECT o.id AS order_id, o.source_type, o.status, o.completed_at, o.occurred_on, o.amount_krw,
       (SELECT COUNT(*) FROM order_items i WHERE i.order_id = o.id) AS item_rows,
       (SELECT COALESCE(SUM(i.amount_krw), 0) FROM order_items i WHERE i.order_id = o.id) AS item_amount_krw
FROM orders o
WHERE o.record_status = 'active' AND o.deleted_at IS NULL AND o.status = 'completed'
  AND (o.appointment_id IS NULL OR NOT EXISTS (
        SELECT 1 FROM appointments a
        WHERE a.id = o.appointment_id AND a.customer_id = o.customer_id AND a.institution_id = o.institution_id
          AND a.status IN ('arrived','completed') AND a.arrived_at IS NOT NULL))
ORDER BY o.id;

-- 3) 第五轮回退/作废/删除会被阻断的完成单候选（缺首次登记时间/金额明细不一致；最终以服务端评估器为准）
SELECT o.id AS order_id, o.completed_at, o.amount_krw,
       (SELECT COALESCE(SUM(i.amount_krw), 0) FROM order_items i WHERE i.order_id = o.id) AS item_amount_krw,
       (SELECT COUNT(*) FROM order_items i WHERE i.order_id = o.id) AS item_rows
FROM orders o
WHERE o.status = 'completed' AND o.record_status = 'active' AND o.deleted_at IS NULL
  AND (o.completed_at IS NULL OR o.amount_krw < 1
       OR (EXISTS (SELECT 1 FROM order_items i WHERE i.order_id = o.id)
           AND (SELECT COALESCE(SUM(i.amount_krw), 0) FROM order_items i WHERE i.order_id = o.id) <> o.amount_krw))
ORDER BY o.id;

-- 4) 待完成/已取消删除可能被阻断的候选（存在明细时金额与明细合计不一致；提成异常见第 10 节 6c 与下方 5）
SELECT o.id AS order_id, o.status, o.amount_krw,
       (SELECT COUNT(*) FROM order_items i WHERE i.order_id = o.id) AS item_rows,
       (SELECT COALESCE(SUM(i.amount_krw), 0) FROM order_items i WHERE i.order_id = o.id) AS item_amount_krw
FROM orders o
WHERE o.status IN ('pending','cancelled') AND o.record_status = 'active' AND o.deleted_at IS NULL
  AND EXISTS (SELECT 1 FROM order_items i WHERE i.order_id = o.id)
  AND (SELECT COALESCE(SUM(i.amount_krw), 0) FROM order_items i WHERE i.order_id = o.id) <> o.amount_krw
ORDER BY o.id;

-- 5) 完成/待完成/已取消单的提成异常候选（直客 active 数量不等于 1；代理商缺订单提成或已有提成）
SELECT o.id AS order_id, o.status, o.source_type,
       (SELECT COUNT(*) FROM direct_order_commissions d WHERE d.order_id = o.id AND d.status = 'active') AS direct_active_rows,
       (SELECT COUNT(*) FROM order_commissions c WHERE c.order_id = o.id) AS agent_commission_rows
FROM orders o
WHERE o.record_status = 'active' AND o.deleted_at IS NULL
  AND ((o.source_type = 'direct' AND o.status = 'completed'
        AND (SELECT COUNT(*) FROM direct_order_commissions d WHERE d.order_id = o.id AND d.status = 'active') <> 1)
    OR (o.source_type = 'agent' AND o.status = 'completed'
        AND (SELECT COUNT(*) FROM order_commissions c WHERE c.order_id = o.id) = 0)
    OR (o.status IN ('pending','cancelled')
        AND ((o.source_type = 'direct' AND EXISTS (SELECT 1 FROM direct_order_commissions d WHERE d.order_id = o.id AND d.status = 'active'))
          OR (o.source_type = 'agent' AND EXISTS (SELECT 1 FROM order_commissions c WHERE c.order_id = o.id)))))
ORDER BY o.id;
```

- 第 10 节第 5 项“统一未结算守卫占用”、第 6 项“直客提成与线下付款核对台账”继续用于第五轮盘点；进入月结（含草稿）、差额、BD reviewed/confirmed 或 BD 调整的订单仍被全部入口阻断。
- 迁移后核对约束定义（只读）：

```bash
docker compose exec -T postgres sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = '"'"'order_lifecycle_snapshots_reason_code_check'"'"';"'
```

应包含 `duplicate`/`misentry`/`test`/`wrong_link`/`no_arrival`/`customer_cancel`/`customer_request`/`other` 且保留 `reason_code IS NULL`。盘点结果交业务/财务确认：无到院历史单清单、将被新校验阻断的完成单与待完成/已取消单、直客提成发放台账；对阻断项按“先更正或人工核查”处理，不要删数据或改表绕过，也不要在目标环境直接执行 `down()` 试回滚。

## 13. 第五轮发布、验收与回退（2026-12-24）

- **当前状态（2026-12-25 更新）**：本机实现、完整门禁与浏览器验收已完成；**本机开发库 `gn_system` 已执行 `php artisan migrate` 并显示 `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes` 为 `Ran`（batch 38）**；本机完整门禁（`ci:check`：docs 61 Markdown/16 ADRs、Pint 751 files、PHPStan 606/606 0 errors、ModuleBoundary 1 passed、PHPUnit **960 passed/17,877 assertions** 565.53s；`npm run build`：597 modules，`BUILD_EXIT=0`，`✓ built in 52.82s`）、浏览器验收（12 张截图，只读 45/45、写流程 37/38、服务层 16/16、最终探针 5/5；0 console error/失败请求/HTTP>=400；1 项写流程差异为验收脚本误断言，代理单首次完成不生成术后提醒属既有设计）均已通过，证据与记录见[项目状态](../project-status.md)顶部。**本轮已推送并更新既有 PR #88（不新建 PR）：PR #88 open、未合并、mergeable=true（base `develop`；首次推送时 updated 2026-12-25T02:22:31Z，此后 head 随修复提交前移）；首次推送 head 为 `f6ab0cf58e4c848102f799a6f1ccb3c122da5983`（`d27ef02` + `8e18b38` + `f6ab0cf`），依赖修复提交 `b8d5020` 已推送，测试修复提交（`tests/Feature/OrderManagementTest.php` + 文档）本次推送后 head 继续前移（最新 head/PR 状态以 PR #88 为准）；push 时 pre-push hook 已运行并通过（两次全量门禁/构建；`Local CI checks passed.`；PHPUnit 960 passed/17,877 assertions 562.08s；npm build 597 modules 55.60s）。**CI 两轮失败均已定位并修复**：**run 1 [51708784095](https://github.com/Moh114514/GN-System/actions/runs/51708784095)（head `f6ab0cf`）结论 failure**：`production-images` success；`ci` job 在 step 13 `Audit PHP dependencies` 失败、step 15 `Run CI Checks` skipped；原因非代码/测试失败，而是新披露安全公告 `spomky-labs/pki-framework` 1.6.4（PKSA-5fcg-ymjr-sx1z / GHSA-p4fv-3wh4-fgcj，affected `>=1.6.2,<1.6.5`；经 laravel/passkeys→web-auth/webauthn-lib→web-auth/cose-lib 传递，为上次成功 run 51331755489 后新发）；**修复 1（依赖，已生效）**：定向更新锁文件 `spomky-labs/pki-framework` 1.6.4 → 1.7.0（仅 `composer.lock` 1 个包；无 `composer.json` 变更；0 installs/1 update，无新增包；`composer audit` → `No security vulnerability advisories found.`；`SecurityTest`/`AuthenticationTest`/`TwoFactorChallengeTest` 13 passed/40 assertions），随提交 `b8d5020` 推送，并在 run 2 的 `Audit PHP dependencies` step 验证通过。**run 2 [51713543585](https://github.com/Moh114514/GN-System/actions/runs/51713543585)（head `b8d5020`，2026-12-25T03:19Z 完成）结论 failure**：`production-images` success；`ci` step 13 `Audit PHP dependencies` success；但 step 15 `Run CI Checks` failure：**958 passed / 17,860 assertions，2 failed 均在 `OrderManagementTest`**（`admin can cancel soft delete restore and reopen pending order`、`non admin cannot read recycle bin or deleted order detail`）；根因：这两个重写的旧 UI 用例依赖 `deleteOrder` 新入口但未显式设置生命周期开关，本机 `.env` 为 true 而 CI `.env.testing` 默认 false，`delete_with_effects` 被开关隐藏→未删除；**属测试环境假设问题，不是产品回归**；**修复 2（测试）**：在 `tests/Feature/OrderManagementTest.php` 这两个方法内显式 `config(['order_lifecycle.recovery_enabled'=>true,'order_lifecycle.combined_actions_enabled'=>true]);`，已用 `ORDER_LIFECYCLE_RECOVERY_ENABLED=false ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false` 定向复跑 → **2 passed / 27 assertions**；测试修复已随本次提交推送（提交 hash 以 `git log` 为准），pre-push hook 会再次运行全量门禁与构建；**最新 CI 结果以 PR #88 最新运行/lead 最终交付说明为准，不预写新 run 已通过**。**UAT 与 Production 均未执行迁移、未部署、未操作、未验收；`feature/order-lifecycle-date-consistency` 未合入 `develop`/`main`、未创建 RC。**
- **变更范围**：新增 migration `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes.php`；新增 `OrderReasonPolicy` 与原因码扩展；订单详情标题右侧入口+按需弹窗+更多操作/删除独立确认+已删除恢复；回退/作废/删除无到院要求（恢复/重确认仍要求真实到院与凭证）；删除完成态统一回退前校验、待完成/已取消删除补保护；查询按需加载/请求内缓存；中韩新增原因与 UI 文案。**无新增环境变量、权限键、依赖或缓存键**；沿用两个生命周期开关（默认 `false`）与阶段 0→1→2。决策与边界见 [ADR-0016](../adr/0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)。
- **发布步骤（UAT/Production 分别执行；三环境互不替代）**：
  1. 确认目标环境（UAT `/srv/gn-system` / `gn_system_uat`；Production `/srv/gn-system/production` / 生产库）与发布标签；备份数据库与私有文件并验证可还原；记录当前 `RELEASE_TAG`、镜像 digest、`migrate:status`、`releases/current` 与三个健康接口结果。
  2. 按第 12 节完成只读盘点；对无到院历史单、新校验会阻断的完成单/待完成/已取消单、直客提成发放台账逐项交业务/财务确认并记录处理口径（先更正/补凭据/人工核查，不删数据、不改表）。
  3. 按标准不可变 RC 流程部署同一提交的 app/web 镜像；由发布流程执行 `php artisan migrate`（**新迁移必须在写入新原因码之前执行；当前迁移仅扩 CHECK，旧代码与新约束兼容**）；部署后核对 `migrate:status` 中 `2026_12_24_000100_extend_order_lifecycle_snapshot_reason_codes` 为 `Ran`，并按第 12 节只读核对约束定义；执行/确认 `optimize:clear`、`queue:restart`；确认两个生命周期开关仍为 `false`；三个严格 TLS 健康接口 200、queue/scheduler 正常。
  4. 阶段 1：按第 5 节开启 `ORDER_LIFECYCLE_RECOVERY_ENABLED`（重建 app/queue/scheduler），验收待完成→已完成（首次完成无原因/补录到院需说明/复用已有预约日期凭证）、已完成→待完成、已取消→已完成一步完成、恢复原完成状态（含硬阻断引导）；阶段 2：开启 `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED`，验收作废、任意状态删除（含更多操作+独立确认弹窗取消无写入）与已删除恢复。每阶段至少观察一个调度周期并记录操作人/时间/环境/开关值。
  5. 按第 6 节 21–30 逐项验收并留存证据；重点覆盖原因矩阵/说明必填、`#340` 类无到院历史单作废/回退/删除及恢复边界、锁定订单任意入口拒绝、取消弹窗无写入、幂等与版本、查询性能观察、迁移与 `down()` 保护。**UAT 通过后再按同一提交/镜像 digest 晋级 Production，并重复必要验收；不得把本机结果写成 UAT/生产已验证。**
- **证据记录**：每项验收记录：环境、日期时间（Asia/Shanghai）、操作人与角色、订单号、操作前状态、目标动作、原因码/说明、页面/弹窗截图文件名、审计事件与 `operation_id`/快照 ID、提成/提醒/预约/客户变化、结果与差异、复核人。本机开发库演练截图保存在未跟踪目录 `docs/manuals/round5-screenshots/`（**不随仓库提交**，不代表 UAT/生产验收），详细记录见未跟踪 `.codex-temp-php/round5-browser/acceptance-report.md`（**不提交**）；截至本机演练已产出：`01-order-detail-initial.png`、`02-status-modal-empty.png`、`03-status-modal-rollback.png`、`03b-status-modal-pending-rollback.png`、`04-status-modal-other-required.png`、`05-more-actions-menu.png`、`06-delete-modal.png`、`07-locked-order.png`、`07b-locked-bd-order.png`、`08-void-success.png`、`09-deleted-restore.png`、`09b-deleted-restore-modal.png`（以验收任务最终清单为准，见[项目状态](../project-status.md)顶部）。UAT/Production 截图与导出证据由管理员保存在该环境受控验收/发布记录位置并在记录中登记文件名，仓库文档只记录脱敏结论与差异，不提交真实客户、订单、凭证或账号信息。
- **验收清单入口**：第 6 节 21–30；每项通过/未通过/差异均需明确填写，不得以“本机通过”代替目标环境验收。
- **回退/止损**：见第 7 节“第五轮回退/止损补充”。优先关闭开关并重建容器；代码/镜像回退前确认无依赖新原因码/无到院撤销/新入口的在途业务，保留新码快照与审计数据；存在新原因码历史时禁止自动 `migrate:rollback`，恢复旧版本需已验证备份或向前修复；任何情况下都不删除快照/审计/提成/结算/BD 历史或用 SQL 代替正常入口。

## 14. 第六轮发布、验收与回退（2026-12-25）

- **当前状态**：本机分支完成实现与定向回归；完整门禁/构建/提交/CI 状态以[项目状态](../project-status.md)顶部第六轮小节为准；**UAT/Production 未操作、未部署、未迁移、未验收**。本轮无新增 migration、环境变量、权限键或依赖，默认开关值不变；不需要在目标环境新增迁移步骤。
- **变更范围**：统一删除弹窗按开关解析动作（阶段 0/1 已取消订单走旧 `soft_delete`，阶段 2 走 `delete_with_effects`，非标准 `false/true` 禁止删除已完成）；旧 `soft_delete` 与组合删除共享已取消/待完成提成异常与金额明细一致性保护（`DatabaseOrderLifecycleGateway::softDelete()` 写入前复用评估器）；`replayFor()`/`persistOperation()` 按入口限定落库动作并校验操作人/订单/摘要/重放权限，跨动作复用 `requestId` 冲突；原因摘要使用归一化说明，切换 `zh_CN`/`ko_KR` 重试同请求成功重放并兼容历史标准标签摘要；评估器摘要与面板/删除/恢复返回 `direct_commission_affected`，直客提示覆盖状态/删除/删除后恢复弹窗与 `OrderEdit`，不涉及提成变化不显示；`.env.testing.example` 与本地 `.env.testing` 显式关闭两开关。详细决策见 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md)。
- **发布步骤（UAT/Production 分别执行）**：
  1. 确认环境（UAT `/srv/gn-system` / `gn_system_uat`；Production `/srv/gn-system/production` / 生产库）、发布标签与当前开关阶段；备份数据库与私有文件并验证可还原（第六轮无新 migration，沿用既有备份流程）。
  2. 按标准不可变 RC 流程部署同一提交的 app/web 镜像（本轮无依赖/前端构建配置变更，但仍按标准流程构建并晋级同一 digest）；部署后核对 `migrate:status`、三个健康接口与 `RELEASE_TAG`。
  3. 在阶段 0（`false/false`）和已有阶段 1/2 下分别按第 6 节 31–34 项验收：默认开关旧删除能力与恢复、旧软删除财务保护一致性、跨动作/跨语言幂等、直客提示覆盖与测试环境开关。
  4. 观察本机与目标环境的报表/看板与现有生命周期功能无回归；本轮不改变 `occurred_on` 统计、历史 `completed_at`、结算/BD/提成事实或看板缓存 `v14`。
- **证据记录**：每项记录环境、时间（Asia/Shanghai）、操作人/角色、订单号、操作前状态、目标动作/原因码/说明、弹窗/页面截图、`operation_id`/快照/审计核对、结果与差异、复核人；不得把本机结果写成目标环境已验收。
- **回退/止损**：无新 migration/配置键可回退；优先把两个开关恢复所需阶段并重建 app/queue/scheduler，或按标准流程回退 app/web 镜像到上一验证版本（保留本轮产生的操作行/审计/快照/提成数据，不删除历史或用 SQL 绕过正常入口）。存在新原因码快照时仍遵守第 13 节禁止自动 `migrate:rollback` 的限制。

## 15. 第七轮发布、验收与回退（2026-12-26）

- **当前状态**：本机分支完成实现与定向/完整验证；完整门禁、构建、浏览器与视觉验收、提交/CI 状态以[项目状态](../project-status.md)顶部第七轮小节为准；**UAT/Production 未操作、未部署、未迁移、未验收**。本轮为缺陷修复，**无新增 ADR、migration、环境变量、权限键或依赖**，无需新增迁移或环境配置步骤；沿用阶段 0→1→2 与既有发布流程。
- **变更范围**：Livewire 旧页面（旧 `orderDetails`/`expectedVersion`/`requestId`）对删除、状态变更（取消/重开/回退/作废/重新确认/恢复完成）、恢复订单与恢复原完成状态的合法重试在面板预检前识别已记录操作并直达网关幂等重放；`deletePanel()`/`restorePanel()` 对已删除或状态变化安全化（`withTrashed`、`trashed`/`state_changed` 标记、不再 404）；订单已被其他页面/用户删除或状态已变化、删除后恢复再收到旧删除请求、新 `requestId` 重复删除等场景清理旧弹窗/临时输入、刷新或跳转订单中心并提示 `orders.detail.state_changed_refresh_required`（中韩成对），旧页面 `render()` 显示 `data-test="state-changed-notice"` 并隐藏过期入口；状态重放按 `REPLAY_ACTION_MAP` 的 `action`+`target` 校验目标并优先识别历史请求，目标/动作/载荷冲突返回 `idempotency_conflict`，网关首次完成无原因历史重放在回退后仍可识别；`OrderEdit` 删除收费明细后立即刷新直客提示与代理商提成预览；网关合法重放不再触发额外报表缓存版本失效。详细决策/边界见 [ADR-0017](../adr/0017-order-lifecycle-round-six-compatibility-and-consistency.md) 第七轮补充与[生命周期与恢复](../modules/order-lifecycle-recovery.md)第七轮小节。
- **发布步骤（UAT/Production 分别执行）**：
  1. 确认环境（UAT `/srv/gn-system` / `gn_system_uat`；Production `/srv/gn-system/production` / 生产库）、发布标签与当前开关阶段；按既有流程备份数据库与私有文件并验证可还原（本轮无新 migration）。
  2. 按标准不可变 RC 流程部署同一提交的 app/web 镜像；部署后核对 `migrate:status`、三个健康接口与 `RELEASE_TAG`。
  3. 在阶段 0（`false/false`）验证默认软删除及其旧页面重试；在阶段 1/2 已有能力下验证组合删除重试、两个页面同时操作同一订单、删除后旧页面提交、删除后恢复订单再重试、状态弹窗与恢复原完成弹窗旧页面重试；在编辑页验证直客/代理商删除收费明细后的财务预览、恢复金额后提示消失、仅改备注无提示；检查浏览器控制台与网络请求无异常。
  4. 观察现有订单中心、月结、BD、报表与看板无回归；本轮不改变 `occurred_on` 统计、历史 `completed_at`、结算/BD/提成事实或看板缓存 `v14`。
- **验收清单**：第 6 节补充项 35–38（旧页面删除/状态/恢复重试与状态变化提示；状态重放目标校验与后续流转后重放；编辑页删除明细/金额恢复财务预览；无回收站权限/失权/新请求号/不存在或无权访问边界）。每项记录环境、时间、操作人/角色、订单号、请求号/版本、操作前后状态、页面提示/截图、快照/审计/提成/提醒/预约/报表缓存版本核对、结果与差异。
- **回退/止损**：无新 migration/配置键可回退；优先按当前阶段恢复两个开关并重建 app/queue/scheduler，或按标准流程回退 app/web 镜像到上一验证版本；不得删除历史快照/审计/提成数据或用 SQL 绕过正常入口；存在新原因码快照时仍遵守第 13 节限制。
- **已知限制（R7-06）**：`OrderReasonPolicy::hashText()` 会把用户手动填写的标准原因标签与空说明摘要归一相同，影响低，本轮不修改历史快照/摘要格式或新增字段；目标环境验收时记录该限制，不据此阻断正常业务。

#### 第六轮补充验收（续，第七轮新增）

35. **第七轮 1：旧页面删除/状态/恢复合法重试与状态变化提示**：在两个标签页/用户先后打开同一订单详情（或模拟旧页面快照），A 删除/取消/重开/回退/作废/确认完成/恢复订单/恢复原完成后，B 以原 `requestId`、原 `expectedVersion`、原载荷再次提交：不得出现 404，不得重复生成快照/审计/提成/提醒/预约/证据或额外失效报表缓存版本，页面刷新/跳转后展示数据库最新状态；同 `requestId` 改原因/说明/目标/载荷返回 `idempotency_conflict` 且无写入；B 使用新 `requestId` 或订单已被其他用户删除时提示“订单已被删除或状态已变化，请刷新后查看最新订单信息。”并清理旧弹窗/临时输入；删除后恢复订单再收到旧删除请求不得再次删除；删除成功但操作人无回收站查看权限时跳转订单中心；操作人失去删除权限后旧页面重放被拒绝；不存在/无权访问订单保留 404/403。
36. **第七轮 2：状态重放目标与后续流转**：取消 R1→重开 R2 后用 R1 改目标为 pending → `idempotency_conflict`；用原始取消 R1（target cancelled）重放 → 不再次取消、保持 pending；首次完成 R1（无原因）→回退 R2→重放 R1 → 不重复完成、保持回退后状态；回退/重新确认/作废/恢复完成后重放对应原始请求不覆盖后续流转结果；相同目标不同动作/不同操作人/不同载荷复用请求 ID 冲突；中韩切换重放成功且无额外写入。
37. **第七轮 3：编辑页删除收费明细财务预览**：直客已完成订单删除非零金额明细后立即显示 `direct-payment-gap-hint`；把剩余明细金额改回原订单总金额且消费日期未变时提示消失；代理商已完成订单删除明细后预计提成/差额即时刷新且不显示直客提示；删除零金额明细无错误提示；仅改备注不触发财务变化提示；连续删除多条明细每次预览正确；只剩一条时不能删除；删除后取消/不保存数据库订单、明细、提成、审计、快照均无变化。页面不新增无关查询。
38. **第七轮 4：控制台/网络与视觉检查**：上述浏览器流程中控制台无 JS 错误、无失败请求、无 HTTP≥400（预期验证性拒绝除外）；检查旧页面状态变化提示（`data-test="state-changed-notice"`）、删除弹窗关闭/刷新、直客提示与代理预览布局无重叠/截断；保留脱敏截图与记录，不提交真实客户数据。
