# API 基础设施骨架 — 实现记录

**日期**: 2026-11-27
**范围**: Laravel 12 纯 API 后端基础设施（不涉及业务代码）
**前端**: Vue3 PC 管理端 + UniApp App 端，共用同一套 RESTful API
**无 composer 依赖变更**（Sanctum 已预装；fruitcake/php-cors 为 Laravel 默认集成）

---

## 做了什么（行为契约）

1. **纯 API 化**
   - 移除 `bootstrap/app.php` 中 web 路由注册；`routes/web.php` 保留但不定义任何 Route
   - 删除默认 welcome.blade.php；`resources/views/` 仅保留空目录
   - `.env` 中 `SESSION_DRIVER=file`，避免 API 请求无意义写 sessions 表
2. **API 版本化**
   - `routes/api.php` 仅负责前缀分组 → `routes/api/v1.php`
   - 新增 `GET /api/v1/ping` 作为探活接口
3. **统一响应格式**（`App\Support\ApiResponse`）
   - 所有响应统一信封：`{ code, message, data, request_id, timestamp }`
   - `code=0` 表示业务成功；非 0 一律视为失败，HTTP 状态码同步给出
   - `paginated()` 返回固定分页元数据（`items / total / page / per_page / last_page`）
4. **统一错误码**（`App\Support\ErrorCode`）
   - 5 位整数、不可跳号复用；`0` 成功；`1xxxx` 请求/认证；`2xxxx` 租户；`3/4/5xxxx` 业务预留；`90001` 系统内部错误
5. **异常统一转 JSON**（`bootstrap/app.php → withExceptions`）
   - `shouldRenderJsonWhen(fn () => true)` 覆盖所有请求
   - ValidationException → 422 / 10001；AuthenticationException → 401 / 10002
   - NotFoundHttpException → 404 / 10004；MethodNotAllowedHttpException → 405 / 10006
   - ThrottleRequestsException → 429 / 10005；ModelNotFoundException → 404 / 10004
   - Throwable fallback → 500 / 90001；APP_DEBUG=true 泄漏堆栈，false 固定 "Server Error"
6. **request_id 全链路追踪**（`App\Http\Middleware\AssignRequestId`）
   - 优先复用客户端 `X-Request-Id`（合法 UUID/ULID），否则生成 ULID
   - 写入 `$request->attributes`、响应头 `X-Request-Id`、Log context
   - 通过 `$middleware->prepend([...])` 注册到全局管道最前端 → 404/health/session 请求也覆盖
   - 同时强制 `Accept: application/json`（无 Accept 头时），避免框架中间件走 HTML/redirect 分支
7. **CORS**（`config/cors.php`）
   - `allowed_origins` 从 `.env → CORS_ALLOWED_ORIGINS`（逗号分隔）读取
   - 默认白名单 `http://localhost:5173, http://localhost:5174`
   - `allowed_headers` 白名单含 `X-Request-Id / X-Device-Id`；`exposed_headers` 暴露 `X-Request-Id`
   - `supports_credentials=false`（纯 Bearer token，不开 cookie 跨域）
8. **鉴权脚手架**
   - `User` 模型加 `HasApiTokens` trait；`config/sanctum.php → stateful=[]`
   - `TokenIssuer` 骨架：`issue(User, tenantId, deviceId, deviceType)` 暂抛 `RuntimeException`，待 auth 模块落地
9. **限流基础**（`AppServiceProvider → boot`）
   - `api` limiter：perMinute(120)，分桶 key = `user_id ?? ip`
   - `ai` limiter：perMinute( `config('ai.rate_per_minute', 10)` )，分桶 key = `tenant_id + user_id + ip`
   - Laravel throttle 中间件自动携带 `X-RateLimit-Limit / Remaining / Reset` 响应头
10. **日志与安全基线**
    - `config/logging.php → channels.api`：daily、30 天、路径 `storage/logs/api.log`
    - stack 默认走 api 通道；request_id 由 middleware 的 `Log::withContext` 自动注入
    - `.env.example` 注释标注生产环境 `APP_ENV=production / APP_DEBUG=false`

---

## 改了哪些文件

