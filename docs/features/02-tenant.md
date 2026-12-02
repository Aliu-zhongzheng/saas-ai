# 租户与成员（Unit 02）— 接口手册

**版本**：2026-11-28 v1
**Base URL**：`/api/v1`
**全局响应 envelope**（同 Unit 01）：

```json
{
  "code": 0,
  "message": "ok",
  "data": { /* 业务数据 */ },
  "request_id": "01M...",
  "timestamp": "2026-11-28T12:00:00+08:00"
}
```

| 字段 | 类型 | 说明 |
|---|---|---|
| code | int | 0=成功；1xxxx=通用（参数/认证/权限/限流）；2xxxx=租户与成员；3xxxx=客户（预留）；4xxxx=单据（预留）；5xxxx=AI 任务（预留）；9xxxx=服务端 |
| message | string | 人类可读；前端应看 code 不要 parse message |
| data | object/null | 业务返回体 |
| request_id | string | UUID，全链路追踪 |
| timestamp | string | ISO 8601 带时区 |

规格原称 10 个接口，"拒绝邀请"（被邀请人主动拒绝）已明确不做——被邀请人只有两条路：接受或忽略。实际 9 个。

---

## 权限模型

本单元引入 `perm` 中间件（`EnsurePermission`），读取 `current_member` 的 `role` 字段，调用 `Permissions::allows(role, point)` 做静态权限点校验。

**权限点格式**：`resource.action`（例 `tenant.view`、`member.manage`）。
**角色集合**：owner / admin / accountant / reviewer / viewer（定义在 `TenantMember::ROLES`）。
**owner 通配**：owner 角色持有 `'*'`，等价所有权限点。
**未知角色**：`allows()` 静默返回 false，中间件返回 403+10003。

**角色→本单元权限矩阵**（仅列本单元涉及的 3 个权限点）：

| 角色 | tenant.view | tenant.update | member.manage |
|---|---|---|---|
| owner | ✅ | ✅ | ✅ |
| admin | ✅ | ❌ | ✅ |
| accountant | ✅ | ❌ | ❌ |
| reviewer | ✅ | ❌ | ❌ |
| viewer | ✅ | ❌ | ❌ |

---

## 接口清单

| # | 方法 | 路径 | 中间件 | 成功码 | 说明 |
|---|---|---|---|---|---|
| 1 | GET | /tenant | auth:sanctum → tenant → perm:tenant.view | 200 | 租户详情（含成员配额用量） |
| 2 | PUT | /tenant | auth:sanctum → tenant → perm:tenant.update | 200 | 更新租户基本信息（name/short_name/contact） |
| 3 | GET | /tenant/members | auth:sanctum → tenant → perm:tenant.view | 200 | 成员列表（含 role、status、joined_at） |
| 4 | PUT | /tenant/members/{id}/role | auth:sanctum → tenant → perm:member.manage | 200 | 变更成员角色（五重 guard） |
| 5 | DELETE | /tenant/members/{id} | auth:sanctum → tenant → perm:member.manage | 200 | 移除成员（软删除：status→0） |
| 6 | POST | /tenant/invitations | auth:sanctum → tenant → perm:member.manage | 201 | 签发邀请码（允许未注册手机号） |
| 7 | GET | /tenant/invitations | auth:sanctum → tenant → perm:member.manage | 200 | 邀请码列表（签发端） |
| 8 | DELETE | /tenant/invitations/{id} | auth:sanctum → tenant → perm:member.manage | 200 | 撤销未使用/已过期邀请码 |
| 9 | POST | /auth/accept-invitation | throttle:5,1（公开，无 auth） | 201 | 被邀请人激活加入租户 |

---

## 接口详情

### 1. GET /tenant — 租户详情

**用途**：任何有效角色可查看当前租户详情。响应附带 `members.used`（当前活跃成员数），其余配额（clients/documents/tokens）返回 null+TODO——属用量统计单元实现。

**中间件链路**：auth:sanctum → tenant → perm:tenant.view

