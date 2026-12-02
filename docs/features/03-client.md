# 客户档案（Unit 03）— 接口手册

**版本**：2026-11-28 v1
**Base URL**：`/api/v1`
**全局响应 envelope**（同 Unit 01/02）：

```json
{
  "code": 0,
  "message": "ok",
  "data": { /* 业务数据 */ },
  "request_id": "01M...",
  "timestamp": "2026-11-28T12:00:00+08:00"
}
```

客户档案是代账公司服务的"被代理企业主体"。一个代账公司（租户）可以有多个客户，每个客户代表一家需要代账服务的公司主体。客户档案独立于租户存在——租户创建时没有必填至少一个客户，但开始上传任何票据前必须先建立至少一个客户档案。

---

## 权限矩阵

本单元新增 2 个权限点：`client.view` / `client.manage`。

**角色→客户权限矩阵**（来自 `Permissions.php::ROLE_DEFAULTS`，实际值）：

| 角色 | client.view | client.manage |
|---|---|---|
| owner | ✅（通配 `*`） | ✅ |
| admin | ✅ | ✅ |
| accountant | ✅ | ✅ |
| reviewer | ✅ | ❌ |
| viewer | ✅ | ❌ |

> **数据来源**：`Permissions.php` 第 52-75 行。owner 通配 `*` 等价所有权限点；admin/accountant 持有 client.manage；reviewer/viewer 只有 client.view。

---

## 接口清单

| # | 方法 | 路径 | 中间件 | 成功码 | 说明 |
|---|---|---|---|---|---|
| 1 | POST | /clients | auth:sanctum → tenant → perm:client.manage | 201 | 创建客户档案 |
| 2 | GET | /clients | auth:sanctum → tenant → perm:client.view | 200 | 客户列表（分页+筛选） |
| 3 | GET | /clients/{id} | auth:sanctum → tenant → perm:client.view | 200 | 客户详情（含 document_count） |
| 4 | PUT | /clients/{id} | auth:sanctum → tenant → perm:client.manage | 200 | 部分更新（只改传入字段） |
| 5 | DELETE | /clients/{id} | auth:sanctum → tenant → perm:client.manage | 200 | 软删客户（不级联单据） |
| 6 | POST | /clients/{id}/restore | auth:sanctum → tenant → perm:client.manage | 200 | 恢复软删客户 |

---

## 接口详情

### 1. POST /clients — 创建客户

**中间件链路**：auth:sanctum → tenant → perm:client.manage

**请求字段**（StoreClientRequest）：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| name | string | ✅ | max:120 | 客户名称（企业全称） |
| credit_code | string | ❌ | size:18 | 统一社会信用代码（18 位；可空；同租户全局唯一含历史） |
| tax_no | string | ❌ | max:30 | 纳税人识别号 |
| taxpayer_type | int | ✅ | in:1,2 | 纳税人类型：1=小规模 / 2=一般纳税人 |
| industry | string | ❌ | max:50 | 行业 |
| accounting_standard | int | ✅ | in:1,2 | 会计准则：1=小企业 / 2=企业 |
| legal_person | string | ❌ | max:50 | 法人 |
| contact_name | string | ❌ | max:50 | 联系人 |
| contact_phone | string | ❌ | max:20 | 联系电话 |
| service_items | array | ❌ | nullable, array | 服务项目数组 |
| service_items.* | string | — | in:bookkeeping,annual_report,tax_filing | 服务项白名单 |
| monthly_fee | numeric | ❌ | nullable, numeric, min:0 | 月费 |
| service_start_date | date | ❌ | nullable, date | 服务开始日期 |
| service_end_date | date | ❌ | nullable, date, after_or_equal:service_start_date | 服务结束日期 |
| owner_member_id | int | ❌ | nullable, exists:tenant_members,id | 负责人（会计交接场景）；缺省 = 调用者自身 |
| status | int | ❌ | in:0,1,2, default 1 | 1=正常 / 2=暂停 / 0=终止 |
| remark | string | ❌ | nullable | 备注 |

**成功响应**（HTTP 201）：`data` = ClientResource。

**Service 层自动填值**：
- `owner_member_id` 缺省 → `$actor->id`（调用者自身）
- `service_start_date` 缺省 → `today()`
- `status` 缺省 → `Client::STATUS_ACTIVE`（=1）