### 新增
| 相对路径 | 说明 |
|---|---|
| `app/Support/ErrorCode.php` | 错误码常量注册表 |
| `app/Support/ApiResponse.php` | 统一响应信封（success / error / paginated） |
| `app/Support/TokenIssuer.php` | 鉴权模块占位骨架（暂抛 RuntimeException） |
| `app/Http/Middleware/AssignRequestId.php` | request_id 生成 + Accept header 强制 JSON |
| `routes/api/v1.php` | v1 版本路由文件（当前仅 ping） |
| `config/ai.php` | `rate_per_minute` / `max_concurrency` |
| `config/cors.php` | 由 `php artisan config:publish cors` 生成后改写 |
| `app/Http/Controllers/Api/V1/.gitkeep` | 目录骨架 |
| `app/Http/Requests/Api/V1/.gitkeep` | 目录骨架 |
| `app/Http/Resources/V1/.gitkeep` | 目录骨架 |
| `app/Services/.gitkeep` | 目录骨架 |
| `app/Jobs/.gitkeep` | 目录骨架 |
| `app/Support/.gitkeep` | 目录骨架 |
| `docs/dev-log/2026-11-27-api-skeleton.md` | 本文档 |

### 修改
| 相对路径 | 说明 |
|---|---|
| `bootstrap/app.php` | 去掉 web 路由注册；`withMiddleware→prepend` 注册 AssignRequestId；`withExceptions` 统一异常 JSON 渲染 |
| `routes/api.php` | 改为 v1 前缀分组 + require |
| `routes/web.php` | 改为注释（不注册路由） |
| `app/Models/User.php` | 加 `use Laravel\Sanctum\HasApiTokens` + trait |
| `app/Providers/AppServiceProvider.php` | boot() 注册 api + ai 两个 RateLimiter |
| `config/sanctum.php` | `stateful=[]`（已关闭 SPA cookie 模式） |
| `config/logging.php` | 新增 `channels.api`（daily, 30d）；stack 默认走 api |
| `.env` | `SESSION_DRIVER=file`；新增 `CORS_ALLOWED_ORIGINS` / `AI_RATE_PER_MINUTE` / `AI_MAX_CONCURRENCY` |
| `.env.example` | 同步上述改动；注释标注生产环境 `APP_ENV=production / APP_DEBUG=false` |

### 删除
| 相对路径 | 说明 |
|---|---|
| `resources/views/welcome.blade.php` | Laravel 默认欢迎页（已纯 API 化） |

---

## 接口逐条登记

### `GET /api/v1/ping`（路由名 `v1.ping`）

| 项 | 值 |
|---|---|
| 鉴权方式 | 无（公开） |
| 所需权限 | 无 |
| 请求字段 | 无 |

**成功返回**（HTTP 200）：
```json
{
  "code": 0,
  "message": "ok",
  "data": { "pong": "2026-11-27T09:26:28+00:00" },
  "request_id": "01M8E57QTJ3PFN5NP8Z6Z9C6W5",
  "timestamp": "2026-11-27T09:26:28+00:00"
}
```
| 字段 | 类型 | 必填 | 说明 |
|---|---|---|---|
| data.pong | string (ISO-8601) | 是 | 服务器当前时间（UTC，由 Carbon 默认时区决定） |
| request_id | string (ULID) | 是 | 与响应头 `X-Request-Id` 一致 |

**可能错误码**：无（该接口不做业务校验）

---

### 框架隐式响应（不在路由表中，但与 API 行为相关）

| 触发条件 | HTTP | 业务 code | message |
|---|---|---|---|
| 无 Bearer token 访问 `auth:sanctum` 路由 | 401 | 10002 | Unauthenticated. |
| 路径不存在 | 404 | 10004 | Resource not found. |
| 方法不允许（如 POST 到 GET 路由） | 405 | 10006 | Method not allowed. |
| 请求体校验失败 | 422 | 10001 | 第一条校验错误消息 |
| 触发 throttle limiter | 429 | 10005 | "Too Many Attempts." 或自定义 |
| 未捕获异常（APP_DEBUG=false） | 500 | 90001 | Server Error |

---

## 数据库变更

本次无新增迁移文件。

已有表：`personal_access_tokens`（Sanctum 自带迁移）。**注意**：该表当前缺少 `tenant_id / device_id / device_type / device_name` 字段，`TokenIssuer::issue()` 因此暂无法实现——待鉴权模块阶段补齐专用迁移。

---

## 测试要点