**请求体**：无

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "tenant": {
      "id": 16,
      "code": "TST5V7B",
      "name": "TestCorp",
      "short_name": "TC",
      "contact_name": null,
      "contact_phone": null,
      "contact_email": null,
      "status": 1,
      "plan_code": "trial",
      "plan_expires_at": "2026-12-12T00:00:00+08:00",
      "created_at": "2026-11-28T11:10:21+08:00"
    },
    "quotas": {
      "members": { "used": 2, "limit": 10 },
      "clients": null,
      "documents": null,
      "tokens": null
    }
  },
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:15:00+08:00"
}
```

**数据来源**：`TenantService::detail()`，`members.used = TenantMember::where(tenant_id)->where(status,1)->count()`。

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 无 token | 401 | 10002 |
| 租户已禁用 | 401 | 20001 |
| 成员已被移除（status=0） | 401 | 20003 |
| 角色不持有 tenant.view | 403 | 10003 |

---

### 2. PUT /tenant — 更新租户基本信息

**用途**：仅 owner 可修改。白名单字段 `name / short_name / contact_name / contact_phone / contact_email` 五选一或多。

**中间件链路**：auth:sanctum → tenant → perm:tenant.update（owner only）

**请求字段**（UpdateTenantRequest）：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| name | string | ❌ | max:100 | 公司名 |
| short_name | string | ❌ | max:50 | 简称 |
| contact_name | string | ❌ | max:50 | 联系人姓名 |
| contact_phone | string | ❌ | max:20 | 联系人电话 |
| contact_email | string | ❌ | email,max:100 | 联系人邮箱 |

> Request 层全部 nullable；至少传一个字段——Service 层做非空校验（`array_filter($payload)` 后为空 → 400）。

**成功响应**（HTTP 200）：`data` = TenantDetailResource（同 GET /tenant 的租户字段）。

**业务规则**：
- Service 层二次校验 `Permissions::allows(actor->role, 'tenant.update')`（防御性；中间件已做，但 Service 被内部调用时也要安全）
- 白名单过滤：只有上述 5 个字段能写入，plan_code / quota / status 等系统字段永远不可通过此接口改

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 非 owner 调 | 403 | 10003（perm 中间件拦截） |
| 传空 payload | 400 | 20006（Service 层 MEMBER_OPERATION_FORBIDDEN 复用——虽然语义是"操作禁止"） |
| 传不存在的字段 | 422 | 10001（Request 层未定义规则字段会被 Laravel 默认忽略，但实际写不进 DB） |

---

### 3. GET /tenant/members — 成员列表

**用途**：任何有效角色可看当前租户的成员花名册。返回 `role / status / joined_at` + 嵌套的 `user` 摘要（name/phone，不含 password）。

**中间件链路**：auth:sanctum → tenant → perm:tenant.view

**请求体**：无

**成功响应**（HTTP 200）：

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
      "user": {
        "id": 1,
        "name": "TestUser",
        "phone": "138****0001"
      }
    }
  ],
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:15:00+08:00"
}
```

**业务规则**：
- `BelongsToTenant` 自动 scope 限制只返回当前租户的成员
- 包含 status=0 的已移除成员（前端可以做"历史成员"展示）
- phone 字段打码（`138****0001`）

---

### 4. PUT /tenant/members/{id}/role — 变更成员角色

**用途**：owner 或 admin 可修改其他成员的角色。五重 guard 链（Service 层）：

1. 权限校验：`perm:member.manage`
2. 目标角色必须是合法五角色之一（`Permissions::isValidRole`）
3. 目标成员必须存在于当前租户且 status=1
4. 禁止变更 owner（owner 不能被降级，也不能变更自己为 owner——只有一个 owner）
5. 禁止变更自己（你不能把自己降职，防止误操作锁死自己）
6. admin 不能变更其他 admin（避免 admin 之间互相夺权）

**中间件链路**：auth:sanctum → tenant → perm:member.manage

**路径参数**：
| 参数 | 类型 | 说明 |
|---|---|---|
| id | int | TenantMember.id（成员关系主键） |

**请求字段**（UpdateMemberRoleRequest）：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| role | string | ✅ | in:owner,admin,accountant,reviewer,viewer | 目标角色 |

