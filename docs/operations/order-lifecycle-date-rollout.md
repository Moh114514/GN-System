# 订单日期口径与生命周期恢复上线手册（UAT/Production）

本文给出 2026-12-22/23 变更在目标环境的上线、分阶段启用、只读核查与回退步骤。
**当前状态：本机实现与完整本地门禁已通过（第四轮 `ci:check` exit 0：916 passed/10,702 assertions；`npm run build` exit 0：597 modules；详见[项目状态](../project-status.md)顶部）；
UAT 与 Production 均未部署、未迁移、未验收。** 目标环境操作必须由管理员按标准发布流程执行，不能把本机结果表述为目标环境已验证。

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

13. **六方向统一入口与动作权限**：订单详情页统一“更改订单状态”面板覆盖六个方向（待完成↔已完成↔已取消两两转换），按服务端可用性/阻断原因展示并可完成；未选择目标时旧动作按钮保留兼容、选择目标后旧按钮区隐藏；`cancelled → completed` 按历史三类自动选路径、不暴露 `pending` 中间态、只推进一次版本；旧动作接口/`changeStatus` 与面板走同一服务/守卫，不能绕过；同状态/未删除范围外的请求被拒绝。权限验收：首次确认（无快照）只要求 `orders.complete`；有快照重新确认/快照恢复要求 `orders.restore_completion`（**重新确认不要求 `orders.complete`**）；来自 `cancelled` 的完成路径均追加 `orders.reopen`；重新确认财务字段变化加 `orders.correct`、缺/补凭证加 `order_evidence.upload`。
14. **严格未结算守卫**：对存在草稿月结明细（`draft`）、任意状态 `settlement_items`、`settlement_adjustments`、BD `reviewed/confirmed` 明细或 BD 调整的订单，六个方向及删除/恢复全部被阻断，返回 `order_in_settlement`/`bd_locked` 且订单、提成、结算、BD、提醒、快照均无变化；先取消/重开再完成、取消→完成、待完成完成等路径同样阻断；超级管理员不能绕过；`forbidden` 不泄露财务摘要；关闭开关不关闭守卫。
15. **回退前可恢复性**：对缺少有效到院、首次登记时间不可解释、直客无/多条 `active` 或费率/金额/负责人/规则不一致、代理缺少提成或规则/金额不一致、订单金额与明细合计不一致的已完成订单，回退/作废被对应 blocker 阻断且不写快照、不清理；补齐到院/资料后成功；快照保留原首次登记时间、原费率、原负责人、原消费日/金额/明细；直客旧 `voided` 与新 `active` 可追溯、不产生重复 `active`。
16. **历史三类与只读核查**：从未完成订单的 `cancelled → completed` 走首次确认；有未消费快照走恢复/重新确认并保留原事实；仅历史审计无快照旧回退以 `legacy_completion_manual_review` 阻断，提示 `orders:inspect-recovery --order=<ID>`；抽查 inspector 输出 A/B/C 分类与候选事实且命令只读（不写表/缓存/文件）；未自动恢复存量旧回退，未用当前日期/费率/客户档案 `arrived_at` 覆盖。
17. **无预约历史订单到院关联**：对缺有效到院关联的历史订单，候选只匹配同客户/同机构/到院或完成且 `arrived_at` 非空、消费日非空时上海自然日到院日=消费日；唯一候选自动带入并确认、多候选必须显式单选、无候选由有权限人员提交真实到院时间补录并关联：优先写入当前关联或唯一一条同客户/同机构、`arrived/completed` 且缺 `arrived_at` 的既有预约；无可用既有记录（无记录或多条缺时间记录无法唯一确定）时**新建 `status=arrived` 预约**（同客户/同机构，`arrived_at`/`scheduled_at`=真实到院时间上海墙钟，`owner` 取订单负责人/操作人，`notes`=原因）并关联——无记录/多条缺时间记录不再以 `appointment_not_found` 拒绝，仅显式 `appointmentId` 无效/不匹配才拒绝；已有到院时间永不覆盖；未来时间、到院日与消费日不一致、用客户档案最新 `arrived_at` 猜测均被拒绝；既有预约补录/关联写 `appointment_associated`、新建预约补录写 `appointment_backfilled` 审计；关联/补录与动作同事务、不推进 `orders.updated_at`，失败回滚（新建预约一并回滚）；新订单登记/首次完成仍要求有效预约与到院日=消费日。
18. **直客付款缺口与最小保护**：财务按第 10 节 SQL 台账逐笔核对直客 `active`/`voided` 提成是否已线下发放并留记录；统一状态面板顶部对直客订单显示 `data-test="status-direct-warning"` 与 `orders.detail.direct_payment_gap_title/hint`（zh/ko：系统无法判断是否已线下发放、先与财务确认、旧记录置 `voided`/恢复按原快照重建 `active`、已发放需人工追回或核对，UI 测试断言；旧 `action-preview`/`OrderEdit` 未显示同一提示列为残余/后续）；回退/作废保留快照并把旧提成置 `voided`，恢复新增 `active`，没有物理删除/多条 `active`；操作者、原因码/原因、IP、前后状态和关联事实进入审计；验收记录明确“完整直客付款状态机/对账未实现，另立 ADR”。
19. **权限方案 A 与快捷组合**：角色权限页在“未结算订单状态管理”下分别勾选/取消“线下订单（offline）”“直客订单（direct）”（`toggleStatusCombo`），只批量加入/移除该 prefix 五个权限（取消同时清理其 scope 草稿），不改变其它权限；已选键允许内保留原 scope、其余复用同 prefix 订单 scope（如 `group` 不被改成 `own`、`own` 不被扩大为 `group`/`organization_read`），无则加最低允许范围（优先 `own`）；仅当前账号可编辑范围覆盖全部五键时启用、否则禁用并提示；预览/保存/高风险校验/审计正常，非管理员不可操作；中韩界面无 raw key；授权后开关关闭仍被拒、授权不自动开启开关。角色权限组合只授予五个键；动作路径权限按第 13 项核对（重新确认不要求 `orders.complete`）。
20. **回归与门禁（本机已通过）**：第四轮新增 `OrderStatusTransitionTest` 23/482、`OrderStatusTransitionUiTest` 7/91、`RolePermissionStatusComboTest` 11/304；3 个旧测试夹具/断言调整后回归通过；`OrderDetailActionsTest` 11/426、`OrderLifecycleAccessTest` 3、`OrderRecoveryTest` 9、`OrderRecoveryInspectorTest` 4、`OrderAppointmentConcurrencyTest` 2、`OrderSettlementConcurrencyTest` 2、`RolePermissionSelectionTest` 等 53 项回归通过；完整 `composer ci:check` exit 0（624.73s：docs 59/15、Pint 745 files、PHPStan 604/604 0 errors、PHPUnit 916 passed/10,702 assertions、ModuleBoundary 1）与 `npm run build` exit 0（597 modules）。详细记录与失败基线复现见[项目状态](../project-status.md)顶部与 [ADR-0015](../adr/0015-unsettled-order-status-transition.md) 验证节。**本机结果不等于 UAT/Production 已验证；UAT 按 13–19 逐项记录证据与差异。**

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

