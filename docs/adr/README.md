# Architecture Decision Records

ADR 记录具有长期影响、存在真实取舍且需要后续开发者理解原因的决策。普通实现
细节、Bug 记录和短期任务不写 ADR。

## 状态

每份 ADR 只能使用以下状态之一：

- Proposed：正在评审，尚未成为约束
- Accepted：已经生效
- Superseded：已被更新决策替代，并注明替代 ADR
- Rejected：评审后未采用

ADR 一旦 Accepted 不直接改写决策内容。需要改变决策时新增 ADR，并把旧 ADR
标记为 Superseded。

## 编号与流程

1. 复制 [模板](template.md)。
2. 使用下一个四位编号和简短英文文件名，例如 `0003-event-policy.md`。
3. 写清背景、决策、理由、后果和验证方式。
4. 同一编号只能存在一个 ADR 文件。
5. 合并 Accepted ADR 时同步更新相关当前态架构文档和实现检查。

下一个编号为 `0019`。订单登记与月结差额闭环见
[ADR-0011](0011-order-registration-and-monthly-settlement-closure.md)；范围权限与系统执行见
[ADR-0012（Accepted）](0012-scoped-rbac-and-system-execution.md)；经营日期合同、生命周期快照与
原单恢复见 [ADR-0013（Accepted）](0013-order-date-contract-lifecycle-snapshot-and-recovery.md)；
月结与订单并发互斥、更正/回滚失败关闭与报表缓存一致性见
[ADR-0014（Accepted）](0014-settlement-order-concurrency-and-fail-closed-guards.md)；
未结算订单状态自由更正、回退前可恢复性、历史完成事实分类、无预约历史到院关联与直客付款锁定缺口的最小保护见
[ADR-0015（Accepted）](0015-unsettled-order-status-transition.md)；
第五轮订单详情弹窗化交互、原因类型策略、无到院历史订单撤销边界、删除路径统一财务保护与原因码迁移见
[ADR-0016（Accepted）](0016-order-detail-modal-reason-policy-and-no-arrival-reversal.md)；
第六轮订单生命周期兼容性、旧软删除财务保护、跨动作/Locale 幂等与直客提示覆盖一致性见
[ADR-0017（Accepted）](0017-order-lifecycle-round-six-compatibility-and-consistency.md)。
月结核对批量更新、已结清漏单核查与受控补结见 [ADR-0018（Accepted）](0018-settlement-reconciliation-batch-updates-and-late-settlement.md)。

当前共 18 份 Accepted ADR（`0001`–`0018`）；ADR-0016 修订 ADR-0015 中关于统一入口 UI 形态、原因填写规则、
回退/作废前到院要求与删除路径校验范围的旧表述；ADR-0017 进一步修订删除动作开关矩阵、软删除财务保护、
幂等动作识别与原因摘要、直客付款提示覆盖范围，其余决策继续有效。