| 场景 | 命令 / 方法 | 期望 |
|---|---|---|
| 正常路径 | `GET /api/v1/ping` | 200 + code=0 + ULID request_id |
| 边界值 / 异常 | `GET /api/v1/not-exist` | 404 + code=10004 |
| 边界值 / 异常 | `POST /api/v1/ping` | 405 + code=10006 |
| 边界值 / 异常 | `OPTIONS /api/v1/ping` 带合法 Origin | 204 + CORS 头正确 |
| 异常路径 | 无 Bearer 访问 `auth:sanctum` 路由 | 401 + code=10002（**验证时需临时加 demo 路由**，验收后删除） |
| CORS | 带 `Origin: http://localhost:5173` | Access-Control-Allow-Origin 精确匹配 + Expose-Headers 含 X-Request-Id |
| 权限 / 租户 | 暂无可测路由（auth 模块未落地） | — |

---

## 调试指引

| 项 | 位置 / 方法 |
|---|---|
| API 日志 | `storage/logs/api-YYYY-MM-DD.log`（daily 滚动，保留 30 天） |
| request_id 注入方式 | `AssignRequestId` middleware → `Log::withContext(['request_id' => $id])` |
| 日志检索关键字 | `request_id=01M8...` 或直接 grep ULID 前缀 `01M` |
| request_id 串联 | 响应头 `X-Request-Id` = body 中 `request_id` = 每条日志的 context；**前端应在每个请求头回传该值**（便于跨服务串联） |
| 生产错误泄漏 | APP_DEBUG=false 时 code=90001 的 data 为 null；APP_DEBUG=true 时附带 file/line/trace 摘要（仅限本地/开发环境） |
| 限流查看 | 响应头 `X-RateLimit-Limit / X-RateLimit-Remaining / X-RateLimit-Reset` |
| 运行环境 | 开发：`php artisan serve` → `http://127.0.0.1:8000`；生产：配置见部署文档 |

---

## 已知限制与待办

| # | 事项 | 状态 | 备注 |
|---|---|---|---|
| 1 | `TokenIssuer::issue()` 占位 | 待实现 | 依赖 `personal_access_tokens` 表新增 tenant/device 四列，计划在鉴权模块迁移中补齐 |
| 2 | `/up` 健康检查返回 HTML | 可接受 | Laravel 默认渲染，负载均衡器只看 200 即可；若需 JSON 健康端点可自定义 `Route::get('/up', ...)` 覆盖 |
| 3 | `FORBIDDEN(10003)` 未注册 render | 待实现 | 当前 `AccessDeniedException` 走 Throwable fallback → 500/90001；需在 `withExceptions` 里单独 render 为 403/10003 |
| 4 | throttle middleware 未显式挂到路由 | ✅ 已修复 | 见 2026-11-28 修复记录 |
| 5 | 目录骨架 `.gitkeep` 文件 | 已完成 | 保留空目录以便后续业务落位；后续可随首条业务提交删除 |
| 6 | CORS `allowed_origins_patterns` 空 | 按需 | 生产环境若有多级子域白名单可启用正则模式 |
| 7 | ValidationException 的 `errors` 字段格式 | 已实现 | 为 Laravel 默认 `$e->errors()` 结构（`[field => [msg, ...]]`） |

---

## 修复记录 — 2026-11-28

### 缺陷 1：限流未生效（实测 140 次请求 0 次 429）

**根因**
Laravel 12 的 api middleware 组（`bootstrap/app.php → withMiddleware`）默认只挂了 `SubstituteBindings`，**不会自动带上 `throttle:api`**。`AppServiceProvider::boot()` 里虽然注册了 `RateLimiter::for('api')`（120/min，按 user_id 或 IP 分桶），但任何路由都没显式挂 `->middleware('throttle:api')`，所以 limiter 闭包永远不会被调用。

**改动文件**

| 文件 | 改动 |
|---|---|
| `bootstrap/app.php` | `withMiddleware` 闭包里在 `$middleware->prepend([AssignRequestId::class])` 之后追加一行：`$middleware->api(prepend: ['throttle:api']);` |
| `.env`（运行环境配置，非业务代码） | `CACHE_STORE=database → file`。throttle middleware 内部要查 cache 做滑动窗口，之前 `database` 驱动在 mysql 未运行时直接抛 `QueryException` 导致 500，限流代码根本没执行到。改成 `file` 与 `SESSION_DRIVER=file` 保持一致 |