**成功响应**（HTTP 200）：MemberResource（含 role/status/user 摘要）。

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "id": 3,
    "role": "accountant",
    "status": 1,
    "joined_at": "2026-11-28T11:10:21+08:00",
    "user": { "id": 5, "name": "Alice", "phone": "139****2222" }
  },
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:20:00+08:00"
}
```

**异常用例**：

| 场景 | HTTP | code | 触发层 |
|---|---|---|---|
| 非 admin/owner 调 | 403 | 10003 | perm 中间件 |
| role 非法值 | 422 | 10001 | Request 层 |
| 目标成员不存在 | 404 | 20004 | Service 层 |
| 目标是 owner | 409 | 20006 | Service 层 |
| 变更自己 | 409 | 20006 | Service 层 |
| admin 变更其他 admin | 409 | 20006 | Service 层 |

---

### 5. DELETE /tenant/members/{id} — 移除成员

**用途**：owner 或 admin 可移除其他成员。

**中间件链路**：auth:sanctum → tenant → perm:member.manage

**关键约束——软删除，不碰 token**：
- **只改 `tenant_members.status = 0`**（软删除）
- **不删除 personal_access_tokens 行**——ResolveTenant 中间件会在下次请求时发现 member.status=0 返回 20003
- 原因：DELETE PAT 会影响跨租户的设备会话；ResolveTenant 单独处理了这个边界

**路径参数**：
| 参数 | 类型 | 说明 |
|---|---|---|
| id | int | TenantMember.id |

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "Deleted.",
  "data": { "id": 3 },
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:20:00+08:00"
}
```

> **为什么 200 不是 204？** 项目统一 envelope 约定，204 空 body 会让前端拿不到 code 与 request_id。Unit 01 的 `DELETE /auth/devices/{id}` 也是 200+信封。

**业务规则**：
- 不能移除 owner（owner 是租户创建者，除非租户整体注销——不在本单元范围）
- 不能移除自己（避免操作锁死）
- 已移除成员（status=0）不能再移除——Service 层返回 404+20004

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 目标不存在或已移除 | 404 | 20004 |
| 目标是 owner | 409 | 20006 |
| 移除自己 | 409 | 20006 |

---

### 6. POST /tenant/invitations — 签发邀请码

**用途**：owner 或 admin 为指定手机号生成 10 位邀请码。

**中间件链路**：auth:sanctum → tenant → perm:member.manage

**关键设计——放开未注册手机号**：手机号不必已在 users 表中存在。签发时：
- 若手机号已注册：检查"已是本租户 active 成员"→ 是则 409+20007
- 若手机号未注册：跳过成员存在性检查，直接签发。accept 时再创建账号。

**请求字段**（StoreInvitationRequest）：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| phone | string | ✅ | max:20 | 被邀请人手机号（可未注册） |
| role | string | ❌ | in:owner,admin,accountant,reviewer,viewer, default accountant | 激活后角色 |
| remark | string | ❌ | max:100 | 备注（如"财务入职"） |

> Request 层不校验 phone 格式——accept 时再校验（允许签发各种格式，accept 再兜底）。

**成功响应**（HTTP 201）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "id": 18,
    "code": "FLTANAG5K7",
    "role": "accountant",
    "phone": "13999998888",
    "invited_by": 1,
    "status": 1,
    "expires_at": "2026-12-05T11:10:21+08:00",
    "remark": null
  },
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:10:21+08:00"
}
```

**业务规则**：
- 邀请码 charset = `ABCDEFGHJKLMNPQRSTUVWXYZ23456789`（排除 0/O/1/I）
- 随机源 = `random_int(0, strlen(charset)-1)` 逐字符，密码学安全
- 过期时间 = `now() + 7 days`
- 配额预检：当前活跃成员数 >= `tenants.quota_members` → 409+20005（失败快检，避免发了码但 accept 时加不上）
- accept 时还有第二次配额检查（真正加入时再核一次，防御配额在签发和 accept 之间被改）

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 配额已满 | 409 | 20005 |
| 该手机号已是本租户 active 成员 | 409 | 20007 |
| role 非法 | 422 | 10001（Request 层） |
| 非 owner/admin 调 | 403 | 10003 |

---

### 7. GET /tenant/invitations — 邀请码列表

**用途**：owner 或 admin 查看当前租户全部邀请码（含已使用/已撤销的历史）。

**中间件链路**：auth:sanctum → tenant → perm:member.manage

**请求体**：无

**成功响应**（HTTP 200）：`data` = InvitationResource 数组，按 created_at 降序。

```json
{
  "code": 0,
  "message": "ok",
  "data": [
    {
      "id": 18,
      "code": "FLTANAG5K7",
      "role": "accountant",
      "phone": "13999998888",
      "invited_by": 1,
      "status": 1,
      "expires_at": "2026-12-05T11:10:21+08:00",
      "used_at": null,
      "remark": null
    }
  ],
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:15:00+08:00"
}
```

**状态枚举**：
| status | 常量 | 含义 |
|---|---|---|
| 1 | STATUS_UNUSED | 未使用 |
| 2 | STATUS_USED | 已使用 |
| 3 | STATUS_REVOKED | 已撤销 |

**业务规则**：
- `BelongsToTenant` 自动 scope 保证只查当前租户的邀请码
- 历史保留：USED 记录不删（审计需要），REVOKED 也保留

---

### 8. DELETE /tenant/invitations/{id} — 撤销邀请码

**用途**：owner 或 admin 撤销一条未使用的邀请码。

**中间件链路**：auth:sanctum → tenant → perm:member.manage

**路径参数**：
| 参数 | 类型 | 说明 |
|---|---|---|
| id | int | TenantInvitation.id |

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "Deleted.",
  "data": { "id": 19 },
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:20:00+08:00"
}
```

