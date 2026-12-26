# Phase 6 多维查询、数据看板与配置中心

## 2026-12-23 未结算状态自由更正对报表口径的影响（第四轮，本机分支，未发布）

第四轮“未结算订单状态自由更正”决策见 [ADR-0015](../adr/0015-unsettled-order-status-transition.md)。
本轮**不改变**经营日期字段、`date_field` 白名单、默认 `occurred_on`、9 列导出格式、`_export_meta`/`_authorization_manifest`、
看板缓存 `v14` 键或 `occurred_on` 统计口径；本机实现与完整门禁已通过（详见[项目状态](../project-status.md)顶部），UAT/Production 未验证。

- **完成/取消集合变化按统一口径重算**：`pending → completed`、`cancelled → completed` 只有在通过到院、凭证、消费日、直客费率/提成快照等既有校验后才成为有效完成订单，
  报表/看板沿用“有效完成且 `occurred_on` 非空”的统一谓词；`completed → pending`/`completed → cancelled` 等不再计入。无业务差异的 `snapshot` 恢复按原快照消费日、
  原负责人与原费率恢复；有差异的重新确认保留原首次登记时间与原费率依据，只按既有更正规则处理显式确认的消费日/金额并留痕；
  不会把旧审计无快照历史当作首次完成去套用当前日期/当前费率。首次完成以本次确认形成的真实消费日/登记事实为准。
- **缺消费日与完成时间口径不变**：缺 `occurred_on` 的完成订单仍不纳入默认经营统计；`completed_at` 仍按 `completion_precision` 解释且不改历史值；
  `cancelled → completed` 的首次完成路径若从有效关联到院日推导消费日，必须等于到院日（上海自然日），不会凭空补造消费日。
- **缓存失效沿用提交后版本**：六方向写成功后继续通过 `ReportDataVersion::bumpAfterCommit()` 在最外层事务提交后递增共享数据版本，
  使看板 `v14` 快照失效；不给状态转换新增缓存键、不直接清缓存、不改变 `diagnostics.missing_occurred_on` 或 `interval_repeat_customers`。
- **直客提成看板/费率不变**：直客提成仍按首次登记时点与快照选择费率/归属月份；回退/作废保留旧 `voided`、恢复按快照新增 `active`，
  直客提成看板与“首次登记时间”字段继续按既有规则读取；完整直客付款/对账状态不在报表与看板范围（缺口见 ADR-0015 第 6 条）。
- 回归范围覆盖 `ReportDateConsistencyTest`、`ReportRegistrationTimezoneTest`、`ReportCacheInvalidationTest`、`DashboardTest`、
`PhaseSixReportingConfigurationTest` 及既有提成/月结回归；第四轮本机新增/调整测试与完整门禁已通过，失败基线复现记录见[项目状态](../project-status.md)顶部。

## 2026-12-22 经营日期口径、看板缓存与导出口径（本机，未发布）

本节覆盖下文较早日期中“默认按成交/登记时间”“看板营收按 `completed_at`”“缓存键 `v13`”等历史描述，
字段字典见[订单经营日期字段字典](order-date-field-dictionary.md)，决策见
[ADR-0013](../adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md) 与
[ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)。

- 多维查询、全局搜索、保存查询和同步/排队导出新增 `date_field` 白名单 `occurred_on | created_at | completed_at`，默认 `occurred_on`；
  日期范围按 `Asia/Shanghai` 自然日。`occurred_on` 为纯日期并拒绝时段；`created_at` 按上海墙钟范围+时段；
  `completed_at` 按 `completion_precision=date` 只按登记日期过滤、`datetime` 按原始 UTC 墙钟范围和时段过滤并展示 `Y-m-d H:i`（不二次 `+8`）；
  日期边界和时段统一使用 `(completed_at AT TIME ZONE 'UTC')` 表达式，查询结果不随 PostgreSQL 会话时区（UTC 或 Asia/Shanghai）漂移。
  旧 URL/旧保存查询/旧排队导出（无 `date_field` 且含 `completed_from/to`）按 `completed_at` 兼容并提示；非法 `date_field`、非法时间和 `occurred_on` 带时段均拒绝。