## 8. 环境差异与未验证项

- 本机开发环境为 Docker Compose 本地卷；UAT/Production 使用独立目录、Compose 项目、`.env`、卷、持久化目录、证书和发布台账，必须分别执行备份、迁移、开关和验收。
- 本机仅验证了测试库 `gn_system_test` 上的自动化测试与本地构建；以下均未在目标环境验证：真实 Redis 持久化下的缓存版本/序列化、真实历史 `completed_at` 分布与查询性能、UAT 业务数据上的恢复分类、并发月结/BD 锁定、队列/调度在开关切换后的行为、生产备份恢复演练。
- 已知残余风险（详见[生命周期文档](../modules/order-lifecycle-recovery.md)与 [ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)）：BD 跨季度更正新归属仍依赖后续生成且多 confirmed/已有调整需人工核对、直客无付款/结算锁定、已存在引用的历史导入批次需人工解除后才能回滚、应用层 advisory lock 仅覆盖同一 PostgreSQL 实例且不替代行锁/唯一约束、P2 指定原单回传未实现、存量恢复写操作未自动执行。
- 第三轮并发/回滚保护的真实多实例部署、真实 Redis 故障切换、真实历史数据上的锁等待/超时和 UAT/Production 既有多 confirmed 来源、已付款导入账单盘点均未在目标环境验证；上线前按第 9 节只读核对，并在 UAT 按第 6 节第 9–12 项验收。
- 第四轮（2026-12-23）仍**无新增 migration/环境变量/依赖/权限键**；**本机实现与完整门禁已通过**（`ci:check` exit 0：916 passed/10,702 assertions；`npm run build` exit 0：597 modules；详见[项目状态](../project-status.md)顶部）。以下均未在 UAT/Production 验证：六方向统一入口与中韩文案、角色权限页快捷组合的预览/保存/高风险确认、旧角色权限与 scope 兼容、真实历史数据上的三类完成事实分类、无预约候选/补录审计、草稿月结/BD 占用阻断覆盖全部方向、直客线下发放核对的执行质量、目标环境回归与备份恢复。
- 第四轮已知限制：直客无完整付款/结算锁定模型，系统无法知道提成是否已线下发放，本轮只提供快照/`voided`/`active`/审计/高风险权限/统一面板提示/只读盘点等最小保护（完整付款状态机与对账需后续 ADR）；旧 `action-preview`/`OrderEdit` 未显示同一提示（后续统一或引导使用统一面板）；旧审计无快照回退只能人工核查，不自动恢复；无候选到院补录依赖有权限人员提供真实到院时间与原因，可能新建 `arrived` 预约并写 `appointment_backfilled` 审计；`delete_with_effects` 删除已完成不在回退前可恢复性前置校验范围（仅回退/作废），恢复阶段仍按快照完整性/人工核查失败关闭；BD 跨季度更正既有限制继续存在。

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
