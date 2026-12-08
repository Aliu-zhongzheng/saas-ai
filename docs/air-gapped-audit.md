# 隔离部署（票面不出内网）可行性审计

> 审计日期：2026-12-08（v1 后端）+ 2026-12-08（v2 补充：前端 / env / 模型前提）  
> 审计范围：saas-ai Laravel 后端 + saas-ai-pc Vue3 前端（只读扫描，未修改任何代码或配置）  
> 审计目标：判断"票面数据 + AI 模型均不出内网"的隔离档是否可成立

**一句话结论（v2 更新）：隔离档可行。后端运行时仅 1 处 HTTP 出网（AI Provider，env 可切内网），前端零 CDN/外链纯本地打包，文件存储硬编码 local disk。但有三个需正视的前置条件：① .env.example 完全没暴露 AI_FORCE_FAKE / DEEPSEEK_BASE_URL，新环境部署极易忘记关掉 FakeProvider；② 空结果拦截硬假设模型返回 invoice_no / amount / is_invoice 三个固定 key，key 名对不上会 100% 判空失败；③ .env 当前实际值 AI_FORCE_FAKE=true，调真模型需显式改。**

---

## 一、出网点清单

### 1.1 运行时真实 HTTP 出网（仅 1 处）

| 编号 | 调用点 | 文件 | 行号 | 配置键 | 当前默认值 | 用途 | 是否可关闭 |
|------|--------|------|------|--------|------------|------|-----------|
| H-01 | `AbstractAiProvider::execute()` → `Http::withToken()->post()` | `app/Services/Ai/Providers/AbstractAiProvider.php` | L52-58 | `ai.providers.{name}.base_url` + `ai.providers.{name}.path` | `DEEPSEEK_BASE_URL=https://api.deepseek.com`，`path=/chat/completions` | AI 能力统一入口：OCR 提取、凭证摘要、模型辅助风险复核、知识库问答，**所有业务类型共用此 Provider 基类** | 可关闭：`ai.force_fake=true` 走本地 FakeProvider 完全不发 HTTP；或改 `base_url` 指向内网地址 |

### 1.2 配置级可选出网（全部默认不启用）

| 编号 | 项目 | 配置文件 | 配置键 | 默认值 | 说明 |
|------|------|----------|--------|--------|------|
| C-01 | Slack 异常告警 | `config/logging.php` L92-99 | `LOG_SLACK_WEBHOOK_URL` | 未设 | 只有在 `LOG_STACK` 显式包含 `slack` 时才启用，默认 stack=api 不包含 |
| C-02 | Papertrail 日志采集 | `config/logging.php` L101-111 | `PAPERTRAIL_URL` / `PAPERTRAIL_PORT` | 未设 | 默认未启用 |
| C-03 | AWS S3 云存储 | `config/filesystems.php` L53-64 | `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_BUCKET` | 未设 | s3 disk 定义存在但**业务代码从不引用**（见下） |
| C-04 | AWS SQS 云队列 | `config/queue.php` L56-65 | `SQS_PREFIX` / `SQS_QUEUE` | 未设 | queue 默认 driver=database，sqs 未启用 |
| C-05 | SES / Postmark / Resend 邮件 | `config/mail.php` L52-66 | `MAIL_MAILER` / `SES_*` / `POSTMARK_*` / `RESEND_*` | `MAIL_MAILER=log` 写文件 | 核心业务**不发任何邮件**，见下 |
| C-06 | Redis | `config/queue.php` L67-74 / `config/cache.php` L75-79 | `QUEUE_CONNECTION` / `CACHE_STORE` | `database` / `database` | 注释里提"生产可用 redis"但默认和代码都不依赖 |

### 1.3 composer.json runtime 依赖筛查

**没有任何以下类型的包**：
- OCR SDK（Tesseract / PaddleOCR / 百度 OCR / 阿里 OCR / 腾讯云 OCR 等）
- 云存储 SDK（AWS SDK / 阿里云 OSS / 腾讯云 COS / Google Cloud Storage 等）
- 短信/邮件/推送服务 SDK
- 监控 / APM / 错误上报 SDK（Sentry / Bugsnag / Rollbar / Datadog / NewRelic 等）