- 查询结果与导出统一为 9 列：消费日期、创建时间、首次登记时间、客户、来源/代理商、项目、机构、翻译、金额 KRW；直客显示“直客”，
  受限代理商与缺失代理商分别显示且不泄露名称。分页、计数和导出共用同一规范化 DTO；默认排序 `occurred_on desc, created_at desc, id desc`（支持字段排序时追加 `id desc` 保证稳定）。
- 导出写入口径版本 `_date_contract_version=2`、`_timezone=Asia/Shanghai`、`date_field` 到 `criteria_snapshot`，并在 `data_snapshot._export_meta`
  和 `_authorization_manifest` 记录实际筛选与授权订单范围；旧队列导出按版本 1 登记口径稳定解释并保留原文件。
- 看板营收、成交订单、月趋势、代理商销售排名、推广费月份、区间/累计复购和生命周期累计改用 `occurred_on`（缺消费日不静默补值）；
  待结算、月结进度仍按截至日/批次口径，机构销售额保持 `occurred_on`。快照 `diagnostics.missing_occurred_on` 单列缺消费日数量、金额和有权限查看的订单 ID；
  `interval_repeat_customers` 暴露区间复购供快照消费。
- 看板缓存键升级为 `report:dashboard:v14:{ReportDataVersion}:{sha256(range|asOf|fingerprint)}`，TTL 为配置刷新秒数（最低 30 秒）；
  共享数据版本在订单/提成/结算写成功及导出强制刷新时递增，缓存值保持语言无关，Locale 不进入 key。
  写路径版本递增改为 `ReportDataVersion::bumpAfterCommit()`：只在最外层事务提交后失效缓存，回滚或嵌套 savepoint 回滚不失效；
  历史导入提交/回滚也递增版本。缓存异常只记录 warning，不影响已提交业务。
  `config/cache.php` 显式允许 Redis 反序列化看板快照 DTO 与 `CarbonImmutable`，修复看板快照在 Redis 缓存上读回不完整对象的既有问题。
- 看板下钻链接显式携带 `dateField=occurred_on&dateFrom/To`；旧 `completedFrom/To` 仍被查询页兼容映射。本机验证见
  `ReportDateConsistencyTest`、`ReportRegistrationTimezoneTest`、`ReportDataVersionTransactionTest`、`ReportCacheInvalidationTest`、`DashboardTest`、`PhaseSixReportingConfigurationTest` 及既有回归测试；
  UAT/Production 未部署。

## 2026-10-30 v0.8.0-rc.2 UAT 部署与验收状态

客户来源占比已调整为环图与来源明细布局，并包含来源及客户总列表下钻；RC2 已离线部署到 UAT，用户于 2026-10-30 22:28（+08:00）确认 UAT 验收通过。
该版本级确认不表示本页记录的每个历史样本都单独重演。生产预检发现的 URL origin 修正已纳入 RC3，RC3 部署并重新验收后才能晋级生产。
RC3 已构建并通过发布门禁，离线包已传到 UAT；因管理员 `sudo` 认证待完成，RC3 尚未部署或重新验收。

## v0.8.0-rc.1 发布状态（RC2 部署前）

角色视角修复与 `operations_director` 已合入 `main` 并包含在 `v0.8.0-rc.1`，RC 门禁通过。
候选已离线部署到 UAT，角色 migration 和服务健康检查通过；真实角色账号的报表、配置及只读边界验收
尚未进行。运营总监角色和权限按需求矩阵已定义；外部平台账号编号、机构属性/合作状态取值、跟进结果和
提醒天数配置仍待业务确认。

## 交付范围

Phase 6 提供以已完成订单为事实的固定 9 维 AND 查询、最近导出记录、按结果规模即时
或异步的 Excel 导出、真实数据看板与 PDF/HTML 导出，以及机构、定向字典、
白名单系统参数、内部用户和高风险配置历史管理。完整 Order/Settlement CRUD、
通用查询构建器、CQRS 和预聚合读模型不在本阶段。

