# GN-System 小白运维指南

## 2026-12-13 权限入口整合与客服看组内客户调整（本机，未发布）

本次在本机代码区将“角色与权限”收纳进左侧“配置中心”菜单，清理了权限页面中的中韩混排文字，并按最新确认规则调整了两项约束：第一，客服现在可以只读查看同业务组同事的客户列表与详情（联系方式和证件仍会打码隐藏，且不可编辑，只能改自己负责的客户），对应新增了自动升级脚本 `2026_12_13_000100_update_customer_service_group_view_template.php`；第二，超级管理员和运营总监这类固定系统身份今后只能由超级管理员来创建、调整或停用。此外，模拟登录入口在正式生产环境已彻底关闭且模拟期间禁止改权限。

本机完整门禁已通过（750 项测试 / 8,061 条断言，前端 597 个模块构建成功）。该迁移目前尚未应用到开发库 `gn_system`，UAT 和生产服务器均未部署或验收；发布前仍须按正式发布流程备份后再升级。

## 2026-12-12 权限编辑和业务组检查：只在本机验证，未发布

本机开发库已经有 11 月 13 日和 12 月 10 日的三项相关迁移，不要按下面的旧状态重复操作。本次没有执行开发库迁移，也没有操作 UAT 或生产环境。

编辑角色时，全选和取消针对整个模块，包括搜索没显示的项目，只改你有权配置的普通权限。灰色项保持原样；仅能授权所属业务组时，预览应显示所属业务组而不是本人。敏感和高风险项由超管单独选择。若提示模板只读，先看原因：版本冲突请保留草稿后重新加载；权限未登记或超出管理范围，请联系管理员。

更新后请刷新权限页，选择员工后先加载再编辑。如果提示版本冲突，先记下自己的修改，再重新加载、核对别人已保存的内容，不要直接重复提交。恢复继承、添加角色或修改共享模板，可能让原本受限的操作重新可用。例如，扩大客户查看范围，也可能让组内敏感资料变得可见。超出委托时请交给有权的管理员复核，不要改选“允许”绕过。验收时在 UAT 用两个窗口测试冲突，不在生产账号上演练。若发生错误授权，立即暂停修改并联系维护人员核查审计；退回旧版本不会自动撤销授权。

新增或编辑角色时，先点“查看变更”，核对新增和移除的权限、调整的范围及风险。持有角色不等于授权一定变化，个人禁止或其他角色可能抵消本次调整。没有查看员工权限时，只能看到持有人总数，不能当作无人受影响。若提示重新预览，草稿还在，重新查看并确认后再保存。

新版本提供两项只读检查：`app:permission-baseline` 查看权限和入口，加 `--stored` 可以对比预置角色；`app:business-group-diagnostics` 统计未来归属和异常。它们不会改权限或修数据。未来安排和管理员调整过的模板不一定有错。若检查失败或报异常，请暂停后续切换并联系维护人员，不要重置模板、清库或回滚迁移。服务器须先核对版本、备份、迁移和业务日期，按[完整运维手册](operations-manual.md)验收。

## 2026-12-10 客户管理系统综合优化改造：本机实现完成，尚未发布

分支 `feature/crm-optimization-plan` 已完成客户管理系统综合优化（订单详情与卡片、结算日期、历史推广费导入校验、看板统计口径、直客提醒、机构月销售时间轴、侧栏精简和业务组生命周期管理），但尚未发布到服务器：

- 本机完整门禁通过：689 项测试 / 5,923 条断言，前端构建成功。新增数据库迁移 `2026_12_10_000100_add_business_group_assignment_cancellation.php` 尚未应用到开发库 `gn_system`，测试仅使用独立测试库 `gn_system_test`。
- UAT 与 Production 本轮未操作、未迁移、未部署、未验收；本机门禁通过不代表服务器已升级或验收通过。
- 后续部署前仍需先备份数据库与私有文件并走标准 RC 流程；部署后可运行只读诊断命令 `php artisan app:business-anomalies` 核对历史已完成代理商订单是否缺少推广费快照（不会自动改数据）。
- 导入历史订单时，Excel 必须填写真实的「实际消费日期」和原始推广费比例/金额，旧预检记录需重新解析；看板缓存会自动切到新版本号 `v11`，无需清空 Redis。
- 业务组归属产生撤销记录后不支持直接回滚该迁移；如需回退，请按[完整运维手册](operations-manual.md)使用已验证备份恢复或发布修复版本。

## 2026-11-19 权限改造当前状态：本机实现与门禁完成，尚未发布

这次按模块细分权限的实现和本机验证已经完成，但不能当作已经发布：

- 完整后端门禁通过：660 项测试、5,715 条断言；前端构建转换 597 个模块。迁移尚未应用到开发库 `gn_system`，测试只连接独立测试数据库。
- UAT 和 Production 本轮没有操作、没有迁移、没有部署，也没有针对新权限体系做目标环境验收。本机门禁通过不等于服务器已验收。
- 以后准备升级时，先确认环境和数据库名称，备份数据库及私有文件，核对用户、角色、个人覆盖、当前/未来岗位和直客负责人，再安排维护窗口，停止新的员工操作并排空或取消旧员工队列任务和调度，最后用标准 RC 发布流程执行。测试只能使用独立测试数据库，不能清空开发库。
- 不要运行 `migrate:fresh`、`docker compose down -v`，也不要直接执行 SQL 修改权限或岗位。新权限数据产生后不能把程序直接切回旧的单角色 `users.role` 模型；出问题时使用已验证备份恢复，或发布修复版本。
- 网页请求不能靠传入空操作人或其他登录参数变成系统管理员。自动月结只能由受限的 `SystemOperation`/调度入口运行；提醒和同步任务也使用受限入口。员工提交的导入和人工月结会保存权限版本、操作和 `task_token`；导出使用独立 export ID，并复核已有权限快照和资源清单。排队、执行、重试、下载时都会重新检查当前权限；旧任务没有有效指纹时必须失效并重新发起。
- `users.permission_version` 只会递增。撤权、停用、角色或范围变化不会让旧任务恢复授权；已经完成的业务事实不自动回滚，未执行任务按授权失效处理。恢复时必须同时恢复匹配的程序、数据库、私有文件和队列状态，不能只切回旧镜像或直接退回旧单角色权限模型。

本节只说明当前状态。真正部署前，请继续阅读本手册下面的历史发布记录和[完整运维手册](operations-manual.md)，并完成目标环境的单独验收。

## 2026-11-03 v0.8.1 已正式发布，UAT 验收通过，Production 未部署

UAT 现在运行候选版本 `v0.8.1-rc.1`，标签指向提交
`93b394d4b231f6ba80f444598abaa6d79bc9de47`。GitHub 发布检查和镜像构建成功；app/web
镜像摘要分别为 `sha256:1962dfaed3d74afd4ef828443af7d87da05d989fa4f856e201d3911da119bc2d`、
`sha256:4a0f0431b46d26dc8f9cf501b8009889afb30e70888d0c9f6d8801bc82f02be4`。
用户于 2026-11-03 指示创建正式版，确认 RC1 UAT 验收完成。正式标签 `v0.8.1` 与 RC1 指向同一提交；正式镜像工作流
已成功按原 digest 晋级，未重新构建。

UAT app、web、PostgreSQL、Redis 健康，queue 和 scheduler 正在运行。严格 TLS 下三个健康接口
`/up`、`/health`、`/health/operations` 都返回 200；HTTP 访问会以 301 跳转到 HTTPS。
升级前备份已验证，位于
`/srv/gn-system/data/backups/GN-System UAT/2026-11-03-00-12-47.zip`（71,238,483 bytes，255 个文件/目录）。
迁移没有待执行项，`.env.uat` 为 UAT 配置且权限是 `0600`。

UAT 仍运行已验收的 `v0.8.1-rc.1` 镜像，内容与正式版完全相同。验收后，发布台账 `current` 和 `history.tsv` 已更新到 RC1，
并清理了校验过的服务器临时传输包；部署前备份继续保留。部署前曾发现容器和 `.env.uat` 指向 RC4，而旧台账停在 RC3。
Production 没有变更或部署。下面的 RC3 和 RC2 说明是历史记录。


## 2026-10-31 v0.8.0-rc.3 已构建，等待 UAT 管理员认证后部署

RC3 标签指向 `ab1cb51eef90347c90d38ee4a6cb44b16e1da931`，GitHub 发布门禁与 app/web 镜像构建均成功。
镜像 digest：app `sha256:be51649457712b42030e8f707306c0f91d136fb35f43b8a5d083b96954fe3dc6`，
web `sha256:416c3c73a9cee5cebfe326012d9ceeaa7f83d0b30fa9882772fd34d9f1f65298`。离线包大小 369,907,200 bytes，
SHA-256 `43bd4157c777353b8fa6b1aa9f101ac850567722b45176f866746208c6acdba7`；已传到服务器 `/tmp`，校验一致。

UAT 仓库当前只读核验在旧 RC2 提交，且干净。服务器要求管理员密码，暂未导入镜像、做部署备份或切换服务；
RC3 还没有部署，也没有重新验收。请管理员通过安全的交互终端完成认证后，再按[局域网离线镜像部署](offline-deployment.md)
继续。密码不要发送到聊天。Production 尚未变更；用户已确认规范地址为 `https://192.168.0.141`。当前证书含该 IP SAN，
Windows 系统 CA 验证通过，有效期至 2027-08-11；三个健康接口返回 200。备份和发布台账仍需管理员权限核实。

## 2026-10-30 UAT 已验收 v0.8.0-rc.2；Production 尚未升级

UAT 已按[局域网离线镜像部署](offline-deployment.md)运行 `v0.8.0-rc.2`，不可变标签指向提交
`ce411b7700509a4322752c40c786f94b6adc9ddb`。部署前备份
`/srv/gn-system/data/backups/GN-System UAT/2026-10-30-18-41-50.zip`（68.02 MB、257 个文件/目录）已校验完整。
服务器 `.env.uat` 记录 RC2、权限为 `0600`，实际数据库为 `gn_system_uat`；升级没有待执行的 migration，
六个服务运行，严格 TLS 的 `/up`、`/health`、`/health/operations` 均返回 200，队列和调度健康。
用户于 2026-10-30 22:28（Asia/Shanghai）确认 RC2 业务验收通过；UAT 发布台账已更新到 RC2，服务器传输包已清理，旧镜像保留。

Production 目前仍运行 `v0.6.2`。服务器代码仓库停留在旧提交并有未提交改动，其中生产 URL 修正已合入 `v0.8.0-rc.3`，
但 RC3 尚未部署到 UAT 或重新验收，不能创建正式标签。不能直接覆盖服务器文件。用户已确认 Production 的 `APP_URL` 为
`https://192.168.0.141`；证书 IP SAN、有效期及 Windows 系统 CA 信任已核验，三个健康接口返回 200。发布台账缺失，生产备份仍未核验；
正式升级前先完成备份和台账检查。
完整步骤、镜像摘要和备份路径见[完整运维手册](operations-manual.md)。

## 2026-10-30 v0.8.0-rc.1 部署与业务验收记录（RC2 发布前）

本节是 RC1 部署时的记录；RC1 时“新代码尚未部署”等描述不代表当前 RC2 状态，请以上方记录为准。