runtime 包全部是框架或纯本地处理：
| 包 | 用途 | 是否出网 |
|----|------|---------|
| `laravel/framework ^12.0` | 框架本身 | 否（所有外部服务驱动都是可选配置，默认走本地） |
| `laravel/sanctum ^4.0` | API token 认证 | 否（本地 DB 存 token） |
| `openspout/openspout 4.28.5` | Excel 导出 | 否 |
| `smalot/pdfparser ^2.14` | PDF 文本层解析 | 否 |

---

## 二、三类归档

### 🔴 强制外网（无法关闭，除非改架构）

**无。** 代码库中没有任何"硬编码外网地址且无法通过配置关闭"的出网点。所有出网都是配置驱动的。

### 🟡 可本地化（有配置项，改 env 或新增 provider 即可）

| 项目 | 当前配置 | 本地化方案 | 改动量级 |
|------|----------|-----------|---------|
| AI Provider HTTP 调用 | `base_url=https://api.deepseek.com` | 改 `DEEPSEEK_BASE_URL` 为内网自建兼容 OpenAI 协议的模型服务地址 | **配置级**（一行 env）。若内网模型 API 协议不同（非 chat-completions），需新增 Provider 子类继承 AbstractAiProvider，实现 buildPayload / extractText / extractUsage |
| ai.force_fake | 默认 `true` | 生产必须 `AI_FORCE_FAKE=false` | **配置级** |

### 🟢 已本地化（默认即不依赖外网）

| 项目 | 默认值 | 证据 |
|------|--------|------|
| 文件存储 | `filesystems.default=local`，业务代码硬编码 `Storage::disk('local')` | `StoreDocumentFileAction.php:216` `->delete()` 全链路引用 `disk('local')`；文件路径 `tenants/{tenant_id}/documents/{Y/m}/{uuid}.{ext}` 落在 `storage/app/private` |
| 队列 | `queue.default=database` | jobs 表在本地 DB |
| 缓存 | `cache.default=database` | cache 表在本地 DB |
| 邮件 | `mail.default=log`，写 storage/logs | 业务代码**无 Mail::to()、无 ->notify()**；`app/Notifications/` 目录不存在；`app/Mail/` 目录不存在 |
| 邀请码 | 纯 DB 写入 | `InvitationService::send()` 只建 TenantInvitation 行，不发短信/邮件/任何外呼 |
| 日志 | daily rolling file | `LOG_STACK=api` 写 `storage/logs/api.log`；slack/papertrail 需显式启用 |
| 调度任务 | 仅僵尸任务回收 + 导出临时文件清理 | `routes/console.php` L13-20，全部本地 DB / 文件操作 |
| 通知类 | User 模型 `use Notifiable` trait 但**从未调用** | Grep `->notify(` / `Notification::send` / `Mail::to` 在 app/ 下零匹配 |

---

## 三、OCR 返回结构专项

### 3.1 调用链

```
DocumentController::upload
  → DocumentService::upload
    → StoreDocumentFileAction::handleCreate()        [本地落盘，Storage::disk('local')]
    → DispatchParseTaskAction::execute()              [建 AiTask + 入队]
      → RunAiTaskJob::handle()                        [queue worker]
        → AiTaskService::run() → runOcrExtract()
          → PdfToImageConverter / ImageCompressor      [本地转图/压缩]
          → AiTaskDispatcher::providerFor('deepseek')  [解析 driver_class]
          → DeepSeekProvider::execute(AiRequest)       [AbstractAiProvider::execute]
            → Http::post(base_url + path, payload)     [唯一 HTTP 出网点]
```

### 3.2 图片传输方式

**base64 内联，不是 URL 引用。** `DeepSeekProvider::buildPayload()` 把图片拼成：
```json
{"type": "image_url", "image_url": {"url": "data:{mime};base64,{base64_data}"}}
```
AI 服务不需要回拉 URL，票面数据直接随 HTTP POST 体走——这意味着**如果 base_url 指向内网，票面永远不出内网边界**。

### 3.3 AI 返回的 OCR 结构化字段（`config/ai.php` prompts.ocr_extract.template）

```json
{
  "invoice_no": "string|null",
  "invoice_date": "YYYY-MM-DD|null",
  "amount": "number|null",
  "tax_amount": "number|null",
  "total_with_tax": "number|null",
  "tax_rate": "string|null 例 '6%'",
  "counterparty": "string|null",
  "item_name": "string|null",
  "confidence": "0.0~1.0",
  "is_invoice": "bool（仅非中国发票时返回）"
}
```

