# Phase 5 月结、结算单与主动提醒

## 2026-12-29 月结修复方案 R01–R16（本机分支，未发布）

本节对应《GN-System 月结修复实施方案》（基线 `0a5fbab`），在 2026-12-28 两期实现之上按第一阶段
（A 批量指纹、B 审核/结算阻断、C 权限与批量重试）和第二阶段（D 补差预览与受控刷新、E 版本/请求幂等、
F 实际抵扣进度）修复；UAT/Production 未操作，完整门禁与 UAT 验收条件见[项目状态](../project-status.md)。

- **批量指纹隔离（A）**：`SettlementRowInspector::FINGERPRINT_VERSION=2`；输入/结果哈希只使用批次白名单
  （批次 ID、起止期、对当前动作可执行性状态、本代理商成员归属），排除全局计数、全量 `existing_agent_ids`、
  通知状态、其他成员与汇总时间；输入哈希包含已持久化月结 ID；预览载荷带版本，旧版/缺失版本预览提交与队列
  执行均拒绝并要求重新预览。批量补生成/补关联只按真实成员重算汇总且不重发整批通知；结果页分别显示成功、
  无变化、已过期、失败项数，重试只针对失败/已过期项。
- **审核与结算统一阻断（B）**：`SettlementHeaderConsistency` 统一核对主表消费额、推广费、明细数与已入账订单/
  已计入主表的调整（沿用快照调整优先规则）；`SettlementWorkflow::assertReadyForFinalization` 在同一事务、
  排序后的期间锁（含链接上游来源周期）内依次校验生成完成、主表一致性、数据新鲜度与上游依赖，用于 KRW/CNY
  审核、结算及 `correctStatus(approved→settled)`；合法 `approved→pending_review` 退回不经过该前向校验。
  失败保持原金额、状态、审核人、时间、单据、调整与审计不变；核对页与审核入口使用同一异常参数与文案。
- **权限与批量重试（C）**：更新操作的查询、轮询、重放、重试与提交响应统一按当前登录人 `settlements.view`
  与动作权限逐项校验当前代理商范围；任一项越权按整批拒绝并返回“数据权限已变化，请按当前范围重新核对”，
  不返回名称、金额、计数或快照；月结中心在权限失败时清空检查、已选代理商、预览、结果与重试状态。
  `retryFailedItems(requestId, originalOperationId, itemIds[], tokens[], reason, confirmed)` 由服务端建立
  `agent_id → original_item_id` 映射，逐项校验原任务归属/可读、期间、批次、动作、代理商与失败或过期状态，
  拒绝重复、缺失、跨任务与成功项；新项各写自己的 `retry_of_item_id`，规范化映射进入 `request_hash`，
  旧单项兼容入口同样校验原任务归属与期间/批次。
- **补差修订/冲正预览与受控刷新（D）**：新增 `previewRevision` / `previewReversal`，复用
  `settlement_update_previews`（`late_revise`/`late_reverse`，`preview_version=2`），服务端绑定操作者、个案版本、
  金额、原因、目标 ID/状态/指纹与有效期，客户端只回传令牌；待审核/已驳回目标须干净（`inspectAgent` 无变化、
  无异常、动作 `none`）才允许追加；已审核目标要求先走受控退回或等待结算后重新预览；已结清目标只追加下一
  可用期间未归属差额，不修改历史账单且不自动切换处理模式。新增 `captureLateRefreshFacts` /
  `refreshLockedForLateAdjustment`：刷新前后逐项比较订单明细（含等额换单）、既有调整、未认领调整、快照、
  结转与表头明细，只允许签名的补差调整及合法结转变化；发现任何额外变化整事务回滚。兼容未回填
  `reserved_target_settlement_id` 的旧目标调整（仅允许 `null → 目标ID` 预留补全）。
