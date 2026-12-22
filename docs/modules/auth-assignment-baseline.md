# 权限与业务归属 V2.0 · S0 核验基线

核验日：2026-12-12。被核验代码：`feature/crm-optimization-plan` 的 `33a12b746560b2439e69bba4ff0ecc3ea53db8e8`。以下记录区分代码、开发库和待确认的业务规则。新增诊断不属于该 SHA；不改变任何授权、归属或历史数据。V2.0 是评审稿，[ADR-0012](../adr/0012-scoped-rbac-and-system-execution.md) 仍为 Proposed。

> 2026-12-22 更新：订单生命周期新增 `offline.orders.complete`、`offline.orders.restore_completion`、`direct.orders.complete`、
> `direct.orders.restore_completion` 四个高风险权限键，当前权限目录为 194 键（普通 105、敏感 17、高风险 72）；普通角色初始模板未批量授予，
> 超级管理员按系统身份拥有全部权限。下文 190 键及模板键数是 2026-12-12 的核验记录，不是当前总数。

## 复核方法

开发 Compose 示例；在目标环境须先核对版本、环境、数据库、迁移和业务时钟，不能照搬开发命令。

```bash
docker compose exec -T app php artisan app:permission-baseline
docker compose exec -T app php artisan app:permission-baseline --summary --stored
docker compose exec -T app php artisan app:business-group-diagnostics
```

- 第一条从 [PermissionCatalog](../../app/Modules/Auth/Application/Services/PermissionCatalog.php)、[初始模板](../../app/Modules/Auth/Application/Services/LegacyPermissionTemplates.php)和 Laravel 注册路由生成 JSON，不读取授权表。用完整的权限键关联 `catalog`（模块、风险、范围、依赖、系统专用）、`initial_grants`（角色 → 键 → 范围）、`routes`（方法、URI、动作、登录、Auth 模块其他中间件和权限组）。`--summary` 省略这三张明细。`permission_groups` 组内任选其一，组间全部通过。未注册的入口键、无效初始授权返回 1。
- 路由只收录展开分组和排除项后含 `Authenticate` 或 `EnsurePermission` 的入口，包含框架注册路由。环境开关和路由缓存可能影响数量。空权限组不等于公开；没有直接引用的键也可能由组件、服务或任务检查。目录和路由不能证明对象级授权、字段过滤或队列重验正确。
- `--stored` 额外读取三个预置业务角色。`added`、`removed`、`changed_scopes` 相对代码初始模板，顺序不算差异；合法差异供人工核对，不报错、不回填。缺失、非预置、已停用或已软删的模板，以及未知键、系统专用键、空或非法范围返回 1。非法授权只计数，不打印库内未知键。未检查自定义角色、个人覆盖、委托或具体员工的权限；单个角色缺少依赖时，还需结合该员工其他授权判断。
- 归属命令在独立 PostgreSQL 只读、可重复读事务内取一次 `BusinessClock`。`future` 只计开始日晚于业务日的未撤销记录，不单独阻断；`anomalies` 任一非零返回 1。检查未撤销成员、岗位、代理商归属三类的倒置日期、重叠、停用组当前/未来残留，另查同组 BD 重叠、岗位超出父期间及已撤销父记录仍有未撤销岗位，共 12 类。按员工、同一成员同一岗位、代理商及同组 BD 分区，以开始日和 ID 排序，每个与之前区间重叠的后续记录计一次。不同类别可以命中同一行，不能相加当作人数。无岗位本身不是异常。
- 两项数据库检查仅供未登录的控制台运行。`errors.stored_comparison_failed` 或 `errors.scan_failed` 表示核验未完成（退出 1），不是零异常。先排查执行身份、连接、迁移和读取权限。只保留受控的脱敏结果，不公开内部入口清单；查明原因并审批后才可另行纠正。大库需先在隔离副本评估窗口排序开销。

**本机结果**：PostgreSQL 16.15 开发库已有 2026-11-13 两项和 2026-12-10 归属撤销迁移，`migrate:status --pending` 无待执行项。本次未执行开发库迁移。190 键（普通 105、敏感 17、高风险 68）；上述口径下 81 条路由，55 条直接用权限中间件，共 69 个不同键，未知键和无效初始授权均为 0。三个预置业务角色均启用且无模板差异。业务日 2026-12-12 的三类未来配置和 12 类异常均为 0。仅代表这次本机读取，未核验 UAT 或 Production。

## 身份和范围矩阵

| 身份或预置角色 | 权限来源 | 初始键数 | 关键范围（不是用户最终授权） |
| --- | --- | ---: | --- |
| `super_admin` | `users.system_role`，已知键特殊判定 | 190 | 不给超管写入模拟范围；仍检查账号状态、环境和业务约束 |
| `operations_director` | 固定代码模板 | 67 | 客户、订单公司级读；配置用 `none`；不默认管理角色 |
| `bd_manager` | 库内业务角色 | 52 | 线下客户、订单及 BD 提成本组；部分敏感下载仅本人 |
| `customer_service` | 库内业务角色 | 42 | `offline.customers.view` 为 `["own","group"]`（本组只读可见、本人优先；修改与敏感仍限本人） |
| `direct_customer_manager` | 库内业务角色 | 45 | 直客、订单及直客提成本人 |