### 3.4 ⚠️ 无位置信息——圈定原文位置做不了

**当前架构完全没有坐标/边框/字符偏移信息。** 原因：

| 维度 | 说明 |
|------|------|
| OCR 实现方式 | 不是传统 OCR SDK（Tesseract/PaddleOCR），而是**多模态 LLM 的 Vision 能力**——LLM 看图片后用自然语言指令（prompt）从视觉里"读出"指定字段，返回的就是一段 JSON |
| Prompt 铁律 | prompts.ocr_extract.template 明确要求"只输出 JSON，不要输出任何解释"，字段列表里**没有任何 position / bbox / coordinates / offset** |
| AI Provider 基类 | `AbstractAiProvider::extractText()` 只取 `choices[0].message.content` 字符串；`DeepSeekProvider` 不做任何图像坐标解析 |
| AiResult DTO | `payload` 字段就是 AI 返回的 JSON，没有坐标相关列 |
| 全链路无中间件 | 没有任何坐标剥离逻辑——因为上游本来就没有 |

要让"圈定原文位置"功能成立，需要在以下二选一：
- **换传统 OCR 引擎**（架构级改动）：引入 PaddleOCR / Tesseract / EasyOCR 等返回 `[{text, confidence, bbox: [[x,y],[x,y],[x,y],[x,y]]}]` 结构的结果，然后改 StoreDocumentFileAction → 建独立 OCR 表存每个字段的 bbox → 前端用 SVG overlay 渲染
- **逼 LLM 返回坐标**：prompt 要求输出每个字段的 bbox + 参考坐标系（0~1 归一化），但 LLM 的坐标定位精度不可靠，实测价值有限

---

## 四、隔离档可行性结论

### 4.1 一句话结论

**隔离档可行，且改动量级极小（配置级 + 可选新增一个 Provider 子类）。唯一需要架构级审视的是"圈定原文位置"功能——当前架构根本不支持，与部署形态无关。**

### 4.2 隔离档成立需要做的事

| 编号 | 事项 | 改动量级 | 说明 |
|------|------|---------|------|
| ✅ 必须 | 关闭 force_fake | 配置级（AI_FORCE_FAKE=false） | 开箱默认 true 走 FakeProvider，生产必须关掉 |
| ✅ 必须 | base_url 指向内网 AI 服务 | 配置级（DEEPSEEK_BASE_URL=http://{内网地址}/v1） | 内网服务只要兼容 OpenAI chat-completions API 协议就零代码改动；若协议不同需新增 Provider 子类 |
| ⚠️ 可选 | 新增 Provider 子类 | 代码级（新文件） | 若内网模型走非 chat-completions 协议，继承 AbstractAiProvider 实现三个钩子即可，基类的 HTTP/错误映射/重试全复用 |
| ✅ 必须 | 确认内网模型支持 Vision | 配置级检查 | OCR 链路走 Vision（`capabilities.vision=true`），内网模型需支持多模态；`ai.models.*.*.capabilities` 是 per-model 配置可独立覆盖 |
| ⚠️ 注意 | PDF 转图和图片压缩 | 无额外改动但需确认内网环境 | Poppler pdftoppm/pdfinfo 走 `config/ai.pdf.*` env；GD/ImageMagick 扩展需安装 |

### 4.3 隔离档不需要做的事

- **文件存储**：已硬编码 local disk，数据天生不出内网
- **队列/缓存/数据库**：默认本地驱动，部署时配内网 MySQL 即可
- **短信/邮件/通知**：业务代码全链路没有任何外呼
- **监控/埋点/异常上报**：composer.json 里没有任何此类包
- **对象存储迁移**：业务代码不引用 s3 disk，不迁移就不会用到
- **composer install / npm install**：部署时离线装依赖即可，运行时零出网

### 4.4 遗留缺口（与部署形态无关）

| 项目 | 影响 | 说明 |
|------|------|------|
| OCR 无坐标信息 | "圈定原文位置"功能做不了 | 换传统 OCR 引擎是架构级改动，与隔离档无关——标准档也没有这个能力 |
| 模型辅助风险复核默认关闭 | 零影响 | `AI_RISK_MODEL_ENABLED=false` 默认关，隔离档无需启用 |
| ai.force_fake 默认 true | 部署时**必须显式关闭** | 生产部署 checklist 第一项 |

### 4.5 风险复核