- **版本与请求幂等（E）**：`revisePosted` / `reversePosted` 增加 `expectedRevision`、`requestId`、`previewToken`；
  新增 `settlement_late_requests`（唯一 `actor_id + request_id`）保存载荷摘要、期望/结果版本、结果事件/调整及
  原始结果快照。同键同载荷重放返回原始结果回执（不按当前最新状态冒充、不重复写入、不重复消费）；同键异参
  拒绝；并发同请求由唯一约束与行锁兜底；旧版本按“该补差已被其他人修改，请重新加载并核对”拒绝；零增量
  修订不产生调整/版本/事件，零增量冲正只置内部 `reversed` 标志而不新增版本/金额记录；重放不依赖当前账单状态。
- **实际抵扣进度（F）**：新增 `SettlementLateProgressService` 批量预加载并按结构校验、目标归属（未归属/仅预留/
  目标已退回待重生成/已入账待结算/已结算）、多目标与负余额结转链证明计算 `posting_progress`；页面与 CSV
  导出统一使用同一计算结果，不提前宣称“已冲正/已结算”；线下登记保持独立口径。新增只读 `/settlements/late/export`
  CSV（沿用 `settlements.reconciliation.export`，按代理商范围过滤，开关关闭仍可用）。
- **迁移与兼容**：新增 `2026_12_29_000100_create_settlement_late_requests_table.php`，`down()` 在存在请求记录时
  拒绝回滚；不修改 2026-12-28 两份旧迁移、不自动修账。旧 `settlement_update_previews` 与旧 `late_post` 预览因
  指纹/预览版本升级自动失效并要求重新预览；上线前须排空或隔离旧 worker，确保应用与队列同版本。默认
  `SETTLEMENT_LATE_WRITE_ENABLED=false` 不变，Phase 1 常规月结修复不依赖该开关。

## 2026-12-28 月结核对批量更新与已结清漏单核查/受控补结（本机分支，未发布）

本节对应 [ADR-0018](../adr/0018-settlement-reconciliation-batch-updates-and-late-settlement.md) 与 2026-12-28 月结核对/漏单补结方案两期实现；UAT/Production
未部署、未迁移、未验收，本机验证记录见[项目状态](../project-status.md)顶部。

- **只读核对**：`SettlementReconciliationService` / `SettlementRowInspector` 按周期起止日（含两端，
  沿用库中原始边界）合并成员、账单、合格代理商、有效订单和到期调整候选，按可见范围过滤并逐单比较
  消费额、推广费、消费日、费率、规则快照、调整与结转；同额换单、移除、缺推广费、重复/错链、其他账单/
  补结占用、周期重叠、下游结转锁定和表头/明细不一致均显式分类；异常金额显示“不可计算”，检查不写财务表。
  非有效订单（待完成、取消、软删除、排除、作废、缺代理商等）另列受限异常，不进入普通代理核算。
- **批量更新**：`settlement_update_previews` 短期凭证 + `settlement_update_operations` / `items` 持久化
  操作；刷新、补生成、补关联分开确认，默认不勾选，原因 1–2000 字；移除明细、负数、历史草稿、差额变化
  需显式确认。执行在每代理商独立事务和代理商+消费月锁内重算并复核预览事实哈希：已等价完成记“无变化”，
  被新事实取代记“预览过期”。请求 ID 唯一、同载荷返回原结果，载荷变化冲突；定时命令
  `app:reconcile-settlement-updates` 重派超时未投递项并超时中断项。
- **共享写入与批次同步**：`SettlementRefreshService` / `SettlementWriteSupport` / `SettlementSupplementService`
  统一刷新、补生成（只新增）和补关联（不改原账单，保留导入/批次标识，证据不足阻断）；按 `settlement_id`
  反查全部引用成员重算批次汇总；重算与完成通知分离，不重复派发。补生成/补关联使用操作者独立授权，
  不借用原批次令牌。已审核回退仅在有可再生成成员、无其他关联成员且下游结转未锁定时开放；回退保留
  原文档标识、调整目标与 `reserved_target_settlement_id` 预留；审批/结清校验上游结转来源待处理依赖。
