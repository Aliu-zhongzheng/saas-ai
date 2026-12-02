# 身份与登录（Unit 01）— 接口手册

**版本**：2026-11-28 v1
**Base URL**：`/api/v1`
**全局响应 envelope**：

```json
{
  "code": 0,
  "message": "ok",
  "data": { /* 业务数据，失败时为 null */ },
  "request_id": "01M8...",
  "timestamp": "2026-11-28T12:00:00+08:00"
}
```

| 字段 | 类型 | 说明 |
|---|---|---|
| code | int | 0=成功；1xxxx=客户端错误；2xxxx=租户/权限错误；3xxxx=业务冲突；4xxxx=请求问题；5xxxx=服务端；9xxxx=系统 |
| message | string | 人类可读，开发调试用；前端应看 code 不要 parse message |
| data | object/null | 业务返回体，结构因接口而异；失败时 null |
| request_id | string | UUID 格式，全链路日志追踪 ID |
| timestamp | string | ISO 8601 带时区 |

---

## 鉴权模型

| 场景 | 中间件 | 说明 |
|---|---|---|
| 公开接口（register/login） | throttle:auth-register / throttle:auth-login | 无 auth，限频 |
| 需登录接口 | auth:sanctum → tenant | Sanctum Bearer Token + ResolveTenant 取租户上下文 |

**Sanctum Token 结构**：
```
{header}.{payload}.{signature}
```
payload 中包含 token hash。服务端用 sha256 解码后查 `personal_access_tokens.token`（BINARY 存储）。

**Token 过期策略**：
| device_type | expires_at |
|---|---|
| pc | now() + 8 hours |
| app | now() + 30 days |

**跨设备并发**：同一 phone + 同一 device_id 再次登录，旧 token 立即删除。不同 device_id 各自独立。

---

## 接口清单

| # | 方法 | 路径 | 鉴权 | 限频 | 说明 |
|---|---|---|---|---|---|
| 1 | POST | /auth/register | ❌ | 3/min per IP | 新用户注册 |
| 2 | POST | /auth/login | ❌ | 5/min per IP+phone | 已注册用户登录 |
| 3 | GET | /auth/me | ✅ | api | 当前用户、当前租户、当前设备 |
| 4 | GET | /auth/tenants | ✅ | api | 当前用户所属的全部租户（跨 scope） |
| 5 | POST | /auth/switch-tenant | ✅ | api | 切换当前租户上下文 |
| 6 | GET | /auth/devices | ✅ | api | 当前用户的全部登录设备（即全部 PAT） |
| 7 | DELETE | /auth/devices/{id} | ✅ | api | 撤销指定设备（删除对应 PAT） |
| 8 | POST | /auth/logout | ✅ | api | 撤销当前 token |
| 9 | POST | /auth/logout-all | ✅ | api | 撤销当前用户全部 token |

---

## 接口详情

### 1. POST /auth/register — 用户注册

**用途**：创建新用户 + 首个租户 + owner 成员关系 + 签发首个 token。一次请求完成，前端无需先调 login。

**请求字段**：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| name | string | ✅ | max:50 | 用户展示名 |
| phone | string | ✅ | regex:/^1[3-9]\d{9}$/ \| unique:users,phone | 中国大陆手机号，唯一 |
| password | string | ✅ | min:8，至少含大小写字母和数字 | 密码强度校验 |
| company_name | string | ✅ | max:100 | 租户公司名 |
| device_id | string | ✅ | max:64 | 设备唯一标识（前端 UUID 或 IMEI/IMEI 组合） |
| device_type | string | ✅ | in:pc,app | 设备类型，影响 token 过期时间 |
| device_name | string | ❌ | max:50 | 设备展示名（如 "iPhone 15"、"My PC"） |

**成功响应**（HTTP 201）：

| 字段 | 类型 | 说明 |
|---|---|---|
| data.token | string | Sanctum Bearer Token |
| data.expires_at | string | ISO 8601，pc ≈ +8h / app ≈ +30d |
| data.user | UserResource | 用户对象（不含 password_hash） |
| data.tenant | TenantResource | 首个租户（status=1, plan_code=trial, 14 天后过期） |
| data.member | TenantMemberResource | 当前用户在该租户的 owner 关系 |

**UserResource 字段**：

| 字段 | 类型 | 说明 |
|---|---|---|
| id | int | 用户主键 |
| name | string | 展示名 |
| phone | string | 手机号 |
| avatar | string/null | 头像 URL |
| status | int | 1=正常, 0=禁用 |
| created_at | string | ISO 8601 |

**TenantResource 字段**：

| 字段 | 类型 | 说明 |
|---|---|---|
| id | int | 租户主键 |
| code | string | 8 位随机码 |
| name | string | 公司名 |
| short_name | string/null | 简称 |
| status | int | 1=正常, 0=禁用 |
| plan_code | string | trial / basic / pro |
| plan_expires_at | string | 计划到期时间 |
| created_at | string | ISO 8601 |

