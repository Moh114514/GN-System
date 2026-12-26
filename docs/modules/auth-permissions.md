# Auth 与权限模块

## 2026-12-22 订单生命周期权限与已付款更正收紧（本机，未发布）

- 权限目录为 `offline.orders` 与 `direct.orders` 新增两个高风险键：`complete`（待完成订单首次确认）与
  `restore_completion`（从快照恢复原完成状态/重新确认）。两者均要求对应 `view` 依赖，默认不批量授予普通角色；
  超级管理员按既有系统身份拥有全部权限。既有 `rollback_completed`、`cancel`、`delete`、`restore`、`reopen`、`correct` 继续按作用域校验。
- 生命周期组合动作在服务端叠加校验：`void_completed` 需 `rollback_completed + cancel`；`delete_with_effects` 按原状态需
  `rollback_completed + cancel + delete`（completed）、`cancel + delete`（pending）或 `delete`（cancelled）；`restore_original` 需
  `restore + reopen + restore_completion`，财务字段有变化时再要求 `correct`；`complete_existing` 有回退快照时走 `restore_completion`，
  财务字段或消费日变化时再要求 `correct`，缺凭证时要求 `order_evidence.upload`。
- `previewAction` 与直接服务调用使用同一权限/开关/财务锁定判断；无权限时返回 `forbidden`，`feature_disabled` 优先于权限检查且不泄露财务摘要；
  `order_lifecycle.recovery_enabled` / `combined_actions_enabled` 默认关闭。
- 已付款代理商订单更正除 `settlements.paid_orders.correct` 外，服务端强制要求调用者为超级管理员；仅有权限的非超管账号被 403 拒绝。
- 权限文案在 `zh_CN`/`ko_KR` 成对新增；`PermissionCatalogTest`、`LocalizationCompletenessTest` 与生命周期/财务/UI 测试覆盖权限负例、伪造 `actorId` 和被禁用开关。

## 2026-12-13 权限配置中心整合、纯单语字典与已确认规则（本机未发布）

- 侧栏将「角色与权限」纳入「配置中心」分组（`员工与业务组`、`角色与权限`），与「配置中心」卡片、员工列表的「授权管理」快捷入口及员工授权页的「调整业务归属」形成双向联动；`configuration.roles` 支持 `?tab=users&userId=X` 直达并加载目标员工档案。
- `PermissionCatalog::all()` 使用语言无关的 ASCII 模块键与翻译键（`'permissions.items.'.$key`），`PermissionCatalog::localized()` 按当前界面语种返回纯简体中文（`lang/zh_CN/permissions.php`）或纯韩语（`lang/ko_KR/permissions.php`）词条；`AccessContext` 权限指纹与接口语种解耦，不因切换中文/韩语而变动。
- 按用户确认结果调整两项基线规则：
  1. `customer_service` 预置角色 `offline.customers.view` 由 `['own']` 扩展为 `['own', 'group']`（同组客户仅列表/详情只读可见，列表排序优先本人负责客户，非本人负责客户的联系方式/证件号及敏感编辑入口保持脱敏或受限；新建离线迁移 `2026_12_13_000100_update_customer_service_group_view_template.php` 幂等同步库内预置模板并递增持有者 `permission_version`）；
  2. 固定系统身份（`super_admin`、`operations_director`）的创建、调整与停用收紧为仅 `super_admin` 可执行，移除原「运营总监可管理其他运营总监」例外。
- 模拟登录路由 `/_test/impersonation` 在 `production` 环境或非 `testing` 且开关关闭时不注册，并在 `PermissionManagementGateway` 全部 6 个写入口校验禁止模拟期间提交授权变更；`UserImpersonationService` 查询有效成员归属同步排除 `cancelled_at IS NOT NULL`。
- 重构 `RolePermissions` 前端页面与 `员工授权` 标签页：保留角色预览、模块批量全选、乐观并发版本校验等既有约束，增加风险筛选、员工摘要卡与有效业务组展示、三个清晰子分区（角色与个人授权 / 有效权限与单点只读诊断 / 委托边界）、按权限定制的个人覆盖作用域选项、一键恢复继承、中文角色名解析以及结构化权限变更审计表格。

## 2026-12-12 角色模板权限选择（本机未发布）