- **调整资格统一**：`SettlementAdjustmentEligibility` 供计算、时效、候选代理商、结转、刷新、再生成、
  跨期核对共用；`settlement_adjustments` 新增 `kind`（`unknown`/`paid_order_correction`/
  `negative_balance_carry`/`late_order`/`late_reversal`）、`late_case_id`、`revision`、
  `reserved_target_settlement_id`。迁移仅用稳定键和结构化快照分类可证明旧记录，其余保留 `unknown`。
- **已结清漏单核查（只读）**：`SettlementCoverageReader` 对 `settled/paid/reconciled` 账单按来源订单、
  推广费记录、代理商和周期关联全库有效引用、调整与个案，区分已覆盖、原单更正链已覆盖（只计增减差额）、
  漏单候选、来源冲突、人工核实、已有处置、反向异常和整张缺失账单；`paid_order_correction` 与
  `late_order`/`late_reversal` 分开，不把补结伪造成原订单改价。整张缺失账单引导原期补生成或人工核实。
- **受控补结（默认关闭）**：`settlement_late_cases` / `settlement_late_case_events` 保存个案与不可变历史；
  经办提交 → 另一名有权财务复核（默认禁止自审）→ 线下全额已付结案（需收款方一致、全额、日期与凭据，
  部分付款/证据不足阻断且不生成应付）或批准待选目标 → 明确选择同代理商、严格晚于来源周期、已关闭、
  普通生成的待审核/已驳回目标（跳过更早周期需原因）→ 预览并锁内重检后单事务写 `late_order` 调整并刷新
  目标。来源订单不成为目标普通明细；经营报表只统计来源订单一次，结算核算列独立包含补结金额。
- **修订与冲正**：补结键为 `late:order:{orderId}:principal` 与 `late:case:{caseId}:revision:{n}`；后续修订
  按“最新确认应付 − 已记账原额与有效调整净和”追加差额；目标已审核须先受控回退，目标已结清只追加后续
  可编辑周期调整；重复冲正无副作用。终止合作代理商有已批准待入账个案时扩展目标周期候选，允许生成仅含
  调整的目标账单。
- **占用与兼容**：订单财务读取器返回 `late_locked`/`late_cases`；核查中允许原编辑但旧预览失效，批准/
  线下已付/已入账后锁定普通财务编辑、状态流转与提成更正/恢复；订单/结算历史导入回滚与写入识别个案、
  调整占用；`app:business-anomalies` 增加周期重叠、成员错链、跨账单重复订单、待处理个案与未分配补结调整
  只读盘点。
- **权限与文案**：新增 `settlements.refresh.batch`、`settlements.runs.supplement`、
  `settlements.reconciliation.export`、`settlements.late.submit/review/post/reverse`，不默认授予旧普通角色；
  中韩文案、月结中心/详情、已结清漏单列表/详情及导出同步更新；详情区分缺刷新权限、已审核须受控更正、
  已结清仅核查、缺推广费记录。第二期写入由 `SETTLEMENT_LATE_WRITE_ENABLED`（默认 `false`）控制，
  关闭时仍可只读核查和查看已有记录。
- **迁移与部署**：新增 `2026_12_28_000100_create_settlement_update_operation_tables.php` 与
  `2026_12_28_000200_extend_settlement_adjustments_and_create_late_case_tables.php`，存在业务记录时
  `down()` 拒绝回滚；三套环境模板新增 `SETTLEMENT_LATE_WRITE_ENABLED=false`。UAT/Production 上线前
  须备份、只读盘点、先在 UAT 只读比对再灰度验证刷新/补生成，经业务确认后再单独开启第二期写入。

## 2026-12-23 未结算状态自由更正下的财务守卫（第四轮，本机分支，未发布）