内部用户与通知负责人配置统一从 `/admin/configuration/users-and-notifications` 进入，页面提供“用户与权限”和“通知设置”两个标签；旧的用户管理和通知设置命名路由保留为带标签参数的重定向，避免书签和既有入口失效。

## 多维查询

- 一级页面为 `/reports/search`，所有启用中的内部用户可访问。
- 顶部搜索回车进入统一结果页，同时展示客户和已完成订单项目；超级管理员还会看到
  代理商结果。下拉菜单继续保留按客户、订单项目和代理商定向搜索的入口。
- 筛选维度为日期字段（默认消费日期 `occurred_on`，可选创建时间 `created_at`/首次登记时间 `completed_at`）、日期区间、时段
  （仅非 `occurred_on` 字段）、客户、代理商、施术项目、机构、翻译姓名、成交金额区间和护照号；全部为 AND。
- 施术项目筛选同时匹配订单摘要和 `order_items.project_snapshot`，一单多项目时任一明细均可命中。
- 护照号由 Customer 使用现有规范化 HMAC 盲索引精确定位，不解密扫描、不返回敏感
  字段。结果默认每页 50 条，只允许成交时间、客户、代理商、项目、机构和金额排序。
- `completed_at` 保存首次正式登记时点，`completion_precision` 区分历史 `date` 与新
  数据 `datetime`；历史 `completed_on` 继续双写旧列以支持镜像回退。2026-12-22 起不重写历史混合时区值，
  查询/展示按精度与上海墙钟解释，详见本页顶部与字段字典。
- 多维查询页面不再显示常用查询入口，既有 report_saved_queries 数据暂不删除，需另行
  确定归档或迁移方案。结果不超过同步阈值时直接生成并下载，超过阈值时进入队列；
  导出使用私有磁盘、创建者下载授权、SHA-256 和 24 小时过期清理。

## 机构月度销售额

- 一级页面为 `/reports/institution-sales`，超级管理员、具备有效业务范围的 BD、直客负责人可访问；
  客服直接访问返回 403。BD 的结果由 Order 报表读取器按当前有效代理商范围过滤；直客负责人只看
  `source_type=direct` 且客户当前负责人为本人的订单；超级管理员查看全部范围。
- 页面支持月份选择和按机构 ID 的权限范围内快速筛选，按机构展示客户数、有效订单数和销售额，并展示当前筛选
  结果的合计。当前启用机构即使目标月份没有订单也会显示为 0；已停用机构仅在目标月份有有效销售时保留在结果中。
  机构名称复用 Config 的 `ReportConfigReader`，不跨模块读取机构 Model；BD 下拉选项只包含其当前可见订单范围内的启用机构，
  超级管理员可选择全部启用机构。
- 统计契约固定为：`orders.institution_id` 分组，`occurred_on` 落在目标自然月，
  `status=completed`、`record_status=active`，排除软删除和 `occurred_on` 为空的订单，
  金额使用数值字段 `amount_krw`。完成日期 `completed_at` 不参与该报表的月份归属。
- 页面和 XLSX/PDF 导出使用同一次 Report 汇总服务结果；机构筛选在 Order 报表读取器的数据库聚合查询中直接按
  `institution_id` 限制，并由服务层再次校验当前权限，避免通过手工请求绕过范围。Excel 的客户数、订单数和金额写入数值
  单元格，PDF 复用统一正式财务单据模板，并通过现有私有导出下载控制器和权限指纹校验提供下载；PDF 继续使用同一份权限过滤的
  汇总结果，但明细会继续通过 Order 报表契约读取 `order_items`，按机构分段展示消费日期、订单号、客户姓名、项目、数量、金额和备注。
  单机构 PDF 不再显示“机构筛选”，元数据标签使用“机构”；全部机构 PDF 按机构分组并保留每组客户数、有效订单数和机构小计。
  导出不进入订单明细异步队列，也不新增汇总表、migration 或预聚合缓存。