- `PermissionManagementGateway::roleSelectionScopes` 按当前登录人、角色及编辑版本返回可改键和范围，不返回委托目标。要求 `auth.roles.view` 和 `auth.roles.manage`；编辑已有模板沿用角色及全部持有人检查。普通管理员只能改明确委托的普通项，自有业务权限不能转授。已有范围只要部分超出委托，整项只读；预览和保存也拒绝删掉或缩小该项。
- 无委托记录的普通管理员连空模板也不能新建、预览或保存；已明确登记空集合的管理员可以新建空模板，不能授予权限。校验角色时一次读取委托，批量读取未被点名授权的持有人当日有效组；每人须至少有一组且所有组都受托。显式目标仍不能绕过自身和系统身份限制。结果不跨请求缓存。搜索或切回页面发现版本冲突、未知权限或越界时，显示只读原因并撤下旧预览；版本冲突提供重新加载入口。
- 无 `auth.scopes.assign` 时，允许委托内的 `none` 操作及已有范围内的调整，不得新增数据范围。模块选择与取消覆盖整个模块（包括搜索隐藏项），仅处理可编辑的普通权限，保留已有合法范围；未指定时取允许范围中的目录首项。仅委托 `group` 不会默认 `own`。超管须单选敏感和高风险项，固定系统项始终不可选。控件不替代预览与事务内的有效权限、依赖和版本检查。

## 2026-12-12 角色模板变更预览（本机未发布）

- 权限页新建、编辑模板时先点“查看变更”。只列新增、移除和范围调整的权限，显示完整的前后范围及敏感、高风险标记。范围顺序不造成差异。没有权限差异时仍可保存名称或说明。
- “持有人总数”是已分配该角色的账号数。“授权受影响的账号数”按账号合并其他启用角色、个人允许和禁止，比较满足依赖后的权限与范围集合，每人最多计一次。例如第二个角色已覆盖拟新增范围，或该键被个人禁止，可能不受影响。这里统计授权配置，不是今天可访问的客户数。停用或尚未接受邀请的受影响账号另列为其中一部分，不因此获得登录资格。依赖变化导致其他敏感或高风险能力恢复、收窄或失效时另行警示。
- `PermissionManagementGateway::previewRole` 单独调用时使用 PostgreSQL 可重复读的只读快照，不锁持有人；若嵌入已有写事务则沿用提交时的行锁顺序。预览与 `saveRole` 均检查版本及委托边界。遇到库内未登记的权限键时阻止写入，先核对版本及模板。模板关联的其他授权与员工覆盖按批读取，不返回员工明细；没有 `config.users.view` 时只显示模板差异和已有持有人总数，不返回影响人数、账号状态统计及间接风险。预览不写角色、版本或成功审计。界面再次请求时若操作者授权指纹改变，清除旧预览。
- 交互式保存须传回受保护的预览摘要 `expectedPreview`。服务端重新计算，核对操作者、模板版本、范围、持有人集合及影响；有权限差异时还纳入员工权限版本与合并授权。即使人数未变，持有人被替换也须重新预览。`preview` 错误保留草稿，`version` 冲突需先重载；二者均不得自动重试。内部直接调用可不传摘要，仍执行授权、版本和影响重算。复制、停用/删除及员工授权不属于此预览入口，仍按各自的服务端约束执行。
- 回归入口：`RolePermissionPreviewTest`、`PermissionEditConflictTest`。大规模上线前要在 UAT 核对共享模板的预览响应时间和保存时的锁等待。

## 2026-12-12 委托恢复与并发编辑（S05 / S06，本机未发布）