本节是 [ADR-0015](../adr/0015-unsettled-order-status-transition.md) 对月结/结算侧的影响；既有月结状态机、已付款更正差额、
并发锁与提醒规则不变。第四轮本机实现与完整门禁已通过（详见[项目状态](../project-status.md)顶部）；UAT/Production 未部署、未验收。

- **严格未结算守卫覆盖全部六方向**：任意状态 `settlement_items` 引用（含 `draft` 月结草稿/待审核等全部结算状态）、
  任意 `settlement_adjustments` 引用（以订单或订单提成为来源）、BD `reviewed/confirmed` 明细或已有 BD 调整，
  都会阻断 `pending/completed/cancelled` 之间的六个方向以及删除/恢复，返回 `order_in_settlement`/`bd_locked`，超级管理员不能绕过。
  原先只在回退/作废/删除/恢复上的财务锁定，现扩展到 `cancel`、`reopen`、`complete_existing`、`restore_completion` 与待完成/已取消删除恢复；
  不能通过“先取消/重开再改状态”绕过月结引用。
- **草稿月结明细也锁**：`settlement_items` 只要存在即视为已进入结算引用，不看账单是否已审核/已结清/已付款；要变更订单必须先按既有月结流程
  处理该引用（刷新/更正草稿或人工核对），不得直接删明细/差额或改表解除。系统不会因状态更正自动解绑月结或冲销已生成账单。
- **已付款更正保持原样**：已付款/已对账/已结清账单的订单更正仍只追加差额，并同时要求 `settlements.paid_orders.correct` 与超级管理员；
  差额读取/幂等/唯一冲突、月结生成/刷新/审批/结清/状态更正/驳回/恢复的并发互斥与失败关闭不变（ADR-0014）。
- **回退/作废前可恢复性校验**：直客提成必须恰好一条 `active` 且负责人/费率/金额/规则一致；代理订单 `order_commissions` 必须存在且费率/金额/规则自洽；
  缺失/不一致以 `commission_snapshot_invalid`/`duplicate_active_commission` 阻断，不写快照、不改订单/提成；快照写后旧直客提成置 `voided` 留存、
  恢复新增 `active`，不删除提成历史。
- **直客付款锁定缺口仍在**：直客提成不进入 `settlement_items`，没有付款/退款/对账事实；本轮只能以快照/`voided`/`active`/高风险权限/
  原因/审计/UI 提示/只读盘点做最小保护，不能判断提成是否已线下发放。完整付款状态机、直客结算/对账与自动追回不在本轮，另立 ADR；
  上线前财务必须按[上线手册](../operations/order-lifecycle-date-rollout.md)第四轮盘点核对直客提成发放台账。
- **运维只读**：`app:business-anomalies` 的月结/BD 占用、直客重复 `active`、缺消费日、回退无快照等只读项继续使用；
  第四轮新增上线前只读盘点 SQL 见上线手册第 10 节；不自动修复或清洗引用。关闭恢复/组合开关只停止新动作，不关闭财务守卫。

## 2026-12-22 财务锁定、恢复与提醒状态（本机，未发布）

本节补充 2026-12-22 生命周期恢复改造对月结、提成和提醒的约束；完整动作/快照规则见
[订单生命周期动作、快照与原单恢复](order-lifecycle-recovery.md)。

- **财务锁定**：任意状态 `settlement_items` 引用、`settlement_adjustments` 引用、BD 季度 `reviewed/confirmed` 明细或已有 BD 调整，
  都会在服务端阻断订单回退、作废、删除和恢复，超级管理员不能绕过。待审核月结不自动重建；已生成账单、已付款/已对账事实保持原样。
- **已付款更正**：仍只追加带幂等键和前后值快照的差额，并同时要求 `settlements.paid_orders.correct` 与超级管理员身份；
  锁结算后重读同键差额，唯一冲突后按同结果返回或 409，不产生重复差额。