**复验（实测值）**

```powershell
# 1. 响应头证明 throttle 已挂载
GET /api/v1/ping
  X-RateLimit-Limit: 120
  X-RateLimit-Remaining: 119  ← 递减正常

# 2. 触发 429（临时把 limiter 改 2/min，跑完还原 120）
5 次连续 GET /api/v1/ping
  req#1 → 200, Limit=2, Remaining=0
  req#2 → 429, {"code":10005,"message":"Too Many Attempts.","request_id":"01M8F...","timestamp":"+08:00"}
  req#3 → 429（同上）
  req#4 → 429
  req#5 → 429
```

**注意**：修复后"已知限制"第 4 条已勾选 ✅，改为"api limiter 已在 api middleware 组 prepend，所有 /api/* 路由默认带上 120/min 分桶；**ai limiter 仍需业务路由显式 `->middleware('throttle:ai')`**"。

---

### 缺陷 2：时区未生效（接口返回 +00:00）

**根因**
`config/app.php` 里 `'timezone' => 'UTC'` 写死了，`env('APP_TIMEZONE')` 根本没人读。Carbon 的 `now()` 调用链是：`Carbon::now()` → 读 `date_default_timezone_get()` → Laravel 启动时由 `config('app.timezone')` 设置 `date_default_timezone_set()`。所以整个应用所有 `now()->toIso8601String()` 都用 UTC。

影响：跨零点单据的 `period` 账期会错位一天（例：上海 23:59 的单据被记录为 UTC 15:59，落入前一天的账期）。

**改动文件**

| 文件 | 改动 |
|---|---|
| `config/app.php` | `'timezone' => 'UTC'` → `'timezone' => env('APP_TIMEZONE', 'Asia/Shanghai')` |

**复验（实测值）**

```powershell
GET /api/v1/ping
  修复前: "timestamp":"2026-11-28T08:38:09+00:00"   ← UTC
  修复后: "timestamp":"2026-11-28T08:38:55+08:00"   ← Asia/Shanghai
```

同时 `.env` 已有 `APP_TIMEZONE=Asia/Shanghai`（session 初始化时顺带加上的），无需额外改动。

---

### 缺陷 3：调试开关失效（`config:cache` 后 DEBUG 始终为 false）

**根因**
Laravel 的 `env()` 函数在 `php artisan config:cache` 之后就**不再读取 `.env`**，返回默认值。原 Throwable 渲染闭包里用的是 `(bool) env('APP_DEBUG', false)`：

- 开发环境（未 config:cache）：恰好能读到 `.env` → 正确
- 执行 `config:cache` 后：`env('APP_DEBUG', false)` **永远返回 false** → 即使 `.env APP_DEBUG=true`，异常堆栈也被吞掉，生产排查时看不到有用信息

而框架本身的 `config/app.php` 已经在文件头用 `'debug' => (bool) env('APP_DEBUG', false)` 正确地把 `.env` 值合并进 config，所以 `config('app.debug')` **无论 config:cache 与否都正确反映当前 APP_DEBUG 值**。

**改动文件**

| 文件 | 改动 |
|---|---|
| `bootstrap/app.php` | Throwable 渲染闭包里 `$isDebug = (bool) env('APP_DEBUG', false)` → `$isDebug = (bool) config('app.debug')` |

**复验（实测值）**

```powershell
# 修复前代码（env()） vs 修复后（config()）
# 临时在 routes/api/v1.php 加一条 throw RuntimeException('intentional boom') 路由验证

# 场景 A：APP_DEBUG=true，未 config:cache → 两边都对
  "message":"intentional boom", "data":{file,line,trace}   ✅

# 场景 B：APP_DEBUG=true，执行 config:cache → 修复前会失效
  修复前 (env()): 始终读默认值 false → "message":"Server Error", data=null  ❌ 看不到堆栈
  修复后 (config()): 读 config('app.debug')=true → "message":"intentional boom", data 带 trace  ✅
```

**最佳实践**：框架代码里**一律用 `config()` 读配置**，`env()` 只出现在 config 文件里（或 bootstrap 入口加载 config 之前的极少数场景）。项目后续任何新增 Support/Service 里若需读 env，都应该先加一行对应的 config key 再通过 `config('xxx')` 读。
