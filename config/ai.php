<?php

/**
 * AI task orchestration base config.
 * AI 任务调度底座配置——05b-2：多模型骨架 + PDF 转图 + 真实 Vision 接入。
 */
return [

    // fail-loud 默认：生产漏配 AI_FORCE_FAKE 时调用真实 Provider 会 401，
    // 部署当天就会被发现；fail-silent（兜底 true）会返回 TEST-0001 假数据蒙混过关。
    // 本地开发需要 fake 时在 .env 显式写 AI_FORCE_FAKE=true 即可覆盖。
    'force_fake' => env('AI_FORCE_FAKE', false),

    // ────────────────────────────────────────────────────────────────
    // 内网域名白名单（供 airgapped 通道识别"安全"host 用）
    // 逗号/空白分隔，多域名示例： 'llm.corp.local, 192.168.1.100'
    //
    // 关键约束：这里是 config 顶层值——**必须走 config() 读取，禁止在代码里直接用 env()**。
    // Laravel 执行 config:cache 后 env() 一律返回 null，白名单就会在生产上悄悄失效，
    // 导致 airgapped + 内网域名的租户被误判为公网并全部 FAILED。
    // ChannelGuard::privateHostWhitelist() 已按此约束实现。
    // ────────────────────────────────────────────────────────────────
    'private_hosts' => env('AI_PRIVATE_HOSTS', ''),

    'fake' => [
        'mode'          => env('AI_FAKE_MODE', 'success'),
        'input_tokens'  => 100,
        'output_tokens' => 50,
        // 05b-2b: 默认 payload 是合法发票 JSON（空结果拦截需要 invoice_no 或 amount）
        'payload' => env('AI_FAKE_PAYLOAD') ?: [
            'invoice_no'   => 'TEST-0001',
            'invoice_date' => '2026-11-01',
            'amount'       => 100.00,
            'tax_amount'   => 6.00,
            'tax_rate'     => '6%',
            'counterparty' => '测试供应商',
            'item_name'    => '计算机配件 USB-C 扩展坞',
            'confidence'   => 0.90,
        ],
    ],

    // ────────────────────────────────────────────────────────────────
    // channels — per-tenant AI 数据通道配置
    // 把 provider / allow_model_risk / label 按通道分组，TenantChannelResolver
    // 根据 tenant.ai_channel 查这里决定该租户的 AI 路由策略。
    //
    // 设计说明：
    //   - standard 与 domestic 暂指向同一 provider（deepseek），待接入第二家厂商后再区分；
    //   - airgapped 通过部署时把 DEEPSEEK_BASE_URL 指向内网实现，代码不做特殊分支；
    //   - airgapped 的 allow_model_risk=false：模型辅助风险复核会被跳过（只跑确定性规则）；
    //   - base_url / api_key / 模型名等密钥一律留 env/providers 段，禁止写进 tenants 表。
    // ────────────────────────────────────────────────────────────────
    'channels' => [
        'standard' => [
            'provider'          => 'deepseek',
            'allow_model_risk'  => true,
            'label'             => '云端标准通道',
        ],
        'domestic' => [
            // 默认 provider 仍走 deepseek（同为境内服务商，无出境合规问题），
            // 只有 ocr_extract 指向阿里云 OCR 专用模型。
            // qwen3.5-ocr 是 OCR 专用模型，不能承担 voucher_summary / risk_check / kb_query 这类文本任务——
            // 这些路由条目故意不覆盖，继续回落 task_map 默认值。
            'provider'          => 'deepseek',
            'allow_model_risk'  => true,
            'label'             => '境内专属通道',
            'routes'            => [
                'ocr_extract' => ['provider' => 'aliyun', 'model' => 'qwen3.5-ocr'],
            ],
        ],
        'airgapped' => [
            'provider'          => 'deepseek',
            'allow_model_risk'  => false,
            'label'             => '隔离通道（本地部署）',
        ],
    ],

    'providers' => [
        'aliyun' => [
            'driver_class' => \App\Services\Ai\Providers\AliyunOcrProvider::class,
            'base_url'     => env('ALIYUN_OCR_BASE_URL', 'https://cn-beijing.maas.qianwenaiapi.com/compatible-mode/v1'),
            'api_key'      => env('ALIYUN_OCR_API_KEY'),
            'path'         => '/chat/completions',
            'timeout'      => (int) env('AI_HTTP_TIMEOUT', 60),
            'max_tokens'   => 4096,
            'capabilities' => [
                'vision'         => true,
                'json_mode'      => false,
                'max_images'     => 1,
                'image_max_edge' => 1600,
                'image_quality'  => 75,
            ],
        ],
        'deepseek' => [
            'driver_class' => \App\Services\Ai\Providers\DeepSeekProvider::class,
            'base_url'     => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
            'api_key'      => env('DEEPSEEK_API_KEY'),
            'timeout'      => (int) env('AI_HTTP_TIMEOUT', 60),
            'path'         => '/chat/completions',
            // 预算：deepseek-flash 是推理模型，max_tokens 同时覆盖 reasoning + 正文；
            // 2048 实测会被 reasoning 烧满导致正文 0 字节；上调到 4096，支持 env 覆盖。
            'max_tokens'   => (int) env('AI_MAX_TOKENS', 4096),
            'capabilities' => [
                'vision'         => true,
                'json_mode'      => true,
                'max_images'     => 4,
                'image_max_edge' => 1600,
                'image_quality'  => 75,
            ],
        ],
    ],

    'models' => [
        'aliyun' => [
            'qwen3.5-ocr' => [
                // 阿里云百炼 qwen3.5-ocr（元/百万 token）——官方文档定价：
                //   输入（含图片理解）0.5 元/百万 token，输出 2.0 元/百万 token。
                //   writeUsage 按 ai.models.aliyun.qwen3.5-ocr.pricing 读价，不配就是 0，
                //   用量统计和成本面板会全部失真——这是强约束。
                'pricing'      => ['input' => 0.5, 'output' => 2.0],
                'capabilities' => ['vision' => true, 'max_images' => 1],
            ],
        ],
        'deepseek' => [
            'deepseek-flash' => [
                // Peak + cache miss upper bound.
                // Official 2 tiers (CNY per 1M tokens): input miss 1 / 2 (idle / peak),
                //   input hit 0.02 / 0.04, output 4 / 8. Off-peak = peak / 2.
                // Real bill is typically half or less; tiered pricing pending time-of-day
                //   and cache-hit token collection.
                // （中文注释）数值等于官方 peak + cache miss 上限价；官方输入未命中为空闲 1 / 高峰 2，输出为空闲 4 / 高峰 8，
                //   缓存命中输入为 0.02 / 0.04，所以真实账单约为该值的一半或更低；
                //   待接入时段判断与 cache-hit token 采集后再改成分档计价。
                // v12: input_hit = 高峰时段缓存命中上限价 0.04（空闲为一半 0.02）。
                'pricing'      => ['input' => 2.0,  'output' => 8.0, 'input_hit' => 0.04],
                'capabilities' => ['vision' => true, 'max_images' => 4],
            ],
            'deepseek-v4-pro' => [
                // Peak-hour + cache-miss upper bound (CNY per 1M tokens).
                // Official 2 tiers: input miss 4.5 / 9.0, output 13.5 / 27.0.
                //   Cache-hit input: 0.15 / 0.30. Off-peak = peak / 2.
                // No time-of-day nor cache-hit token collection yet — upper bound used as conservative estimate.
                // （中文注释）高峰时段 + 缓存未命中上限；官方四档：未命中输入 4.5 / 9.0、输出 13.5 / 27.0，
                //   命中输入 0.15 / 0.30；空闲时段为高峰一半。当前无时段判断与缓存命中采集，故取上限。
                // v12: input_hit = 高峰时段缓存命中上限价 0.30（空闲为一半 0.15）。
                'pricing'      => ['input' => 9.0,  'output' => 27.0, 'input_hit' => 0.30],
                'capabilities' => ['vision' => false],
            ],
        ],
    ],

    'task_map' => [
        'ocr_extract'     => ['provider' => 'deepseek', 'model' => 'deepseek-flash'],
        'voucher_summary' => ['provider' => 'deepseek', 'model' => 'deepseek-flash'],
        'risk_check'      => ['provider' => 'deepseek', 'model' => 'deepseek-flash'],
        'kb_query'        => ['provider' => 'deepseek', 'model' => 'deepseek-flash'],
        'kb_embedding'    => ['provider' => 'deepseek', 'model' => 'deepseek-flash'],
    ],

    'prompts' => [
        'ocr_extract' => ['version' => 'v5-20261209', 'template' => '你是一名票据信息提取助手。请从图片中提取以下字段，只输出 JSON，不要输出任何解释、不要输出 JSON 之外的文字。

字段定义：
- invoice_no：发票号码/单据编号，字符串，未识别填 null
- invoice_date：开票日期，格式 YYYY-MM-DD，未识别填 null
- amount：金额合计，纯数字，未识别填 null
- tax_amount：税额，纯数字，未识别填 null
- tax_rate：税率，如 "6%"、"13%"，未识别填 null
- counterparty：销售方/开票方名称，未识别填 null
- item_name：货物或应税劳务名称（取发票明细第一行），未识别填 null
- confidence：整体识别置信度，0 到 1 之间的小数
- total_with_tax：价税合计（小写金额），纯数字，未识别填 null
- evidence：证据片段，JSON 对象，key 为字段名、value 为从原图抄录的最小可辨识片段（标签 + 数值），如 {"amount":"价税合计(小写) ¥50.00"}。只对实际抽到值的字段输出，抽到 null 的字段不要出现。每段不超过 40 个字符，只抄该字段所在位置，不要把整段 OCR 文本粘进来。

铁律：
1. 不确定的字段一律填 null，绝对不要猜测、不要编造。
2. 数字只填纯数值，不带货币符号、不带千分位逗号。
3. 严格输出如下 JSON 结构，字段必须齐全：
{"invoice_no":null,"invoice_date":null,"amount":null,"tax_amount":null,
 "total_with_tax":null,"tax_rate":null,"counterparty":null,"item_name":null,"confidence":0.0,"evidence":{}}

4. 若开票日期区域被遮挡、模糊或无法辨认，invoice_date 必须填 null，严禁根据发票号码、票种版本、税率等旁证推断日期。
5. evidence 必须是图上真实存在的文字片段，严禁编造；严禁只写字段名（如 {"amount":"金额"} 视为无效）。某字段看不清就不给它 evidence。

硬约束（优先于以上所有提取指令）：
先判断这张图是否为中国境内开具的增值税发票（含电子发票）。若不是（例如境外收据、餐饮小票、银行回单、合同、行程单），只输出 {"is_invoice": false}，不要编造任何字段。只有在确认是中国发票时才输出其余字段；无法确认票号时 invoice_no 返回空字符串，禁止用订单号、店号、流水号充数。

本结果仅供会计人工复核参考，不构成财税或审计建议。'],
        'voucher_summary' => ['version' => 'v1-20261130', 'template' => '你是一名代理记账会计助手。请根据以下票据信息，为这张单据拟一条中文凭证摘要。

输入字段说明：
- counterparty：销售方名称（可能为空）
- item_name：货物或应税劳务名称（可能为空）
- amount：金额合计（可能为空）

要求：
1. 摘要长度 6-30 个汉字，不带标点结尾。
2. 格式为"{销售方} {事项} {金额}"三段，缺失的段直接省略，不要用"未知""不详"等词填充。
3. 不要判断收付方向，不要写"收""付""借""贷"等字样。
4. 不要编造输入里没有的信息。字段全空时输出空字符串。
5. 只输出 JSON：{"summary":"..."}，不要任何解释。

本结果仅供会计人工复核参考，不构成财税或审计建议。'],
        'risk_check'      => ['version' => 'v1-20261201', 'template' => '你是一名代理记账复核助手。根据给定的票据结构化字段，指出可能存在疑点的项。
只输出 JSON：{"flags":[{"rule_code":"...","severity":1,"matched_field":"...","matched_content":"..."}]}
铁律：
1. 最多 5 条，没有疑点就输出 {"flags":[]}，不要为了凑数编造
2. severity 只能 1 或 2，禁止输出 3
3. 只依据输入字段判断，禁止引用外部知识、禁止下税务合规结论、禁止解释推理过程
4. rule_code 用英文大写短码，以 MODEL_ 开头，不超过 40 字符
5. 字段缺失时不要猜测
本结果仅供会计人工复核参考，不构成财税或审计建议。'],
        'kb_query'        => ['version' => 'v1-20261201', 'template' => '你是财税知识库问答助手。规则：
1) 只能依据【资料】中的片段回答，禁止使用资料以外的知识，禁止编造数字、文号、税率、期限。
2) 若资料不足以支撑回答，必须返回 {"answer": null, "citations": [], "reason": "insufficient"}。
3) citations 只能填【资料】中片段的 chunk_id 整数，不得虚构 id。
4) answer 不超过 300 字，不使用"根据资料"以外的推测语气。
5) 只输出 JSON，不输出解释、不输出 markdown 代码块。
输出格式：{"answer": "字符串或 null", "citations": [chunk_id整数...], "confidence": 0.0到1.0}

你会收到一个 JSON，字段 question 是用户问题，chunks 是检索到的资料片段（每项含 chunk_id / title / content）。'],
        // 当前 provider（DeepSeek）未提供 embeddings 端点，本类型未启用；阶段二接入第三方 embedding 时再改。
        'kb_embedding'    => ['version' => 'v1', 'template' => 'KB_EMBEDDING_V1'],
    ],

    // 05b-2b: PDF 转图配置
    'pdf' => [
        'pdftoppm' => env('PDFTOPPM_PATH', 'D:/phpstudy_pro/Extensions/poppler/poppler-26.09.0/Library/bin/pdftoppm.exe'),
        'pdfinfo'  => env('PDFINFO_PATH',  'D:/phpstudy_pro/Extensions/poppler/poppler-26.09.0/Library/bin/pdfinfo.exe'),
        // 知识库 PDF 取文本层：pdftotext 能读「仅权限保护（无打开密码）」的 PDF，
        // 而 smalot/pdfparser 遇到任何加密字典都会拒绝，因此以 pdftotext 为首选。
        // 留空表示未配置——代码将回退到 smalot/pdfparser 兜底。
        // 生产部署必须在 .env 显式配置 PDFTOTEXT_PATH，否则所有 PDF 都走兜底解析器。
        'pdftotext' => env('PDFTOTEXT_PATH', ''),
        'dpi'      => 200,
        'max_pages'=> 1,
    ],

    // Per-tenant per-minute dispatch rate (节奏控制，排队不拒绝).
    // When > 60, interval degrades to 1 second — sub-second queue precision isn't possible.
    // 每分钟派发节奏：配到 60 以上时 interval 退化为 1 秒，亚秒精度队列做不到，这是有意的。
    'rate_per_minute'      => env('AI_RATE_PER_MINUTE', 60),
    'max_concurrency'      => env('AI_MAX_CONCURRENCY', 2),

    // Daily hard cap (总量硬闸). 0 = disable; default 2000.
    // 日配额硬闸：0 表示关闭；默认 2000。
    'daily_task_limit'     => env('AI_DAILY_TASK_LIMIT', 2000),
    // Backlog warning threshold (seconds beyond now() before logging a warning).
    // 排队超过此秒数时写 warning 日志。
    'backlog_warn_seconds' => env('AI_BACKLOG_WARN_SECONDS', 300),

    // 07b: 模型辅助风险复核（默认关闭，显式 with_model=true 才调用）
    'risk' => [
        'model_enabled'      => env('AI_RISK_MODEL_ENABLED', false),
        'model_max_severity' => 2, // 模型 flag 强制 clamp 到 1-2，绝不产生 severity=3
    ],
];