**为什么 200 不是 204**：同 DELETE /tenant/members/{id}——项目统一 envelope 约定。

**业务规则**：
- 只能撤销 status=1（UNUSED）或 已过期（expires_at < now）
- **不能撤销 status=2（USED）**——历史保留，防止审计链断裂
- 撤销 → status 改为 3（STATUS_REVOKED），不是物理删除

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 邀请码不存在 | 404 | 10004（NOT_FOUND） |
| 邀请码已被使用 | 409 | 20008（INVITATION_INVALID 复用） |
| 非 owner/admin 调 | 403 | 10003 |

---

### 9. POST /auth/accept-invitation — 公开接受邀请

**用途**：被邀请人凭 code + phone + password 激活加入租户。**无 auth、无 tenant context**——完全公开接口。

**中间件链路**：throttle:5,1（5 次/分钟 per IP）

**关键设计——password 双语义**：
- **新用户**（phone 未注册）：password 作初始密码，`CreateUserRecordAction` 自动 bcrypt，新账号以 `is_default=1` 加入租户
- **老用户**（phone 已注册）：password 作身份校验凭据，`ValidateUserPasswordAction` 校验匹配，加入新租户，`is_default=0`（保留原有默认租户）

> **为什么老用户也要验密码？** 邀请码可能被转发。如果不验密码，任何人拿到 code 就能把自己加进租户——安全红线。

**不签发 token**：本接口只完成"加成员"动作，不发设备 token。原因：
- 公开接口没有 `device_id` / `device_type`——硬塞 token 会破坏 Unit 01 的设备会话模型（Sanctum PAT 必须绑定 device_id）
- 响应体提示前端"请用手机号+密码登录"
- 前端拿到响应后，直接跳转到 `/auth/login` 流程

**请求字段**（AcceptInvitationRequest）：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| code | string | ✅ | size:10 | 10 位邀请码 |
| phone | string | ✅ | max:20 | 手机号，必须与签发时绑定的号码一致 |
| password | string | ✅ | min:8,max:72 | 双语义——新用户=初始密码，老用户=身份校验 |
| name | string | ❌ | nullable,max:50 | 仅新用户时使用；缺省 `'用户' + substr(phone, -4)` |

**成功响应**（HTTP 201）：

```json
{
  "code": 0,
  "message": "Invitation accepted. Please login.",
  "data": {
    "member_id": 15,
    "user_id": 42,
    "tenant_id": 16,
    "role": "accountant",
    "user_created": true,
    "is_default": true
  },
  "request_id": "01M...",
  "timestamp": "2026-11-28T11:10:21+08:00"
}
```

| 响应字段 | 类型 | 说明 |
|---|---|---|
| member_id | int | 新建的 tenant_members 主键 |
| user_id | int | users 主键——新/老用户都返回 |
| tenant_id | int | 加入的租户 ID |
| role | string | 激活后的角色（= 邀请码里绑定的 role） |
| user_created | bool | true=本次 accept 新建了用户；false=老用户加入 |
| is_default | bool | true=新用户以该租户为默认租户；false=老用户保留原默认 |