[权限迁移](../../database/migrations/2026_11_13_000100_add_scoped_business_permissions.php)按旧 `users.role` 初始化系统身份和普通角色关系。`business_roles`、`user_business_roles`、`role_permissions(permission_key, scope_keys)` 已存在，不按候选表名重复建表。普通员工合并启用且未软删角色与个人 `grant`，`user_permission_overrides.deny` 优先，恢复继承删除覆盖。固定身份与普通角色互斥；总监不接受个人禁止。新建用户仍有旧角色为空时初始化客服的兼容路径，不能仅凭旧字段判断存量授权。

[解析器](../../app/Modules/Auth/Application/Services/DatabaseAccessContextResolver.php)按业务日加载有效组及代理商；[AccessContext](../../app/Modules/Auth/Application/Data/AccessContext.php)按键合并范围并递归校验依赖。`own` 和 `group` 必须落实到每种资源；`organization_read` 不能机械改成所有操作的 `all`。现行 `none` 表示操作无需行范围，通过权限及依赖检查后不再按对象限制，**不是**方案中无数据的 `none`；不得直接赋给新增行级资源。`team`、`custom` 不是现行存储值。

## 入口、服务与回归定位

左列归纳方案 §3.3/§8.2，权限列是应优先复用的现行键或键族，不表示批准扩权。完整的路由和键映射由命令生成；下表补足中间件之外的主要路径。测试列为 `tests/Feature` 下的回归起点，不是全部用例通过的声明。

| 资源 / 入口 | 当前检查位置 | 复用键及对象口径 | 回归起点 |
| --- | --- | --- | --- |
| 登录、总监、员工与模拟 | `User`、`DatabaseUserManagementGateway`、`UserImpersonationService` | `config.users.*`；系统身份另查，模拟受环境、开关和超管限制 | `ScopedPermissionsTest`、`BusinessGroupsAndRolesTest` |
| 角色、个人覆盖、范围与委托 | `configuration.roles` → `RolePermissions` → `DatabasePermissionManagementGateway` | `auth.roles.view/manage/assign`、`auth.permissions.assign`、`auth.scopes.assign`；`manage` 未拆 CRUD，委托由超管维护 | `PermissionDelegationBoundaryTest`、`PermissionDatabaseConcurrencyTest` |
| 菜单、配置、权限及业务审计 | 侧栏、`EnsureConfigurationAccess`、`DatabaseAuditLogReader` | 配置按 `config.*` 分域；`auth.changes.view` 与 `audit.view` 分开，不能只看导航 | `ConfigurationNavigationTest`、`AuditLogIndexTest` |
| 业务组、岗位、代理商 | `UserManagement` → 配置协调器 → Auth/Agent 网关；`AgentDirectory` | `config.business_groups.*` 管理；`offline.agents.view` 按当前归属或公司读 | `BusinessGroupsAndRolesTest`、`BusinessGroupDiagnosticsTest` |
| 客户、跟进、状态、移交 | `CustomerDirectory`、`CustomerAccessScope`、`CustomerTransferManager` | `direct` / `offline` 下的 `customers.*`、`followups.*`、`customer_status.*`、`transfers.*`；本人看负责人，本组看来源代理商；批量逐对象校验 execute 和 bulk | `CustomerLifecycleTest`、`CustomerTransferAndApprovalTest`、`AccessScopeTest` |
| 订单、预约、凭证和机构回传 | `OrderAccessScope`、`OrderEvidenceFileController`、`InstitutionReturnAccess` | 分渠道 `orders.*`、`appointments.*`、`order_evidence.download` 和 `institutions.returns.*`；订单与可见客户取交集，凭证走客户下载检查 | `OrderManagementTest`、`InstitutionReturnFormTest` |
| 搜索、看板、团队、机构销售 | `GlobalSearch`、`DashboardService`、`TeamOverviewService`、机构销售入口 | `search.global.use`、`dashboard.*`、`offline.team.view`、`institutions.sales.*`；聚合与下钻需分别核对来源范围 | `PermissionSurfaceTest`、`DashboardTest`、`InstitutionMonthlySalesTest` |
| 报表、导出与下载 | `DatabaseReportOrderReader`、`GenerateReportExport`、`ReportExportManager` | `reports.query`、`reports.export.*`；校验发起人、指纹、类型权限及下载清单中订单/客户的当前可见性 | `PhaseSixReportingConfigurationTest` |
| 推广费、月结和更正 | `SettlementReadScope`、`SettlementTaskAuthorization` | `config.agent_commission_rates.manage` 等与 `settlements.*` 分开；按代理商或公司读，手动批次重验快照，自动生成限指定系统操作 | `PhaseFourAgentCommissionTest`、`PhaseFiveSettlementTest` |
| BD 与直客提成 | `BdQuarterlyCommissionService`、`DirectCustomerCommissionReportService` | `bd_commissions.*` 按当前组，`direct.commissions.view` 按本人，另有公司读；历史归属不能用当前组重算 | `BdQuarterlyCommissionTest`、`DirectCustomerOrderCommissionTest` |
| 提醒、导入及后台执行 | `ReminderWorkspace`、`ImportAuthorization`、导入解析任务 | `reminders.*` 按指派人、创建人或可见客户；`imports.historical.*` / `imports.reference.*` 校验批次发起人、操作、预检和快照，维护中心另限超管 | `PhaseFiveReminderTest`、`DataImportAuthorizationTest`、`AsyncPermissionRevocationTest` |