- `deny → inherit` 和 `deny → grant` 都可能重新开放多个角色的授权。普通受托管理员保存前，Auth 锁定员工和相关模板，按登录解析共用的 `UserPermissionGrants` 汇总启用且未软删除的角色、其余个人覆盖和拟授予范围。核对恢复键的范围并集，以及因依赖满足而重新可用的权限；不能只检查表单提交的范围。超出明确委托、激活不可转授权限或缺少必要的 `auth.scopes.assign` 时整笔拒绝。停用或待接受邀请的员工也检查恢复后配置，但不会因此获得登录权限。固定身份、预置模板、日期与订单历史口径不变。
- `PermissionManagementGateway` 的写入调用者必须保留**开始编辑时**的版本。已有角色的 `saveRole`、`retireRole` 传 `roles()` 返回行的 `version`，只有新建可不传；员工的 `assignRoles`、`setOverride`、`setDelegation` 传 `userAccess()` 顶层的 `permission_version`。三类员工操作共用一个版本，其他使该版本递增的变动也可能触发冲突。角色模板与员工版本独立，模板变动仍进入授权指纹，恢复继承以事务内重读的角色为准。
- Livewire 绑定编辑对象和版本。服务端在事务中持锁核对，过期请求返回 `version` 校验错误，不执行写入、不递增版本、不追加成功审计。请保留需要的草稿，重新加载并核对他人修改后再提交，禁止用最新版本自动重试旧内容。切换员工后须重新加载。
- 添加角色、调整个人授权或修改共享模板时，也检查原本因依赖不足而不可用的权限。共享模板按持有人逐一核对；例如只扩大普通查看范围，也不能顺带开放组内敏感资料。对现有 `own`、`group` 两个独立条件，按本人、本组、二者兼有、二者皆非分别比较 `canAccess()`，不依赖员工此刻是否在组。新增范围类型时须同步更新这项比较。没有个人覆盖时重复恢复继承仍校验权限与版本，但不递增版本、不写变更审计。
- 模板写入先按 ID 顺序锁定操作者和持有人，再锁定模板，并重新检查操作者权限。普通受托人若遇到新加入但未锁定的持有人，必须重载后核对。员工授权写入先按 ID 顺序锁定操作者、员工，再按需读取并锁定角色。不要改为先锁角色再锁员工。
- 回归入口：`DelegatedOverrideRestorationTest`、`PermissionDelegationBoundaryTest`、`PermissionEditConflictTest` 和 `PermissionDatabaseConcurrencyTest`。最后一项使用独立 PostgreSQL 连接，确认写者确实等待行锁再提交先前事务，检查后到的旧覆盖被拒绝。以上保护不代表 V2.0 的完整影响预览、全量鉴权切换或业务规则已验收。

## 2026-12-12 权限与归属只读核验

[权限与业务归属 S0 基线](auth-assignment-baseline.md)记录权限键、初始授权、入口与测试映射、快照保护和待确认事项。`app:permission-baseline` 不把初始模板当作员工实际权限；`--stored` 可按需核对库内预置角色。`app:business-group-diagnostics` 按业务日汇总未撤销归属，不返回个人资料，不纠正数据。本机开发库已查到下述 11 月、12 月三项迁移；较早记录是当日状态，本次没有执行迁移或发布。

## 2026-12-10 业务组生命周期与归属软撤销：本机实现完成，尚未发布

分支 `feature/crm-optimization-plan` 在多岗位 RBAC 基础上补齐业务组停用、成员/代理商归属软撤销、有效期编辑与一键跨组转移；以下为本机实现时的记录，相关能力已随 `v0.9.1` 发布并经 UAT 验收：

- 新增迁移 `2026_12_10_000100_add_business_group_assignment_cancellation.php`，为 `business_group_memberships`、`business_group_membership_roles`、`agent_business_group_assignments` 增加 `cancelled_at`、`cancelled_by`、`cancellation_reason` 字段及索引；4 条 PostgreSQL GiST 排他约束改为仅约束 `cancelled_at IS NULL` 的有效记录，触发器 `gn_check_membership_role_period()` 排除已撤销子岗位并阻断已撤销父归属下挂有效子岗位。
- 所有权限解析、归属查询与有效范围默认排除已撤销记录；管理界面列表保留已撤销记录的只读历史标识。
- 立即停用业务组将此前生效的成员归属截断至昨天、当天生效成员走软撤销、未来成员需在停用影响预览（含 `blockers`）明确确认后软撤销；存在当前或未来代理商归属时阻止停用。
- 常规将当前开放/未来结束归属截断至昨天只需 `config.business_groups.members.end` / `config.business_groups.agents.end` 权限；修改已结束历史记录、回溯修改开始日期或早于昨天的结束日期仅 `super_admin` 可执行，且通过 `Order\Application\Contracts\BusinessGroupOrderHistoryReader` 仅校验实际变更的历史日期子区间，命中历史订单归属快照时明确拦截，绝不自动改写历史订单快照。
- 一键跨组转移在单事务内加锁完成旧归属截断/同日软撤销与新归属及岗位创建，并触发 `AccessContextResolver::recordScopeChange()` 使旧权限缓存/任务失效。产生已撤销记录后迁移 `down()` 拒绝回滚，恢复须依赖已验证备份或向前修复版本。

## 2026-11-19 按模块权限改造：本机实现完成，尚未发布

当前工作区已实现用户确认的“多业务角色 RBAC + 角色权限模板 + 用户个人授权/撤销 + 独立数据范围 + 有边界委托”，
并接入现有业务、文件和异步任务入口。本节记录设计状态与长期边界；相关能力已随 `v0.9.1` 发布并经
UAT 验收，Production 部署状态以[项目状态](../project-status.md)顶部为准。