**TenantMemberResource 字段**：

| 字段 | 类型 | 说明 |
|---|---|---|
| id | int | 成员关系主键 |
| user_id | int | 用户 ID |
| tenant_id | int | 租户 ID |
| role | string | owner / admin / member |
| status | int | 1=正常, 0=禁用 |
| joined_at | string | ISO 8601 |

**异常用例**：

| 场景 | HTTP | code | message |
|---|---|---|---|
| 手机号格式错 | 422 | 10001 | "Validation failed: phone must match..." |
| 手机号已注册 | 422 | 10001 | "Validation failed: phone has already been taken" |
| 密码不足 8 位 | 422 | 10001 | "Validation failed: password must be at least 8 chars" |
| 密码无大小写/数字混合 | 422 | 10001 | "Validation failed: password must contain..." |
| 1 分钟内第 4 次注册 | 429 | 10005 | "Too Many Attempts" |

**成功响应示例**：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "token": "eyJ...",
    "expires_at": "2026-11-28T19:10:21+08:00",
    "user": { "id": 1, "name": "TestUser", "phone": "138****0001", "status": 1 },
    "tenant": { "id": 16, "code": "TST5V7B", "name": "TestCorp", "status": 1, "plan_code": "trial", "plan_expires_at": "2026-12-12T00:00:00+08:00" },
    "member": { "id": 1, "role": "owner", "status": 1, "joined_at": "2026-11-28T11:10:21+08:00" }
  },
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:10:21+08:00"
}
```

---

### 2. POST /auth/login — 用户登录

**用途**：已注册用户凭据登录。同 device_id 重复登录自动撤销旧 token。

**请求字段**：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| phone | string | ✅ | regex:/^1[3-9]\d{9}$/ | 注册手机号 |
| password | string | ✅ | string | 原密码（服务端 bcrypt 校验） |
| device_id | string | ✅ | max:64 | 设备唯一标识 |
| device_type | string | ✅ | in:pc,app | 设备类型 |
| device_name | string | ❌ | max:50 | 设备展示名 |

**成功响应**（HTTP 200）：与 register 成功相同结构（token + expires_at + user + tenant + member）。

**异常用例**：

| 场景 | HTTP | code | message | security note |
|---|---|---|---|---|
| 密码错 | 401 | 10008 | "Invalid credentials" | 不枚举，防用户名探测 |
| 手机号不存在 | 401 | 10008 | "Invalid credentials" | 同上面值 |
| user.status=0（账号禁用） | 401 | 10007 | "Account disabled" | 需要明确提示用户 |
| tenant.status=0（租户禁用） | 401 | 20001 | "Tenant unavailable" | 明确提示 |
| member.status=0 | 401 | 20003 | "Tenant access denied" | 明确提示 |
| 1 分钟内第 6 次同手机号登录 | 429 | 10005 | "Too Many Attempts" | 桶 key = ip+phone |

> **关键安全设计**：密码错和手机号不存在返回完全相同的 10008。服务端内部可以区分（audit_logs.payload.failure 记录 bad_password_or_user_not_found），但绝不暴露给前端。

---

### 3. GET /auth/me — 当前用户上下文

**用途**：登录后心跳 + 拿用户资料 + 当前租户 + 当前登录设备。前端每次进入 App 首页调一次。

**鉴权**：Bearer Sanctum Token

**成功响应**（HTTP 200）：

| 字段 | 类型 | 说明 |
|---|---|---|
| data.user | UserResource | 当前用户 |
| data.tenant | TenantResource | ResolveTenant 中间件确定的当前租户 |
| data.member | TenantMemberResource | 当前用户在当前租户的关系 |
| data.current_device | DeviceResource | 触发本次请求的 PAT 对应的设备信息 |

**DeviceResource 字段**：

| 字段 | 类型 | 说明 |
|---|---|---|
| id | int | PAT 主键（删设备时传这个 ID） |
| device_type | string | pc / app |
| device_name | string/null | 设备名（register 时可选传入） |
| last_ip | string | 最近一次使用 IP（本次请求的 X-Forwarded-For 或 Remote-Addr） |
| last_used_at | string | ISO 8601 |
| created_at | string | 签发时间 |

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 无 Authorization header | 401 | 10002 |
| Token 已过期（expires_at 早于 now） | 401 | 10002 |
| Token 已被 revoke | 401 | 10002 |
| 当前租户已禁用 | 401 | 20001 |
| 当前租户成员状态=0 | 401 | 20003 |

---

### 4. GET /auth/tenants — 跨租户成员列表

**用途**：列出当前用户拥有的全部租户成员关系。跨 BelongsToTenant scope 查询（用 `withoutTenantScope()`）。

**鉴权**：Bearer Token

**成功响应**（HTTP 200）：`data` 是 TenantMemberResource 数组（每个成员关系带嵌套的 tenant 信息）。

```json
{
  "code": 0,
  "message": "ok",
  "data": [
    {
      "id": 1,
      "role": "owner",
      "status": 1,
      "joined_at": "2026-11-28T11:10:21+08:00",
      "tenant": {
        "id": 16,
        "code": "TST5V7B",
        "name": "TestCorp",
        "status": 1
      }
    }
  ]
}
```

**异常**：同 /auth/me（401+10002 / 20001 / 20003）。

---

### 5. POST /auth/switch-tenant — 切换租户上下文

**用途**：前端"工作台切换"时调用。ResolveTenant 中间件后续请求会用新 tenant_id 查 DB。

**请求字段**：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| tenant_id | int | ✅ | exists:tenants,id | 目标租户 ID |
| device_id | string | ✅ | max:64 | 当前设备 ID（用 SwitchTenantRequest 校验） |
| device_type | string | ✅ | in:pc,app | 当前设备类型 |

> Request 层只做格式校验，"该租户是否属于当前用户"在 AuthContextService::switchTenant 里查 DB 判断，不在 Request 层跨 scope 查询。

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "tenant_id": 16,
    "tenant_name": "TestCorp",
    "role": "owner"
  }
}
```

