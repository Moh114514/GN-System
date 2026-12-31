# ADR-0018：月结核对批量更新、已结清漏单核查与受控补结

- 状态：Accepted
- 日期：2026-12-28
- 关联：[ADR-0009](0009-settlement-run-members-and-historical-sources.md)、[ADR-0011](0011-order-registration-and-monthly-settlement-closure.md)、[ADR-0014](0014-settlement-order-concurrency-and-fail-closed-guards.md)、[ADR-0017](0017-order-lifecycle-round-six-compatibility-and-consistency.md)

## 背景

月结批次生成完成只说明首次生成任务结束，不代表账单仍与后续补录、订单更正、历史导入或调整一致。
已存在的月结批次此前不能安全地批量补录未结清账单，也不能在已结清后发现全新漏单时留下
可审计的财务处置路径；只在页面比较 `updated_at` 或直接覆盖整张账单会漏掉同额换单、迟到的
推广费快照、已锁定下游结转和重复结算风险。第二期补结写入涉及新的金额确认与付款治理规则，
在业务规则确认前必须默认关闭。

## 决策

### 1. 只读核对与差异判定

新增 `SettlementReconciliationService`、`SettlementRowInspector` 和批量读取数据加载器，以周期起止日
（包含两端，已有批次沿用库中原始边界）读取订单、推广费快照、账单明细、调整与批次成员。
候选代理商为原成员、本期账单、合格代理商、有效已完成代理订单涉及代理商和到期调整涉及代理商的并集，
并与 `SettlementReadScope` 可见范围相交；非有效订单另列受限异常，不进入普通核算。

核对逐单比较订单 ID、推广费 ID、消费额、推广费、消费日、费率与关键规则快照，独立对账表头、
明细和调整；同额换单、移除、缺推广费快照、重复/错链、跨账单占用、周期重叠、下游结转锁定等均显式
列出。异常行不可通过刷新写入；`settlement_items` 的 `item_count` 继续包含调整，界面拆分为订单数、
调整数和总明细数。检查全程只读，不创建批次、成员、账单、差额、文档、通知或缓存版本。

### 2. 预览凭证、操作记录与幂等执行

批量刷新、补生成、补关联必须先生成服务端短期预览凭证：绑定操作者、动作、周期、代理商、账单及状态、
订单/推广费事实、可认领调整、负余额结转与批次摘要；客户端只提交行 ID、版本凭证、原因和请求 ID，
金额与状态一律在锁内重算。预览与执行共用事实哈希；执行时若事实已等价完成则记为“无变化”，
若被其他变化取代则记为“预览过期”，不覆盖最新事实。

新增 `settlement_update_operations`、`settlement_update_items`、`settlement_update_previews` 持久化主操作、
待执行项和凭证；队列任务只携带操作项 ID，领取后重新解析当前账号、权限和代理商范围。业务写入与成功
标记同事务，失败另事务记录；请求 ID 唯一，相同载荷返回原结果，载荷变化拒绝。定时命令
`app:reconcile-settlement-updates` 重派超时未投递项并超时中断项。执行原因去空格后 1–2000 字；
移除原明细、负数金额或负差额、历史导入草稿及差额认领/变化必须显式确认。

### 3. 共享锁内写入与批次汇总

抽取 `SettlementRefreshService`、`SettlementWriteSupport` 和 `SettlementSupplementService`：
单张刷新与批量刷新共用期间锁内的计算、明细重建、差额认领和结转写入；补生成只允许新增成员和账单，
不覆盖已有账单；补关联不修改原账单内容，只补成员并保留 `import_batch_id`、`settlement_run_id` 与快照，
证据不足时转人工核查。所有操作先按排序后的代理商+消费月键取得 `SettlementPeriodLock`，再锁业务行。

新增 `SettlementAdjustmentEligibility` 统一调整资格谓词：`target_settlement_id` 与
`reserved_target_settlement_id` 共同构成预留；受控回退保留两者，避免其他周期因 target 置空而抢占；
计算、时效检查、候选代理商、结转、刷新、再生成和跨期核对共用同一谓词。刷新、补生成、补关联、
回退与迟到补结按 `settlement_id` 反查全部引用成员去重后重算批次汇总；汇总重算与完成通知分离，
已发送/已排队通知不重复派发。新写入前检查订单是否被其他账单、补结或有效漏单个案占用，防止后补
历史资料重复进入普通明细。