**完整流程**（InvitationService::accept）：

```
1) FindInvitationByCodeAction::execute(code)
   → TenantInvitation::withoutTenantScope()->where('code',$code)->first()
   → 不存在 / status≠1 / expires_at<now → 统一 403+20008（不区分原因，防枚举）

2) $inv->phone !== phone → 403+20008（号码不匹配 → 同码不不同号也拒）

3) $user = User::where('phone',$phone)->first()

4) if ($user exists) {
     ValidateUserPasswordAction($user->password, $password) → 失败 401+10008
     已在本租户 active 成员 → 409+20007
     isDefault=false, userCreated=false
   } else {
     name ??= '用户' + substr($phone, -4)
     isDefault=true, userCreated=true
   }

5) CheckMemberQuotaAction(tenant_id, quota_members) → >= limit → 409+20005

6) DB::transaction {
     [if userCreated] CreateUserRecordAction(name, phone, password)
     AttachMemberAction(tenant_id, user, role, invited_by, isDefault)
     MarkInvitationUsedAction($inv, $user)
   }

7) return array
```

> **Transaction 原子性**：User 创建 + AttachMember + MarkInvitationUsed 三步同属一个 `DB::transaction`，任何一步失败整体回滚——不会出现"建了账号但没加成员"的孤儿数据。

> **withoutTenantScope 的必要性**：accept 是公开接口，没有 Bearer Token，ResolveTenant 不会跑，BelongsToTenant 的全局 scope 也不会被正常填充。必须手动 `withoutTenantScope()` 才能查到这条邀请码。

**异常用例**：

| 场景 | HTTP | code | 安全说明 |
|---|---|---|---|
| code 不存在 / 已过期 / 已撤销 | 403 | 20008 | 统一错误码，不枚举具体原因 |
| code 已被使用（别人用了同码） | 403 | 20008 | 同上 |
| code 与手机号不匹配 | 403 | 20008 | 同上 |
| 老用户密码错 | 401 | 10008 | INVALID_CREDENTIALS，同 Unit 01 login |
| 已是本租户成员（再次 accept） | 409 | 20007 | 拒绝重复加入 |
| 配额已满 | 409 | 20005 | 拒绝新成员 |
| 1 分钟第 6 次试码 | 429 | 10005 | throttle 拦截 |

---

## 中间件链路图

### Public（accept 接口）

```
AssignRequestId (prepend) → throttle:5,1 → PublicInvitationController
                                              → InvitationService::accept()
                                                  → FindInvitationByCodeAction (withoutTenantScope!)
                                                  → ValidateUserPasswordAction [if old user]
                                                  → CheckMemberQuotaAction
                                                  → DB::transaction {
                                                        [CreateUserRecordAction]
                                                        AttachMemberAction
                                                        MarkInvitationUsedAction
                                                    }
```

### Protected（签发端 8 个接口）

```
AssignRequestId → throttle:api → auth:sanctum → tenant (ResolveTenant) → perm:{point} → Controller
                                                         ↑                     ↑
                                                         │                     ├── 必须在 tenant 之后！
                                                         │                     │ 顺序反了：
                                                         │                     │  perm 读 current_member
                                                         │                     │  tenant 还没设置就会
                                                         │                     │  403+10003
                                                         │
                                                         └── ResolveTenant 做了三件事：
                                                              1) PAT.tenant_id → current_tenant_id
                                                              2) verify tenant.status=1
                                                              3) 注入 request.attributes + container
```

**perm 中间件的 current_member 来源**：ResolveTenant 设置完 tenant context 后，Controller 基类（或 Service 层）用 `$request->user()->members()->where('tenant_id', $tid)->first()` 查 tenant_members 行，写入 `request.attributes('current_member')`——perm 从这里读 role 再算权限点。

---

## 数据模型

本单元唯一新表：`tenant_invitations`（其余 tenant_members / users / tenants / personal_access_tokens 均属 Unit 01）。

### tenant_invitations