**Service 层校验顺序**（ClientService::create）：
1. CheckClientQuotaAction → `clients` 未软删 count >= `tenants.quota_clients` → 409+20002
2. CheckCreditCodeUniqueAction（带 `withTrashed()`）→ 含历史唯一 → 409+30001
3. Client::create(...)

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 无 token | 401 | 10002 |
| 角色无 client.manage | 403 | 10003 |
| tax_no / credit_code 格式错 | 422 | 10001 |
| 配额已满 | 409 | 20002 |
| 同租户 credit_code 已存在（含历史） | 409 | 30001 |

---

### 2. GET /clients — 客户列表

**中间件链路**：auth:sanctum → tenant → perm:client.view

**查询参数**：

| 参数 | 类型 | 必填 | 说明 |
|---|---|---|---|
| status | int | ❌ | 按状态筛选 |
| taxpayer_type | int | ❌ | 按纳税人类型筛选 |
| keyword | string | ❌ | 模糊匹配 name 或 credit_code |
| per_page | int | ❌ | 每页条数，默认 15 |

**排序**：`created_at DESC`。

**成功响应**（HTTP 200）：ApiResponse::paginated 信封，items 为 ClientResource（精简 DTO，不含 document_count/owner_name/updated_at）。

**业务规则**：
- BelongsToTenant 自动 scope 限定当前租户
- 仅返回未软删客户（SoftDeletes 默认排除）
- keyword 模糊匹配：`name LIKE %kw% OR credit_code LIKE %kw%`

---

### 3. GET /clients/{id} — 客户详情

**中间件链路**：auth:sanctum → tenant → perm:client.view

**路径参数**：`id` = Client.id。`whereNumber('id')` 防路径段冲突。

**成功响应**（HTTP 200）：`data` = ClientDetailResource（含完整字段）。

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "id": 60,
    "name": "Alpha Renamed",
    "credit_code": "911101082024010160",
    "tax_no": null,
    "taxpayer_type": 1,
    "accounting_standard": 1,
    "industry": null,
    "legal_person": null,
    "contact_name": null,
    "contact_phone": null,
    "service_items": ["bookkeeping"],
    "monthly_fee": 500.00,
    "service_start_date": "2025-01-01",
    "service_end_date": null,
    "owner_member_id": 220,
    "owner_name": "Owner",
    "status": 1,
    "remark": "重点客户",
    "document_count": 1,
    "created_at": "2026-11-28T15:34:11+08:00",
    "updated_at": "2026-11-28T15:34:11+08:00"
  }
}
```

**Service 预加载**：`Client::with(['owner.user'])->withCount('documents')->findOrFail($id)`。

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 客户不存在 / 跨租户 / 软删 | 404 | 10004 |
| 角色无 client.view | 403 | 10003 |

---

### 4. PUT /clients/{id} — 部分更新

**中间件链路**：auth:sanctum → tenant → perm:client.manage

**关键语义——部分更新**：只更新请求体里**实际出现的字段**，未传字段保持 DB 原值。

**请求字段**（UpdateClientRequest）：所有字段 `sometimes`——只校验请求中出现的。完整字段同 StoreClientRequest，但：
- 不加 `after_or_equal:service_start_date`——部分更新时请求体里可能只有 end_date，交叉校验在 Service 层做
- 新增 `status`（sometimes + in:0,1,2）
- 新增 `owner_member_id`（sometimes + required + integer）

**Service 层校验顺序**（ClientService::update）：
1. `Client::findOrFail($id)` → 软删/跨租户/不存在 404
2. 若 payload 有 credit_code → `CheckCreditCodeUniqueAction(tenantId, code, excludeClientId=$id)`
   - 第三参排除自身，把原样传回当前 code 不会误判为重复
3. 若 payload 有 owner_member_id → `CheckMemberBelongsToTenantAction(tenantId, memberId)`
   - 目标负责人必须属于本租户（会计交接场景）
4. 日期交叉校验：`array_merge($client->only([start,end]), $payload)` 后比较，end < start → 422+10001
5. `$client->update($payload)`

**异常用例**：

| 场景 | HTTP | code | 触发层 |
|---|---|---|---|
| credit_code 撞其他客户 | 409 | 30001 | CheckCreditCodeUniqueAction |
| credit_code = 自己当前值 | 200 | — | excludeClientId 生效，不报错 |
| owner_member_id 非本租户 | 404 | 10004 | CheckMemberBelongsToTenantAction |
| service_end_date < start | 422 | 10001 | Service 层 |
| 角色无 client.manage | 403 | 10003 | perm 中间件 |

---

### 5. DELETE /clients/{id} — 软删

**中间件链路**：auth:sanctum → tenant → perm:client.manage

**关键语义——只软删，不级联**：
- 只把 `clients.deleted_at` 置当前时间（SoftDeletes trait）
- **不删除 documents 行**——客户停服是常态，历史票据是法定留存证据
- **不级联删 document_uploads 行**——事件表与 documents 的 FK RESTRICT 不允许删客户而留历史事件，但 documents 没被删所以事件表安全
- **不删物理文件**——归 documents 管理，客户级无物理文件

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "Client deleted.",
  "data": { "id": 60, "deleted": true }
}
```