后续用用户历史表和新增跨月订单夹具做了[联合验收](business-flow-uat-review.md)。原表有 84/94 行预检错误，
没有正式覆盖旧数据；独立样本的混合月结、费率快照和负余额结转结果一致。但历史导入后仍缺明细、到院及业务归属资料，
新增业务还可能缺机构费率，不能把“导入成功”当作“全部流程可用”。后续已在网页完成独立样本导入、跨月登记、
已付款连续更正和保护验证；发现当期历史月结不纳入追加消费、“已完成”归草稿及终止合作页面报错，仍不能标记全部通过。
服务测试已回滚；网页验收样本和审计保留，最终 22 笔订单、23 位客户、9 批次。两个测试代理已暂停，
时间模拟关闭、后台恢复、临时超管停用；Production 未操作。
之后在本地新分支修复了这三项代码问题并补了测试，也调整了客户来源占比看板；PHP 语法、静态检查、文档检查和前端构建通过，
后续通过授权执行环境连接 Docker，相关测试通过 31 项、完整本地测试通过 601 项，前端构建通过；本机浏览器已确认新布局生效。
此前没有生效的旧样式已通过重启本机 Vite 开发服务刷新。新代码没有部署或创建新 RC；服务器 UAT 仍运行 `v0.8.0-rc.1`，
仍需等新候选部署后重新验收，不能把本机检查当作服务器验收。

UAT 已按[局域网离线镜像部署](offline-deployment.md)运行 `v0.8.0-rc.1`。本机下载并核对 app/web 镜像后，
导出到 D 盘、通过局域网传输，再在服务器校验和导入。重新生成的全量备份为 68.14 MB / 227 个文件，
归档完整性检查通过；三项数据库迁移均已完成（batch 12 / Ran）。六个服务运行，三个 HTTPS 健康地址
均返回 200，队列和调度心跳正常；Production 没有操作。

Windows 电脑也能通过严格 HTTPS 访问健康页；未登录访问订单页会转到登录页。本轮本地完整检查通过
596 项测试 / 4261 条断言，前端构建通过，文档检查通过；这些结果不能替代下面列出的 UAT 页面业务验收。

后续已用独立隔离浏览器和专用超管完成页面验收：19 个主要页面可访问，正常 TOTP 登录通过，凭证为空时拒绝，
仅截图和仅小票分别成功登记 #31/#32；登录后可下载凭证，未登录被转到登录页。通过 UAT 自带角色切换，
验证 BD、客服 A1/A2 的配置/报表限制和客户范围。测试客户 #29 保留；两笔测试订单已取消、推广费清除，
临时超管 #9 已停用，已有会话失效。老板/运营总监、Excel 回传、导入和月结完整流程仍待验收。
按线下指南，发布标记 `current` 和 `history.tsv` 暂保留
原来的 `v0.6.0-rc.1`，当前运行的应用镜像已经是新候选；请不要仅凭发布标记判断运行版本。验收通过后再更新
发布记录、删除服务器传输包，旧镜像继续保留。

只读检查发现历史资料仍需核对：11 笔订单缺项目明细、2 笔完成订单未关联到院记录、11 条完成到院记录缺实际时间、
35 张月结缺付款截止日。本次没有猜测补填或重算历史订单。完整备份路径、检查结果和待验步骤见
[完整运维手册](operations-manual.md)。此前 GHCR 下载失败已通过离线转运解决；10 月 22 日历史验收说明
与服务器发布历史的差异仍待核对。

## 2026-10-28 角色视角验收修复（当日状态：本地 PR，尚未合入）

截至 10 月 28 日，需求文档中的运营总监角色已在本地 PR 实现，登录需要双因素认证。运营总监可以查看全公司业务页面、机构报表和业务配置；不能修改客户或订单、查看完整敏感证件信息、做财务更正、管理超级管理员账户或打开数据维护/时间模拟/审计日志。

本次还限制机构月报和导出只由老板、运营总监使用，并补上团队月报 BD 筛选、客户所属 BD 筛选和 PDF 订单来源。新增 migration `2026_10_28_000100_add_operations_director_role`，用于让数据库接受运营总监角色；没有依赖、环境变量或服务器操作。该 PR 在 10 月 28 日尚未合入；当前候选和 UAT 状态见本指南顶部当前状态。发布时按标准发布或离线指南运行 migration，不能手工改数据库约束。该角色仍有账号时，migration 会拒绝回滚；先按批准的账号处置流程处理并评估后才能回滚。

团队月报的 BD 筛选只使用当前有效的业务组归属，历史 BD 不会混进选项或替代当前负责人。本地开发库目前没有有效且已接受的 BD 经理归属，所以浏览器页面按设计隐藏筛选器；Feature 测试验证有效 BD 存在时筛选器会出现。本轮 `docker compose exec app composer ci:check` 通过（595 项测试、4192 条断言；代码风格、静态分析、架构和文档检查通过）；`docker compose exec vite npm run build` 成功转换 597 个模块。Codex 浏览器只读检查了 Dashboard、机构月报、客户列表和团队月报，没有提交表单或写入业务数据。其他角色的路由与操作边界由 Feature 测试验证；浏览器没有使用各角色的独立账号。正式发布前仍要在 RC 使用老板、运营总监、线上负责人和 BD 经理账号逐一复验，不能用本机结果代替 UAT。

机构属性分类、合作状态和订单状态可配置规则还没有明确口径，暂未改数据结构或状态逻辑。完整环境步骤见[完整运维手册](operations-manual.md)。

## 2026-10-25 剩余业务模块改造（尚未发布）

本机 `develop` 工作区已完成剩余业务模块实现，并在 Codex 内置浏览器对总览、提醒中心、客户/订单详情、团队与提成、机构明细和配置中心做了只读检查；没有提交表单或写入业务数据。改造包含一个跟进记录 migration：新增可空跟进结果和提醒关联。

完整本地门禁已通过：`docker compose exec app composer ci:check` 为 589 项测试、4130 条断言通过；
`docker compose exec vite npm run build` 成功转换 597 个模块。PHPUnit 结果缓存权限和 Vite 大包体积各有非阻断警告。

运行中的应用已核实为本地环境，实际数据库是 `gn_system`；跟进 migration 已应用并确认状态为 `Ran`（batch 31）。自动化测试使用隔离的 `gn_system_test`。
没有连接 UAT/Production，也没有在那里迁移或部署。Codex 浏览器的只读检查不代表 UAT 验收。

未来发布时先按完整运维手册备份目标环境数据库和私有文件，通过正常 RC 发布脚本执行 migration。旧程序可忽略新增列；
若跟进结果或提醒关联已产生，不能直接回滚 migration，因为回滚会删除这些数据。恢复时要使用验证过的数据库备份和匹配的程序版本。
页面上线前还要在 UAT 用相应角色检查导航、权限、客户跟进、站内通知、月报及机构明细导出；当前自动化门禁已通过，但 UAT 验收尚未完成。

截至 10 月 25 日，市场部运营总监是否需要独立角色仍待确认；10 月 28 日已按需求矩阵在未合并 PR 中新增，目标环境尚未验收。
外部平台账号编号、机构属性/合作状态分类、跟进结果选项及提醒天数仍待业务确认，当前没有增加相关字段或状态逻辑。
已同步核对[完整运维手册](operations-manual.md)。

## 2026-10-22 正式版本 v0.7.0 已推送