| 维度 | 判断 |
|------|------|
| 票面数据是否出内网？ | ❌ 不出。图片 base64 内联传给内网模型；存储在本地 disk |
| AI 模型是否出内网？ | ❌ 不出。base_url 指向内网地址即可 |
| 是否存在静默出网调用（埋点/上报/心跳）？ | ❌ 不存在。composer.json 无监控 SDK，日志默认写文件 |
| 是否存在硬编码外网地址？ | ❌ 不存在。所有 URL 都是 env 驱动 |
| composer.json 里有没有 OCR SDK 偷偷出网？ | ❌ 没有。OCR 就是 LLM Vision，无独立 SDK |

---

## 五、补充审计（前端 / env 值 / 模型前提）

### 5.1 前端外链审计（saas-ai-pc）

#### 5.1.1 运行时外链扫描结论：**前端零外链**

| 检查点 | 位置 | 结果 | 证据 |
|--------|------|------|------|
| index.html 外链 | `saas-ai-pc/index.html` | 零 | 仅 `/favicon.svg` 和 `/src/main.ts`，全部相对路径 |
| vite.config | `vite.config.ts` | 零 | 无 CDN、无 unpkg、无 jsdelivr、无 importmap |
| 产物 dist/index.html | `dist/index.html` | 零 | 仅 `/assets/index-DzBive-2.js` 和 `/assets/index-VQuXXvHm.css`，纯相对路径 |
| public 目录 | `public/favicon.svg` | 零外链 | 单个 svg 文件 |
| src/ 运行时 `https?://` 匹配 | 全目录 grep | 全是注释 | `components.d.ts:7` 是注释里的 GitHub PR 链接，`http.ts:28` 是注释里的 fallback 说明；无实际 fetch/axios.get 远程资源 |
| Element Plus / Icons | `src/main.ts:3-14` | npm 本地引入 | `import 'element-plus/dist/index.css'` / `import * as ElementPlusIconsVue from '@element-plus/icons-vue'`，全部走 npm bundle |

#### 5.1.2 package.json 运行时依赖筛查

无任何运行时加载远程资源的包：
- **无地图 SDK**（高德/百度/腾讯地图等）
- **无图表云服务**（ECharts 云模板 / Chart.js CDN 等）——若后续加 ECharts 需确认是否走 npm 本地
- **无在线字体**（Google Fonts / Font Awesome CDN / iconfont CDN 等）
- **无埋点/监控 SDK**（Sentry/百度统计/神策/友盟等）

运行时依赖全集：
```
vue ^3.5.46 · vue-router ^5.6.0 · pinia ^4.1.0
element-plus ^2.14.9 · @element-plus/icons-vue ^2.3.2
@vitejs/plugin-vue ^6.0.11 · axios ^1.21.1
```

#### 5.1.3 断网环境前端能否完整加载

| 场景 | 能否加载 | 前提条件 |
|------|---------|---------|
| `npm install` 离线 + `vite build` 完成后的 dist | ✅ 完全可以 | 首次构建需要在线装依赖；构建产物零外链，丢到 nginx 静态目录即可 |
| `npm run dev`（Vite dev server） | ⚠️ 不可（构建时需要 npm 拉包） | dev server 必须在线；隔离档部署应走 `vite build` + nginx 静态 |