- 机构名称可下钻到 `/reports/institution-sales/{institution}` 详情页。详情页展示机构 KPI、代理商贡献（直客负责人不显示）和订单明细；代理商和订单事实由 Order 报表 Contract 提供，名称由 Agent/Customer 报表 Contract 批量解析。零订单机构仍可打开详情并显示空态。
- 当前版本暂不提供趋势、同比环比、邮件或月报冻结。真实规模验收时应对
  `occurred_on` 聚合执行 `EXPLAIN ANALYZE`，根据实际计划再决定是否新增索引。

## 看板口径

看板支持今日、本周、本月、本季度、本年和自定义区间，并使用紧邻的等长前一周期
计算环比。看板按角色返回数据：客服只能看到本人负责代理客户的客户/成交/提醒/机构汇总；
直客负责人只能看到当前由本人负责的直客客户/订单/提醒/机构销售；直客提成仍按订单完成时的负责人快照汇总。超级管理员及 BD
才能读取代理商财务与经营指标。客服和直客负责人的快照不包含代理商排名、推广费、等级、
代理商来源分布或月结进度。Dashboard 导出在服务端按当前权限和日期区间重建快照。

代理商业绩排行按完成且有效的代理商订单金额汇总，不再按推广费排行。推广费数据仍保留为正数，
看板仅将其显示为红色负值。复购率以区间内完成订单客户计算；跟进完成率是区间内完成提醒数
除以到期提醒总数；待结算金额排除已结清结算单覆盖的推广费。客户数、有效成交订单数、直客提成
和权限可见能力随快照返回。

Dashboard 总营收、线上销售额和线下销售额自 2026-12-22 起按 `occurred_on`、`status=completed`、
`record_status=active`、`occurred_on IS NOT NULL`、`amount_krw` 统计（此前按 `completed_at`），并复用同一个 Order 报表范围。线上销售额对应
`source_type=direct`，线下销售额对应 `source_type=agent`；这是直客/代理商业务线映射，
不是客户获客渠道判断。超级管理员可看两项，BD 和客服只看权限范围内的代理商销售额，
直客负责人只看本人权限范围内的直客销售额。不可见的渠道指标不进入对应快照和导出。

「各机构销售额」不再固定业务时钟当前自然月，而是按看板所选统计区间汇总：`occurred_on`
落在区间内、`status=completed`、`record_status=active` 的订单按 `institution_id` 合计，
口径与机构月度销售额一致。区间恰好落在同一自然月时，面板和机构行可下钻到该月机构月度
销售总览/详情；跨月区间不提供单月下钻，避免把多月数据伪装成单月结果。超级管理员仍可看到
区间内零销售的活动机构，客服和 BD 继续受既有报表权限范围限制。

客户来源占比使用所选区间内、当前权限范围内的新建客户档案数，按 `customers.source_type`
区分直客（线上）和代理商（线下）；只有具备组织级读取权限的超级管理员与运营总监获得该全局面板。
来源行按快照中的来源列表渲染，保留零人数项；环图中心显示区间新增客户合计，与来源行合计一致。
来源行进入带 `sourceType`、`createdFrom`、`createdTo` 筛选的客户总列表，环图中心进入只保留
日期区间筛选的同一列表。该列表仅允许组织级读取角色访问，并按客户来源打开对应详情。
无客户时仍显示零人数来源项。

总客户数指标卡保持截至所选区间结束时的累计客户口径，并在卡片内以“线上/线下”小字标注同一口径
的累计客户数；该明细只在同时具备直客与代理商客户查看权限时返回并渲染，避免单一渠道角色看到
误导性的 0 值。客户统计统一使用 `customers.created_at` 系统建档时间；历史导入未提供可靠原始
建档时间时，不推断或回写真实首次建档日期。