- Auth 维护代码定义的权限目录、业务角色、角色权限、用户个人覆盖、委托边界和权限上下文。普通员工的有效权限为启用角色与个人 grant 的并集减去个人 deny；deny 优先，恢复继承通过删除覆盖完成并保留审计记录。
- `super_admin` 与 `operations_director` 是独立系统身份，不能与业务角色组合。超级管理员拥有全部业务能力但仍遵守环境和数据完整性限制；运营总监的固定基础能力不接受个人 deny，新增权限管理能力仍须明确授予。普通员工可同时拥有多个业务角色。
- 每个权限键独立绑定支持的数据范围（本人、所属业务组、公司级只读或无数据范围）。敏感字段、下载、导出、审批、付款和配置回滚除基础查看权限外还要经过对应高风险权限及资源范围检查。全局搜索、统计和报表不得因自身权限返回无权数据。
- `AccessContext` v2 通过 `AccessContextResolver` 提供带授权来源、范围和指纹的上下文；客户、订单、结算、报表、提醒、代理商和配置模块只消费 Auth Application Contract/Data，不读取 Auth Model 或表。无登录的普通上下文拒绝访问。
- 业务组父成员关系继续保存用户—业务组有效期；`business_group_membership_roles` 保存 BD/客服等岗位历史。岗位期间必须包含于父成员期间，每组最多一个有效 BD，同一成员同一岗位期间不得重叠；自定义业务角色不会自动取得 BD/客服岗位。

本机工作区已加入 `2026_11_13_000100_add_scoped_business_permissions.php` 与
`2026_11_13_000200_add_business_group_membership_roles.php`。迁移尚未应用到本地 `gn_system` 开发库；自动化测试使用独立测试数据库。
`docker compose exec app composer ci:check` 已通过（660 项测试、5,715 条断言），
`docker compose exec vite npm run build` 已成功（597 个模块）。UAT/Production 未操作，目标环境迁移演练和业务验收仍是发布前置条件。

导出、导入解析和文件下载保存发起人、权限版本/指纹及资源标识；入队、执行、重试和下载分别重新解析当前员工并复验权限和范围。撤权、停用、角色模板变化、个人覆盖变化或资源转移应使旧任务失效。自动月结、提醒和订单后续副作用只能使用显式、受限的内部/调度入口；HTTP 参数不能伪造系统身份，`current()` 不得在无用户时退化为 unrestricted。

迁移到 UAT 前必须核对用户、系统身份、角色、个人覆盖、当前/未来成员岗位和直客负责人，使用独立数据库及私有文件备份完成演练，并按标准 RC 发布流程执行。迁移新增数据后不支持回到旧的单值 `users.role` 授权模型；迁移 `down()` 的拒绝是有意的，恢复应使用已验证备份或向前修复版本。长期边界见 [ADR-0012](../adr/0012-scoped-rbac-and-system-execution.md) 和[模块边界](../architecture/module-boundaries.md)。

## 2026-10-30 UAT 发布状态

`operations_director` 角色包含在 `v0.8.0-rc.1`，经 CI 测试并于 2026-10-30 离线部署到 UAT。
角色约束 migration 为 batch 12 / Ran，服务健康检查通过；真实运营总监及其他业务角色账号的菜单、直达 URL、
只读范围和敏感操作验收尚未完成。发布标记保留原值，不能把迁移成功等同于权限页面验收通过。

## 责任范围

Auth 拥有内部用户、兼容角色字段、业务组、业务组成员有效期和权限上下文。Agent 拥有代理商
到业务组的有效期归属。配置中心只编排两者的 Application Contract，不直接写用户、成员或
代理商归属表。

## 角色和有效范围

系统身份与业务角色分离。`super_admin`、`operations_director` 是互斥的系统身份；普通员工可同时拥有以下预置业务角色及自定义业务角色：

- `bd_manager`：预置模板按有效业务组限定代理商客户、订单、团队和提成范围；BD 季度提成不因此开放规则管理、生成、审核、确认或人工调整。
- `customer_service`：预置模板中 `offline.customers.view` 为本组及本人只读可见（列表优先本人负责客户，非本人负责客户脱敏且不可编辑），订单、敏感字段与提醒按本人/业务归属限制；非负责人客服不能下载或导出敏感机构回传文件。
- `direct_customer_manager`：预置模板只开放本人直客客户、订单和相关提醒；不自动加入 BD/客服岗位。直客由 `source_type=direct` 与有效直客渠道共同标识。
- 自定义角色可组合代码权限目录中的已有权限键；分配角色或个人授权仍受权限委托、高风险权限和数据范围规则约束。

