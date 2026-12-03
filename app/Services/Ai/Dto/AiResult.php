<?php

namespace App\Services\Ai\Dto;

/**
 * AI provider result DTO — final readonly.
 * Provider 调用结果：值对象，不可变。
 */
final readonly class AiResult
{
    /**
     * @param  array<string, mixed>  $payload  结构化输出（JSON 解析后的数组）
     */
    public function __construct(
        public string $content,
        public array $payload = [],
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?string $requestId = null,
        public int $latencyMs = 0,
        // Provider finish_reason（length / stop / tool_calls / content_filter / null）
        // 放在末尾+默认值，保证所有既有 new AiResult(...) 调用不被破坏。
        public ?string $finishReason = null,
        // v12: DeepSeek 缓存命中/未命中 token 采集（缺失时默认 0，兼容 fake 和不支持的 provider）
        // 语义：inputTokens = cacheHitTokens + cacheMissTokens
        public int $cacheHitTokens = 0,
        public int $cacheMissTokens = 0,
        // v12: 推理 token 数（deepseek-flash 等推理模型 completion_tokens 含 reasoning）
        public int $reasoningTokens = 0,
    ) {}

    /**
     * Sum input + output tokens.
     */
    public function totalTokens(): int
    {
        return $this->inputTokens + $this->outputTokens;
    }
}