| # | 字段 | 类型 | 默认 | 说明 |
|---|---|---|---|---|
| 1 | id | bigint PK | — | 自增主键 |
| 2 | tenant_id | unsigned bigint | — | 所属租户；FK → tenants.id ON DELETE RESTRICT |
| 3 | code | char(10) | — | 10 位邀请码，charset 剔除 0/O/1/I |
| 4 | role | varchar(20) | accountant | 激活后角色 |
| 5 | phone | varchar(20) | — | 绑定手机号；accept 时必须匹配 |
| 6 | invited_by | unsigned bigint nullable | null | 邀请人 member_id；**无外键** |
| 7 | status | tinyint | 1 | 1=未使用 / 2=已使用 / 3=已撤销 |
| 8 | expires_at | timestamp | — | 失效时间，签发时 now()+7d |
| 9 | used_at | timestamp nullable | null | 实际使用时间 |
| 10 | used_by | unsigned bigint nullable | null | 激活后的 user_id；**无外键** |
| 11 | remark | varchar(100) nullable | null | 备注 |
| 12 | created_at | timestamp nullable | — | — |
| 13 | updated_at | timestamp nullable | — | — |

**索引**：

| 索引名 | 字段 | 类型 | 说明 |
|---|---|---|---|
| uniq_invitations_code | code | UNIQUE | 邀请码唯一 |
| idx_invitations_tenant_status | tenant_id, status | INDEX | 租户内查 UNUSED 码 / 撤销时找目标 |
| idx_invitations_phone | phone | INDEX | 签发时快速判断"同手机号已存在码" |

**外键**：

| 约束名 | 字段 | 引用 | 删策略 |
|---|---|---|---|
| fk_invitations_tenant | tenant_id | tenants.id | RESTRICT（租户有未撤销邀请码时禁止删租户） |

**为什么 invited_by / used_by 不加外键？** 外键会导致 `tenant_members` 删除时级联处理 invitation 状态——实际业务需要保留历史。"人字段不加外键"是本项目约定。

---

## 错误码索引

| 码 | 常量 | 含义 | 典型触发场景 |
|---|---|---|---|
| 10003 | FORBIDDEN | 无权限 | perm 中间件拦截非 owner/admin 的 member.manage 调用 |
| 10004 | NOT_FOUND | 资源不存在 | 撤销不存在的邀请码 |
| 10008 | INVALID_CREDENTIALS | 凭据错误 | accept 时老用户密码验证失败（同 Unit 01 login） |
| 20004 | MEMBER_NOT_FOUND | 成员关系不存在 | 改角色 / 移除成员时目标 tenant_members 行不存在或 status=0 |
| 20005 | MEMBER_LIMIT_EXCEEDED | 成员配额已满 | 签发邀请配额预检 / accept 真正加入时二次检查 |
| 20006 | MEMBER_OPERATION_FORBIDDEN | 操作禁止 | 移除 owner / 移除自己 / admin 改其他 admin / 改自己角色 |
| 20007 | USER_ALREADY_MEMBER | 已是本租户成员 | 签发邀请时目标手机号已在本租户 active / accept 时老用户已是成员 |
| 20008 | INVITATION_INVALID | 邀请码无效 | **统一码，不枚举原因**：码不存在 / 已过期 / 已撤销 / 已使用 / 号码不匹配 都返回它 |
| 20009 | ROLE_NOT_ALLOWED | 非法角色值 | 签发邀请 / 改角色时 role 不在五角色范围内 |

> **20008 的安全考量**：accept 是公开接口。如果"码不存在"和"码存在但已使用"返回不同错误码，攻击者可以枚举——先发不存在的码看 20008、发已使用的码看另一个码，就能判断哪些手机号被发过邀请。三条原因合成一个统一错误，防止信息泄露。

---

## 测试覆盖

| 脚本 | 覆盖点 | 结果 |
|---|---|---|
| test-tenant-01 | GET /tenant + PUT /tenant 双闭环（owner 更新白名单字段 + 非 owner 禁止） | 7/7 |
| test-tenant-02 | 成员 3 接口 + 五重 guard（改 owner / 改自己 / admin 改 admin / 配额 20005 边界） | 9/9 |
| test-tenant-03 | Invitation V2：send 放开未注册 + accept 新/老/错码/过期/撤销/号码不符 + 不造 orphan trial 租户 + wrong password 不留成员痕迹 + 软删除 200 | 19/19 |

**合计 35/35 全绿**。

脚本使用 `teardown` 清理全库（tenant_invitations → tenant_members → tenants → users 顺序，因 FK RESTRICT）。
