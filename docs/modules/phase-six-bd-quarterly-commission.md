# PR6 BD季度提成

## 2026-12-23 未结算状态自由更正下的 BD 锁定（第四轮，本机分支，未发布）

本节是 [ADR-0015](../adr/0015-unsettled-order-status-transition.md) 对 BD 季度提成的影响；季度规则、订单归属快照、人工调整、
审核/确认状态机与更正差额算法不变。第四轮本机实现与完整门禁已通过（详见[项目状态](../project-status.md)顶部）；UAT/Production 未部署、未验收。

- **BD 锁定纳入统一未结算守卫**：订单在 `bd_quarterly_commission_items` 中存在 `reviewed` 或 `confirmed` 季度明细，或
  `bd_commission_adjustments` 中存在以该订单为来源的调整时，六个状态方向（`pending`/`completed`/`cancelled` 之间）及删除/恢复全部以 `bd_locked` 阻断，
  超级管理员不能绕过；即使通过 `cancel`、`reopen`、`complete_existing`、`restore_completion` 或先取消/重开也不能绕过。
- **仍不自动冲销/重算**：已审核/已确认季度或已有 BD 调整的订单状态转换/财务更正继续失败关闭；需按既有 BD 人工核对/调整流程处理，
  不自动重算季度、不自动写冲销调整、不删除既有 BD 明细/调整。生命周期 `void_completed`/`rollback_completed` 不会对锁定季度产生冲销。
- **与既有更正规则的关系**：`updatePending` 的 `bd_locked`、`BdQuarterlyCommissionService::onOrderCorrected` 的
  `order_already_adjusted`/`correction_source_ambiguous`、`reviewed/confirmed` 不可重算/不可人工调整、目标季度只写 `draft/generated` 等规则保持不变；
  本轮新增的是把相同锁定面扩展到全部未结算状态转换入口。
- **只读盘点**：上线前用上线手册第 10 节 SQL 核对 reviewed/confirmed 明细占用、已有 BD 调整与跨季度/多 confirmed 来源历史异常；输出交业务/财务确认，
  不自动清洗。BD 跨季度更正既有算法缺口继续保留为已知风险（ADR-0014）。

## 2026-10-30 发布状态

候选 `v0.8.0-rc.1` 通过 RC 门禁，已离线部署到 UAT；候选迁移及服务健康检查通过。
BD 季度提成页面验收尚未进行，发布标记保留原值；Production 未操作。继续按本页规则核对 `occurred_on`、
业务归属快照、季度生成/审核/确认及订单更正差额。

## 当前业务口径

PR6 当前实现采用明确、可替换的第一版默认口径：订单 `amount_krw` 作为提成基数，币种为
KRW，使用基点费率并按半入取整计算。规划文档中列出的业绩基数、币种、基础费率、分档方式、
人工调整权限和确认后更正归属仍属于产品确认项；系统不会用一次修改覆盖历史规则，而是新增
`bd_commission_rules` 生效日期版本。未配置生效规则时，季度正式生成会以明确错误阻止。

## 事实与生命周期

- 订单按 `occurred_on` 进入自然季度边界，季度末包含在本季度内。
- 订单完成或更正时写入 `business_attribution_snapshot`，其中保存发生日期对应的代理商业务组和
  BD 成员快照；季度生成不会按当前业务组重新解析历史订单。
- `bd_quarterly_commissions` 依次使用 `draft`、`generated`、`reviewed`、`confirmed` 状态。
  预览不写入业务表；正式生成可以重建未审核周期；`reviewed` 与 `confirmed` 周期及其明细不可重算或修改。
- 审后漂移处理（保留已审核快照）：若 `reviewed` 季度在确认前出现补录订单、撤单或同金额换归属，
  直接确认会被阻断；管理员需登记审后差额结转（`source = 'reviewed_drift_carry'`，带原因与审计记录），
  按订单、BD 及业务组维度将未结转净差额写入后续第一个开放季度（跳过 `reviewed` 与 `confirmed`）。
  同一差额幂等去重；仅当全部未结转差额均已登记后，原季度才允许按原审核快照确认。
  `bd_commission_adjustments.business_group_id` 记录行级业务组归属（冲销沿用原快照归属，新增采用新归属；历史无法可靠判定的记录保持 `NULL`，仅管理员可见）。
  来源季度转出、目标季度转入、季度列表、详情、预览与导出均按同一行级 `business_group_id` 过滤，仅含本组调整的目标季度也会在列表中独立可见。
  页面切换季度起始日时会立即清空旧选择并在提交时校验季度一致，确认后会同步刷新顶部快照摘要并单列已结转差额。
- 每笔订单在同一季度通过唯一约束只生成一条明细。人工调整必须带金额和原因，并进入
  `bd_commission_adjustments` 与审计日志；人工调整只允许写入 `draft`/`generated` 季度，页面也只在
  这两种状态展示调整表单。
- 已确认季度中的订单更正会把旧 BD 的反向差额和同季度新归属的正向差额写入后续第一个开放季度
  （跳过 `reviewed` 与 `confirmed`）草稿；若订单进入后续季度，则该调整季度只记录原已确认贡献的反向差额，
  后续正式生成再按新订单事实计入。
- 订单已有任意 BD 调整时，`onOrderCorrected` 不再自动冲销，抛 `order_already_adjusted`，需人工核对；
  多个 `confirmed` 来源或 `confirmed`/`reviewed` 混合来源抛 `correction_source_ambiguous`。仅 `reviewed`
  来源保持 no-op，不向 `reviewed` 季度写入；生命周期 `updatePending` 对已审核/已确认/已有调整的代理商
  订单财务更正直接以 `bd_locked` 阻断，非财务字段仍可编辑。详见
  [ADR-0014](../adr/0014-settlement-order-concurrency-and-fail-closed-guards.md)。

## 权限与入口

`/bd-commissions` 使用 `settlement.read`：BD 只能查看自身历史归属快照对应的明细，超级管理员
可以查看全部周期。正式生成、规则版本、人工调整、审核和确认均在 Application Service 再次限制为
超级管理员，不能只依赖 Blade 隐藏按钮。Dashboard 控件和应用侧栏均提供报表入口；页面顶部通过
`page-back.blade.php` 返回 Dashboard，并使用命名路由和 `wire:navigate`。

## 环境与验收

本 PR 新增数据库迁移，不新增环境变量、外部服务或队列任务。本机必须先运行 PR6 定向测试和
完整 `composer ci:check`，再构建 Vite。UAT/Production 尚未执行迁移或人工验收；部署前应备份数据库，
执行迁移后确认规则版本、历史订单快照、季度生成/审核/确认、人工调整和更正差额抽样结果。