- **直客提成**：新记录统一 `HALF_UP`；部分唯一索引 `direct_order_commissions_active_order_unique (order_id) WHERE status='active'`
  在只读盘点无重复后创建，迁移遇到重复 `active` 时阻断；恢复保留原负责人/首次登记墙钟/原费率快照并新增 active、保留旧 voided，
  原快照缺失或不一致时阻断。代理恢复在消费日改变时按新消费日匹配当前有效规则，仅金额变化时沿用原确认费率。
- **提醒生命周期**：人工取消（`source=manual`）不再被调度器复活；仅因订单回退/作废/删除取消且仍未来到期的提醒可在原单恢复后重新激活；
  `sent` 事实保留且不重复推送，`completed` 不重开，已过期不补发，`snoozed` 不自动重排，`transferred` 保留状态与负责人。
  有到院保持到院键，无到院改为按订单键去重并兼容旧日期键；同到院有效订单消费日冲突或旧键多候选时跳过并记录警告，不自动合并/翻转。
- **展示**：提醒中心、历史和订单详情按真实状态显示 `pending/completed/cancelled/snoozed/transferred/unknown`；订单详情使用
  `reminders.statuses.*` 文案（含新增 `snoozed/transferred/unknown`）。取消原因与回退备注保持可见。
- **写入后缓存**：直客/代理提成、已付款差额、结算审核/结清/状态更正/刷新、实际生成结算成功后递增共享报表数据版本，使看板 v14 快照失效；
  版本递增改为 `ReportDataVersion::bumpAfterCommit()`：只在最外层事务提交后执行，回滚/嵌套 savepoint 回滚不失效，Redis 异常只记录日志不阻断提交；历史导入提交与回滚同样递增版本。
- **并发互斥（2026-12-22 第三轮）**：月结生成、刷新、审批、结清、状态更正、驳回和恢复先获取
  `SettlementPeriodLock` 的代理商 + 消费月 advisory lock（跨期按排序键），再获取 run/member/settlement/adjustment/commission 行锁并重读状态；
  订单登记、更正、回退、恢复、作废、删除、导入与导入回滚使用同一组键。跨月更正/恢复同时锁旧月与新月；
  同一到院的回退/恢复/追加/首次完成在判定有效完成订单前统一锁到院记录行。详见
  [ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)。
- **残余限制**：应用层 advisory lock 依赖同一 PostgreSQL 实例；BD 跨季度更正仍只做失败关闭与人工核对；直客仍无付款/结算锁定模型；
  历史导入回滚的已付款/已对账账单缺口已由 FIX-02 阻断，但已有历史引用需人工解除。
- **只读核查**：`app:business-anomalies` 新增已进入月结/BD 锁定占用、直客重复 active、历史回退无快照等只读项；存量恢复不自动执行。

## 2026-10-30 v0.8.0-rc.2 UAT 部署与验收状态

RC2 包含历史导入月结草稿新增订单后的明细刷新和审计修复，并明确拒绝未知结算状态；该 RC 已离线部署，用户于 2026-10-30 22:28（+08:00）确认 UAT 验收通过。
本次没有新增 migration。RC2 接受不表示本页记录的每个历史样本都单独重演；生产预检发现的 URL origin 修正已纳入 RC3，RC3 部署并重新验收后才能晋级生产。
RC3 已构建并通过发布门禁，离线包已传到 UAT；因管理员 `sudo` 认证待完成，RC3 尚未部署或重新验收。

## v0.8.0-rc.1 UAT 状态（RC2 部署前）

`v0.8.0-rc.1` 已离线部署到 UAT，订单登记/月结和跟进关联 migration 均为 batch 12 / Ran。
六个服务运行，三个严格 TLS 健康端点均为 200，Queue/Scheduler 心跳及调度任务正常；Production 未操作。
只读异常清单中 35 张历史月结缺付款截止日，未推算回填；到期未分配差额、负余额缺结转均为 0。
月结预览与生成金额、已付款更正/结转、提醒关联等业务验收仍待完成，服务健康不替代业务验收。