**异常**：

| 场景 | HTTP | code |
|---|---|---|
| tenant_id 不存在 | 422 | 10001（Request 层 exists 校验） |
| tenant 存在但不属于当前用户 | 403 | 20003（Service 层拒绝） |
| tenant.status=0 | 401 | 20001（ResolveTenant 拦截） |

---

### 6. GET /auth/devices — 当前用户的全部登录设备

**用途**：前端"安全中心 → 我的登录设备"。直接查 personal_access_tokens，挂 BelongsToTenant scope 只返回当前租户的 PAT（同用户不同租户各自独立）。

**鉴权**：Bearer Token

**成功响应**（HTTP 200）：`data` 是 DeviceResource 数组，按 last_used_at 降序。

```json
{
  "code": 0,
  "message": "ok",
  "data": [
    {
      "id": 23,
      "device_type": "app",
      "device_name": "iPhone 15",
      "last_ip": "127.0.0.1",
      "last_used_at": "2026-11-28T11:15:00+08:00",
      "created_at": "2026-11-28T11:10:21+08:00"
    },
    {
      "id": 18,
      "device_type": "pc",
      "device_name": "MyPC",
      "last_ip": "127.0.0.1",
      "last_used_at": "2026-11-28T11:16:00+08:00",
      "created_at": "2026-11-28T11:10:21+08:00"
    }
  ]
}
```

**异常**：同 /auth/me。

---

### 7. DELETE /auth/devices/{id} — 撤销指定设备

**用途**：用户主动"踢下线"某个设备。删除 PAT 行 → 该设备下一次用此 token 访问立即 401。

**路径参数**：
| 参数 | 类型 | 说明 |
|---|---|---|
| id | int | DeviceResource.id（即 PAT 主键） |

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "revoked": 1,
    "device_id": 23
  }
}
```

**立即生效验证**：
```bash
# 删除后立即用该 token 调 /me，必须 401
curl -H "Authorization: Bearer $OLD_TOKEN" /api/v1/auth/me
→ HTTP 401 code=10002 "Token revoked"
```

**异常**：

| 场景 | HTTP | code |
|---|---|---|
| id 不存在或不属于当前用户 | 404 | 10002 |
| 无 token | 401 | 10002 |

---

### 8. POST /auth/logout — 撤销当前 token

**用途**：前端"退出登录"。只撤销当前 bearer token 对应的 PAT，其他设备不受影响。

**请求体**：空

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "revoked": 1
  }
}
```

**立即生效验证**：同 DELETE /devices/{id}，logout 后再用同一 token 必须 401。

---

### 9. POST /auth/logout-all — 撤销当前用户全部 token

**用途**："一键登出所有设备"。删除当前用户名下全部 PAT 行（所有租户跨 scope）。