**本地化/自托管替换方案**（当前全部不需要，但以下变更需要关注）：
- 若后续引入 Google Fonts → 用 [google-webfonts-helper](https://gwfh.mranftl.com/fonts) 下载 woff2 到 `public/fonts/`
- 若后续引入 Font Awesome → npm 装 `@fortawesome/fontawesome-free`，不要用 CDN `<link>`
- 若后续引入 Sentry → 确认走 npm 包而非 CDN loader

### 5.2 实际 env 值审计

#### 5.2.1 三套 env 文件里 AI_FORCE_FAKE 的值

| 文件 | AI_FORCE_FAKE | DEEPSEEK_BASE_URL | DEEPSEEK_API_KEY |
|------|--------------|-------------------|-----------------|
| `.env`（本地开发实际值） | **`true`** L82 | `https://api.deepseek.com` L86 | `sk-...`（有真 key）L87 |
| `.env.testing`（测试） | **`true`** L83 | `https://api.deepseek.com` L87 | 空 L88 |
| `.env.example`（⚠️ 生产模板） | **完全没这两个变量** | **完全没这行** | **完全没这行** |
| `config/ai.php` fallback | `env('AI_FORCE_FAKE', true)` L9 | `env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com')` L31 | — |

#### 5.2.2 ⚠️ .env.example 的部署陷阱（严重）

`.env.example` 作为生产部署模板，**完全缺失以下关键 AI 配置行**：
```
AI_FORCE_FAKE=
AI_FAKE_MODE=
AI_HTTP_TIMEOUT=
AI_MAX_TOKENS=
DEEPSEEK_BASE_URL=
DEEPSEEK_API_KEY=
ALIYUN_OCR_BASE_URL=   ← 空值占位，说明曾计划过阿里云 OCR provider
ALIYUN_OCR_KEY=
```

后果：
1. 用 `.env.example` 新建生产环境时，**config/ai.php 的 `env('AI_FORCE_FAKE', true)` 兜底命中默认值 true** → **OCR 永远走 FakeProvider 返回假数据**，不调真实模型，部署上线后才发现"为什么识别结果全是 TEST-0001"
2. 没有 `DEEPSEEK_BASE_URL` / `DEEPSEEK_API_KEY` → 新部署者不知道 AI 配置在哪
3. `.env.example` 里 APP_DEBUG 默认 true、APP_ENV 默认 local（注释说"uncomment below"但实际默认是危险值）

**建议**（审计建议，不代表当前必须执行）：.env.example 补齐 AI 段 + 注释显式标生产必须 `AI_FORCE_FAKE=false` + `DEEPSEEK_BASE_URL` 指向内网 + `APP_ENV=production` + `APP_DEBUG=false`。

#### 5.2.3 其他假实现/debug 类开关的生产默认值

| 开关 | config 文件 | env 键 | fallback 默认 | 生产应设为 | 当前 .env 实际值 |
|------|-----------|--------|-------------|-----------|-----------------|
| ai.force_fake | `config/ai.php:9` | `AI_FORCE_FAKE` | **true** | **false** | true |
| ai.fake.mode | `config/ai.php:12` | `AI_FAKE_MODE` | `success` | N/A（force_fake=false 时不读） | success |
| ai.risk.model_enabled | `config/ai.php:177` | `AI_RISK_MODEL_ENABLED` | **false** | false（隔离档默认关闭模型风险复核） | 未设 |
| APP_DEBUG | `config/app.php:42` | `APP_DEBUG` | false | **false** | true |
| APP_ENV | `config/app.php` 通过 env 读 | `APP_ENV` | — | **production** | local |
| CACHE_STORE | `config/cache.php:18` | `CACHE_STORE` | database | redis 或 database | file |
| QUEUE_CONNECTION | `config/queue.php:16` | `QUEUE_CONNECTION` | database | database 或 redis | database |
| MAIL_MAILER | `config/mail.php:17` | `MAIL_MAILER` | log | smtp / log（隔离档选 log） | log |
| LOG_LEVEL | `config/logging.php` 多处 | `LOG_LEVEL` | debug | warning 或 info | debug |
| LOG_STACK | `config/logging.php:61` | `LOG_STACK` | api（daily 单 channel） | errorlog 或 api | single |

### 5.3 隔离档的模型前提

#### 5.3.1 OCR 请求完整 payload 结构

**HTTP 层**：`POST {base_url}/chat/completions`，兼容 OpenAI chat-completions 协议

**Request body**（`DeepSeekProvider::buildPayload`）：
```json
{
  "model": "{task_map 里的 model 名}",
  "messages": [
    {
      "role": "user",
      "content": [
        { "type": "image_url", "image_url": { "url": "data:{mime};base64,{base64_data}" } },
        { "type": "text", "text": "{prompt 模板原文}" }
      ]
    }
  ],
  "temperature": 0,
  "stream": false,
  "response_format": { "type": "json_object" },
  "max_tokens": 4096
}
```

**图片传输**：base64 内联在 multipart content 数组里（`type: image_url` + `data:{mime};base64,{data}`），**不是 URL 引用**，AI 服务不需要回拉，票面数据永远在请求体内。

**非 OCR 任务**（summary / risk_check / kb_query）：`images: []`，`content` 直接是字符串（prompt 模板 + 实际字段 JSON）。

#### 5.3.2 内网模型必须满足的能力矩阵

| 能力 | 来源 | 必须满足 | 说明 |
|------|------|---------|------|
| HTTP 协议兼容 | `AbstractAiProvider::execute()` | ✅ `POST {base_url}{path}` + Bearer token + JSON request/response | path 默认 `/chat/completions`，内网服务可配任意 path |
| Vision 多模态 | `config/ai.providers.deepseek.capabilities.vision=true` | ✅ 必须能解析 `data:image/jpeg;base64,...` 格式的 content | OCR / 原始知识文档上传链路需要；纯文本任务（summary / risk_check）不需要但走同 Provider 基类 |
| JSON 输出格式 | `DeepSeekProvider::buildPayload` L63 + prompt 铁律 | ✅ 必须遵循 `response_format: {type: "json_object"}` 或自行输出合法 JSON | 否则 `json_decode` 失败会被封装为 `['raw' => $text]`，空结果拦截会把所有正常返回判成 FAILED |
| max_tokens 参数 | `buildPayload` L67-70 + config `ai.providers.*.max_tokens` | ✅ 必须接受并遵守 | 预算从 config 或 env 读；OCR 链路有 finish_reason=length 时自动翻倍重试 |
| 图片尺寸能力 | `config/ai.providers.deepseek.capabilities` | ✅ 建议 ≥ 2048px 长边 + 支持 jpeg/png/pdf-to-image（PDF 转图是本地做的，AI 收到的是图） | 20MB 单文件限制发生在上传阶段；AI 收到的是压缩后的 ≤1600px / quality 75 的 jpeg |
| Token 计费字段 | `DeepSeekProvider::extractUsage` + `writeUsage` | ✅ 必须返回 `usage.prompt_tokens` + `usage.completion_tokens`（或兼容等价字段） | 否则 usage_records 里都是 0，但不会崩，只是客户计费不准 |
| finish_reason 字段 | `AbstractAiProvider::execute` L78 | ⚠️ 建议返回 | 缺失时 length 重试逻辑不触发，可能出现"正文截断但没重试"；不会崩 |

**注意**：capabilities 里的 `max_images=4` 和 `image_max_edge=1600` 是代码里自己校验的——Provider 层只在传入时 `assertCapabilities`，这些值完全由 config 驱动，内网模型无需主动适配这些数值，只要能接图就行。

#### 5.3.3 ⚠️ 返回格式硬假设清单

这是换模型后最容易踩坑的地方。按"崩不崩 vs 逻辑对不对"分三档：

##### 🔴 致命级——直接把正常结果判成 FAILED 或解析崩溃

| 硬假设 | 位置 | 代码 | 假设内容 | 后果 |
|--------|------|------|---------|------|
| OCR 空结果拦截（核心） | `AiTaskService.php:432-434` | `$hasInvoice = ! empty($result->payload['invoice_no']); $hasAmount = isset($result->payload['amount']) && is_numeric(...)` | **必须返回 key 名完全等于 `invoice_no` 且非空** 或 `amount` 且为数字 | 内网模型若返回 `invoiceNumber` / `total` / `price` 等其他 key → 所有正常结果被判定为"空结果"→ FAILED（error_code 50010） |
| 非发票判定 | `AiTaskService.php:440` | `($result->payload['is_invoice'] ?? null) === false` | 非中国发票时输出 `{"is_invoice": false}` | 缺失此 key 走不到 50009 分支，**会被 50010 判空** |
| risk_check flags | `AiTaskService.php:706` | `$rawFlags = $result->payload['flags'] ?? []` | 模型辅助风险检查必须返回 `flags` 数组 | 内网模型返回空或换 key → 零 flag 被静默跳过，不崩但功能无效 |
| voucher_summary summary | `AiTaskService.php:615` | `$summary = $result->payload['summary'] ?? null` | 凭证摘要生成必须返回 `summary` 字符串 | 返回空 → 静默跳过，不崩但功能无效 |

##### 🟡 软假设——字段写 null，不崩但数据不全

| 硬假设 | 位置 | 代码 |
|--------|------|------|
| invoice_date 正则 `^\d{4}-\d{2}-\d{2}$` | `SyncDocumentFromTaskAction.php:109` | 日期不是此格式 → 写 null（但 `InvoicePayloadBuilder::normalizeDate` 有多重兜底） |
| tax_rate 正则 `^([\d.]+)\s*%?$` | `SyncDocumentFromTaskAction.php:149` | "6%" 这种格式能解析，"税率6点" 这种中文描述 → 写 null |
| confidence 必须 is_numeric | `SyncDocumentFromTaskAction.php:161-162` | 返回 "0.9" 字符串能转，返回 "百分之九十" → 写 null |

##### 🟢 无假设——代码做了容错

| 项目 | 说明 |
|------|------|
| JSON 解析 | `AbstractAiProvider::stripFences` + `json_decode` 失败封装为 `['raw' => $text]`，不会抛异常 |
| 缺失 token 字段 | `extractUsage` 所有键都用 `?? 0` 兜底 |
| 缺失 request_id | `extractRequestId` 从响应头 x-request-id 或 body.id 取，缺失写 null |
| extractText | 直接取 `choices[0].message.content`，缺失写空串 |

#### 5.3.4 Prompt 契约（决定模型输出结构的源头）

OCR prompt（`config/ai.php:86-111`）硬编码要求：
```json
{
  "invoice_no": "...",
  "invoice_date": "YYYY-MM-DD",
  "amount": 100.00,
  "tax_amount": 6.00,
  "total_with_tax": 106.00,
  "tax_rate": "6%",
  "counterparty": "...",
  "item_name": "...",
  "confidence": 0.90,
  "is_invoice": false  // 仅非发票时返回
}
```

**换内网模型时的两条路**：
1. **零代码改动方案**：内网模型理解中文 prompt，直接输出上述 JSON 结构 → 完美兼容
2. **加一层 Schema 适配**：内网模型返回的字段名/结构不同 → 需要在 Provider 子类里 `extractText` 之后加一层 key map（`invoiceNumber → invoice_no`），属于**轻量代码级**改动（~30 行）

#### 5.3.5 兼容性汇总

| 内网模型接入难度 | 场景 | 改动 |
|----------------|------|------|
| **零改动** | 兼容 OpenAI chat-completions + 中文 prompt + Vision + JSON 输出 + 返回上述 key 名 | 仅改 env（`DEEPSEEK_BASE_URL=http://内网` + `AI_FORCE_FAKE=false`） |
| **轻量代码级**（< 100 行） | 协议兼容但返回 key 名不同 / 要加 Schema 转换层 | 新增 Provider 子类继承 AbstractAiProvider，在 extractText 或 extractUsage 里做映射 |
| **中等代码级**（< 300 行） | 协议不同（非 chat-completions，如自定义 HTTP / gRPC / 直接 SDK） | 新增 Provider 子类，buildPayload + extractText + extractUsage 三个钩子都重写，基类 HTTP 逻辑可能也要 override |
| **架构级** | 需要换传统 OCR SDK（要 bbox / 坐标信息） | 引入 SDK + 新建 OCR 表 + 改前端 overlay 渲染（但本审计场景隔离档不需要坐标功能） |

---

## 六、隔离档部署 Checklist（来自 v1+v2 审计汇总）

| # | 事项 | 改动量级 | 负责层 |
|---|------|---------|--------|
| 1 | `.env` 设置 `AI_FORCE_FAKE=false` | env | 运维 |
| 2 | `.env` 设置 `DEEPSEEK_BASE_URL=http://内网-ai-gateway/v1`（或自建 endpoint） | env | 运维 |
| 3 | `.env` 设置 `DEEPSEEK_API_KEY`（内网服务的 API key） | env | 运维 |
| 4 | `.env` 设置 `APP_ENV=production` + `APP_DEBUG=false` | env | 运维 |
| 5 | `.env` 设置 `LOG_LEVEL=warning` + `LOG_STACK=api` | env | 运维 |
| 6 | 确认内网模型支持 Vision + JSON 输出 + 上述 prompt key 契约 | 验证 | AI 方 |
| 7 | 若内网模型返回 key 名不同 → 新增 Provider 子类（~30-100 行） | 代码（可选） | 后端 |
| 8 | 后端 `.env.example` 补齐 AI_FORCE_FAKE / DEEPSEEK_BASE_URL / DEEPSEEK_API_KEY 模板行 | .env.example | 后端 |
| 9 | 前端 `npm install` + `vite build` 离线打包，产物丢 nginx 静态目录 | 运维 | 前端 |
| 10 | 后端 `composer install` 离线装 vendor（镜像或 vendor folder 预打包） | 运维 | 运维 |
| 11 | 确认 Poppler / GD 扩展安装（PDF 转图 + 图片压缩） | 运维 | 运维 |