**为什么 200 不是 204**：项目统一 envelope 约定。

---

### 6. POST /clients/{id}/restore — 恢复

**中间件链路**：auth:sanctum → tenant → perm:client.manage

**关键语义——停服后重新签约**：客户停服后重新签约走 restore，不走"新建同码客户"。原因：
- 唯一索引 `uniq_clients_tenant_credit_code(tenant_id, credit_code)` **不含 deleted_at**
- 软删行一直占着唯一索引位
- 期间不可能有人用同码建客户（create 的 CheckCreditCodeUniqueAction 带 withTrashed，会拦住）

**Service 实现**（ClientService::restore）：
1. `Client::withTrashed()->findOrFail($id)`
2. `!$client->trashed()` → 409 + 10001 PARAM_INVALID
3. `$client->restore()`
4. `$client->fresh(['owner.user'])`

**不重校验 credit_code**：软删行一直在唯一索引里，不可能有人用同码建客户，跳过校验。

**成功响应**（HTTP 200）：ClientDetailResource。

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 客户不存在 / 跨租户 | 404 | 10004 |
| 客户未软删（调 restore 多余） | 409 | 10001 |

---

## 错误码索引

| 码 | 常量 | 含义 | 触发接口 |
|---|---|---|---|
| 10001 | PARAM_INVALID | 参数非法 | PUT date cross-check / POST restore non-trashed |
| 10002 | AUTH_REQUIRED | 无 token | 全部 protected |
| 10003 | FORBIDDEN | 无权限 | viewer/reviewer 的 manage 操作 |
| 10004 | NOT_FOUND | 资源不存在 / 跨租户 / 软删 | show/update/destroy/restore |
| 20002 | QUOTA_EXCEEDED | 配额超限 | POST 创建客户 |
| 30001 | CLIENT_CODE_DUPLICATE | credit_code 重复（含历史） | POST / PUT |

> **数据来源**：ErrorCode.php 第 21、30、53、85 行。

---

## 关键业务规则（五条）

1. **PUT 是部分更新语义**：`$client->update($payload)` 只更新传入字段，未传字段保持 DB 原值。不要传的字段不要塞进来（Service 层没做白名单过滤——依赖 UpdateClientRequest 的 `sometimes` 规则过滤非法字段）。

2. **编辑时 credit_code 唯一校验排除自身**：`CheckCreditCodeUniqueAction::execute($tenantId, $code, $excludeClientId)`。不传第三参 = create 路径（默认 null，查全局唯一）；传当前 client id = update 路径（排除自身，把原样传回的 code 不会误判）。

3. **软删不级联删除单据**：客户停服后，其历史 documents 行全部保留。前端看到这些单据仍显示客户名——`Document::client()` 关系加了 `withTrashed()`。软删客户走 DELETE /clients/{id} 只打 deleted_at，不删物理文件、不删单据、不删事件。

4. **客户软删后单据仍查得到 client_name**：`app/Models/Document.php#L86-L94` 客户关联用 `->withTrashed()`。如果不加，软删客户后 DocumentResource 的 client_name 会变 null，前端看起来像一堆"无主票据"——客户停服后历史票据恰恰是最需要能查到的时候。

