<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\Dto\AiRequest;

/**
 * Aliyun Bailian qwen3.5-ocr chat-completions provider.
 * 阿里云百炼 qwen3.5-ocr Provider——只实现三个钩子：buildPayload / extractText / extractUsage。
 * HTTP 调用、错误映射、围栏剥离、capabilities 断言全部上移到 AbstractAiProvider 基类。
 *
 * 关键差异（与 DeepSeekProvider 的不同）：
 *   - 不写 response_format：qwen3.5-ocr 即使不传 response_format 也能按 prompt 返回 JSON，
 *     且强制加 response_format 反而会拒绝非 OCR 输出格式；capabilities.json_mode=false 就是这个意思。
 *   - usage 里没有 prompt_cache_hit_tokens / prompt_cache_miss_tokens / reasoning_tokens ——
 *     阿里云 OCR 模型不返回这些字段，extractUsage 里一律返回 0 即可。
 */
final class AliyunOcrProvider extends AbstractAiProvider
{
    /**
     * 兼容直接 new AliyunOcrProvider(config) 的调用（单元测试用）。
     */
    public function __construct(array $config)
    {
        parent::__construct($config);
    }

    public function name(): string
    {
        return 'aliyun';
    }

    /**
     * Build chat-completions payload for Aliyun qwen3.5-ocr.
     *
     * 无图 → content 为字符串
     * 有图 → content 为 multimodal array（image_url + text）
     *
     * 不传 response_format——json_mode=false 且阿里云 OCR 模型本身按 prompt 指令返回 JSON。
     */
    protected function buildPayload(AiRequest $request): array
    {
        if ($request->images === []) {
            $content = $request->prompt;
        } else {
            $parts = [];
            foreach ($request->images as $img) {
                $parts[] = [
                    'type'      => 'image_url',
                    'image_url' => ['url' => "data:{$img['mime']};base64,{$img['data']}"],
                ];
            }
            $parts[] = ['type' => 'text', 'text' => $request->prompt];
            $content = $parts;
        }

        $messages = [['role' => 'user', 'content' => $content]];

        $payload = [
            'model'       => $request->model,
            'messages'    => $messages,
            'temperature' => 0,
            'stream'      => false,
        ];

        // 不写 response_format——qwen3.5-ocr 模型自身按 prompt 返回 JSON。

        // max_tokens：优先使用 request 级覆盖（length 重试时翻倍），否则回退 provider config。
        $maxTokens = $request->maxTokens ?? (int) ($this->providerConfig['max_tokens'] ?? 0);
        if ($maxTokens > 0) {
            $payload['max_tokens'] = $maxTokens;
        }

        return $payload;
    }

    protected function extractText(array $body): string
    {
        return (string) ($body['choices'][0]['message']['content'] ?? '');
    }

    protected function extractUsage(array $body): array
    {
        $usage = $body['usage'] ?? [];

        // 阿里云返回 prompt_tokens / completion_tokens / prompt_tokens_details.image_tokens ——
        // 只有前两个参与成本计算；image_tokens 含在 prompt_tokens 里已计入总价。
        // cache_hit / cache_miss / reasoning 阿里云不返回，一律 0。
        return [
            'input'      => (int) ($usage['prompt_tokens'] ?? 0),
            'output'     => (int) ($usage['completion_tokens'] ?? 0),
            'cache_hit'  => 0,
            'cache_miss' => 0,
            'reasoning'  => 0,
        ];
    }
}
