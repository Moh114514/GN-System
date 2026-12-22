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

## 7. 回退、恢复与禁止事项

- **优先关闭开关**：将两个开关设为 `false` 并重建 app/queue/scheduler，可立即停止新动作入口；旧动作与报表仍可用。
- **代码/镜像回退**：仅在尚未产生无法兼容的数据时按发布手册切回旧标签。旧镜像不读取 `order_lifecycle_snapshots`，新增列/表通常不影响旧代码，但旧镜像不会执行新报表口径，也不会识别新审计事件；旧镜像下已消费快照的恢复将不可见。回退前必须先确认没有依赖新快照的业务恢复需求，并保留数据库备份。
- **migration 回滚**：`000100` 在存在任何操作记录时拒绝回滚；`000200` 的 `down()` 只删除唯一索引。不要为了回滚迁移而删除操作/审计/提成数据。需要回到迁移前状态时，使用已验证备份恢复数据库并匹配旧镜像，而非手工删表。
- **恢复演练**：备份必须验证可还原；仅 `pg_dump` 成功不等于可恢复。UAT 至少演练一次备份恢复或由管理员确认既有恢复流程。
- **禁止**：直接改生产业务表、清空/重建数据库、删除既有账单或提成历史、关闭财务守卫、用 SQL 代替正常动作入口做存量恢复。

## 8. 环境差异与未验证项

- 本机开发环境为 Docker Compose 本地卷；UAT/Production 使用独立目录、Compose 项目、`.env`、卷、持久化目录、证书和发布台账，必须分别执行备份、迁移、开关和验收。
- 本机仅验证了测试库 `gn_system_test` 上的自动化测试与本地构建；以下均未在目标环境验证：真实 Redis 持久化下的缓存版本/序列化、真实历史 `completed_at` 分布与查询性能、UAT 业务数据上的恢复分类、并发月结/BD 锁定、队列/调度在开关切换后的行为、生产备份恢复演练。
- 已知残余风险（详见[生命周期文档](../modules/order-lifecycle-recovery.md)）：BD 跨季度更正既有缺口、直客无付款/结算锁定、导入批次回滚历史已付款账单缺口、月结生成与回退并发锁未重构、P2 指定原单回传未实现、存量恢复写操作未自动执行。