Dashboard 快照缓存键为 `report:dashboard:v14:{ReportDataVersion}:{sha256(range|asOf|fingerprint)}`，包含统计区间、业务日期、
权限指纹与共享数据版本。PDF/HTML 导出复用同一权限化快照，展示获准的渠道销售额、区间新增客户及管理员客户来源占比。

## 剩余业务模块改造（2026-10-25，当日状态：本地未发布）

- 侧栏保留原命名路由并按总览、线上直客、线下渠道、合作机构、配置中心五类入口组织。线上团队报表由 `DirectTeamOverviewService` 汇总有效直客订单；客服提成按 `direct_order_commissions` 保存的逐单快照分月汇总，明细保留作废记录但不计入有效金额。
- `team-overview` 增加业务月份筛选、代理商客户池和逐代理商订单排行。销售数据仍按 `occurred_on` 和订单中的 `business_attribution_snapshot.business_group` 归属；已转组代理商的历史月份订单仍列在原团队。代理商客户池反映当前可见客户归属，不是历史时点客户池。BD 不能通过历史排行链接越权打开已转出代理商的当前档案。
- 客户跟进记录增加可空结果文本和可空 Reminder 外键；提醒关联唯一，跟进与提醒完成、提醒事件、通知已读和下一次提醒创建在同一事务中完成。列表提供最新跟进、下次提醒和待办状态。状态按 BusinessClock 划分为逾期、今天、3 天内即将到期、待处理或无待办；3 天为当前产品默认值，后续应确认是否需要可配置。通知铃铛按当前用户列出未读通知并允许标记已读。
- BD 季度提成页增加月份和 BD 筛选。月度销售额及逐单提成只汇总已存订单快照，不从季度确认总额反推；季度人工调整和更正差额仍单独保留在季度，不拆分到月份。
- 合作机构明细支持全部/线上/线下来源筛选，Excel 增加订单明细工作表并明确代理商贡献只统计线下订单。配置中心将现有入口分成员工与权限、合作机构资料、提成规则、基础设置四组，不改变各所有者模块的计算服务。
- 新 migration `2026_10_25_000001_extend_customer_followups_for_reminders` 仅添加 nullable `result`、nullable 唯一 `reminder_id` 外键。迁移前需按标准流程备份；若写入跟进结果或关联事实，不能直接回滚该迁移，恢复需使用核验过的数据库备份及匹配代码版本。迁移是向前兼容的新增列/索引，但旧版本不包含相应跟进工作流。
- 仍须明确后再扩展：“直客平台编号”是否为系统客户编号还是外部账号 ID；机构属性值和合作状态语义；跟进结果固定选项及即将到期天数是否需要配置。运营总监角色和权限按需求矩阵已实现；没有据未确认口径新增外部账号字段、机构分类值或跟进配置。
- 截至 2026-10-25，本段业务实现处于本地工作区，UAT/Production 未操作；后续发布状态见本页 2026-10-29 记录。目标环境仍须按标准 RC 流程备份数据库与私有文件，并核对 migration、双语页面和各角色访问范围。

线上团队概览仅允许超级管理员和直客负责人访问。超级管理员按有效直客负责人汇总，负责人仅能看到自己。
销售额、订单数和成交客户数统一按 `orders.source_type=direct`、`status=completed`、
`record_status=active` 与业务消费日期 `occurred_on` 统计；成交客户数为该月有效完成订单的不同客户数。
负责人下钻到统一订单中心时会保留月份、业务来源和负责人筛选。

客服绩效与提成月报从 `direct_order_commissions` 的逐单规则快照汇总，仅将 `status=active` 的记录
计入当月业绩；明细同时保留作废记录以供核对。费率显示使用各订单固化比例，多档费率显示为“多档”，
不会因当前规则变化而重算历史订单。负责人筛选仍受超级管理员或当前直客负责人的权限范围约束。

