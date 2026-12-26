# 订单经营日期字段字典与查询口径

本文是 2026-12-22 经营日期合同（[ADR-0013](../adr/0013-order-date-contract-lifecycle-snapshot-and-recovery.md)）的字段字典。
它描述当前代码和自动化测试已经实现的口径；UAT/Production 是否已部署见[项目状态](../project-status.md)顶部。

## 1. 时间环境前提

- 应用时区为 `Asia/Shanghai`；业务日、业务月、自然日边界和页面展示按上海时间解释。
- PostgreSQL 会话时区可能是 `UTC`（当前本机/CI 默认）或 `Asia/Shanghai`；`timestamp` 列不带时区；历史 `completed_at` 同时存在“上海零点形态”和“上海墙钟形态”。登记时间口径的筛选、时段、排序、展示和导出统一以显式 UTC 墙钟表达式解释 `timestamptz`，**结果不随会话时区变化**。
- 本次**不修改数据库时区、不批量重写历史 `completed_at`、不改变直客按首次登记时间选择费率的规则**。所有查询、排序、展示和导出按下面的“精度 + 墙钟”规则解释存量值。

## 2. 字段定义

| 字段 | 类型 | 业务含义 | 写入规则 | 查询/展示口径 |
|---|---|---|---|---|
| `occurred_on` | `date` (可空) | 消费业务日期；经营报表、机构销售、月结取单、BD 季度归属和直客术后提醒的默认归属依据 | 正式登记时由业务输入/到院日期固化；历史缺失不按 `created_at` 或 `completed_at` 静默补值 | 纯日期，按上海自然日比较；默认查询字段；缺失时默认消费日口径不纳入统计 |
| `completed_on` | `date` (可空) | 历史兼容登记日期；与 `occurred_on` 双写 | 新登记继续双写；旧模板/旧代码依赖 | 仅用于历史日期精度登记的解释与双写兼容，不作为默认经营归属 |
| `created_at` | `timestamp` | 记录创建时间（系统建档时点） | Laravel 时间戳，按应用时区写入 | 可按 `date_field=created_at` 查询；按上海墙钟范围过滤并使用 `created_at::time`（不带时区 timestamp，不随会话时区漂移）；不是默认经营归属 |
| `completed_at` | `timestamp` (可空) | 首次正式登记时点；直客提成费率选择依据 | 新登记写入 `BusinessClock` 当前业务时点；正常更正、回退恢复保留原值；本次不改写历史值 | 可按 `date_field=completed_at` 查询；按 `completion_precision` 拆分为日期或墙钟；墙钟边界/时段显式使用 `AT TIME ZONE 'UTC'`，不随会话时区漂移；展示不二次 `+8` |
| `completion_precision` | `varchar` | 登记时间精度：`date` 或 `datetime` | 新登记为 `datetime`；历史日期导入为 `date` | `date` 只显示日期且不参与小时筛选；`datetime` 显示 `Y-m-d H:i`（原始墙钟） |
| `updated_at` | `timestamp` | 乐观锁与订单版本来源 | 写动作后单调递增；同一秒内冲突时继续递增 | 生命周期动作的 `expectedVersion` 沿用规范化后的 `updated_at`，客户端不能自行指定费率/首登时间 |

有效完成订单的统一谓词：`status='completed' AND record_status='active' AND deleted_at IS NULL`；经营统计还要求 `occurred_on IS NOT NULL`。

## 3. 多维查询与导出筛选

- `date_field` 白名单只有 `occurred_on | created_at | completed_at`，缺省为 `occurred_on`；非法字段在 Application 层拒绝，不静默回退。
- 日期范围为上海自然日闭区间；`occurred_on` 是纯日期，携带时段条件会被拒绝（`search.errors.time_not_supported`）。
- `created_at`：左闭右开上海墙钟范围（`>= from 00:00:00` 且 `< nextDay 00:00:00`），可叠加 `time_from/time_to`；时间格式为 `HH:MM` 或 `HH:MM:SS`，非法值拒绝。
- `completed_at`：按 `completion_precision` 拆分：
  - `date`：登记日期取 `COALESCE(completed_on, occurred_on, (completed_at AT TIME ZONE 'UTC')::date)`，只按日期范围过滤；带时段条件时无法精确匹配的行不纳入，不把零点伪装成准确时刻。
  - `datetime`：按原始墙钟 `(completed_at AT TIME ZONE 'UTC') >= "$from 00:00:00" AND (completed_at AT TIME ZONE 'UTC') < "$nextDay 00:00:00"` 过滤，可叠加 `(completed_at AT TIME ZONE 'UTC')::time` 时段；两者均不依赖 PostgreSQL 会话时区。
  - 无任何登记事实（三日期全空）的订单不出现在 `completed_at` 模式。
