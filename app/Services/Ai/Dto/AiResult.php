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
        // 新增：Provider finish_reason（length / stop / tool_calls / content_filter / null）
        // 放在末尾+默认值，保证所有既有 new AiResult(...) 调用不被破坏。
        public ?string $finishReason = null,
    ) {}

    /**
     * Sum input + output tokens.
     */
    public function totalTokens(): int
    {
        return $this->inputTokens + $this->outputTokens;
    }
}