多维查询及其导出复用同一 AccessContext：客服按本人负责的代理客户，直客负责人按本人当前负责的
直客客户，BD 按当前代理商范围，超级管理员不受限。无 scope 的角色不返回订单；直客负责人不接收代理商筛选项，机构筛选选项按实际
可见订单收敛。客服和直客负责人的客户/提醒数据分别由 Customer/Reminder 自有 Contract 过滤；提醒聚合使用
Customer 提供的 scoped customer ID Contract，避免在报表路径物化完整提醒客户数据 DTO。

聚合缓存最长五分钟；缓存异常只记录告警并回退数据库聚合。PDF/HTML 使用同一服务端
SVG/表格快照，并保留相同区间、指标和快照生成时间。
缓存快照中的客户状态、提醒类型和其他系统标签只保存语言无关标识，页面与导出在请求 Locale 下投影文案，避免中文请求生成的缓存污染韩文输出。报表导出失败保存稳定消息键和命名参数，最近导出列表按当前 Locale 渲染；未知异常仅返回安全通用信息，不展示原始异常正文。
应用镜像在构建阶段从 Debian 的中文、韩文 TrueType 字体合并出独立的
`GNSystemSans-Regular.ttf` 和 `GNSystemSans-Bold.ttf` 供 Dompdf 使用，并在镜像构建与 CI
中校验中文、韩文、`₩`、数字和英文 glyph 以及 Regular/Bold 字形差异；升级已有开发、UAT
或生产实例时必须重建或拉取包含这两份字体的新 app 镜像，
仅重启旧容器不能修复字形缺失。

页面沿用 Phase 1 已确认的经营总览布局，而不是把全部序列平铺为统一图表网格：

- 顶部五项摘要为营收、新增客户、待跟进提醒、代理商推广费和复购率。
- 第二排为月度营收/订单组合图、代理商推广费排行和客户生命周期漏斗。
- 第三排为今日待办、最近客户和最近月结进度。

这些区域都由 Report 通过数据所有者的只读契约组装。生命周期按截至区间结束时的
去重客户计算：建档、已预约、生命周期状态已到院、已有跟进记录和至少两笔完成订单；
最近客户展示其真实来源、当前状态、建档日期和负责人。原有八项分析序列继续保留在
同一不可变快照中供服务端导出使用。

## 总览数据下钻

PR5 为经营总览的可下钻入口复用现有命名路由和页面权限：营收、复购率及月度营收/订单
趋势进入多维查询并携带当前 `dateField=occurred_on&dateFrom=...&dateTo=...`（旧 `completedFrom`/`completedTo` 仍兼容并按登记口径映射）；新增客户卡片按角色进入对应来源列表：直客负责人进入 `direct-customers.index`，客服和 BD 进入 `customers.index`，并携带 `createdFrom`/`createdTo`。超级管理员的新增客户统计包含代理商客户及直客，卡片保留合计展示但不链接单一来源列表；最近客户仍链接具体客户详情，直客经权限检查转到 `direct-customers.show`。客户列表的日期边界按 Asia/Shanghai 的自然日
解释；Dashboard 预设区间的下钻也按目标页面现有的日期粒度截止到所选结束日。代理商排行在超级管理员可见时进入对应代理商详情，提醒入口继续复用 Reminder 的
可见范围，月结入口仅对超级管理员显示；BD 季度提成入口对超级管理员和 BD 开放，BD 只读自身
归属。看板不新增数据库表、预聚合或权限模型。

客户来源占比使用加高的环图与来源明细行展示。环图中心显示区间新增客户数并进入 `/customers/all`
（携带 `createdFrom`/`createdTo`），来源项进入同一列表并额外通过 `sourceType` 预先筛选；该统一列表
只向超级管理员和运营总监开放，并对直客与代理商客户分别使用各自的详情路由。总客户数指标卡内的
线上/线下累计人数仅作展示，不新增下钻。

## 团队管理 PR2

业务组详情提供“查看全组客户”，包含未分配和负责人异常客户；客服行的“查看客户”同时携带
`businessGroupId` 与 `ownerId`，不会因客服转组后仍持有其他组客户而混入其他组结果。
客户明细复用 CustomerDirectory 的权限范围与现有客户列表，展示客户编号、姓名、状态、负责人、
代理商和创建日期。管理员用户管理中的活动业务组详情提供客户概览及全组客户入口；BD 继续从
团队管理进入，用户管理仍仅限超级管理员。