5. **同租户 credit_code 全局唯一含历史**：唯一索引 `uniq_clients_tenant_credit_code` **不含 deleted_at**，所以软删行仍占索引位。重建同码客户必然撞 1062 SQL 错误。重新签约走 POST /clients/{id}/restore，不走新建。

---

## 已知限制与待确认项

| 项 | 状态 | 说明 |
|---|---|---|
| client_id 级联删单据 | ❌ 不做 | 法定留存证据，属归档任务范围 |
| 客户档案导出 CSV | ❌ 待 Unit export | 预留 export.run 权限点 |
| 客户名下单据数实时缓存 | ❌ 不做 | 直接 withCount('documents') |
| credit_code 为空时唯一校验 | ✅ 已处理 | CheckCreditCodeUniqueAction 对 null 直接 return |
| 软删客户与新客户同 credit_code 抢占 | ✅ 已处理 | 唯一索引不含 deleted_at，软删行占坑，新客户必然撞 1062 |

---

## 数据模型

本单元唯一新表：`clients`。

### clients

| # | 字段 | 类型 | 默认 | 说明 |
|---|---|---|---|---|
| 1 | id | bigint PK | — | 自增 |
| 2 | tenant_id | unsigned bigint NOT NULL | — | 所属租户；FK → tenants.id ON DELETE RESTRICT |
| 3 | name | string(120) NOT NULL | — | 客户名称（企业全称） |
| 4 | credit_code | char(18) nullable | null | 统一社会信用代码；同租户唯一含历史 |
| 5 | tax_no | varchar(30) nullable | null | 纳税人识别号 |
| 6 | taxpayer_type | tinyint NOT NULL default 1 | 1 | 1=小规模 / 2=一般纳税人 |
| 7 | accounting_standard | tinyint NOT NULL default 1 | 1 | 1=小企业 / 2=企业 |
| 8 | industry | varchar(50) nullable | null | 行业 |
| 9 | legal_person | varchar(50) nullable | null | 法人 |
| 10 | contact_name | varchar(50) nullable | null | 联系人 |
| 11 | contact_phone | varchar(20) nullable | null | 联系电话 |
| 12 | service_items | json nullable | null | 服务项目数组 |
| 13 | monthly_fee | decimal(12,2) nullable | null | 月费 |
| 14 | service_start_date | date NOT NULL | — | 服务开始日；create 时缺省 today() |
| 15 | service_end_date | date nullable | null | 服务结束日 |
| 16 | owner_member_id | unsigned bigint nullable | null | 负责人 member_id；**无 FK** |
| 17 | status | tinyint NOT NULL default 1 | 1 | 0=终止 / 1=正常 / 2=暂停 |
| 18 | remark | text nullable | null | 备注 |
| 19 | created_at | timestamp nullable | — | — |
| 20 | updated_at | timestamp nullable | — | — |
| 21 | deleted_at | timestamp nullable | null | SoftDeletes |

**索引**：

| 索引名 | 字段 | 类型 | 说明 |
|---|---|---|---|
| uniq_clients_tenant_credit_code | tenant_id, credit_code | UNIQUE | **不含 deleted_at！** 软删行仍占索引位 |
| idx_clients_tenant_status | tenant_id, status | INDEX | 列表筛选 |
| idx_clients_tenant_name | tenant_id, name | INDEX | 列表 keyword 模糊 |
| idx_clients_tenant_owner | tenant_id, owner_member_id | INDEX | 按负责人筛选 |

---

## 测试覆盖

| 脚本 | 覆盖点 | 结果 |
|---|---|---|
| test-client-01 | POST + GET 列表最小闭环（配额 20002 / 软删 30001 / 跨租户 404 / viewer 403） | 13 个断言 \| 13/13 |
| test-client-02 | 详情 + 部分更新 + 软删 + 恢复（含 credit_code 自身排除 ★ / 软删后单据 client_name 非空 ★ / owner_member_id 跨租户 / end < start / restore 未删 409） | 30 个断言 \| 30/30 |

**合计 43/43 全绿**。

---

## 中间件链路

```
AssignRequestId → throttle:api → auth:sanctum → tenant (ResolveTenant) → perm:{point} → Controller
                                                                                          ↑
                                                                               client.view  → 只读接口
                                                                               client.manage → 写接口
```
