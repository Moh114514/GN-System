# 模块边界

> 最后核验：2026-12-22
> 决策依据：[ADR-0002](../adr/0002-module-boundaries-and-data-ownership.md)、
> [ADR-0004](../adr/0004-application-import-contracts.md)、
> [ADR-0005](../adr/0005-daily-application-contracts.md)、
> [ADR-0006](../adr/0006-synchronous-order-commission-contract.md)、
 > [ADR-0007](../adr/0007-phase-five-settlement-reminder-processing.md)、
 > [ADR-0010](../adr/0010-formal-order-facts-and-bd-commission-history.md)、
 > [ADR-0012](../adr/0012-scoped-rbac-and-system-execution.md)、
 > [ADR-0013](../adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)

## 按模块细分权限与系统执行边界（Accepted，2026-11-14 决策，2026-12-14 核验）

ADR-0012 已接受，权限模型已接入全部业务模块并通过本机完整门禁与 UAT 验收；相关能力已随
`v0.9.1` 发布，Production 部署状态以[项目状态](../project-status.md)顶部和
[完整运维手册](../operations/operations-manual.md)为准。

- Auth 独占权限目录、业务角色模板、角色权限、用户个人 grant/deny、权限委托、`AccessContext` 及其指纹。权限目录由代码维护，后台只能配置已有并且有服务端执行入口的权限键。
- `super_admin`、`operations_director` 等系统身份与普通业务角色分离并互斥；普通员工多角色按权限键合并，个人 deny 优先。授权来源与数据范围必须随每个权限键计算，不能以一个全局角色等级替代资源所有者规则。
- Auth 通过 Application Contracts/Data 提供权限判断、上下文、角色/覆盖/委托管理和用户/业务组引用。Customer、Order、Agent、Settlement、Reminder、Report、Config、DataImport 和 Audit 仍拥有各自资源、SQL 范围、事务和文件；它们不得直接读取 Auth Model 或权限表。
- `PermissionManagementGateway::roleSelectionScopes` 仅向角色编辑页提供当前可改权限及范围，不暴露委托对象。Auth 在预览和保存时独立复核修改前后的范围，不信任页面返回的选择。
- `PermissionManagementGateway` 的既有角色修改传入编辑时的角色版本，员工权限修改传入编辑时的员工权限版本。Auth 在同一事务内持锁校验委托与版本并写入审计；解除禁止按恢复后的范围和重新生效的依赖权限核验。角色编辑页还须将 `previewRole` 的影响摘要传回 `saveRole`，由 Auth 在保存事务内重新计算；摘要不能替代权限和版本检查。调用者不得在冲突后以最新版本重放旧草稿。详见 [Auth 模块](../modules/auth-permissions.md)。
- 授权边界覆盖路由、Livewire 初次加载和动作、Application 查询/写入、候选项、统计、搜索、上传/下载/解密、导出以及队列任务。菜单和隐藏按钮只能改善体验，不能代替服务端检查；无权数据不应通过名称、数量、文件名或通知正文泄露。
- `AccessContextResolver::current()` 在无认证用户时拒绝普通业务访问。系统任务必须使用明确、受限的 console/调度入口；Web 请求不能传入空 actor 获取系统权限。队列按发起人重新解析上下文并核对当前权限指纹，资源标识清单在下载时再次验证。
- 业务组成员父表仍由 Auth 所有，岗位历史位于 `business_group_membership_roles`；复合外键、有效期包含关系、同组单 BD 和同成员岗位不重叠由数据库约束与事务共同保证。Agent 仍独占代理商归属，其他模块只消费其 Contract。
- 旧 `users.role` 和 `is_super_admin` 仅作迁移兼容数据，不再是普通业务授权的长期来源。新权限表产生业务数据后不提供回到单角色模型的直接迁移回滚；恢复只能使用经过验证的备份或发布向前修复版本。

截至 2026-12-14，相关迁移已应用到隔离测试库和本地 `gn_system` 开发库；UAT/Production 尚未操作，
不能据此声称目标环境已统一使用新权限边界。目标环境验收须在 `v0.9.0-rc.1` 部署后按
[Auth 与权限](../modules/auth-permissions.md)和两份运维文档执行。开发库仍保留早期 WIP 迁移造成的
schema/预置模板数据漂移，只影响本机开发环境，详见[项目状态](../project-status.md)顶部记录。

## 当前模块

`app/Modules/` 下包含 Auth、Customer、Agent、Order、Settlement、Reminder、
Report、Config、Audit 和 DataImport。共享技术能力位于 `app/Infrastructure/`，
不属于业务模块。

## 当前可执行规则

`tests/Unit/ModuleBoundaryTest.php` 扫描业务模块内的 PHP 文件。跨模块引用仅在
调用方位于 Application 层，且目标是数据所有者模块的 `Application/Contracts`
或 `Application/Data` 时允许。