## 月结边界

月结批次使用 `settlement_run_members` 保存每个代理商的处理结果；`SettlementRun` 只表示批次，`Settlement` 表示单个代理商在一个周期内的月结事实。推广费使用 KRW 作为内部计算基准；代理商等级是人工配置属性，不参与月结自动评估。

未结清的历史导入草稿若发现同周期有新增订单，可由超级管理员填写原因刷新账单明细。刷新沿用正式订单已有推广费快照，保留导入来源及 `not_applicable` 生成状态，并记录金额变化和增删订单；不刷新已审核或已结清月结，也不推测缺失的历史事实。

每条 Settlement 独立保存：

- `settlement_currency`：`KRW` 或 `CNY`
- `exchange_rate` / `exchange_rate_krw_per_cny`
- `exchange_rate_date`
- `exchange_rate_source`
- `total_consumption_krw`、`total_commission_krw`、`payout_amount_cny_fen`

KRW 月结不做汇率换算；CNY 月结按本次汇率计算并保存快照，之后报价接口变化不会改写已生成月结。

## 等级

等级策略、当前等级和生效历史仍由配置中心人工维护。月结预览、正式生成和刷新不会读取月业绩门槛，不会创建新的等级评估或升降级建议，也不会发送等级调整通知；历史相关表保留用于审计和迁移兼容。

## 通知

配置中心的通知负责人页面维护 `notification_recipient_configs`。月结不再触发等级调整通知；其他仍在使用的站内、钉钉通知继续按 `internal` / `dingtalk` 通道发送。钉钉负责人通过 `users.dingtalk_mention_type` 与 `users.dingtalk_mention_value` 绑定，支持企业 `user_id` 和普通群验证过的 `mobile`。未绑定用户不能被选择，Webhook 按绑定类型分别使用 `atUserIds` 或 `atMobiles` 定向 @，并在 Markdown 正文追加经过格式校验的 `@绑定值`，这是钉钉识别真实提及所需的组合。钉钉投递写入 `notification_deliveries`，由队列执行并自动重试。

## 主动提醒

代理商客户和直客均生成两条独立系统预约提醒：预计到院前一天 18:00 联系客户、预计到院当天 09:00 提醒到院；内容明确展示预计到院时间，过期时按当前业务时间补偿生成。预约改期会取消旧的未发送实例并生成对应新实例，已经发送的实例保留为历史记录；到院或完成时关闭业务待办，但不把已发送通知的 `sent` 历史改写为 `cancelled`。代理商客户不生成通用自动 Reminder Rule；直客客户可使用通用规则并生成术后 7 天和 30 天提醒。术后提醒以订单消费完成日期 `occurred_on` 为基准，而不是订单登记时间；已完成订单更正消费日期后，未来的提醒会重排并记录 `rescheduled`，更正后已过期的不再保留待办并记录 `cancelled`。提醒实例使用独立幂等键，回退并重新设置相同结束时间不会重复生成。旧生命周期自动提醒实例、旧系统规则和模板由客户生命周期清理迁移一次性删除。

新建主动提醒默认使用当前用户作为负责人，也只允许选择启用且已接受邀请的内部用户；自动生成的客户、预约和订单提醒继续沿用各自业务记录的负责人。

## 运行和验收
钉钉绑定迁移的回滚会在检测到仍存在 `mobile` 绑定时主动中止，以避免手机号绑定被静默丢弃；如确需回滚，必须先完成绑定导出或清理，并在目标环境确认后再执行。

月结 Queue 任务的失败回调使用独立的 `SettlementFailureRecorder`，不会再次解析完整的
`SettlementGenerator` 依赖链。`SettlementRunReconciler` 每分钟比较 `SettlementRun`、Laravel
Batch 和 `SettlementRunMember`；发现 Batch 失败、批次结束但 member 仍 pending、缺少批次或
运行过久时，批次标记为队列异常，月结中心提供重新派发等待任务的操作。