已审核回退仅在存在可再生成的原始批次成员、无独立/历史关联成员、无已锁定下游负余额结转时开放；
保留原文档标识、调整预留与原审计摘要。审批、结清增加上游结转来源待处理依赖检查；负余额结转若会
改变已锁定下游账单，源操作整体失败并指出目标账单。

### 4. 已结清漏单覆盖与个案补结

新增只读 `SettlementCoverageReader` 独立核查已结清（`settled`/`paid`/`reconciled`）月份来源订单：
按订单 ID、推广费记录、代理商及来源周期关联全库有效结算引用、调整与个案，区分已覆盖、原单更正链
已覆盖（只算增减差额）、来源冲突、人工核实、已有处置、反向异常和真实漏单候选；原始汇总缺逐单依据、
未识别调整或疑似重复导入不得仅因“找不到明细”就认定漏付款。整张代理商账单缺失时区分补生成原期账单
与人工核实；其他代理商结清不代表该代理商结清。

新增 `settlement_late_cases` 与不可变 `settlement_late_case_events`，`settlement_adjustments` 扩展
`kind`、`late_case_id`、`revision`、`reserved_target_settlement_id` 等列。有效个案按来源订单唯一；
迁移仅用稳定键和结构化快照把可证明的旧记录分类为 `paid_order_correction` 或 `negative_balance_carry`，
其余保留 `unknown` 供人工核查，不批量重写历史。

补结流程为：经办提交个案 → 另一名有权财务复核（默认禁止自审）→ 退回补充/重新提交，或确认线下全额
已付结案（不生成应付，部分付款、收款方不一致或证据不足阻断），或确认未付进入待选目标 → 财务在
同代理商、严格晚于来源周期、已关闭、普通生成且待审核/已驳回的目标账单中明确选择（跳过更早周期需
原因）→ 预览目标全部变化并在锁内重检来源事实、覆盖证据与目标状态 → 单事务写入 `late_order` 调整
并刷新目标账单、汇总与审计。来源订单不成为目标账单普通明细；补结消费与推广费只进入结算核算列，
经营报表仍只统计来源订单一次。

补结调整使用稳定键 `late:order:{orderId}:principal` 与 `late:case:{caseId}:revision:{n}`，写入
`source_order_id`、`order_commission_id`、`target_settlement_id`、`late_case_id`、`revision` 与快照，
保持来源和目标双向可追查。后续修订按“最新确认应付 − 截至本次已记账原额与有效调整净和”追加差额，
不重复完整原额；目标已审核须先受控回退，目标已结清只追加后续可编辑周期调整，重复冲正无副作用。
终止合作代理商存在已批准待入账个案时扩展目标周期候选代理商，允许生成仅含调整的目标账单。

### 5. 订单、提成、导入与报表边界

`OrderFinancialReader::forOrder` / `lifecycleLockFacts` 返回补结占用事实（`late_locked`、`late_cases`）；
核查中允许原合法编辑但旧预览立即失效，批准、线下已付或已入账后锁定普通财务编辑、生命周期状态变更与
提成更正/恢复。`DatabasePaidOrderCorrectionGateway` 与财务读取只把真实 `paid_order_correction` 纳入
原单更正链，不把 `late_order`/`late_reversal` 伪造成原订单改价；`DatabaseOrderImportGateway` 与
`DatabaseSettlementImportGateway` 的回滚阻断和写入检查识别补结个案、调整占用及已锁定订单。
`app:business-anomalies` 扩展周期重叠、成员错链、跨账单重复订单、待处理个案与未分配补结调整等只读盘点。

### 6. 权限与默认关闭

`PermissionCatalog` 新增 `settlements.refresh.batch`、`settlements.runs.supplement`、
`settlements.reconciliation.export`、`settlements.late.submit/review/post/reverse`，不自动授予旧普通角色；
所有服务端接口、再检查、导出、队列执行和页面下钻按 `settlements.view` / `settlements.detail.view` 与
代理商范围校验，越权行不返回名称、金额和订单号。第二期个案、复核、补结、撤销写入由
`config/settlements.php` 的 `SETTLEMENT_LATE_WRITE_ENABLED`（默认 `false`）统一控制；关闭时只读核对和
已有记录仍可查看，写入返回明确错误。预览有效期与超时配置分别为 `SETTLEMENT_PREVIEW_TTL_MINUTES`（默认 30）
与 `SETTLEMENT_OPERATION_ITEM_TIMEOUT_MINUTES`（默认 15）。

## 理由