## 归属、快照和迁移风险

- **有效日**：[岗位迁移](../../database/migrations/2026_11_13_000200_add_business_group_membership_roles.php)和[撤销迁移](../../database/migrations/2026_12_10_000100_add_business_group_assignment_cancellation.php)采用 DATE，起止日均有效，结束为空无上界。12 月 10 日交接时旧组最后有效日是 9 日，新组首日是 10 日。GiST 内部已用 `daterange(from, until + 1, '[)')`，不可再次平移；如改存半开区间，须按原有效日集合做一次性转换、重跑及边界核对。成员与岗位不是一张表；不得从业务角色反向重建历史岗位。
- **历史事实**：订单以 `orders.occurred_on` 和 `business_attribution_snapshot` 核对事件当日业务组及 BD，历史保护读取包含软删订单。保留推广费 `order_commissions.rule_snapshot`、`settlements.snapshot`、`settlement_items.rule_snapshot`、`direct_order_commissions.owner_id/rule_snapshot`、`bd_quarterly_commission_items.business_group_id/attribution_snapshot/rule_snapshot`。转组前后按同一订单、账期、币种逐笔核对归属、费率、金额及汇总，不从当前负责人推断旧归属。缺失快照另行预览、审批，诊断不回填。参见 [ADR-0010](../adr/0010-formal-order-facts-and-bd-commission-history.md) 和 [ADR-0011](../adr/0011-order-registration-and-monthly-settlement-closure.md)。
- **授权回归**：在 `33a12b7` 基线，S05 的 `setOverride` 未比较恢复后的范围与委托上限；S06 的角色保存虽加行锁并递增版本，但角色编辑和个人覆盖都没有核对编辑时版本。基线之后的本机修复与专项测试见 [Auth 模块](auth-permissions.md)，不属于该 SHA。模拟路由目前无条件注册，环境限制在服务端，与生产不注册的目标不同。
- **切换与恢复**：在独立副本验证备份及恢复，记录目标版本、迁移、必要扩展、时区和权限差异；按身份、对象、动作做新旧影子比对，复查任务撤权、附件下载、批量原子性和历史财务。禁止覆盖人工模板。先消除或审批差异，再按正常 RC 流程验收。旧 RBAC 和岗位迁移拒绝逆转，出现撤销记录后撤销迁移也拒绝回退；不得依赖单角色降级。优先向前修复，必要时停写、经批准恢复一致备份并核对增量。

## 进入后续阶段前的决策（V2.0 §14）

| 编号 | 需确认的选择；未确认前不改变现状 |
| --- | --- |
| Q1 | **已确认（2026-12-13）**：收紧为仅超管维护固定系统身份（`super_admin` / `operations_director`），移除总监管理其他总监例外；固定模板继续由代码维护。 |
| Q2 | **已确认（2026-12-13）**：`customer_service` 查看改为本组及本人（`offline.customers.view` = `["own","group"]`），编辑与敏感仍限本人；预置及使用中角色禁止停用/删除，未使用自定义角色支持停用/软删。 |
| Q3 | 明确受托人、员工/组/角色目标、普通权限与范围上限；恢复继承也要核对实际变化。 |
| Q4 | 是否保留单组、同组可兼任 BD 和客服、每组最多一名有效 BD？ |
| Q5 | 是否保留按业务日含尾交接？业务时区取 `APP_TIMEZONE`（默认 `Asia/Shanghai`），是否确需日内交接？ |
| Q6 | 停用已阻断当前/未来代理商，未来成员需确认；哪些客户、订单或待审批责任也应阻断或先移交？ |
| Q7 | 历史更正遇到订单快照已有拦截；哪些情况要双人审批或走正式财务更正？ |
| Q8 | 转组后旧组数据和历史提成是否需独立只读权限？不得由历史归属自动授予当前访问权。 |
| Q9 | 临时授权、自定义对象范围是否延期？现有模型不支持。 |
| Q10 | 新权限何时纳入模板、由谁批准？`system_only` 不能按普通角色授权，现有模板不自动重置。 |
