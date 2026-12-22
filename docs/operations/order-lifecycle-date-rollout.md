# 订单日期口径与生命周期恢复上线手册（UAT/Production）

本文给出 2026-12-22 变更在目标环境的上线、分阶段启用、只读核查与回退步骤。
**当前状态：仅在本机开发环境完成实现和本地门禁；UAT 与 Production 均未部署、未验收。** 目标环境操作必须由管理员按标准发布流程执行，不能把本机结果表述为目标环境已验证。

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

## 7. 回退、恢复与禁止事项

- **优先关闭开关**：将两个开关设为 `false` 并重建 app/queue/scheduler，可立即停止新动作入口；旧动作与报表仍可用。
- **代码/镜像回退**：仅在尚未产生无法兼容的数据时按发布手册切回旧标签。旧镜像不读取 `order_lifecycle_snapshots`，新增列/表通常不影响旧代码，但旧镜像不会执行新报表口径，也不会识别新审计事件；旧镜像下已消费快照的恢复将不可见。回退前必须先确认没有依赖新快照的业务恢复需求，并保留数据库备份。
- **migration 回滚**：`000100` 在存在任何操作记录时拒绝回滚；`000200` 的 `down()` 只删除唯一索引。不要为了回滚迁移而删除操作/审计/提成数据。需要回到迁移前状态时，使用已验证备份恢复数据库并匹配旧镜像，而非手工删表。
- **恢复演练**：备份必须验证可还原；仅 `pg_dump` 成功不等于可恢复。UAT 至少演练一次备份恢复或由管理员确认既有恢复流程。
- **禁止**：直接改生产业务表、清空/重建数据库、删除既有账单或提成历史、关闭财务守卫、用 SQL 代替正常动作入口做存量恢复。

## 8. 环境差异与未验证项

- 本机开发环境为 Docker Compose 本地卷；UAT/Production 使用独立目录、Compose 项目、`.env`、卷、持久化目录、证书和发布台账，必须分别执行备份、迁移、开关和验收。
- 本机仅验证了测试库 `gn_system_test` 上的自动化测试与本地构建；以下均未在目标环境验证：真实 Redis 持久化下的缓存版本/序列化、真实历史 `completed_at` 分布与查询性能、UAT 业务数据上的恢复分类、并发月结/BD 锁定、队列/调度在开关切换后的行为、生产备份恢复演练。
- 已知残余风险（详见[生命周期文档](../modules/order-lifecycle-recovery.md)与 [ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)）：BD 跨季度更正新归属仍依赖后续生成且多 confirmed/已有调整需人工核对、直客无付款/结算锁定、已存在引用的历史导入批次需人工解除后才能回滚、应用层 advisory lock 仅覆盖同一 PostgreSQL 实例且不替代行锁/唯一约束、P2 指定原单回传未实现、存量恢复写操作未自动执行。
- 第三轮并发/回滚保护的真实多实例部署、真实 Redis 故障切换、真实历史数据上的锁等待/超时和 UAT/Production 既有多 confirmed 来源、已付款导入账单盘点均未在目标环境验证；上线前按第 9 节只读核对，并在 UAT 按第 6 节第 9–12 项验收。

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