- 展示值由读取器提供，不依赖数据库会话时区：读取器用 `completed_at AT TIME ZONE 'UTC'` 输出原始墙钟；`date` 精度输出日期；`datetime` 输出原始墙钟 `Y-m-d H:i`，不再 `+8`。排序表达式同样按 `completion_precision` 取日期零点或 UTC 墙钟。
- 旧 URL、旧保存查询、旧排队导出（无 `date_field` 且含 `completed_from/completed_to`）按 `completed_at` 登记口径解释并给出可见提示；新快照写入 `_date_contract_version=2`、`_timezone=Asia/Shanghai`、`date_field`。
- 同步/排队查询导出统一写 `_export_meta`（`date_field/date_contract_version/timezone/locale`）和 `_authorization_manifest`（导出时的订单/客户范围），并使用同一规范化查询 DTO 计算总数、行集和文件；9 列固定为：消费日期、创建时间、首次登记时间、客户、来源/代理商、项目、机构、翻译、金额 KRW。

## 4. 各业务口径归属

| 业务 | 归属日期/时点 | 说明 |
|---|---|---|
| 看板营收、成交订单、月趋势、代理商销售排名、推广费月份、区间/累计复购 | `occurred_on` | 仅有效完成且非空；生命周期累计复购为 `occurred_on <= to` |
| 看板机构销售额、机构月度销售与详情 | `occurred_on` | 与机构销售既有口径一致 |
| 多维查询/全局搜索/导出默认 | `occurred_on` | 可选 `created_at`/`completed_at` |
| 月结取单、BD 季度归属 | `occurred_on` | 本次不改既有取单/季度规则 |
| 直客提成费率选择与提成看板月份 | 首次登记时点 `completed_at` | 保留既有规则；恢复时沿用原费率快照 |
| 待结算、月结进度、已生成账单 | 截至日/批次口径 | 不因消费日更正自动重算已生成账单 |
| 直客术后 7/30 天提醒 | `occurred_on`（缺失时按既有兼容回落 `completed_on`） | 无到院按订单键去重，有到院按到院键；详见生命周期文档 |

## 5. 缺消费日处理

- 默认消费日口径不把缺 `occurred_on` 的订单计入营收、成交、趋势、排名或复购，也不按登记日补值。
- 看板快照的 `diagnostics.missing_occurred_on` 返回数量、金额和有权查看的订单 ID；仅具备相应订单查看权限时返回。
- 完成订单可在 `completed_at` 模式中列出并核查；只读命令 `app:business-anomalies` 列出“已完成有效订单缺少消费日期”。

## 6. 历史值盘点与未来治理

部署前可在目标库执行只读核对（不写数据）：

```sql
SHOW timezone;
SELECT completion_precision, COUNT(*) FROM orders GROUP BY completion_precision;
SELECT COUNT(*) FROM orders WHERE status='completed' AND record_status='active' AND deleted_at IS NULL AND occurred_on IS NULL;
SELECT COUNT(*) FROM orders WHERE status='completed' AND completion_precision='date' AND (completed_at AT TIME ZONE 'UTC')::time <> '00:00:00';
```

历史 `completed_at` 的时区/精度差异是已知环境事实，本次不做数据修复。若未来要统一 PostgreSQL 时区或历史 `completed_at`，必须另立 ADR、先完成只读盘点、备份和回滚演练，并取得生产写入批准。

会话时区一致性由 `tests/Feature/ReportRegistrationTimezoneTest.php` 覆盖：分别在 PostgreSQL 会话时区 `UTC` 与 `Asia/Shanghai` 下核对 `completed_at` 的跨日/跨月/午夜边界筛选、时段、排序、展示、当前导出与旧登记快照导出，并同时回归 `created_at` 与 `occurred_on` 口径。实现中禁止再次引入 `completed_at >= '...'` 的无时区字符串比较或 `completed_at::time`（会随会话时区漂移）。
