<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\Dto\AiRequest;

/**
 * DeepSeek chat-completions provider — extends AbstractAiProvider.
 * 只实现三个钩子：buildPayload / extractText / extractUsage。
 * HTTP 调用、错误映射、围栏剥离、capabilities 断言全部上移到基类。
 */
final class DeepSeekProvider extends AbstractAiProvider
{
    /**
     * 兼容直接 new DeepSeekProvider(config) 的调用（BLOCK 11-13 测试用）。
     */
    public function __construct(array $config)
    {
        parent::__construct($config);
    }

    public function name(): string
    {
        return 'deepseek';
    }

    /**
     * Build chat-completions payload.
     *
     * 无图 → content 为字符串（与 05a 完全一致，不许变）
     * 有图 → content 为 multimodal array
     *
     * json_mode=true 时加 response_format。
     */
    protected function buildPayload(AiRequest $request): array
    {
        $caps = (array) ($this->providerConfig['capabilities'] ?? []);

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

        if (! empty($caps['json_mode'])) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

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
        $details = $usage['completion_tokens_details'] ?? [];

        return [
            'input'      => (int) ($usage['prompt_tokens'] ?? 0),
            'output'     => (int) ($usage['completion_tokens'] ?? 0),
            // v12: DeepSeek prompt caching — 缺失时一律 0（fake / 不支持缓存的 provider）
            'cache_hit'  => (int) ($usage['prompt_cache_hit_tokens'] ?? 0),
            'cache_miss' => (int) ($usage['prompt_cache_miss_tokens'] ?? 0),
            // v12: 推理阶段 token（仅推理模型如 deepseek-flash 有值）
            'reasoning'  => (int) ($details['reasoning_tokens'] ?? 0),
        ];
    }
}
