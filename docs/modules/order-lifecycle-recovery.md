# 订单生命周期动作、快照与原单恢复

本文描述 2026-12-22 实现（[ADR-0013](../adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)）的订单生命周期能力。
代码和自动化测试已在 `feature/order-lifecycle-date-consistency` 分支落地；UAT/Production 尚未部署、未验收。

## 1. 开关与权限

| 配置 | 环境变量 | 默认 | 控制范围 |
|---|---|---|---|
| `order_lifecycle.recovery_enabled` | `ORDER_LIFECYCLE_RECOVERY_ENABLED` | `false` | `rollback_completed`、`complete_existing`、`restore_completion`、`restore_original`；`void_completed` / 删除已完成订单也要求它 |
| `order_lifecycle.combined_actions_enabled` | `ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED` | `false` | `void_completed`、`delete_with_effects`（任意未删状态一次删除） |

- 旧 `cancel`、`reopen`、`soft_delete`、`restore` 不需要上述开关，保持兼容；`restore` 仍只恢复为已取消、不自动计佣。
- 新增权限键（高/中风险，默认不批量授予普通角色）：`*.orders.complete`、`*.orders.restore_completion`；旧 `rollback_completed`、`cancel`、`delete`、`restore`、`reopen`、`correct` 继续按原作用域校验。
- 组合动作权限：`void_completed` 需 `rollback_completed + cancel`；`delete_with_effects` 按原状态需 `rollback_completed + cancel + delete`（completed）、`cancel + delete`（pending）或 `delete`（cancelled）；`restore_original` 需 `restore + reopen + restore_completion`，财务字段有变化时再要求 `correct`。
- `previewAction` / 直接服务调用均在服务端重新鉴权；`forbidden` 时不泄露财务摘要，`feature_disabled` 优先于权限检查。

## 2. 动作矩阵

| 动作 | 允许原状态 | 关键效果 |
|---|---|---|
| `rollback_completed` | completed 有效未删 | 先写快照；清空消费日/登记字段，撤销直客/代理提成，取消回退来源提醒，回到 pending；不改 1→0 的客户/预约历史事实 |
| `void_completed` | completed 有效未删 | 先写快照；撤销完成财务效果并置为 cancelled；不物理删除 |
| `delete_with_effects` | pending / completed / cancelled 有效未删 | 一个事务完成撤销（如需要）、置 cancelled、移入回收站、取消提醒与写审计；completed 写快照，cancelled/pending 仅记操作行不新建完成快照 |
| `complete_existing` | pending 有效未删 | 首次确认完成；无快照走首次确认校验（到院、凭证、费率、未来日期等），有回退快照时走重新确认，保留首次登记时间与原费率（财务字段/消费日变化时要求 `correct`） |
| `restore_completion` | pending 有效未删；或 trashed + cancelled 有效 | 消费最近未消费快照恢复原完成状态；未编辑直接恢复，编辑过要求重新确认；回收站场景写 `restore_original` 操作行 |
| `restore_original` | trashed + cancelled 有效 | `restoreCompletion` 自动识别回收站并在恢复完成状态时移除软删除；快照缺失/原费率缺失则阻断 |
| `cancel` / `reopen` / `soft_delete` / `restore` | 各自既有状态 | 保持兼容；`restore` 恢复为 cancelled，不自动计佣/不消费完成快照 |

状态与版本：每个动作要求 `expectedVersion`（`orders.updated_at` 规范化字符串）与 UUID `requestId`（旧动作可选）；同一 `requestId` 同载荷同操作人重放返回原结果，不重复写入；同键异载荷、异操作人或异订单抛 `idempotency_conflict`；版本过期抛 `stale_version`，不写任何表或文件。

## 3. 操作账本与快照

表 `order_lifecycle_snapshots`（migration `2026_12_22_000100_add_order_lifecycle_snapshots.php`）：

- `operation_id` 唯一；`payload_hash` 防止同键异载荷；`order_id/action/before_status/after_status/actor_id/created_at` 用于审计和重放。
- `snapshot` JSONB 保存恢复与审计所需的订单、明细、凭证摘要、到院、提成规则、结算/BD 引用和提醒摘要；不保存凭证二进制、客户敏感信息或原始文件名。
- `restored_from_snapshot_id` 唯一，防止同一快照被并发重复消费；只有存在 `snapshot` 的完成状态操作行可被恢复。
- `down()` 在表内存在任何操作记录时拒绝回滚。
- 审计事件：`completion_rolled_back`、`voided`、`deleted`、`restored_completion`、`restored_original`、`completed_existing`、`reconfirmed`、`corrected`、`cancelled`、`reopened`、`restored`、`updated`；completed 订单编辑由 `updated` 改为 `corrected`。