超级管理员拥有全部业务能力并须启用 TOTP 双因素认证，但仍受环境及业务完整性约束。运营总监保留现有员工和业务配置管理能力并须启用 TOTP；其固定基础权限不接受个人 deny，不能创建、修改或停用任何固定系统身份（`super_admin`、`operations_director`），不能访问数据维护、时间模拟或审计日志。新增权限体系管理能力须由超级管理员显式授予。公司级只读授权不会开放客户/订单写入或敏感字段。

旧的内部用户角色值通过 `users.role` 兼容回填到当前角色模型；兼容字段不会绕过新的有效成员
和代理商归属检查。业务组成员、代理商归属和有效日期由 PostgreSQL 约束防止同一主体的重叠
有效期；未归属用户和代理商必须在发布前处理。已启用但尚未接受邀请的 BD/客服可以提前
配置成员历史，但在接受邀请前 `AccessContext` 保持 deny-all，不得执行客户、提醒或转派等
业务操作。

配置中心的成员候选包含所有启用的 BD/客服，并显示其业务日期下的当前业务组，允许管理员
提前配置不重叠的未来转组关系。成员和代理商归属历史提供“结束归属”操作，结束日期和原因
会通过现有 Application Contract 写入并审计；所有默认日期、当前归属和未归属检查统一使用
`BusinessClock`，正式生产环境因此仍等同于真实当前时间。

## AccessContext 规则

认证后由 Auth Application 层生成 `AccessContext`，包含系统身份、多个业务角色、有效业务组、代理商、可见组内用户、每项有效权限的来源与范围，以及权限指纹。Customer、Agent、Order、Reminder、Settlement、Report 和导出流程只消费这个上下文或其序列化快照，不得跨模块读取 Auth Model 或表。

范围必须在 Application 查询/写入边界和每个 Livewire 动作重新检查；路由、隐藏按钮和前端参数
不是授权边界。队列导出和私有文件下载还要核对创建者、当前用户和当前权限指纹，防止权限变化后
继续使用旧快照。Dashboard 缓存键也包含权限指纹，避免同一用户或不同业务组之间串读。直客负责人只能管理本人当前负责的直客；订单、报表及机构销售访问范围跟随客户当前负责人，订单完成时的负责人快照仅用于历史归属和提成。超级管理员负责直客负责人转移审批。

客户管理的列表、表单和选项读取在 Customer Application 层核对角色：代理商客户面向超级管理员、运营总监、BD 和客服；直客列表/详情面向超级管理员、运营总监和直客负责人，运营总监仅有全局只读权限；直客表单仍只面向超级管理员和直客负责人。详情同时核对客户来源及当前数据范围。直客页面不加载代理商选项，客服的代理商列表筛选只返回本人客户涉及且仍有访问权的活动代理商；新建客户的代理商候选仍按有效业务范围提供。

订单详情中，直客负责人即使因客户当前归属而能访问历史订单，也只能读取 `direct_order_commissions.owner_id` 属于本人的提成快照；其他负责人的历史提成金额和费率在 Settlement Application Contract 边界不返回。超级管理员和运营总监可以读取任意直客订单财务快照。

## 配置与审计

用户邀请、角色设置、启停、成员有效期、业务组和权限相关变更统一从
`/admin/configuration/users-and-notifications` 进入，并保留旧命名路由重定向。高风险操作记录
操作者、原因和 IP；不能停用自己或最后一个启用的超级管理员。直客负责人仍名下有直客时不得改为其他角色，必须先完成客户转移。

## 验证与发布边界

Feature 测试覆盖角色兼容、成员/代理商重叠约束、业务角色范围、运营总监全局只读边界、跨业务组 URL、直接 Livewire
调用、下载/导出拒绝和缓存隔离。UAT 还必须使用真实测试账号逐项验证页面、直达 URL、下载、
导出、全局搜索和权限变更后的缓存隔离；本机测试不能替代 UAT/Production 验收。

`operations_director` 由 migration `2026_10_28_000100_add_operations_director_role` 加入 `users_role_check`。
部署时通过标准发布脚本应用；回滚 migration 前必须确认没有该角色的用户，migration 会在仍有此类账号时拒绝回滚。

权限上下文属于现有模块化单体内的 Application 协作，不引入通用 Policy 框架、领域事件或新的
投影数据库。跨模块约束见[模块边界](../architecture/module-boundaries.md)，跨订单与结算事实的
长期决策见[ADR-0010](../adr/0010-formal-order-facts-and-bd-commission-history.md)。
