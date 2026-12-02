# 批次 10 — 用量统计面板

纯后端 API，前端后续统一做。只读，不写任何表。

## 接口清单

| Method | Path             | perm          | 说明                    |
|--------|------------------|---------------|-------------------------|
| GET    | /usage/summary   | usage.view    | 月度用量汇总（可选 period） |
| GET    | /usage/trend     | usage.view    | 按天趋势（days ∈ 7/30/90）|
| GET    | /usage/tasks     | usage.view    | 用量明细分页              |

全部走 `['auth:sanctum','tenant','perm:usage.view']`。

## 权限

usage.view 是完整读权限，只给 **owner / admin / accountant**。
reviewer / viewer 不加 —— 成本数据只给管理者与会计看。

## 计费口径（必须写进代码注释，测试覆盖）

```
calls            = 该周期内全部 usage_records 行数
total_tokens     = 全部行的 total_tokens 之和（含 is_billable=0）
billed_tokens    = is_billable=1 的 total_tokens 之和
cost             = is_billable=1 的 cost_amount 累加（decimal 累加，BC 精度）
non_billable_calls = is_billable=0 的行数
```

**为什么 cost 与 billed_tokens 只算 billable？**
因为产品允许赠送额度、试用额度、人工补偿等场景，这些记录落库时 is_billable=0。
前端成本面板必须展示真实花的钱，不能把赠送的也加进去。

**为什么 total_tokens 要含 billable=0？**
因为前端展示"总消耗了多少 token"要反映事实用量，赠送额度也是被消耗的。
用户看到 total_tokens=1000，cost=0.0000 → 明白这 1000 是免费额度用的。

## quota 与 summary 同源

`quota.tokens_used` 直接等于 `totals.total_tokens`（同一数据源聚合，不做二次查询）。
好处：避免两处算出不同数（race condition 或聚合逻辑不一致）。

## 日期补齐（trend）

days=30 就返回 30 个点，无数据的天给 0。
**不允许只返回有数据的 3 天。**

**为什么要补？** 前端图表要连续横轴，缺天会导致折线断开。

日期边界用 `whereBetween(occurred_at, [startOfDay, endOfDay])` —— 不用 `whereDate`（避免索引失效）。
usage_records 已有 `(tenant_id, occurred_at)` 联合索引支撑。

## cost 精度

- DB::sum 返回字符串（decimal），全部用 `bcadd` 累加
- 禁止 float 直加（浮点误差会导致 0.0015 × 3 = 0.0044999...）
- 输出保留 4 位小数

## 只读保证

三个接口全流程不写任何表：
- 不写 usage_records
- 不写 audit_logs
- 不写 ai_tasks
- 测试脚本 U27 断言：三个接口各调一次后 usage_records 行数不变

## 数据源

summary / trend 直接查 usage_records（tenant_id + 时间范围）。
tasks 明细 join ai_tasks 取 status —— usage_records 自身没有 status 字段。

## 禁止事项

- 禁止用 float 直接累加金额
- 禁止 trend 只返回有数据的日期
- 禁止把 is_billable=0 的 cost 算进 totals.cost（token 算、钱不算）
- 禁止在空数据时返回 null 或省略字段（必须全字段返回，值为 0 / []）
- 禁止把分页上限、白名单校验交给前端
- 禁止无条件 `$passes += 1`