- 允许模块引用自身命名空间、Laravel 和非业务模块的基础设施能力。
- 允许 Application 层定向引用其他模块的公共 Contract 和 Data。
- 禁止直接引用其他业务模块的 Model、具体 Service、Repository、Infrastructure、
  Presentation 或 Event。
- 禁止直接写入其他模块拥有的数据表。

边界测试只检查 PHP `use` 导入，不能证明动态类名、字符串调用、原生 SQL 或数据
表所有权完全合规。代码审查和功能测试仍必须检查这些路径。

## 依赖方向

模块内部预期采用：

`Presentation -> Application -> Domain`

Infrastructure 或模块内 Application Service 可以实现 Application Contract，但
不得让领域层依赖具体框架设施。

## 跨模块协作

DataImport 使用同步 Application Contract 协调历史导入和基础配置导入。基础配置
批次按 Config/Customer/Agent 的字典、Agent 政策等级、Settlement 机构费率、Agent
档案与等级分配的顺序，在一个事务中调用各数据所有者契约；DataImport 不直接写入
这些模块的数据表。Phase 3 Customer 使用
最小同步 Contract 读取 Agent/Config 引用数据、聚合 Order/Reminder/Audit 详情，
并在建档事务中调用 Order 首次预约和 Audit 审计写入。各数据所有者仍只写自己的表。

Phase 4 Agent Application 通过 Customer/Order/Config/Settlement 的最小 Contract
聚合代理商详情和配置；Order Application 在完成订单的事务中同步调用 Settlement
核算，Settlement 通过 Agent Contract 读取当月等级。Order 只写订单表，Settlement

PR6 Settlement Application 通过 Order 的 `BdCommissionOrderReader` 获取季度订单事实，
只使用订单内不可变业务归属快照，不在报表生成时读取 Agent/Auth 的当前归属 Model。Order
在已完成订单更正事务中只调用 Settlement 的 `BdCommissionCorrectionGateway`；季度规则、
明细、人工调整和确认事实仍由 Settlement 独占，BD 范围过滤也在 Settlement Application 层执行。
只写费率、特批和推广费表，Agent 只写代理商及政策等级表。

Phase 5 Settlement Application 通过 Order、Agent 的只读 Contract 获取月结订单、
代理商资格和等级建议上下文；等级调整仍由 Agent Contract 安排下月生效。Order
完成事务同步调用 Reminder Contract 创建术后系列提醒，Reminder 定时扫描通过
Order、Customer 只读 Contract 生成预约和日期规则实例。队列 Job 只调用本模块
Application Service；外部钉钉通知在业务事务提交后执行。

Phase 6 Report Application 通过 Customer、Agent、Order、Config、Settlement、
Reminder 和 Auth 的只读 Contract/Data 组合查询与看板快照。Order 只查询自己的
订单事实，Auth 仅批量映射负责人姓名，其他数据所有者解析筛选、批量名称和各自聚合，
Report 不跨模块引用 Model/Builder。
Config Application 通过 Agent、Customer、Settlement 的配置历史 Contract 和 Auth
的用户管理 Contract 聚合配置页面；每个数据所有者仍独占实际写入、快照和回滚。

Auth 拥有 `users.role`、`business_groups` 和 `business_group_memberships`，并通过
`BusinessGroupReferenceReader` 与 `BusinessGroupManagementGateway` 暴露业务组、成员
有效期和未归属用户查询/写入契约。Agent 拥有
`agent_business_group_assignments`，通过 `AgentBusinessGroupAssignmentGateway`
暴露代理商归属有效期和未归属代理商查询/写入契约。该契约的 `assignmentDiagnostics()`
仅供未登录的控制台核验：Auth 传入业务日期和停用组 ID，Agent 在自己的表内统计未来配置、
倒置期间、重叠和停用组残留，只返回计数。这样无需绕过模块边界读取明细或拼接跨模块 SQL。
Config 只编排这些 Application
Contract，不直接引用对应 Model 或写入业务表；订单主流程和业务数据范围不由本 PR 改变。

领域事件、通用 Service Bus 和异步跨模块一致性机制尚未形成，不得从同步契约放行
推断它们可用。

## PR2 access scope boundary

Auth owns the `AccessContext` snapshot and permission fingerprint. Other modules consume it through the Auth application contract; they must not read user roles, memberships, or assignment tables directly across module boundaries. Agent exposes the agent assignment scope through its application contract. Presentation and queued export flows may rehydrate a serialized access snapshot, but must still enforce the current user and current fingerprint before serving a file or mutating data.

Scope enforcement belongs at the module application query/gateway boundary and at every Livewire write action. A route or hidden button is not an authorization boundary. Customer Service response DTOs must remain minimal, and Settlement read-only BD access must not reuse administrator write operations.