## 4. 财务守卫与恢复

- 任意状态的 `settlement_items` 引用、`settlement_adjustments` 引用、BD 季度 `reviewed/confirmed` 明细或已有 BD 调整，均阻断回退、作废、删除和恢复，超级管理员不能绕过。
- 已付款订单更正仍只追加差额，并同时要求 `settlements.paid_orders.correct` 与超级管理员身份；差额/幂等/唯一冲突处理保持原语义。
- 直客提成：新记录统一 `HALF_UP`；记录前校验已有 `active` 唯一与字段一致；部分唯一索引 `direct_order_commissions_active_order_unique (order_id) WHERE status='active'` 由 `2026_12_22_000200` 创建，迁移前只读盘点，存在重复 `active` 时阻断迁移，不清洗数据。
- 直客恢复：保留原负责人、原首次登记墙钟、原费率与规则快照；新 `active` + 旧 `voided` 留存；原快照缺失/不一致时阻断并提示人工核对，不套用当前配置。
- 代理恢复：消费日改变时按新 `occurred_on` 重配当前有效规则；仅金额变化且日期未变时沿用原快照费率与 `override_reason`；写 `corrections` / `restored_at` 追踪。
- BD 跨季度 `onOrderCorrected` 既有算法未重构；本次通过 `lifecycleLockFacts.bd_locked` 阻断已审核/已确认/已有调整的季度，避免新增双重冲销。该缺口保留为已知风险。

## 5. 到院与提醒

- 以“本次到院的有效完成订单数”处理：0→1 补齐客户成交、预约完成与预约提醒取消并生成/复活一套直客术后 7/30 天提醒；1→多或多→1 不重复改客户，保留一套提醒并重挂到仍有效的直客订单；1→0 不回退客户/预约事实，只取消该单触发且未完成的提醒。
- 人工取消（`source=manual`）的提醒不复活；只有回退/作废/删除来源且到期时间仍为未来的提醒才在原单恢复后重新激活；`sent` 事实保留且不重复推送；`completed` 不重开；已过期不补发；`snoozed` 不自动重排；`transferred` 保留状态与负责人。
- 有到院保持 `visit:{appointmentId}` 到院键；无到院改按 `order:{orderId}` 键，兼容旧日期键并记录冲突；同到院多单消费日冲突或旧键多候选时跳过并写 `Log::warning`，不自动合并/翻转。
- 提醒中心、历史与订单详情显示真实状态（`pending/completed/cancelled/snoozed/transferred/unknown`），未知状态使用 `reminders.statuses.unknown` 兜底。

## 6. 页面与兼容

- 订单详情移除通用状态下拉，按 `detail.actions` 展示动作、阻断原因、影响预览、差异表、凭证补充、原因码（`duplicate/misentry/test/wrong_link/other`，`other` 必填说明）和确认；恢复/重新确认/回收站“恢复原状态”均先预览。
- `OrderDetail::changeStatus` 仅作为旧测试/旧调用兼容入口保留；`OrderEdit` 传递 `requestId` 与 `reasonCode`；`OrderUpdateData` 尾部追加可选字段保持旧构造兼容。
- 详情接口保留旧 `can_*` 字段，并新增 `version/evidence_count/actions/snapshot`；新动作由独立方法提供。

## 7. 只读核查与异常清单

- `php artisan orders:inspect-recovery --order=<ID> [--json]`：只读检查订单、快照、审计候选、财务引用、提醒、关联订单和分类（可恢复/需人工核对/阻断）；不写表、不写缓存、不输出客户姓名/凭证路径。
- `php artisan app:business-anomalies`：除既有异常外，新增“已完成有效订单缺少消费日期”“历史回退缺少生命周期快照”“直客存在多条有效提成”“同一到院存在多个生效消费日”“已完成订单已进入月结（回退/作废/删除将被阻断）”“已完成订单被已审核/确认 BD 季度占用”只读项。
- 存量恢复写操作不在本次自动执行；需按只读分类由有权限人员逐单确认并走正常动作入口。

## 8. 已知限制

- 生成/刷新月结与订单写并发锁未做完整重构；回退与生成并发仍可能表现为明确错误或需刷新待审核月结，已付款/已对账不会被改写。
- 直客仍无付款/结算锁定模型；复核已发放提成需业务另行确认。
- 导入批次回滚已付款/已对账历史账单的既有缺口未处理；历史 `intdiv` 直客行与严格 `HALF_UP` 校验的兼容需按只读盘点结果人工处理。
- 机构回传指定待完成原单（P2 可选）不在本次范围；旧模板沿用原契约并提示重复风险。