**请求体**：空

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "revoked": 4
  }
}
```

revoked 数字 = 本次请求实际删除的 PAT 行数。

**立即生效验证**：logout-all 后任意设备再用原 token 访问 → 401。

---

## 错误码索引

| 码 | 常量 | 含义 | 典型触发接口 |
|---|---|---|---|
| 0 | SUCCESS | 成功 | 全部 |
| 10001 | VALIDATION_ERROR | 请求参数校验失败 | register/login/switch-tenant |
| 10002 | UNAUTHORIZED_TOKEN | 鉴权失败：无 token、过期、被撤销、设备被删 | me/tenants/devices/logout/... |
| 10005 | TOO_MANY_ATTEMPTS | 限流 | register/login |
| 10007 | ACCOUNT_DISABLED | 用户账号禁用 | login |
| 10008 | INVALID_CREDENTIALS | 凭据错误（密码错或手机号不存在） | login |
| 20001 | TENANT_INVALID | 租户不存在或 status=0 | login/me/switch-tenant |
| 20003 | TENANT_ACCESS_DENIED | 当前用户不是该租户的有效成员 | switch-tenant |

---

## Audit Log 记录

所有成功/失败的 auth 操作都会写 audit_logs（`action` 字段值）：

| action | 触发场景 | 关键字段 |
|---|---|---|
| register | 新用户注册 | phone, tenant_id, company_name |
| login | 登录成功 | member_role, device_type, tenant_id |
| login | 登录失败 | failure 枚举（bad_password_or_user_not_found / account_disabled / tenant_invalid）, phone_masked |
| switch-tenant | 切换租户 | from_tenant_id, to_tenant_id |
| logout | 退出登录 | device_type |
| logout-all | 全设备登出 | revoked_count |
| device-delete | 撤销设备 | device_id, device_type |

> **安全红线**：audit_logs.payload 绝不写密码明文。phone 统一打码 `138****0001`。

---

## 中间件链路图

```
公开路由:
  AssignRequestId (prepend) → throttle:api → throttle:auth-register / throttle:auth-login → Controller

Protected 路由:
  AssignRequestId → throttle:api → auth:sanctum → ResolveTenant (tenant) → Controller
```

ResolveTenant 做了三件事：
1. 从 `$request->user()->currentAccessToken()` 取 PAT 的 `tenant_id`
2. `DB::table('tenants')->where('id',$id)->where('status',1)` 验证租户状态
3. 同时写入 `$request->attributes('current_tenant_id')` 和 `app()->instance('current_tenant_id', $id)`（attributes + container 双写）

---

## 数据库表与字段（本单元用到的）

### users
| 字段 | 类型 | 说明 |
|---|---|---|
| id | bigint | 主键 |
| name | varchar(50) | 展示名 |
| phone | varchar(20) | 手机号（唯一） |
| password_hash | varchar(255) | bcrypt |
| avatar | varchar(255) nullable | 头像 |
| status | tinyint | 1=正常 0=禁用 |
| last_login_at | timestamp nullable | 最近登录 |
| created_at / updated_at | timestamp | — |

### tenants
| 字段 | 类型 | 说明 |
|---|---|---|
| id | bigint | 主键 |
| code | char(8) | 随机码 |
| name | varchar(100) | 公司名 |
| status | tinyint | 1=正常 0=禁用 |
| plan_code | varchar(20) | trial/basic/pro |
| plan_expires_at | timestamp | 计划到期 |
| created_at / updated_at | — | — |

### tenant_members
| 字段 | 类型 | 说明 |
|---|---|---|
| id | bigint | 主键 |
| tenant_id | bigint | → tenants.id |
| user_id | bigint | → users.id |
| role | varchar(20) | owner/admin/member |
| status | tinyint | 1=正常 0=禁用 |
| joined_at | timestamp | 加入时间 |

### personal_access_tokens（含扩列）
| 字段 | 类型 | 说明 |
|---|---|---|
| id | bigint | 主键 |
| tokenable_type | varchar | 'App\Models\User' |
| tokenable_id | bigint | user_id |
| name | varchar(100) | "{device_type}:{device_id}" |
| token | char(64) | sha256(token)，BINARY 存储 |
| abilities | text | JSON，当前所有 ability 用 '*' |
| expires_at | timestamp nullable | 过期时间（NOT NULL 约束确保已填） |
| tenant_id | bigint | 扩列，PAT 所属租户 |
| device_id | varchar(64) | 扩列 |
| device_type | varchar(10) | 扩列 pc/app |
| device_name | varchar(50) nullable | 扩列 |
| last_ip | varchar(45) | 扩列 IPv4/IPv6 |
| last_used_at | timestamp nullable | 扩列 |
| created_at | timestamp | — |

### audit_logs（**不挂 BelongsToTenant**）
| 字段 | 类型 | 说明 |
|---|---|---|
| id | bigint | 主键 |
| tenant_id | bigint | 零外键：0 = 无租户上下文 |
| member_id | bigint nullable | 登录失败时为 null |
| action | varchar(30) | register / login / switch-tenant / logout / logout-all / device-delete |
| ip | varchar(45) | — |
| user_agent | varchar(500) | — |
| request_id | varchar(36) | UUID |
| payload | text | JSON，业务细节 |
| created_at | timestamp | — |

> AuditLog **没有 updated_at 字段**（只追加不更新）。模型设置了 `$timestamps = ['created_at']`。