## PR3 customer transfer and rollback boundary

Customer owns `customers.arrived_at`, `customer_transfer_requests`,
`customer_owner_histories`, and `customer_status_change_requests`. Its Application
services own the transactional transfer and status-approval workflows. Customer may
consume Auth's `AccessContextResolver`, active Customer Service membership reader and
user reference contract, Order's future-appointment/order-existence contract, Reminder's
unfinished-reminder transfer contract, Config's internal-notification contract, and
Audit's recorder contract. Customer must not read those modules' models or tables
directly. Follow-up and historical status records remain owned by their existing
Customer/Reminder contracts, and the transfer workflow changes only the owner of
future/open work; it does not rewrite historical creators.

Customer 档案允许空出生日期，并在日期变更的同一事务中通过 Reminder 的
`TreatmentReminderGateway::cancelPendingBirthdayReminders` 取消旧的未完成生日规则提醒。
Reminder 独占提醒和事件写入；Customer 不读取或写入 Reminder 表。Order 的
`CustomerAppointmentData.ownerId` 允许 NULL，以保存管理员/BD 建立的待分配客户首次预约；
操作人继续独立用于审计，不填补客户业务归属。

The effective-target check is performed inside the locked transaction. A pending
transfer is applied only after review and is invalidated if the source owner or target
scope changed. Batch transfers lock customers in deterministic ID order and roll back
the whole batch on any invalid item. Status rollback requests use the same Customer
status manager with an explicit approval marker; the manager still enforces the current
actor's scope and the no-order rollback rule.

## PR4 institution return and order facts boundary

Order owns `institution_form_templates`, `institution_return_files`, `order_items`, and the
new order fact columns (`occurred_on`, `record_status`, `business_attribution_snapshot`, and
`source_return_file_id`). Its Application layer owns template generation, hidden metadata
signing, fixed-form parsing, encrypted private storage, duplicate protection, and the atomic
institution-return processor. Order may consume only the Config institution reader, Customer
customer/order reference and treatment-completion contracts, Agent reference contract,
Settlement daily commission contract, Reminder treatment-reminder contract, and Audit recorder
contract. It must not import those modules' Models or write their tables directly.

Customer owns the customer status transition performed through
`CustomerTreatmentCompletionGateway`; it does not create orders or reminders as a side effect.
The Order processor schedules the two postoperative reminders exactly once after the customer
completion contract succeeds. Settlement owns the commission snapshot, Reminder owns reminder
instances, and Audit owns audit records. This remains synchronous application-contract
coordination; domain events, a general event bus, and asynchronous cross-module consistency are
not assumed.

The `2026_08_24_000200_add_institution_return_order_facts.php` migration refuses to start when
legacy orders cannot be mapped safely and refuses rollback after order facts, order items, or
original return files exist. Private source files are encrypted before being written to the
configured private disk and are served only after scope checks.

## PR5 order and settlement boundary

Order may consume Agent's `AgentBusinessAttributionReader` contract and Settlement's existing
commission contracts; it does not write Settlement models directly. Settlement consumes Order's
`SettlementOrderReader` and Agent's `SettlementAgentGateway`, while its pure calculation service
is shared by preview and formal generation. Settlement preview has no persistence side effects.
Agent grades remain policy and assignment attributes, but settlement generation does not evaluate
monthly thresholds, create grade suggestions, or send grade-adjustment notifications. Existing
historical grade-related rows remain readable for migration and audit purposes.

## 2026-10-20 订单登记与月结差额闭环

Order 继续独占订单、订单明细、到院预约和登记草稿；订单正式登记使用稳定提交键与载荷指纹实现重试幂等，
并通过 `CustomerOrderGateway` 读取/绑定准确到院记录。Order 可调用 Settlement 的
`PaidOrderCorrectionGateway`，但不得直接写月结或差额表。Settlement 独占 `settlement_adjustments`、
付款截止日与负余额结转；订单详情通过 `OrderFinancialReader` 只读展示更正链。

`AgentReferenceReader::orderEligibility` 向 Order 提供合作起止日期和状态，不暴露 Agent Model。
历史月结更正、预约时间和差额处理分别由各自数据所有者事务完成。跨模块协作仍只引用
Application Contracts/Data；没有引入事件机制、直接写表或通用兼容层。

新增到院、订单提交、登记草稿、付款日期及月结差额数据后，迁移拒绝直接回滚。部署前后核对使用
只读 `app:business-anomalies` 命令；其输出不会自动修复旧数据。

历史到院补录命令通过 Order Application 服务只写 Order 自有预约，并通过 Audit Contract 记录核对依据；
不回写 Customer 状态。`SettlementAgentGateway::forMonth` 仅供结算身份/等级资料展示，合作结束后使用最后
合作月资料；推广费和新订单资格仍由 `AgentCommissionContextReader` 独立检查。月结的候选代理商、差额选择和
金额计算统一由既有 `SettlementCalculationService` 提供，预览保持只读。