- 事实哈希与期间锁结合，才能把“批量入口”与“单张写入”放在同一财务一致性边界内，既不漏差异也不重复记账。
- 把补结个案与调整分离、以目标和修订号约束追加差额，可在原已结清账单不可变的前提下保留完整付款追溯。
- 默认关闭第二期写入把尚未最终确认的线下付款与自审治理规则隔离在发布开关之后，同时保留可先验收的只读盘点。

## 后果

- 新增 2 个 migration；`down()` 在存在更新操作、补结个案、事件或已分类差额时拒绝回滚。旧数据仅按可证明
  来源分类，`unknown` 差额不会被自动猜测；新增唯一约束主要为稳定调整键、请求 ID 和来源订单个案。
- 批量操作通过队列异步执行；本地或生产测试须保证队列与调度容器运行，或在受控测试中显式使用同步队列。
- 已锁定下游负余额结转会阻断源账单刷新/回退，需要先按先旧后新顺序核对下游；已审核更正仍走单张受控回退。
- 第二期（个案与补结）写入默认关闭，UAT 须先确认线下付款证据、目标选择、撤销/冲正与自审禁止规则，
  再由环境配置显式启用；关闭开关不等于删除历史补结识别逻辑。
- 本机验证（定向测试、并发测试、完整门禁、前端构建与本地浏览器验收）见[项目状态](../project-status.md)顶部；
  UAT/Production 未部署、未迁移、未验收，本机结果不代表目标环境已验证。

## 验证

- 新增/扩展：`SettlementReconciliationTest`、`SettlementLateSettlementTest`、`SettlementOrderConcurrencyTest`
  及既有 `PhaseFiveSettlementTest`、`SettlementOrderConcurrencyTest`、`OrderLifecycleFinanceTest`、
  `DataImportCommitTest`/`DataImportRollbackTest`/`DataImportConcurrencyTest`、`LocalizationCompletenessTest`、
  `PermissionCatalogTest`、`ModuleBoundaryTest`。
- 覆盖第 2 节 A–F 算例、只读与差异/换单/边界、缺推广费阻断、历史导入草稿批量刷新、补生成/补关联/
  成员错链、受控回退与预留、下游结转锁定、预览过期与幂等重放、队列恢复、线下已付/部分付款/
  来源冲突/反向异常/未知调整、目标缺失/先审核/显式改选、修订与冲正防重、经营口径与补结独立核算、
  权限越权与只读角色、开关关闭兼容及真实 PostgreSQL 并发等待。

## 2026-12-29 补充：修复方案 R01–R16 的约束细化

本节补充 2026-12-29 月结修复实施（基线 `0a5fbab`），不改变上方已接受的总原则：

- 批次指纹升级为版本 2，仅哈希批次 ID、周期、动作可执行性与本代理商成员归属，排除全局统计/通知/其他成员；
  输入哈希加入已持久化月结 ID；旧版本预览失败关闭并要求重新预览，旧队列任务须先排空/隔离后再切换。
- 新增共享主表一致性服务与统一前向最终校验：审核（KRW/CNY）、结清、`approved→settled` 纠正均在期间锁与上游
  期间锁排序内复核生成、主表、数据新鲜度和上游依赖；合法退回不走该前向校验。
- 操作结果/轮询/重放/重试/提交响应按当前操作者权限与代理商范围整批校验，默认整批拒绝以避免计数侧信道；
  批量重试以服务端映射逐项绑定原失败/过期项并写入 `retry_of_item_id`，映射进入请求摘要。
- 补差修订/冲正采用服务端绑定的短时预览（`preview_version=2`）、期望版本、请求 ID 与 `settlement_late_requests`
  唯一键；重放返回原始结果快照；目标必须按预览模式执行，不得在状态变化后自动改投；可刷新目标使用签名单调整
  的受控刷新守卫逐项核对前后事实，任何额外变化整事务回滚。旧目标仅填 `target_settlement_id` 而缺新预留列的
  兼容数据仅允许 `reserved_target_settlement_id` 补齐为目标，不改历史金额。
- 新增只读进度计算（按真实调整归属、目标状态、退回/预留/多目标与负余额结转链证明），不修改历史状态枚举；
  列表、详情、订单提示与只读导出共用；新增迁移 `2026_12_29_000100_create_settlement_late_requests_table.php`，
  存在请求记录时拒绝回滚；`SETTLEMENT_LATE_WRITE_ENABLED` 默认仍为 `false`，常规月结修复不依赖该开关。
