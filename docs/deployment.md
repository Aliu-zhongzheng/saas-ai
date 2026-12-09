# 部署说明：AI 通道与数据隔离

> 适用：本项目的生产部署与私有化部署。开发机（`APP_ENV=local`）不需要按此配置。
> 相关实现：`config/ai.php`、`app/Services/Ai/ChannelGuard.php`、`app/Services/Ai/TenantChannelResolver.php`。

---

## 一、AI 相关环境变量

| 变量 | 默认值 | 说明 |
|---|---|---|
| `AI_FORCE_FAKE` | `false` | `true` 时所有 AI 调用返回假数据（`TEST-0001`）。只能用于本地开发 |
| `DEEPSEEK_BASE_URL` | `https://api.deepseek.com` | provider 地址。隔离部署时改指向内网服务 |
| `DEEPSEEK_API_KEY` | 空 | 缺失时启动自检会报错 |
| `AI_HTTP_TIMEOUT` | `60` | 单次调用超时（秒） |
| `AI_MAX_TOKENS` | `4096` | 输出预算，`finish_reason=length` 时重试会翻倍一次 |
| `AI_PRIVATE_HOSTS` | 空 | 内网域名白名单，逗号或空格分隔 |

**`AI_FORCE_FAKE` 生产必须为 `false`。** 它默认已经是 `false`（fail-loud），不要为了"先跑通"改成 `true` 上线——那会让所有 OCR 静默返回假发票号，且任务仍然 SUCCESS。

启动自检（`AppServiceProvider::boot()`，仅 production）会在以下两种情况写 `Log::error`：

1. `AI_FORCE_FAKE=true`；
2. `AI_FORCE_FAKE=false` 但 `DEEPSEEK_API_KEY` 为空。

自检只记日志、不阻断启动，所以**部署后要主动看一眼 `storage/logs`**。

---

## 二、三档通道

| 通道 | 当前 provider | 模型辅助风险复核 | 用途 |
|---|---|---|---|
| `standard` | `deepseek` | 开启 | 云端标准通道 |
| `domestic` | `deepseek` | 开启 | 境内专属通道（**目前与 standard 同 provider，待接入第二家厂商**） |
| `airgapped` | `deepseek`（部署时指向内网） | 关闭 | 隔离通道（本地部署） |

租户通道存在 `tenants.ai_channel`，默认 `standard`。切换命令：

```bash
php artisan ai:channel:set {tenant_id} {channel} --by={operator_id} --reason="变更原因"
```

每次切换写入 `tenant_channel_events`（审计），只允许 `standard` / `domestic` / `airgapped` 三个值。

---

## 三、`airgapped` 的硬要求

`airgapped` 的含义是**该租户的所有模型调用都不能出公网**。代码层有三处拦截，任何一处判定失败都会 fail-closed：

| 拦截点 | 时机 | 判定失败时 |
|---|---|---|
| `ai:channel:set` | 切换到 `airgapped` 时 | 拒绝执行，exit 1，`tenants` 与 `tenant_channel_events` 都不写 |
| 任务执行 | 任务 CAS `QUEUED→RUNNING` 成功后、任何类型分流前 | 任务置 `FAILED`，错误码 `50011 AI_CHANNEL_MISCONFIG`，`cost_amount=0`，单据置 `FAILED` |
| 启动自检 | production 启动时，若存在 `airgapped` 租户 | 写 `Log::error`，不阻断启动 |

**注意：`airgapped` 不会自动让 OCR 改走内网。** 它只是拦住了"配了公网地址还继续跑"。真正让图片不出境，必须在部署时把 `DEEPSEEK_BASE_URL` 指向客户内网自建的模型服务，或改用本地 OCR 方案。只切通道、不改地址，等于什么都没做——任务会直接被拒。

---

## 四、`AI_PRIVATE_HOSTS` 与配置缓存（最容易踩）

判定"内网还是公网"的规则（`ChannelGuard::isPrivateBaseUrl`）：

- `localhost`、`::1` → 私有
- IPv4 `127.0.0.0/8`、`10.0.0.0/8`、`172.16.0.0/12`、`192.168.0.0/16` → 私有
- `AI_PRIVATE_HOSTS` 白名单内的域名 → 私有（例如 `llm.corp.local`）
- 其余一律按公网处理
- **不做 DNS 解析**，所以内网域名必须显式写进白名单，否则会被判公网并拒绝

三条必须记住：

1. **白名单是内网域名的唯一通道。** 客户用 `10.x` / `192.168.x` 这类 IP 不需要配；用域名就必须配。
2. **不配白名单时它是空的**，所有内网域名都会被判公网、`airgapped` 任务全部被拒，症状是"明明配了却没生效"。
3. **改了 `AI_PRIVATE_HOSTS` 之后必须重新执行 `php artisan config:cache`。** 白名单读的是 `config('ai.private_hosts')`，而 `config:cache` 之后 `env()` 一律返回 `null`。只改 `.env` 不重新缓存，读到的还是旧值——这和"白名单没配"的症状完全一样。

```bash
# 私有化部署的标准动作
php artisan config:cache
php artisan ai:channel:set {tenant} airgapped --by=1 --reason="私有化上线"
```

如果第二条命令被拒，先确认 `DEEPSEEK_BASE_URL` 指向的是内网地址、且内网域名已在 `AI_PRIVATE_HOSTS` 里并重新缓存过。

---

## 五、测试环境前置

测试走 MySQL（`.env.testing` 里 `saas_ai_test`），不是 SQLite。原因是项目 migration 里有 `ALTER TABLE ... COMMENT`，SQLite 不支持，`RefreshDatabase` 会在 `migrate:fresh` 阶段直接崩。

新机器上跑测试前先建库：

```bash
mysql -uroot -proot -e "CREATE DATABASE IF NOT EXISTS saas_ai_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

`.env.testing` 已提交在版本库里，默认连 `root/root@127.0.0.1` 的 `saas_ai_test`。本地 MySQL 密码不同时改这个文件即可——但不要把生产凭据写进去。

---

## 六、上线检查清单

- [ ] `APP_ENV=production`、`APP_DEBUG=false`
- [ ] `AI_FORCE_FAKE=false`（且确认不是从 `.env.example` 抄漏）
- [ ] `DEEPSEEK_API_KEY` 已配置且有余额
- [ ] 若存在 `airgapped` 租户：`DEEPSEEK_BASE_URL` 指向内网，且未漏配 `AI_PRIVATE_HOSTS`
- [ ] 执行过 `php artisan config:cache`（改过任何 `AI_*` 变量后都要重跑）
- [ ] 部署后检查 `storage/logs`，确认没有 `AI pricing missing`、`force fake`、`airgapped ... public base_url` 的 error
- [ ] 用 `php artisan ai:channel:set` 试切一次目标通道，确认预期结果（该拒的拒、该过的过）