## PR7 发布边界

PR1–PR6 的边界实现仍属于当前 feature worktree，未改变服务器上的已发布版本。迁移、备份、
角色与业务组映射、订单历史快照抽样和恢复方案由发布收尾手册管理；不能通过直接 SQL 写入跨模块
表来完成 UAT 准备。长期决策见 [ADR-0010](../adr/0010-formal-order-facts-and-bd-commission-history.md)。

正式财务导出模板位于 `app/Support/Exports`，只负责文档布局、格式化和文件输出，不持有业务模型、
不计算提成或月结金额。Settlement Application 服务先按既有权限范围取得已保存结果，再将 DTO 交给
该共享技术能力；因此不会形成跨业务模块的 Model、Service 或表引用。

## 2026-12-22 经营日期、生命周期快照与原单恢复边界

- Order 独占 `orders`、`order_items`、`appointments` 与新增 `order_lifecycle_snapshots` 操作账本/快照；快照中的提成、结算与 BD 引用只作为只读事实记录，
  不复制财务表所有权。Order 通过 Settlement 的 `OrderFinancialReader::lifecycleLockFacts` 读取锁定事实，通过
  `DirectOrderCommissionGateway::restoreForCompletedOrder` / `DailyCommissionGateway::restoreForCompletedOrder` 恢复提成，
  通过 `PaidOrderCorrectionGateway` 追加已付款差额；不得直接写 Settlement 或 BD 表。
- Settlement 通过 `RestoreDirectOrderCommissionData` / `RestoreAgentOrderCommissionData` 接收恢复输入，仍独占提成、规则快照、结算与 BD 季度写事务；
  `DatabaseOrderFinancialReader::lifecycleLockFacts` 只读返回 `settlement_refs`、`settlement_adjustments`、`bd_items`、`bd_adjustments`、`bd_locked`、
  `direct_commission`、`order_commission`。Order 不读取 Settlement Model，Settlement 不读取 `order_lifecycle_snapshots` 表。
- Report 通过 `ReportOrderReader` 获取经营日期口径的事实、看板聚合和 `missingOccurredOnSummary`；Order 读取器内部使用
  `occurred_on/created_at/completed_at` 精度感知规则，不向 Report 暴露 Builder。Report 的 `DashboardService` 只写自己的快照缓存，
  共享数据版本由 `App\Infrastructure\Reporting\ReportDataVersion` 提供，写路径通过该基础设施类递增，不形成跨模块直接调用。
- Reminder 仍独占提醒和事件；Order 通过 `TreatmentReminderGateway::schedule/cancelForOrder` 请求重挂/取消，通过
  `ReminderSourceReader` 读取有效完成订单与到院冲突。提醒去重键与旧键采纳/冲突跳过在 Reminder 内部完成，Order 不直接写提醒表。
- Order 的只读核查命令 `orders:inspect-recovery` 只调用自身与只读 Contract，不写表/缓存/文件；`app:business-anomalies` 扩展的只读项
  只读取各模块已公开事实和只读表，不修改数据。跨模块协作仍为同步 Application Contract/Data，不引入事件总线或通用兼容层。


## 2026-12-28 月结核对与漏单补结边界

- Order 通过 `SettlementOrderReader` 扩展只读合同 `periodOrderFacts`、`orderFactsByIds` 向 Settlement 提供周期订单事实（含非有效订单审计字段、登记时间、软删除状态），继续不暴露 Order Model/Builder；`SettlementPeriodOrderFactData` 位于 Order `Application/Data`。
- Settlement 独占 `settlement_update_*`、`settlement_late_cases`、`settlement_late_case_events`、`settlement_late_requests`（修订/冲正请求幂等）、`settlement_adjustments` 新列、`SettlementLateProgressService`（批量抵扣进度）及只读漏单导出与全部对账/补结写事务；跨模块仍只消费 Order `SettlementOrderReader`、Agent `SettlementAgentGateway`/`AgentReferenceReader` 等 Application 合同，不新增直接跨模块写表或模型导入。
- Settlement 通过 `OrderFinancialReader` 向 Order 暴露 `late_locked`/`late_cases` 只读锁定事实，Order 生命周期评估器、状态守卫、更新网关、提成网关和导入回滚据此失败关闭；Order 仍不读取 Settlement 表判断业务状态，现有 `settlement_adjustments` 阻断读取仅作为同步合同之外的只读安全补充沿用。
- 新控制器、Livewire、队列任务只调用本模块 Application Service；导出与页面下钻均重新校验权限与代理商范围；模块边界测试保持对 Application 层跨模块 `Contracts`/`Data` 的定向白名单。