Report 提供 `/team-overview` 一级页面，用于组织和团队工作视角，不替代 Dashboard 的经营 KPI。
BD 仅能查看当前有效业务组，超级管理员可以查看全局业务组并下钻到单组详情；客服不开放该页面。
页面只通过 Customer、Reminder、Order 的只读 Application Contract 组合业务组总量、负责人工作量、
客户生命周期、提醒和自然月成交统计，并复用已有客户列表、提醒中心和业务组详情路由，不直接读取
其他模块的 Model 或 Builder。本能力不新增表、migration、缓存或后台任务。成交总额按订单
`occurred_on`、有效记录和订单归属快照统计，负责人离组或代理商转组不会重写历史团队口径；空客户状态
单独计入 `unset`。超级管理员选择业务组时顶部 KPI 切换为该组，关注卡片会分别下钻到逾期提醒、未分配客户
和待处理移交筛选。
团队统计的客户/提醒范围包含当前有效期内的全部代理商，暂停或终止状态只影响“有效代理商数”展示；
失效客服负责人名下的客户单独计入负责人异常。超级管理员单组下钻会把业务组编号传给客户和提醒页面，
目标页面及 Order 读取器会重新校验当前访问权限。历史完成订单缺少归属快照时，发布前使用
`app:backfill-order-attribution-snapshots` 先预览异常，确认唯一匹配后再用显式 `--apply --actor --reason`
逐单写入并审计，无法匹配的订单不会被自动猜测。

## 配置与数据所有权

- Config：机构、施术项目/翻译语种字典、查询分页数和看板刷新秒数。
- Customer：客户状态、流转和直客渠道；渠道维护组件嵌入现有直客业务配置页，读写与审计仍在 Customer Application 内完成。
- Agent：类型代码、政策体系和等级。
- Settlement：机构费率、代理商特批和月结周期。
- Auth：内部用户邀请、四种业务角色、业务组成员有效期、启停与会话撤销。

订单和预约保存可空字典引用及原始名称快照；停用项不再用于新录入，但历史展示不受
重命名影响。用户停用会递增会话版本，使数据库或 Redis 中的旧会话都失效；禁止
停用自己或最后一个启用中的超级管理员。

代理商配置、客户状态流转及 Settlement 费率/月结配置各自保存 JSONB 快照并公开历史、差异和回滚
Application Contract。回滚在所有者事务中保存回滚前版本、恢复目标、写入新的
回滚记录、失效缓存并审计；订单推广费快照、结算文档和已结算内容不重新计算。

## PR6 BD 季度提成入口

Report 只提供 Dashboard 和侧栏导航，不读取 BD 季度提成表。季度规则版本、预览、正式生成、
审核、确认、人工调整和订单更正差额均由 Settlement 页面及其 Application Service 负责；
超级管理员可操作完整流程，BD 只能在自己的业务归属范围内查看已生成历史。直接访问 URL、
Livewire 动作和下载仍由 Settlement 的权限范围重新检查。

## 跨模块与运行要求

Report 只协调数据所有者的只读 Application Contract/Data；Order 执行分页事实
查询，其他模块负责筛选解析、批量名称和所属聚合。Config 页面同样只调用数据所有者
公开的写入/历史契约。跨模块不暴露 Model 或 Builder。

生产必须运行 Queue 与 Scheduler、配置 SMTP，并把私有导出目录持久挂载。发布使用
兼容迁移与双写代码；回退旧镜像继续依赖保留的 `completed_on`。完整门禁与 UAT
至少包括：

```bash
docker compose exec app composer ci:check
docker compose exec vite npm run build
```

真实规模 UAT 还需执行 `EXPLAIN ANALYZE`，目标为多维查询 < 1 秒、看板首屏
< 2 秒；未达标先调整索引和查询，预聚合另行立项。