开发 Compose 使用 `queue:listen`；UAT/Production 使用 `queue:work`，发布后必须完成
`migrate --force`、`optimize:clear` 和 `queue:restart`。时间模拟页面的“设置并立即执行”表示
业务检查已提交到队列，不代表月结已经成功；最终结果以 Batch 和 member 状态为准。

月结仍通过现有批次、队列、重试、审核、结清、文档生成和历史归档流程运行。相关本地测试覆盖 KRW/CNY 审核、汇率快照、无等级副作用、提醒幂等、通知接口和日期边界；真实钉钉凭据、UAT/Production 迁移和人工业务验收仍需在目标环境执行。

## PR5 月结预览、生成日与等级暂停

PR6 的 BD 季度提成与代理商月结分开持久化，不复用 `settlements` 或
`settlement_items`。季度提成规则、订单归属快照、人工调整和确认状态见
`docs/modules/phase-six-bd-quarterly-commission.md`。

月结中心的预览调用 `SettlementCalculationService`，与正式生成共享订单和推广费计算，
但不写入批次、结算单、明细、等级评估、建议或通知表。正式生成默认在每月 5 日窗口处理
上一个自然月；旧配置按 `effective_from` 保留历史边界。

等级策略、当前等级、代理商分配、佣金规则、覆盖配置和历史快照继续保留；系统不再提供
通过环境变量恢复自动等级评估的路径。发布前应在目标环境确认迁移完成，以及月结仍生成
佣金且不产生新的等级评估、建议或通知。

## PR7 发布收尾

代理商月结和 BD 季度提成继续使用独立事实表、规则版本和确认生命周期；月结不读取 BD 当前
成员映射来重算已确认季度。发布 PR1–PR6 前必须按
[PR7 UAT 迁移与发布收尾手册](../operations/pr7-uat-migration-runbook.md) 完成备份、角色/业务组
映射、跨月订单抽样、预览与正式生成一致性、季度确认锁定和恢复方案核对。

## 2026-10-20 月结付款与更正差额（当日状态：本地未发布）

月结继续按自然月生成；新生成月结单记录次月 10 日付款截止日，不因节假日自动顺延。已有或导入的历史账单不推算付款截止日，缺失项由只读异常清单报告。已结清、已付款或已对账月结保持原样。
超级管理员更正已付款代理商订单时，Settlement 保存带前后金额/费率、原因、操作者和幂等键的正负差额，进入
当前或后续可生成月结；负佣金余额生成稳定结转记录并逐月抵扣。待审核月结的差额会参与新鲜度检查，
尚未分配的到期差额会让月结变为过期，必须刷新后才能审核。

预览、正式生成和刷新共用同一差额读取与金额计算：只纳入目标周期已到期、未分配或已属于本账单的差额，
未来差额和其他账单已使用的差额不重复计算。预览不分配差额或创建负余额结转，订单数仍只统计订单。
有待处理差额的代理商即使已经终止合作也会进入批次；结算展示使用最后合作月的等级资料，订单核算的合作资格
仍由独立的 `AgentCommissionContextReader` 校验，不因此开放合作结束后的新订单。

状态更正仅适用于尚未结清的 `approved` 账单。`settled`、`paid`、`reconciled` 不允许退回审核或重建明细，
包括不存在差额或差额为零的情况；订单更正通过后续差额进入新账单，原账单、付款事实和文档保持可追溯。

新 migration 的 `down()` 在到院、订单登记键、截止日期、草稿或差额事实存在时拒绝回滚，以保护可追溯记录。
目标环境上线前需要备份、查看 `app:business-anomalies` 的只读结果，并完成人工裁定和 UAT 验收；本地代码状态不代表环境已应用迁移。