你已确认服务器 UAT 验收通过，正式标签 `v0.7.0` 已推送，与已验收的 `v0.7.0-rc.1` 固定在同一提交
`4d81dca1685eb9fb324ba0d0d71d48d8356eb4d4`，与发布时的 `main` 一致。
[正式发布流水线](https://github.com/Moh114514/GN-System/actions/runs/39781680735)成功，直接晋级原来的
app/web 镜像，没有重新构建；已分别读取正式版和 RC 的摘要，确认完全一致。完整镜像引用和 digest
见[完整运维手册](operations-manual.md)。正式标签推送检查通过 579 项测试/3928 断言和前端构建。

Agent 本轮没有连接或更新生产服务器。生产升级前先按完整手册核验数据库与私有文件备份，进入
`/srv/gn-system/production/repository` 获取标签并切换到 detached `v0.7.0`，把独立 `.env.production`
的 `RELEASE_TAG` 改成 `v0.7.0`、权限保持 `0600`，核对镜像摘要后运行仓库发布脚本。
UAT 与生产继续使用各自的配置、数据和发布历史。不要在服务器改业务代码、安装应用依赖或重新构建镜像。

本版包含新的订单 migration；生产升级后仍需检查旧到院资料、订单登记/追加、月结差额/结转和三个健康接口、
队列/调度、文件下载。写入新业务事实后不能直接回滚 migration，恢复要用已核验的数据库与私有文件备份，
同时恢复匹配应用版本。生产是否已更新、迁移及健康检查是否通过，需要在目标环境部署后核对。
两份运维指南已同步；后续文档记录在 `develop` 更新，不改变已验收发布提交或现有标签。
下方日期记录保留对应阶段当时状态。

## 2026-10-22 新 UAT 候选版本 v0.7.0-rc.1

订单和月结改造已通过 PR #52、#53 合入，候选标签 `v0.7.0-rc.1` 固定在提交 `4d81dca`；创建和推送时已核对
与 `main` 一致。本机和标签推送检查通过 579 项测试/3928 断言、前端构建及 PHP/npm 安全审计。
先查看 [RC 发布流水线](https://github.com/Moh114514/GN-System/actions/runs/39776845868)，确认成功后再核对
app/web 两个镜像；完整引用和摘要核对命令见完整运维手册。标签存在不代表服务器已更新或业务已验收。

本轮没有连接服务器部署或迁移。更新 UAT 前先按完整手册备份数据库和私有文件，在 UAT 独立目录切换明确的
`v0.7.0-rc.1` 标签，修改独立 `.env.uat` 的 `RELEASE_TAG`，权限保持 `0600`，再运行发布脚本。
本版有新的订单 migration，开放页面前先检查异常并核对旧到院记录。之后测试登记、同次追加、月结差额和结转；
生产继续使用独立目录和数据，等待 UAT 验收。写入新业务事实后不能直接回滚 migration，恢复时需要经过核验的
数据库与私有文件备份，并配套恢复应用版本。

此后的文档记录会在 `develop` 更新，不移动 RC；正式版必须使用本 RC 的同一提交和已验收镜像，不能重新构建。
下方日期记录描述当时进展，当前候选版本以上述流水线与完整手册为准。

## 2026-10-22 新 UAT 候选发布准备

本轮计划合并后发布 `v0.7.0-rc.1`，目前尚未创建标签或部署服务器。RC 成功后需确认 app/web 两个镜像均可读取，
再按完整手册备份并更新 UAT；生产继续保持独立目录和环境，等待 UAT 业务验收。

发布前发现前端构建工具 Vite 的安全公告，已把锁定版本从 `8.1.5` 定向升级为 `8.1.6`，PHP/npm 审计通过。
本机使用更新后的锁文件安装；服务器继续使用 CI 生成的镜像，不要手工安装 npm 包。没有新增环境变量或额外迁移。
回退旧镜像会回退安全补丁；本轮订单 migration 的备份、旧到院资料核对及恢复要求继续适用。

## 2026-10-22 审查修复与旧到院资料核对（尚未发布）

现有改造已保存为本地提交 `47968a0`；后续修复的完整本地门禁通过 579 项测试/3928 断言，容器内前端构建通过。
修复没有新增数据库迁移或配置，服务器 UAT/生产的实际部署、迁移和验收状态没有改变。

正式发布仍须分别备份两套环境，走 RC 和发布脚本。迁移完成、开放页面之前，运行异常检查，特别查看
“已到院记录缺少实际到院时间”。这类旧客户需要管理员核对原始凭据，然后在对应环境 app 容器内运行
`php artisan app:backfill-appointment-arrival <预约ID> --arrived-at="YYYY-MM-DD HH:MM:SS"` 预览。
时间统一按中国时区填写；核对预约、客户、机构和时间后，追加
`--apply --actor=<启用的超级管理员ID> --reason="凭据及核对原因"` 才会保存，并留下审计记录。
已有时间不能覆盖，缺凭据的记录先保留异常，不要猜日期。

补录后再检查异常，并验证旧客户可登记、同次追加不重复随访、月结预览与生成一致、已付款账单不能回退、
终止合作后的差额仍可结转。开发/UAT 可按现有配置使用测试时钟，生产使用真实时间。写入业务事实后不能直接
回滚迁移；有问题按完整手册使用经过核验的备份恢复，数据库、私有文件及应用版本要匹配。

## 2026-10-20 本地未发布变更：先不要部署

本地功能分支增加了订单登记、到院和月结差额改动及一份数据库 migration，尚未合入、创建 RC 或部署。Docker 已恢复，
测试数据库已核对为独立的 `gn_system_test`；定向测试及容器内前端构建已通过，完整门禁结果以本轮交付记录为准。
服务器当前状态不能由这份本地代码推断出来，请不要在 UAT 或生产手工执行该 migration。

后续发布前要先按完整手册完成本地门禁、RC 与 UAT 验收，并分别备份目标环境。迁移完成后，先运行只读异常检查
`php artisan app:business-anomalies`，把异常清单交给管理员处理；命令只列出数量和样本 ID，不会替你修数据。
新到院、订单登记、月结截止日或差额写入后不能直接回滚 migration，需按完整手册使用经过核验的备份恢复。
旧账单和历史导入不会自动套用新的付款截止日；清单里缺少截止日的账单，要先核对付款凭据再处理。

## 2026-10-15 正式版本 v0.6.2（当前已发布制品）

## 2026-10-15 正式版本 v0.6.2（先看这里）

`v0.6.2-rc.1` 与 `v0.6.2` 均指向 `main` 发布提交 `20275f6`，
[RC 构建](https://github.com/Moh114514/GN-System/actions/runs/38745069895)和
[正式晋级](https://github.com/Moh114514/GN-System/actions/runs/38749794915)均成功。两个正式镜像与 RC 的摘要已逐一核对相同，
没有重新构建；完整摘要见[完整运维手册](operations-manual.md)。本机、标签推送检查和 RC 均通过 558 项测试/3747 断言及前端构建。
用户确认业务 UAT 已验收通过，生产部署由用户自己操作；Agent 未连上服务器复核，不能把镜像发布写成生产上线。

此前 `v0.6.1` 的正式标签与 RC 不在同一提交，因此正式发布失败，没有生成该版本的 app/web 镜像。
保留旧标签，改用 `v0.6.2`。截图中生产部分服务已停止，是否恢复仍需现场检查。
在生产独立仓库 `/srv/gn-system/production/repository` 获取标签并切换 detached `v0.6.2`，将
`.env.production` 的 `RELEASE_TAG` 改为 `v0.6.2`，保持权限 `0600`。先执行
`sudo docker compose --env-file .env.production -f compose.production.yaml pull`，确认成功后再运行
`sudo ./deploy/deploy.sh .env.production`。镜像拉取失败时先排查，不要反复运行会停止服务的发布脚本。
完成后检查服务和三个健康接口，并用 `sudo cat /srv/gn-system/production/releases/current` 确认版本；
发布历史文件权限不足时使用 sudo 读取，不放宽权限。本版相对 `v0.6.0` 没有新迁移，回退仍按完整手册保留数据，
注意旧版必填表单和安全补丁差异。UAT 仍使用 `/srv/gn-system/repository` 和独立环境文件。
以下日期记录说明当时状态，当前发布结果以本节为准。

## 2026-10-15 客户档案调整说明

客户和直客的意向、联系方式、出生日期均可不填。管理员/BD 可以留空负责人，之后通过现有分配操作指定；
客服和直客负责人建档自动归属本人。未分配直客只有管理员能查看和分配，完成订单前要先分配，以免错算提成。
清空联系方式需要确认；清空生日会取消旧生日待办，保留已完成和已发送历史。分配客户会同步预约及未完成提醒。

本轮及前轮修复已按功能 PR → `develop` → `main` 交付并纳入 `v0.6.2`，服务器部署核验状态见顶部。
没有新增数据库迁移或环境配置。本机 558 项测试/3747 断言和前端构建通过，
浏览器已验证管理员、BD、客服；本机没有直客负责人账号，该角色还需要在目标环境手工检查。
超长内容会被拒绝，但提示显示 `validation.max.string`，这处文案问题尚未修复。先分别备份 UAT/生产数据，按完整手册
发布 RC，在 UAT 检查两种客户的空值保存/补填、四种角色权限、负责人分配、生日提醒及订单登记，再安排生产。
合并前还发现两个现有 Symfony 包的安全公告，锁文件已定向更新到 `http-foundation 7.4.19` 和 `yaml 7.4.18`，
新锁文件的本机和远端审计、门禁均已通过。本机安装依赖时可按完整手册处理容器依赖卷权限；服务器只使用标准流程构建的修复镜像，
不要登录服务器手工安装 Composer 包。本机更新不代表 UAT/生产已经升级；回退时也要核对旧镜像的依赖版本。
如需回退，使用上一已验证镜像并保留客户数据；旧版可能要求补齐字段后才能编辑，不要填造生日或把管理员当负责人。

## 2026-10-14 修复说明

本次本地修复后，手工登记、客户详情 Excel 回传、机构回传中心都只需沟通截图或结算小票合计至少一份，
仍可传多份。团队可以查看全组客户（包括未分配客户），点击客服只查看该业务组内的客户；管理员在
业务组详情也有客户入口。看板改为“最近结算进度”。修复已纳入 `v0.6.2`，部署核验状态见顶部，没有新增数据库迁移或环境配置。

发布前按完整手册分别核对和备份 UAT、生产。先在 UAT 的三个入口检查：仅截图、仅小票、两类、多文件
均能登记；不传、错误类型、超限文件均被拒绝；BD 不能看到其他组客户。验收后再按 RC 流程安排生产。
如需回退，使用上一已验证标签和标准部署脚本，保留已登记的单类凭证订单及文件；旧版会恢复两类必填规则，
不要清空数据库或删除凭证。

邀请邮件仍需检查各服务器实际邮件配置和发送日志。“已发送”不能证明收件成功；失败后使用“重新发送邀请”。
修改邮件环境文件后，UAT 使用完整手册的 `./deploy/reload-config.sh uat`；生产使用标准部署流程的
`./deploy/deploy.sh .env.production`，不能套用仅限 UAT 的重载脚本。排查时不要公开 SMTP 密码或邀请链接中的 Token。

## 2026-10-12 正式版本（先看这里）

`v0.6.0` 标签和正式 app/web 镜像已经发布，[正式工作流](https://github.com/Moh114514/GN-System/actions/runs/38236014809)
成功。它复用 `v0.6.0-rc.1` 的提交 `290a368` 和两个镜像 digest，没有重新构建。
完整 digest 记录见[完整运维手册](operations-manual.md)。本机完整检查再次通过
503 项测试/3284 断言，前端构建和推送检查通过。

这次是用户知悉 UAT 前置要求后明确要求晋级正式制品，不能据此认为 UAT 已验收。
服务器 SSH 仍连接超时；UAT/生产均未部署本次版本，数据、备份和实际版本未核实。
服务器恢复连接后，仍须先检查、分别备份、部署 UAT 并验收，再安排生产上线。
不要因标签存在就跳过这些步骤，也不要重置数据库。两套环境路径仍按本指南使用。
下方日期记录只说明对应日期当时状态。

## 2026-10-09 最新候选版本（先看这里）

直客方案和管理员渠道维护已经通过 PR #41、PR #42 合入 `develop`、`main`。
候选标签 `v0.6.0-rc.1` 已创建并上传，对应发布提交 `290a368`；镜像是否发布成功及
digest 请查看[RC 工作流](https://github.com/Moh114514/GN-System/actions/runs/37924051352)。
标签存在不代表 UAT 已验收或生产已部署，正式 `v0.6.0` 仍未创建；服务器实际版本、备份
和数据库状态待核验。UAT 通过后才能使用同一提交和同一镜像 digest 晋级生产。

最终发布代码的本地完整检查通过 503 项测试/3284 断言，前端构建成功；渠道单文件回归
8 项/104 断言通过，共享推送检查再次通过。当天额外联网审计因网络失败，不能记为通过；
同一提交的 GitHub CI 已通过最新安全审计。本机结果不能代替 UAT/生产验收。

本机 Docker 再次启动失败是残留 socket 无法被 Windows 访问，不是数据库损坏。
已退出 Docker，保存改名两处仅含运行时 socket 的目录，再启动成功；没有恢复出厂设置
或删除数据卷。此操作只适用于已确认的本机问题，详细路径和检查条件见完整运维手册，
不要直接套用到 Linux 服务器。七个开发服务及健康检查恢复，10 用户/200 客户/250 订单
的新模拟数据保留；旧开发数据仍未找回。测试继续使用独立 `gn_system_test`。

## 2026-10-07 发布准备（先看这里）

直客方案 PR1–PR6 和审查修复在 PR #41 中。本次先完成本地验收、依次合入 `develop`、
`main`，再发布 `v0.6.0-rc.1` 镜像。正式 `v0.6.0` 要等 UAT 验收通过，并使用同一
提交和同一镜像 digest；不能重新构建正式镜像。

发布准备时 GitHub 最新正式标签为 `v0.5.3`，对应 RC 为 `v0.5.3-rc.1`，提交均为
`9001f7b`。标签存在不代表服务器已经部署。此次连接 `192.168.0.141:22` 超时，
UAT 和生产当前运行版本、备份和数据库状态都待核验，服务器部署暂缓。恢复连接后要先
只读检查，再分别备份、迁移、部署和验收；保留已有数据，不运行 UAT reset。
后续合并、标签和镜像结果以 GitHub PR 与发布工作流为准；下方旧日期记录只说明当时状态。

本次还补齐“直客业务配置”内的管理员渠道维护，可以新增、改显示名称/排序和启停。
渠道代码保存后不变；停用后不能新增选择，已有客户仍可保留原渠道编辑，历史订单不改写。
这次补齐不增加数据库迁移、依赖或环境变量，UAT 要检查管理员操作及普通角色越权拒绝。
本机旧 Docker 容器和卷未找到，已按用户授权重建七个开发服务，旧开发数据未恢复；
本机测试只连接独立测试库，不代表 UAT 或生产已经部署、恢复或验收。

发布前还修复了已有 PHP/前端依赖的安全审计问题，正常运行和数据库结构不变。
开发机使用新的锁文件安装；服务器直接部署新的 RC 镜像，不手动更新依赖。
并行启动工具的子依赖临时固定到安全版本，具体版本与移除条件见完整运维手册。

## 最近一次开发状态（2026-09-30）

直客 PR #41 审查修复仍在 open PR 中，尚未合入 `develop`。订单转移后，旧负责人的直客提成不会显示给新负责人；代理商客户列表只展示代理商来源，直客负责人不能读取其他负责人的候选信息；订单卡片按来源显示，历史日期不补出午夜时间。本轮定向测试通过 101 项/886 断言，本地完整门禁通过（495 项测试/3178 断言），前端构建成功（597 个模块；主 JS chunk 为 1,124.64 kB，超过 500 kB 提示）。
本轮将客户管理、团队管理、配置中心统一为点击整行展开/收起，具体页面从子菜单进入。直客详情、高亮与返回路径已分开；直客负责人不能打开代理商客户页面，客服列表只显示本人客户涉及的代理商筛选项。新增客户卡按角色进入对应列表，管理员的两类客户合计卡仅展示数字；长订单卡片可自动增高。三个菜单的本机浏览器操作已验证，直客详情与角色权限通过独立测试数据库验证；目标环境仍要用实际账号检查。

本轮没有新增 migration 或环境配置，三套环境沿用相同页面与权限规则。代码尚未发布，UAT reset 和本 PR 已有 migration 均未在目标环境执行。不要在服务器上直接部署 `codex/direct-customer-follow-up`；待合入 `develop`、创建递增 RC 并按完整发布手册
完成备份、migration、规则核对和 UAT 验收后，才能进入服务器发布流程。

> 维护要求：系统状态发生变化时，必须同时核对本指南和[完整运维手册](operations-manual.md)。
> 两份文档面向不同读者，但环境、版本、部署状态和已知问题等事实必须保持一致；如果
> 某次变化不影响其中一份，也要在 Pull Request 中说明已经核对。

> 发布准备基线：2026-10-07
>
> 适用服务器：Ubuntu Server 24.04 LTS，局域网地址 `192.168.0.141`
>
> 当前情况：已核实仓库最新正式标签 `v0.5.3`、RC `v0.5.3-rc.1`；服务器连接超时，UAT/Production 实际部署与验收状态待核验

这份文档写给不熟悉 Linux、Docker 和服务器的人。它主要解决四件事：

1. 从局域网内的 Windows 电脑连接服务器；
2. 使用 VS Code 查看服务器文件和终端；
3. 让 Codex 按本项目规则协助排查问题；
4. 完成日常检查，同时避开可能造成数据丢失的命令。

新版本发布、数据库恢复、证书更换等工作，请按照
[GN-System 完整运维手册](operations-manual.md)执行。不要只看本页的零散命令完成
发布或恢复。新规划 PR1–PR6 的角色映射、迁移预检和恢复步骤还要先读
[PR7 UAT 迁移与发布收尾手册](pr7-uat-migration-runbook.md)。

## 1. 先认识几个词

| 名称 | 简单理解 |
|---|---|
| 本机/本地电脑 | 你正在使用的 Windows 电脑 |
| 服务器 | 地址为 `192.168.0.141` 的 Ubuntu 主机,是在桌面上运行着大量命令行的那个一体机 |
| SSH | 通过网络打开服务器命令行的安全连接方式 |
| 命令行/终端 | 输入文字命令操作电脑的窗口 |
| UAT | 给公司内部测试和验收新版本的环境 |
| Production | 正式业务环境，简称“生产环境” |
| Docker | 把系统所需程序分开运行的工具 |
| 容器 | Docker 中正在运行的一个服务，例如 Web、数据库或队列 |
| Compose | 统一管理 GN-System 六个容器的工具 |
| 日志 | 程序运行记录，排查报错时通常先看它 |
| `sudo` | 临时用管理员权限执行一条命令 |
| Codex | 可以阅读文件、执行命令、分析代码和日志的编程 Agent |

GN-System 当前有两套服务器环境，不能混用：

| 项目 | UAT | Production |
|---|---|---|
| 用途 | 测试、验收 RC 版本 | 正式业务 |
| 根目录 | `/srv/gn-system` | `/srv/gn-system/production` |
| 仓库目录 | `/srv/gn-system/repository` | `/srv/gn-system/production/repository` |
| 环境文件 | `.env.uat` | `.env.production` |
| Compose 名称 | `gn-system-uat` | `gn-system-production` |
| 访问地址 | `https://gncrm-uat.local:8443` | `https://192.168.0.141` |
| 当前状态 | 待核验（历史记录为已运行） | 待核验（历史记录为仅初始化） |

看到 `/srv/gn-system` 时，不要直接把它当成 Git 仓库。UAT 仓库实际在
`/srv/gn-system/repository`。

### 历史版本变化（各日期当时的记录）

| 版本/提交 | 普通话说明 | 运维提醒 |
|---|---|---|
| `v0.5.0-rc.8` / `8ab9498` | 最近一个已经创建的 UAT 候选，包含界面、实时汇率、订单和受控回退 | 只能部署这个明确标签，不能用 `main` 代替 |
| `d405781`、`0971130`、`b2ab309` | 增加往期月结、历史合作资格、周期边界、零订单、汇率失败提示和生成状态 | UAT 要准备历史代理商、零订单、重复点击和报价失败数据 |
| `884f874`、`4aa35d4` | 增加既有月结回填、`unverified` 审计恢复和 `not_applicable` 只读保护 | 部署前必须备份，并确认 `000100` 和 `000200` 两个 migration |
| `main` `2fe5d13` | 已把上述变更合入主分支，但不是已经验收的 RC | 需要创建下一个递增 RC（预计 `v0.5.0-rc.11`）后才能部署 UAT |
| `develop`（2026-08-14 工作区） | 国际化基础设施、PR-B/PR-C/PR-D 及规划 PR1–PR6 已加入；PR4 增加指定节假日客服提醒，PR5 增加 Dashboard 数据下钻，PR6 增加自然月月结生成 | 尚未发布；PR1 包含不可逆 `2026_08_14_000100_remove_direct_sales_business` migration，PR6 新增 `2026_08_14_000200_add_generation_day_to_settlement_configurations`。发布前备份数据库，核对 PR1/PR6 数据前置条件，并人工检查客户状态树、提醒文案、指定日期规则、Dashboard 日期范围跳转和月结生成时间 |
| `develop`（2026-08-17 工作区） | PR7 让月结中心默认展示最新已生成周期，支持周期切换；历史月结改用业务日期重叠查询；已结清详情保留下载，历史 `paid`/`reconciled` 月结支持只读详情按需生成并下载 Word/PDF | 尚未发布；不新增 migration。UAT 需核对周期下拉、业务日期起止边界、已结清详情下载，以及历史文档生成后状态不变 |
| `feature/business-groups-and-roles`（2026-08-26 本地工作区） | 新规划 PR1 增加角色、业务组、成员有效期历史和代理商业务组有效期历史；配置中心支持结束开放式归属、提前配置未来转组、按 BusinessClock 显示当前归属并检查未归属；新增 `2026_08_21_000100_add_roles_business_groups_and_agent_assignments` migration | 只在本地开发 Compose 测试数据库验证，尚未发布。以后发布前要备份数据库，并人工检查角色、成员结束归属、未来转组、代理商归属及未归属列表；不要在服务器手工建表 |
| `feature/business-groups-and-roles`（2026-08-30 本地工作区） | 财务单据导出审查修复：BD 调整金额只计入一次，PDF 使用合并的 CJK TrueType 字体和 table 布局，规则配置 UI 调整为 12 栏响应式布局，并增加金额/PDF 文本测试 | 未处理 `develop`/`main` 分叉，未创建 RC，未推送、部署或执行 UAT/Production migration；Docker app 镜像需重建，UAT/Production 需核对字体、`pdftotext` smoke test、月结/BD 中文韩文及金额；本机结果不替代目标环境验收 |
| `feature/institution-sales-drilldown`（2026-09-07 本地工作区） | 机构月度销售额总表补全零订单启用机构，并新增机构销售详情下钻、代理商贡献和订单明细 | 不新增 migration、依赖或环境变量；只在本地通过定向测试，未合入 `develop`、未创建 RC 或部署；发布前按完整门禁和 RC 流程验收，不能把本机结果当作 UAT/Production 验收 |
| `feature/pr1-order-registration`（2026-09-10 本地工作区） | 方案 PR1 增加客户已到院后的订单一单多项目手工登记、沟通截图/结算小票私有凭证及按客户权限下载；机构 Excel 回传继续保留 | 新增 `2026_09_10_000100_create_order_evidence_files.php` migration 和私有加密文件；发布前备份数据库与 `storage/app/private`，按 RC 流程执行 migration；本机测试不等于 UAT/Production 验收 |
| `feature/pr1-order-registration`（2026-09-10 本地工作区） | 方案 PR2 将机构 Excel 模板升级为 v2，保留隐藏客户元数据，预填 `arrived_at` 日期，并在回传时强制校验客户已到院及日期一致 | 不新增 migration、依赖或环境变量；只完成本地自动化测试，未合入 `develop`、未创建 RC 或部署；UAT 要检查 v2 列、隐藏签名、日期篡改、数量/金额和旧字段淘汰 |
| `feature/pr1-order-registration`（2026-09-10 本地工作区） | 方案 PR3 完善机构月度销售额 PDF，读取订单项目明细并支持单机构/全部机构分组 | 不新增 migration、依赖或环境变量；只完成本地自动化测试，未合入 `develop`、未创建 RC 或部署；UAT 要检查机构标签、订单/客户/项目明细、机构分组、小计、权限范围和中韩文字体 |
| `feature/pr1-order-registration`（2026-09-14 本地工作区） | 方案 PR4 客户工作台迁移；PR5 增加按机构月度正式口径的当前月营收对比、客户移交 BD 站内/钉钉通知，以及 Excel 回传凭证强制校验 | 不新增 migration、依赖或环境变量；仅完成本地自动化验证，未合入 `develop`、未创建 RC 或部署；UAT 要检查机构范围、当月零营收活动机构、当前月销售下钻、BD/客服通知对象、审批人不自收钉钉和 Excel 两类凭证拒绝路径 |
| `feature/customer-status-tree`（历史工作分支） | PR2 客户详情状态流转可视化及 Agent 详情“关联客户”中韩文案 | 内容已合入 `develop`，不作为当前发布目标 |

服务器实际版本以 `/srv/gn-system/releases/current` 和
`/srv/gn-system/releases/history.tsv` 为准。GitHub 上看到提交，不代表服务器已经运行该提交。

每次更新代码或镜像后，必须按以下顺序处理：更新 Git/镜像 → 执行
`php artisan migrate --force` → 执行 `php artisan optimize:clear` → 启动应用 → 重启 Queue Worker → 检查健康接口。
在 migration 和缓存清理完成前不要打开业务页面；否则代码可能已经是新版本，数据库仍是旧结构，
会出现页面访问数据库列不存在的错误。

开发环境的 Queue 是 `queue:listen`，修改 Provider 后下一次任务会重新加载代码；UAT 使用
`queue:work`，部署脚本会执行 `queue:restart`，也可以在确认目标是 UAT 后手动重启 Queue 容器。

月结详情页会通过接口盒子自动获取每日更新的 KRW/CNY 汇率并预填，审核人可以修改后再提交。刷新失败时页面会明确提示；如果已有旧汇率，系统会标记为“保留旧汇率”，不会把失败显示成成功。
UAT 和 Production 必须分别在环境文件中配置接口 ID/Key；如果服务不可用，页面会提示人工输入，
不要把旧汇率当作实时汇率使用。完整变量和发布要求见[完整运维手册](operations-manual.md)第 3.3 节。

月结中心还可以在“往期月结”区域选择最近已关闭的历史周期生成月结；同一周期已有批次时不会覆盖，
后续仍按普通月结流程审核、生成文档和结清。重复点击时页面会说明批次正在处理、已经完成或部分失败，不会假装重新排队；没有订单的代理商也会生成可审核的零订单月结。

PR6 的月结统计周期固定为自然月。默认每月 5 日 09:00（`Asia/Shanghai`）生成上一个
自然月；4 日和 5 日 09:00 前不应生成该周期，5 日窗口停机后在当月恢复会补生成，
再次执行不会创建第二个批次。旧配置仍使用历史 `boundary_day`，不能把它改成 5 来代替
新生成日。

PR7 的月结中心默认只展示最新已生成周期，可从顶部下拉切换已生成周期。历史月结归档不再按月份控件筛选，
而是使用业务日期起止；只要月结周期与查询区间相交就应命中。已结清月结重新打开详情后，审核时生成的 Word/PDF
仍应保留并可下载；历史 `paid`/`reconciled` 月结可在只读详情点击生成文档后下载，且状态不变。

月结失败详情即使遇到代理商没有当月政策等级、资格异常或代理商已删除，也应能正常打开和下载报告；已删除代理商会保留原始 ID，并显示“未知/代理商不存在或已删除”。每次下载都是独立文件，连续点击不会互相覆盖。保存、重试等一次性操作失败会用红色 Toast 提示，仍会阻断页面操作的持续状态才显示顶部提示。

上一轮月结修复本身没有新增 migration、依赖或服务器命令；本轮韩文化收尾新增 `000400`、`000500` migration，并把 `league/commonmark` 安全升级到锁文件允许的修复版本。PR4 复用现有提醒表和 Scheduler，不新增 migration 或第三方节假日服务。部署 UAT 前仍需按完整手册执行门禁、数据库备份和 migration，并人工复验失败详情、报告下载、系统提醒、指定日期规则和韩文提示行为。

PDF 字体修复需要使用包含 `/usr/local/share/fonts/gn-system/GNSystemSans-Regular.ttf`、
`/usr/local/share/fonts/gn-system/GNSystemSans-Bold.ttf`、`pdftotext` 和 `pdffonts` 的新版 app 镜像；只重启旧容器不会更新字体。UAT/Production 需要抽取测试 PDF 文本，确认简体中文、한글、₩ 和 `123,456` 可读，并用 `pdffonts` 确认只嵌入 GN System Sans Regular/Bold。日期控件已统一为由系统语言控制的日期选择器，仍提交 `Y-m-d` 日期值。

国际化 PR-A、PR-B、PR-C 及 PR-D 当前批次只在 `develop` 本机工作区完成，不能据此认为 UAT 或 Production 已支持韩文。
发布时要先备份数据库，再按 RC 流程执行 migration；既有用户默认保持 `zh_CN`。业务页面、导出
主要业务异常码、已知审计动作、历史固定审计描述、默认客户状态、系统提醒模板和安全失败文案的韩文化已完成；未知历史自由文本会保留原文或显示安全通用说明，已知动态错误保存消息键与命名参数。语言设置页可直接选择 `한국어`；发布到 UAT/Production 前仍需按 RC 流程执行至 `000500` 的 migration，并抽查韩文配置页、客户状态、系统提醒、月结失败和最近导出。回退 migration 会删除新结构化本地化元数据，操作前必须备份数据库。

如果是把旧版本升级到包含生成状态字段的版本，先让运维完成数据库备份，再运行 migration。
升级会自动识别已有明细、系统生成快照、结算文档和有效批次；历史导入会显示为“不适用”，无法确认来源的记录会显示为“无法确认”。
“无法确认”的月结不能直接审核。超级管理员要填写核验依据，然后选择归档为历史导入，或创建恢复批次重新生成；系统会记录操作人、前后状态和 IP，普通用户没有这个操作入口。
“不适用”的历史月结不能重新生成月结明细，但历史 `paid`/`reconciled` 记录可以在只读详情单独生成 Word/PDF 并下载，状态不会改变。月结生成后如果补录了同周期订单，待审核或已驳回月结会显示“源数据已发生变化”；管理员填写刷新原因后可以刷新明细，系统会同时更新原批次金额并记录审计。已通过、已结清、历史已支付、历史已对账月结不能直接刷新。未关联批次的历史月结请从“历史月结归档”入口查询，历史明细使用月结快照，已删除订单会显示为已归档订单。
迁移后还要抽查待审核、已驳回、已通过、已结清、零订单和历史导入记录，确认明细数量与实际明细一致。
完整步骤见[完整运维手册](operations-manual.md)第 3.3.1 节。

PR1 还有一项单独的客户/订单模型迁移。它会删除直销来源和渠道字段，并要求客户、订单都有代理商，
所以不能在未确认备份和数据计数前发布。升级前请让熟悉数据库的运维人员只读确认直销记录和缺少代理商
归属的记录都是 0；发现任何记录就停止，不要手工改成随意的代理商。迁移成功后检查客户建档、登记订单、
导入模板和订单/看板页面。该迁移不能回滚，若必须恢复只能按完整运维手册从发布前备份恢复。

### PR4 机构回传和订单事实升级

PR4 不允许在订单页面手工新建或手工标记完成。业务人员要从“机构回传中心”下载固定模板，
填写后上传原始文件。系统会检查客户、日期、项目、数量、单价、金额和文件是否重复；上传成功
才会一次性生成订单、推广费、客户完成状态和术后提醒。

这项升级新增数据库结构和私有加密文件，因此发布前必须：

1. 确认当前操作目录是 UAT 还是 Production，并完成对应备份；
2. 让发布脚本执行 migration，看到 pending 订单、完成订单缺日期/代理商/推广费快照或不可映射状态时立即停止；
3. 检查私有文件目录持久化且没有被 Nginx 直接公开；
4. 在 UAT 用一个跨月案例验证业务发生日期归属、重复上传、金额错误、失败回滚、7/30 天提醒各只有一条，
   以及客户只能下载自己范围内的原始文件。

当前电脑只完成本地自动化测试，不能据此说明 UAT 或 Production 已升级。不要手工建表、删除回传文件目录，
也不要使用 `docker compose down -v`；完整发布、回退和恢复流程以[完整运维手册](operations-manual.md)为准。

## 2. 连接服务器前需要什么

一台电脑满足下面条件后才能连接：

- 电脑已经连接公司局域网，且能访问 `192.168.0.141`；
- Windows 已安装 OpenSSH 客户端；
- 已取得服务器账号和 SSH 密钥，或管理员允许使用密码登录；
- 防火墙没有阻止 SSH 使用的 22 端口；
- 使用者已获得服务器运维授权。

“局域网内任意电脑”是指任意一台**已授权并配置好凭据**的电脑。不要多人共用或通过
聊天、网盘传递同一份私钥。新电脑最好生成自己的密钥，再由服务器管理员添加它的公钥；
人员或电脑不再使用时，也可以单独撤销。

### 2.1 先检查网络

在 Windows 中右键开始菜单，打开“终端”或 PowerShell，运行：

```powershell
Test-NetConnection 192.168.0.141 -Port 22
```

重点看：

```text
TcpTestSucceeded : True
```

- `True`：网络和 SSH 端口基本可达，可以继续；
- `False`：先检查是否连上同一个局域网、服务器是否开机、IP 是否变化；
- 这一步失败时，不要反复修改密码或 SSH 配置，因为连接还没有到登录阶段。

`ping 192.168.0.141` 可以辅助判断，但有些防火墙会禁止 Ping，所以 Ping 失败不一定
代表服务器不可用，22 端口检查更有参考价值。

### 2.2 检查 Windows 是否有 SSH

```powershell
ssh -V
```

正常情况会显示 OpenSSH 版本。若提示找不到 `ssh`，在 Windows“可选功能”中安装
“OpenSSH 客户端”，安装后重新打开终端。

### 2.3 新电脑怎样准备自己的密钥

如果管理员要求使用密钥登录，可以在新电脑的 PowerShell 中生成一套独立密钥：

```powershell
ssh-keygen -t ed25519 -C "电脑名称-使用者"
```

没有特殊要求时，按 Enter 使用默认保存位置。生成后会有两个文件：

```text
id_ed25519       私钥，只能留在这台电脑
id_ed25519.pub   公钥，可以交给服务器管理员
```

如果默认位置已经存在密钥，看到覆盖询问时选择 `n`，不要覆盖。请改用一个新的文件名，
或先让管理员确认原密钥用途。

查看公钥：

```powershell
Get-Content $env:USERPROFILE\.ssh\id_ed25519.pub
```

只把以 `.pub` 结尾的公钥交给管理员，让管理员将它加入服务器的授权列表。不要发送
`id_ed25519` 私钥，也不要用聊天软件截取包含私钥的终端画面。

### 2.4 业务时间模拟（仅开发环境和 UAT）

发布新版本时，系统会通过标准 migration 创建 PostgreSQL 的
`business_clock_states` 表；不要手动创建或清空这张表。

为了测试月结、术后提醒和日期规则，开发环境与 UAT 可以在网页中模拟业务时间。
正式生产没有这个入口，也不会读取模拟时间。

登录后打开“配置中心 → 系统测试 → 时间模拟”：

1. 设置日期和时间，或点击 `+1 天`、`+7 天`、`+30 天`、`+1 个月`。
2. 需要立刻检查业务结果时，勾选要执行的检查，再点击“设置并立即执行”。
3. 测试完成后点击“恢复真实时间”。页面顶部出现黄色提示时，说明模拟仍在开启。

这项功能只改变业务判断使用的时间，不会修改服务器时间。队列任务可能需要稍等片刻，
请同时查看页面结果和队列状态。不要在正式生产尝试设置，也不要通过清空 PostgreSQL/Redis
来处理状态；状态由 PostgreSQL 的 `business_clock_states` 表保存。

### 2.5 用户身份模拟（仅开发环境和 UAT）

为了检查 BD 经理和客服看到的数据、菜单以及可执行操作，开发环境和 UAT 的超级管理员登录后，
可以在页面顶部的“测试身份”菜单选择一个已启用且已接受邀请的真实内部用户。模拟后，系统会按该用户的
角色、业务组和代理商范围运行；顶部红色提示会一直显示当前测试身份。

模拟不会修改超级管理员或目标用户的数据库角色。测试完成后点击“退出模拟”，系统立即恢复超级管理员。
如果账号被停用、环境开关关闭或正式环境误留了旧会话，系统会清除模拟状态。Production 的
`APP_IMPERSONATION_ENABLED` 必须保持 `false`，并且代码会按 `APP_DEPLOYMENT_ENV=production` 再次阻断该功能。
启动和退出模拟会写入 `auth-impersonation` 审计记录，记录真实操作者和目标用户。UAT 发布后应分别验收
BD、客服、跨业务组访问、配置中心隐藏和退出恢复；本机自动化测试不能代替 UAT/Production 人工验收。

## 3. 使用命令行连接

### 3.1 已经配置过 `gn-server`

项目维护电脑通常已经在 SSH 配置中保存了 `gn-server`，直接运行：

```powershell
ssh gn-server
```

首次连接可能询问是否信任主机指纹。先向管理员核对它确实是
`192.168.0.141`，确认无误后输入 `yes`。不要在地址异常或指纹突然变化时直接接受。

### 3.2 新电脑还没有别名

临时连接格式为：

```powershell
ssh <服务器用户名>@192.168.0.141
```

请把 `<服务器用户名>` 替换成管理员分配的真实账号，不要把尖括号原样输入。

想以后使用 `ssh gn-server`，可在下面的文件中添加配置：

```text
C:\Users\<你的Windows用户名>\.ssh\config
```

示例：

```sshconfig
Host gn-server
    HostName 192.168.0.141
    User <服务器用户名>
    IdentityFile C:/Users/<你的Windows用户名>/.ssh/id_ed25519
```

注意：

- `User` 要写服务器账号，不是 Windows 账号；
- `IdentityFile` 要指向这台电脑自己的私钥；
- 如果管理员要求使用其他密钥文件，就按实际路径填写；
- SSH 配置保存后，先在 PowerShell 中测试 `ssh gn-server`，成功后再配置 VS Code。

### 3.3 登录时看不到密码字符

Linux 输入密码或 `sudo` 密码时，屏幕通常不会显示字符，也不会显示星号。这是正常
现象，不是键盘失效。直接输入完整密码并按 Enter。

连接成功后通常会看到类似：

```text
服务器用户名@服务器名:~$
```

这表示后续命令在服务器上运行。结束连接使用：

```bash
exit
```

## 4. 使用 VS Code 连接服务器

VS Code 的 Remote - SSH 扩展可以在本机窗口中浏览服务器文件，并打开服务器终端。
官方说明见 [Remote Development using SSH](https://code.visualstudio.com/docs/remote/ssh)。

### 4.1 第一次准备

1. 在 Windows 安装 Visual Studio Code。
2. 打开左侧“扩展”。
3. 搜索并安装 Microsoft 发布的 `Remote - SSH`。
4. 先在 PowerShell 中确认 `ssh gn-server` 可以正常登录。

### 4.2 从左下角连接

1. 点击 VS Code 左下角的远程连接图标。
2. 选择 `Connect to Host...` 或“连接到主机”。
3. 选择 `gn-server`。
4. 如果没有这个选项，选择 `Add New SSH Host...`，输入
   `ssh <服务器用户名>@192.168.0.141`，再选择 Windows 用户目录下的 SSH
   `config` 文件保存。
5. 第一次被询问服务器系统类型时选择 `Linux`。
6. 按提示输入密码或密钥口令。
7. 等待 VS Code 完成连接。第一次会在服务器安装 VS Code Server，时间可能稍长。

连接成功后，左下角会显示类似：

```text
SSH: gn-server
```

如果左下角没有这行字，先不要把当前终端当成服务器终端。

### 4.3 打开正确的目录

连接 UAT 后选择“文件 → 打开文件夹”，输入：

```text
/srv/gn-system/repository
```

Production 仓库目录是：

```text
/srv/gn-system/production/repository
```

Production 的实际部署状态须先核验。没有明确任务时，不要进入 Production 目录进行修改或运行
命令。

打开“终端 → 新建终端”，用下面三条命令确认位置：

```bash
hostname
whoami
pwd
```

### 4.4 VS Code 连接失败

按这个顺序检查：

1. 回到 PowerShell，确认 `ssh gn-server` 是否成功；
2. 运行 `Test-NetConnection 192.168.0.141 -Port 22`；
3. 点击“查看 → 输出”，在下拉菜单选择 `Remote - SSH`；
4. 若没有出现密码输入位置，在 VS Code 设置中启用
   `Remote.SSH: Show Login Terminal` 后重试；
5. 检查 SSH 配置中的 `HostName`、`User` 和 `IdentityFile`；
6. 不要在连接失败时删除服务器文件、重装 Docker或修改 GN-System 配置。

官方故障说明见
[Remote Development Tips and Tricks](https://code.visualstudio.com/docs/remote/troubleshooting)。

## 5. 优先让 Codex 协助排查

服务器出现问题时，优先使用 Codex。它可以按项目文档逐层检查网络、Docker、容器、
健康接口和日志，比把几张零散截图交给普通聊天更容易保留完整证据。

Codex 不是自动获得无限权限的运维机器人。它仍然可能理解错目标环境，因此要让它先
读规则、先只读检查，再决定是否允许修改。

### 5.1 推荐打开方式

在维护电脑上找到：

```text
C:\Users\TFKJ\Desktop\workspace\codex-ssh
```

然后：

1. 右键 `codex-ssh` 文件夹；
2. 选择“通过 Code 打开”或“使用 Visual Studio Code 打开”；
3. 在 VS Code 中打开 Codex 插件；
4. 新建对话时明确要求它先读当前文件夹的 `AGENTS.md`；
5. 让它通过 `ssh gn-server` 连接服务器，不要把服务器项目复制到本机；
6. 让它进入服务器仓库后，再读 `/srv/gn-system/repository/AGENTS.md` 和本指南。

Codex 会在开始任务时读取工作目录中的 `AGENTS.md`。`codex-ssh` 内的这份文件规定了
远程运维边界，服务器仓库中的 `AGENTS.md` 规定了项目、版本、数据和发布规则，两份
都需要遵守。

这是本项目推荐的 AI 运维方式。不要默认在 Remote - SSH 窗口中重新安装并运行 Codex；
那样启动的位置和读到的规则可能不同。人工查看可用 Remote - SSH，Codex 运维则优先
从本机 `codex-ssh` 文件夹启动。

不要直接把 `codex-ssh` 文件夹替换成服务器仓库副本。这个文件夹的用途是保存本机
SSH 运维规则，让 Codex 从本机安全地发起远程检查。

### 5.2 可以直接复制给 Codex 的排障开场

```text
请先完整阅读当前文件夹的 AGENTS.md，然后通过 ssh gn-server 连接服务器。
进入 /srv/gn-system/repository 后，再阅读仓库里的 AGENTS.md 和
docs/operations/beginner-operations-guide.md。

现在 GN-System 出现的问题是：<在这里描述现象、发生时间和操作步骤>。

本轮先只读检查并分析原因，不要修改文件、配置、数据库、容器或服务；
不要输出 .env、密码、令牌、私钥和未脱敏业务数据。
请先确认目标是 UAT 还是 Production，再汇报证据、判断和建议。
```

描述问题时，尽量补充：

- 什么时候开始；
- 哪个页面、哪个账号角色或哪个功能；
- 浏览器显示的完整错误；
- 最近是否部署、断电、重启或改过网络；
- 所有人都受影响，还是只有一台电脑；
- 问题能否重复出现。

### 5.3 需要 Codex 修复时

等只读分析完成后，再发：

```text
根据刚才的只读结论，请先给出最小修复方案，说明：
1. 将修改哪个环境、文件、服务或数据；
2. 是否会中断使用；
3. 操作前要检查什么备份；
4. 如何验证修复成功；
5. 失败后如何回退。

先汇报方案，不要立即执行写操作，等我确认。
```

确认方案时必须看清目标环境。如果 Codex 说不清它正在操作 UAT 还是 Production，
不要批准。

### 5.4 新版本部署的开场

部署不是普通排障。使用：

```text
请先阅读本机 AGENTS.md、服务器仓库 AGENTS.md，以及完整运维手册和发布管理手册。
目标是把 <明确标签，例如 v0.5.0-rc.11> 部署到 <UAT 或 Production>；如果该标签尚未创建，先停止并确认发布流程。

本轮先只读核对 GitHub Actions、标签、镜像、服务器当前版本、目标环境、环境文件权限、
容器状态和可用备份。请汇报部署步骤、影响、验证和回退方案，等我确认后再执行。
```

不要只对 Codex 说“帮我更新一下”。缺少明确标签和环境时，它应当停止并询问。

### 5.5 不要发送给 AI 的内容

- `.env.uat` 或 `.env.production` 完整内容；
- 密码、Token、Cookie、SSH 私钥；
- TLS 私钥；
- 备份压缩包密码；
- 未脱敏的客户、订单、代理商和结算数据；
- 包含以上内容的完整终端截图。

可以提供变量名、脱敏后的错误、有限条数的日志，以及隐去敏感字段的截图。

## 6. 命令行最基础的操作

### 6.1 常用命令

| 命令 | 作用 | 是否通常安全 |
|---|---|---|
| `pwd` | 显示当前目录 | 只读 |
| `ls` | 显示当前目录内容 | 只读 |
| `ls -lah` | 显示更完整的文件信息 | 只读 |
| `cd /某个目录` | 进入目录 | 不修改文件 |
| `cd ..` | 返回上一级目录 | 不修改文件 |
| `cd ~` | 返回当前用户主目录 | 不修改文件 |
| `clear` | 清空当前终端显示 | 不影响服务 |
| `history` | 查看当前账号的历史命令 | 只读，但输出可能含敏感信息 |
| `cat 文件名` | 一次显示整个文本文件 | 只读，不适合大文件或敏感文件 |
| `less 文件名` | 分页查看文件，按 `q` 退出 | 只读 |
| `head -n 20 文件名` | 查看开头 20 行 | 只读 |
| `tail -n 100 文件名` | 查看最后 100 行 | 只读 |
| `exit` | 退出 SSH | 不关闭服务器 |

Linux 路径区分大小写。`Data` 和 `data` 是两个不同名称。

按 Tab 可以补全命令或路径，建议多用它减少输错。方向键上可以找回上一条命令，但
执行前要重新读一遍，不要在错误目录重复历史命令。

### 6.2 “没有输出”通常是什么意思

很多 Linux 命令成功时不会输出，例如：

```bash
cd /srv/gn-system/repository
```

只要命令结束并重新出现 `$` 提示符，通常表示它已经执行完毕。可用下面命令查看上一条
命令的退出码：

```bash
echo $?
```

- `0` 通常表示成功；
- 非 `0` 通常表示失败；
- 退出码只能说明命令是否报告成功，不能代替业务检查。

如果迟迟没有重新出现提示符，命令可能仍在运行或等待输入。

### 6.3 `Ctrl+C` 会做什么

`Ctrl+C` 通常是结束当前前台命令或停止继续显示日志，不是关闭服务器。

例如执行：

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml logs --follow --tail 200
```

日志会持续显示。按 `Ctrl+C` 只是退出日志查看，不会停止容器。

有些命令正好在等待网络或磁盘结果，第一次按 `Ctrl+C` 后才返回提示符，看起来像
“突然动了”。这是正常的中断表现。不要连续乱按其他快捷键。

### 6.4 `sudo` 是什么

`sudo` 表示用系统管理员权限执行一条命令。它不是“让命令更容易成功”的通用开关。

看到下面这类命令时应格外谨慎：

```bash
sudo ...
```

如果不知道命令会修改什么，先不要运行。输入 `sudo` 密码时屏幕不显示字符是正常的。

### 6.5 使用 Nano 编辑器

只有在手册明确要求修改环境文件，且已经核对目标环境时才使用：

```bash
sudo nano <明确文件>
```

常用按键：

- 方向键：移动；
- `Ctrl+O`：保存，再按 Enter 确认文件名；
- `Ctrl+X`：退出；
- 退出时出现保存询问：看清改动后再选择；
- `Ctrl+W`：搜索。

不要用 Nano 直接修改服务器仓库中的 PHP、Blade、JavaScript、Compose 或部署脚本。
代码修改必须在开发分支完成并通过发布流程。

## 7. 每次登录后的安全检查

当前 UAT 已运行，日常检查以 UAT 为主。

### 7.1 确认自己在哪里

```bash
hostname
whoami
pwd
date
```

然后进入 UAT 仓库：

```bash
cd /srv/gn-system/repository
```

检查 Git 和当前版本：

```bash
git status --short --branch
git describe --tags --exact-match
cat /srv/gn-system/releases/current
```

服务器发布仓库通常停在明确标签的 detached HEAD，这是正常的。不要因为看到
`detached HEAD` 就随手切回 `main` 或运行 `git pull`。

### 7.2 查看六个服务

```bash
sudo docker compose \
  --env-file .env.uat \
  -f compose.production.yaml \
  ps
```

应看到：

- `web`
- `app`
- `queue`
- `scheduler`
- `postgres`
- `redis`

六个服务都应处于运行状态；`web`、`app`、`postgres`、`redis` 的健康状态应正常。

### 7.3 查看三个健康接口

下面的写法会明确显示 HTTP 状态码：

```bash
curl --silent --show-error --output /dev/null \
  --write-out '/up: HTTP %{http_code}\n' \
  https://gncrm-uat.local:8443/up

curl --silent --show-error --output /dev/null \
  --write-out '/health: HTTP %{http_code}\n' \
  https://gncrm-uat.local:8443/health

curl --silent --show-error --output /dev/null \
  --write-out '/health/operations: HTTP %{http_code}\n' \
  https://gncrm-uat.local:8443/health/operations
```

正常应为 `HTTP 200`：

| 地址 | 检查内容 |
|---|---|
| `/up` | Laravel 和 PHP 是否能响应 |
| `/health` | PostgreSQL 和 Redis 是否可用 |
| `/health/operations` | Queue 和 Scheduler 是否有最近心跳 |

不要用 `curl -k` 作为“系统正常”的最终证据。它会跳过证书校验，只能临时帮助判断
问题是否来自证书信任。

### 7.4 查看磁盘、内存和运行时间

```bash
df -h
free -h
uptime
sudo docker stats --no-stream
```

磁盘满了也不要直接运行 Docker 清理命令。先让 Codex 或熟悉服务器的人分析哪些内容
可以安全删除。

### 7.5 查看有限条数的日志

查看 UAT 最近 200 行日志：

```bash
sudo docker compose \
  --env-file .env.uat \
  -f compose.production.yaml \
  logs --tail 200 app web
```

队列和定时任务：

```bash
sudo docker compose \
  --env-file .env.uat \
  -f compose.production.yaml \
  logs --tail 200 queue scheduler
```

持续查看时加 `--follow`，结束按 `Ctrl+C`。不要直接导出没有时间和条数限制的全部日志，
其中可能包含业务信息。

## 8. 常见现象先怎么看

| 现象 | 先做什么 | 先不要做什么 |
|---|---|---|
| 所有电脑都打不开网页 | 检查 22、8080、8443 端口，查看 Compose 状态 | 不要立即重装或删除容器 |
| 只有一台电脑打不开 | 检查这台电脑网络、hosts 和证书信任 | 不要重启整台服务器 |
| 页面显示 500 | 保存时间和页面，查看 `app`、`web` 最近日志 | 不要改数据库或源码 |
| 页面显示 502/504 | 查看 `web`、`app` 状态和日志 | 不要先恢复数据库 |
| 登录或 TOTP 突然失效 | 检查是否改过 `APP_KEY`、时间和环境 | 不要生成新的 `APP_KEY` 覆盖 |
| `/health` 失败 | 查看 `app`、`postgres`、`redis` | 不要暴露数据库端口 |
| `/health/operations` 失败 | 查看 `queue`、`scheduler`，等待心跳刷新 | 不要只重启 `web` |
| 收到备份失败邮件 | 查看备份列表和相关日志 | 不要只删除邮件 |
| 浏览器证书报警 | 检查访问域名、证书有效期和客户端信任 | 不要长期点击忽略 |
| 磁盘空间不足 | 查清目录和 Docker 占用 | 不要运行 `prune -a --volumes` |

把结果交给 Codex 时，提供命令、有限输出、时间和现象，不要只说“服务器坏了”。

## 9. 哪些操作会影响正在使用的人

下面不是只读命令。只有明确判断需要，并确认目标是 UAT 后才执行。

### 9.1 重启 Queue 和 Scheduler

```bash
cd /srv/gn-system/repository
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml restart queue scheduler
```

正在处理的后台任务可能中断后重试。执行后要检查：

```bash
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml ps queue scheduler
curl --fail --show-error \
  https://gncrm-uat.local:8443/health/operations
```

### 9.2 重启应用和 Web

```bash
cd /srv/gn-system/repository
sudo docker compose --env-file .env.uat \
  -f compose.production.yaml restart app web
```

网页会短暂不可用。执行后要检查六个服务和三个健康接口。

### 9.3 重启或关闭服务器

```bash
sudo reboot
```

会重启整台服务器，SSH 会断开，UAT 会暂时不可用。服务器恢复后必须重新登录，检查
六个服务、三个健康接口、Queue、Scheduler 和备份。

安全关机：

```bash
sudo shutdown -h now
```

关机后不能通过 SSH 远程开机，除非另有远程电源管理。不要把“网页打不开”直接等同于
“应该重启服务器”。

## 10. 明确禁止照抄的危险命令

不了解完整影响时，禁止运行：

```bash
docker compose down -v
docker system prune -a --volumes
php artisan migrate:fresh
php artisan db:wipe
rm -rf <目录>
git reset --hard
git clean -fd
```

它们可能删除数据库卷、缓存、镜像、文件或未提交修改。命令前面加 `sudo` 不会让它更
安全。

还要遵守：

- 不在服务器直接修改 `app/`、`resources/`、`routes/` 等源码；
- 不在服务器运行 `composer install`、`npm install` 或 `docker build`；
- 不通过 `git pull` 直接更新系统；
- 不部署 `latest`、分支名或未发布提交；
- 不移动、删除或复用已经推送的版本标签；
- 不把 UAT 数据、账号、密钥或证书复制给 Production；
- 不随意修改已经运行环境的 `APP_KEY`；
- 不把 `.env`、私钥、密码、令牌或备份发送到聊天中；
- 不在没有确认备份和恢复方法时执行数据库修改或版本回退。

## 11. 新版本不是“拉一下代码”

GN-System 的服务器版本来自已经发布的标签和 GHCR 镜像，不是在服务器执行
`git pull` 后现场构建。

简化流程是：

```text
开发分支
  → PR 合入 develop
  → 发布 PR 合入 main
  → 创建 RC 标签
  → GitHub Actions 构建镜像
  → UAT 部署和验收
  → 创建同一提交的正式标签
  → Production 部署
```

UAT 只部署 `vX.Y.Z-rc.N`，Production 只部署 `vX.Y.Z`。版本部署前必须确认标签、
镜像、环境、备份和回退方式。服务器访问 GHCR 不稳定时，不要反复执行标准部署脚本；
应阅读[局域网离线镜像部署](offline-deployment.md)，由办公电脑下载明确版本镜像，
通过局域网传到服务器并使用 `--pull never` 完成部署。

实际部署时阅读：

- [GN-System 完整运维手册](operations-manual.md)
- [UAT 测试版本与正式发布流程](release-management.md)
- [局域网离线镜像部署](offline-deployment.md)
- [局域网生产部署与恢复](production-deployment.md)

## 12. Windows 浏览器访问 UAT

SSH 能连接不代表浏览器一定认识 `gncrm-uat.local`。如果公司还没有内网 DNS，
Windows hosts 文件需要包含：

```text
192.168.0.141 gncrm-uat.local
```

hosts 文件位置：

```text
C:\Windows\System32\drivers\etc\hosts
```

修改时需要管理员权限。保存后可以在 PowerShell 检查：

```powershell
ping gncrm-uat.local
Test-NetConnection gncrm-uat.local -Port 8443
```

UAT 地址：

```text
https://gncrm-uat.local:8443
```

若域名能访问但浏览器仍警告证书，需要把签发该证书的根证书加入 Windows 的受信任根
证书。客户端只安装根证书或需要公开的证书链，绝不能分发服务器私钥。

Production 开放后使用 `https://192.168.0.141`，端口为标准的 443；TLS 证书必须包含该 IP 的 SAN。
`gncrm.local` 是可选别名，只有客户端配置该名称解析且证书包含对应 DNS SAN 时才使用。

## 13. 建议的日常检查频率

### 每天或有人反馈异常时

- 确认六个服务正常；
- 确认三个健康接口返回 200；
- 看最近备份时间是否合理；
- 看磁盘是否接近满载；
- 看 `app`、`queue`、`scheduler` 是否连续报错。

### 每周

- 检查 Docker 和主机磁盘占用趋势；
- 检查是否有长期失败的后台任务或备份；
- 检查 Ubuntu 和浏览器访问是否正常；
- 检查是否有人在服务器仓库留下受跟踪修改；
- 记录发现的问题和处理结果。

### 每月

- 检查证书到期时间；
- 在独立空环境进行一次备份恢复演练；
- 检查 Production 异机备份。Production 尚未部署时，此项标记为未启用，不能写成
  “已经正常”；
- 清理已离职人员或停用电脑的 SSH 公钥和账号。

## 14. 最短日常检查清单

只想快速确认 UAT 是否正常时：

```bash
ssh gn-server
cd /srv/gn-system/repository

sudo docker compose --env-file .env.uat \
  -f compose.production.yaml ps

curl --silent --show-error --output /dev/null \
  --write-out '/up: HTTP %{http_code}\n' \
  https://gncrm-uat.local:8443/up
curl --silent --show-error --output /dev/null \
  --write-out '/health: HTTP %{http_code}\n' \
  https://gncrm-uat.local:8443/health
curl --silent --show-error --output /dev/null \
  --write-out '/health/operations: HTTP %{http_code}\n' \
  https://gncrm-uat.local:8443/health/operations

df -h
free -h
exit
```

如果有一项异常，先保存输出，再用第 5 节的模板交给 Codex 做只读分析。不要边猜边改。

## 15. 一句话判断是否该停手

出现下面任意一种情况，就先停止执行并让 Codex 或熟悉项目的人核对：

- 不确定当前是 UAT 还是 Production；
- 命令中出现 `-v`、`--volumes`、`fresh`、`wipe`、`rm`、`reset --hard`；
- 准备修改数据库、`.env`、证书、网络或备份；
- 准备部署、回退或恢复；
- 发现 Git 仓库存在未提交修改；
- 看到了密码、令牌或私钥，准备把它贴到聊天；
- Codex 无法说明修改目标、影响、验证和回退方法；
- 实际服务器状态和文档不一致。

停下来核对不会让问题变严重；在环境不明时继续尝试，才容易把小问题变成数据或服务
事故。
## PR-C UAT reset and configuration reload

These commands must be run on the UAT host from the repository `/srv/gn-system/repository`, not from Production. The UAT root is `/srv/gn-system`:

```bash
cd /srv/gn-system/repository
./deploy/reset-uat.sh --business-data
./deploy/reload-config.sh uat
```

Business-data reset keeps administrator accounts and most base configuration. It asks for `RESET gn_system_uat`, makes a backup, clears approved UAT business records and private business files, flushes UAT Redis, restarts services, and checks all three health URLs with the UAT certificate and a bounded 180-second retry for worker heartbeats. It restores the default direct-customer channels, but clears configured direct commission rates; configure those rates again before accepting UAT commission results. For a complete first-time UAT initialization use `./deploy/reset-uat.sh --full` only after confirming the target and accepting that the UAT database will be rebuilt. It also requires the same exact phrase and asks you to create a new administrator.

The reset writes phase audit records after the database cleanup: database cleanup completed, private files cleanup completed, and reset completed. If a later phase fails, it records reset failed and the phase when the audit backend is available.

Use the administrator commands to disable or enable accounts and rotate passwords. Always provide both a reason and an operator or ticket identifier. Passwords are entered at a hidden prompt; do not put them in shell history. The last active super administrator cannot be disabled, and there is no delete-admin command.

Never run these operations in `/srv/gn-system/production`, against `gn_system`, or with `docker compose down -v`. Do not copy secrets into chat or expect the reload script to print them.

## PR2 access scope status (2026-08-24)

The current `feature/business-groups-and-roles` worktree also contains PR2 permission scoping. It limits business pages and reports by role, business group, agent owner, and customer owner. BD can read only its settlement scope; mapped non-owner Customer Service accounts cannot export or download sensitive returned data. Dashboard caches and queued exports are separated by a permission fingerprint.

There is no PR2 database migration. This is a local feature-branch result only: it is not merged and has not been checked in UAT/Production. Do not manually change server code or tables. A future release must use the normal RC deployment flow and verify the four role identities, cross-group links, Livewire actions, file downloads, export permissions, and dashboard separation in the target environment.

## 客户视角 PR1（2026-08-29）

客户管理列表现在可以按负责人筛选，地址栏会保留 `ownerId`。下拉框只显示当前账号访问范围内、已启用且已接受邀请的客服；客服自己的客户会排在同范围其他客户前面。BD 和超级管理员仍按原有范围查看，手工把地址栏改成其他业务组的负责人编号也不能扩大结果。

这次没有新增 migration、依赖或服务器配置，只在本机 feature 分支完成自动化测试，尚未合入、部署或完成 UAT/Production 验收。正式发布时按正常 RC 流程，在 UAT 用客服、BD、超级管理员分别检查负责人下拉框、URL 保留、客服本人优先、跨业务组 URL 和无业务组客服的空结果；不要在服务器手工改代码或数据库。

## 团队管理 PR2（2026-08-29）

当前本地 feature 分支新增 `/team-overview`“团队管理”一级页面。BD 只能看到自己有效业务组的数据；超级管理员可以看到全局业务组并点击进入某个组的详情；客服不显示侧栏入口，直接输入地址也会被拒绝。页面展示客服、客户、代理商、待跟进/逾期提醒、月度成交和负责人工作量，并跳回已有客户管理、提醒中心和业务组页面。

本次没有新增 migration、依赖或服务器配置，只完成本机自动化测试，尚未合入、部署或完成 UAT/Production 验收。正式发布时按 RC 流程，在 UAT 用 BD、超级管理员和客服分别检查业务组隔离、暂停/终止代理商客户和提醒是否仍纳入、失效负责人异常客户、组选择下钻、按发生日/归属快照统计的工作量、生命周期“未设置”、需关注卡片筛选链接和 2FA 模拟身份门槛；开放业务页面前先预览历史订单归属快照回填，只有全部唯一匹配并经批准后才用显式 actor/reason 参数执行。不要在服务器手工改代码或数据库。

## 方案 PR1 订单登记基础（2026-09-10）

当前 `feature/pr1-order-registration` 只在本机开发 Compose 测试数据库验证，尚未合入、发布或完成
UAT/Production 验收。本次新增 `2026_09_10_000100_create_order_evidence_files.php` migration；订单沟通截图
和结算小票写入 `storage/app/private` 并加密，不能手工放到公开目录。

正式发布前先分别备份目标环境数据库和私有文件目录，再让标准 RC 发布流程执行 migration。UAT 至少使用
客服、BD 和管理员检查：未到院客户不能登记；一单多项目金额正确；两类凭证合计至少一份，任一类可单独上传；客服不能下载别人的
凭证；失败或重复提交不会留下半成品订单。不要在服务器手工建表、删除凭证表或直接修改订单凭证；回退
必须使用标准回退流程和已验证备份。本机结果不能当作 UAT/Production 结果。

## 方案 PR2 机构表单 v2（2026-09-10）

本次把机构 Excel 表单从 v1 升级为 v2。机构只填写客户姓名、消费日期、项目、数量、金额和业务备注；
客户编号、客户 ID、机构和表单编号仍放在隐藏的 `__GN_META` 工作表里。下载模板时系统会预填客户姓名
和实际到院日期，上传时会检查客户确实已到院，并且 Excel 消费日期没有被改成别的日期。

这次没有新增 migration、依赖或环境变量，只完成本机测试。发布到 UAT 前不能继续使用旧 v1 模板；要让
标准 RC 流程升级 app、queue、scheduler 后重新下载 v2 模板，再检查旧列（客户编号、规格、单价）已经
消失、隐藏元数据仍能验签、改日期/客户/表头会失败、多个项目会生成一张订单和多条明细。UAT/Production
仍未验证，本机结果不能替代目标环境验收。

## 方案 PR3 机构月度销售额 PDF（2026-09-10）

这次只改机构月度销售额的 PDF，页面、筛选、机构详情和 Excel 汇总不改。单机构 PDF 会列出消费日期、订单号、
客户姓名、项目、数量、金额和备注；全部机构 PDF 会按机构分段，并在每段显示客户数、有效订单数和机构小计。顶部
显示“机构”，不再显示“机构筛选”或通用的“对象”。

本次没有新增 migration、依赖或环境变量。发布到 UAT 前要用标准 RC 流程升级 app，并检查单机构、多机构、零订单机构、
权限范围、一单多项目、金额合计、中文/韩文和 `pdftotext` 文本；本机测试通过不代表 UAT/Production 已验收。

## 方案 PR4 客户工作台迁移（2026-09-14）

客户管理页现在在筛选区和客户列表之前显示“客户工作台”，包括待跟进、今日待办、客户生命周期和最近客户。
这些内容由独立的 `CustomerOverview` 子组件提供，原来的客户筛选、批量移交和分页仍然保留。Dashboard 不再显示这四类
客户运营内容，也不再为它们查询数据库。

这次没有新增数据库表、依赖或环境变量。当前只在本机 Docker Compose 测试库完成定向测试、完整后端门禁和前端构建，
没有合入 `develop`，也没有创建 RC、部署或完成 UAT/Production 验收。发布前要用客服、BD 和超级管理员账号分别登录，
确认工作台只显示各自有效范围内的客户、提醒和生命周期数据，并确认 Dashboard 不再出现客户工作台四个模块；发布和
回退必须继续使用标准 RC 流程，不能在服务器直接改业务代码。

## 方案 PR5 机构营收图与 BD 通知（2026-09-14）

Dashboard 的“本月各机构销售额”按业务时钟当前自然月显示横向金额条和占比，且复用机构月度销售的正式订单口径；条目可以进入该月已有机构月度销售总览或机构详情。超级管理员可看到当月零营收的活动机构，客服和 BD 仍只能看到原有报表权限范围内的数据。

客服提交客户负责人移交申请后，系统按客户当前业务归属通知对应 BD。通知会写入 BD 的站内提醒；若 BD 绑定了 DingTalk `user_id` 或手机号，还会排队发送钉钉。BD 驳回会通知原客服，批准、直接移交和批量移交完成后会通知原负责人和新负责人，不再给执行审批的 BD 发送动态钉钉提醒。客户详情和机构回传中心的 Excel 回传还必须各自上传沟通截图和结算小票，缺少任一类会被拒绝。通知不广播到其他业务组。

本次没有新增数据库表、依赖或环境变量。当前只在本机 Docker Compose 测试库完成定向验证，尚未合入 `develop`、创建 RC、部署或完成 UAT/Production 验收。上线前在 UAT 用客服、BD、超级管理员账号分别检查机构范围、零营收机构、总览/详情跳转、移交申请通知、驳回/批准通知，以及钉钉成功和失败重试；真实钉钉凭据必须在目标环境单独验证。

## PR5 order and settlement status (2026-08-24)

PR5 is currently local branch work only. It adds scoped order editing, a new migration
`2026_08_24_000300_add_pr5_settlement_generation_day.php`, settlement preview without database
writes, and the default generation day 5. Grade evaluation is off by default with
代理商等级由配置中心人工维护；月结仍正常生成佣金，但不会自动评估等级、生成升降级建议或发送等级通知。

Before release, take the normal backup and let the RC deployment process run the migration. Do not
edit production tables manually. In UAT, check that BD sees and edits only assigned-agent orders,
settled orders cannot be edited, preview totals equal formal totals, the scheduler waits for the
day-5 window, old effective configurations still use their historical day, and no automatic grade
records or notifications are created while commission records are created. UAT and Production are not
verified from this computer.

## PR3 客户负责人移交与状态回退（2026-08-24）

当前电脑上的 `feature/business-groups-and-roles` 还包含 PR3 及后续完成的 PR6，但没有推送、合入或部署。PR3 和 PR6 都新增数据库 migration，服务器不能直接手工改表；以后发布时要按正常 RC 流程先备份，再由发布脚本执行 migration，并同时更新 app、queue、scheduler。

上线前需要在 UAT 逐项确认：客服提交/撤回负责人移交，BD 审核、驳回、直接移交和批量移交，超级管理员跨业务组移交，未来预约和未完成提醒换负责人，历史跟进创建人不变，重复到院更新时间且保留历史，状态回退审批，重复/失效申请拒绝，批量操作原子性，以及已有订单后不能普通回退。当前仅完成本地自动化测试，不能把本机结果写成 UAT 或 Production 已验证。

## 直客方案 PR2：直客 CRUD 与负责人转移（2026-09-20）

当前 `codex/direct-customer-pr2` 只在本机开发 Compose 测试库完成直客列表、建档、编辑、`DC` 编号和负责人转移审批验证，尚未合入、发布或完成 UAT/Production 验收。本次新增 migration，正式发布前必须分别备份目标环境数据库，并让标准 RC 流程执行 migration；不要在服务器手工建表、改约束或修改业务代码。

上线前用直客负责人和超级管理员检查渠道必填、编号连续性、只能看到本人直客、客服/BD 不能打开直客页面、转移申请和审批、未来预约/未完成提醒换负责人，以及历史负责人记录不被覆盖。app、queue、scheduler 要一起升级；本机测试不能替代目标环境验收，回退必须使用标准流程和已验证备份。

# PR6 BD季度提成（部署后操作）

这次版本增加了 BD 季度提成表。部署前请先做数据库备份；部署脚本完成 migration 后，登录
`/bd-commissions`，先配置已经产品确认的规则版本，再按照“预览 → 正式生成 → 提交审核 → 确认”
操作。预览不会写入季度明细，确认后的季度不能修改。BD 账号只能看到自己的历史归属记录，
人工调整必须填写金额和原因。

在季度详情中，超级管理员先选择要导出的 BD，再使用“导出 Excel”或“导出 PDF”；BD 账号只能导出
自己的记录，客服账号即使直接访问下载地址也会被拒绝。导出的销售额、计提基数、订单提成、人工调整
和应付金额均来自季度服务已经生成的明细与汇总，不在导出阶段重新计算，也不自行补充未分配金额。

月结详情的导出下拉菜单提供 Word、Excel 和 PDF。Excel 适合作为可编辑明细，PDF 适合作为归档文件，
Word 保留现有兼容场景；三种格式使用相同的标题、元数据、主金额、明细、汇总、备注和货币显示口径。

本机测试已通过；服务器 UAT 和正式环境还没有执行迁移或人工验收。服务器验收时要用测试账号
检查季度边界、BD/代理商中途转移、重复订单、草稿重算、确认锁定、人工调整审计、越权访问、季度
Excel/PDF 下载、月结三种格式下载、中文/韩文文件名、长明细跨页表头和订单更正差额是否进入后续季度。
本机结果不能替代 UAT/Production 验收。

## PR7 发布收尾提示

PR1–PR6 仍是本机 feature worktree 的未发布内容。小白运维人员不要在服务器上运行
`git pull`、手工 migration、手工 SQL 映射或 `docker compose down -v`。角色、业务组和代理商
归属必须在备份后按目标 RC 的页面和 Application 约束配置；迁移失败时停止写入并联系发布负责人，
按 PR7 手册选择兼容版本回退或经过验证的备份恢复。当前 UAT/Production 仍未由本机验证。
