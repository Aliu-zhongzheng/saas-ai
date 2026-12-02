<?php

namespace App\Services\Ai\Dto;

/**
 * AI provider request DTO — final readonly.
 * Provider 调用请求：值对象，不可变。
 */
final readonly class AiRequest
{
    /**
     * @param  array<string, mixed>  $snapshot  脱敏入参快照
     * @param  array<int, array{data:string, mime:string}>  $images  原始 base64，不带 data-url 前缀（前缀由各 Provider 拼）
     */
    public function __construct(
        public string $taskType,
        public string $model,
        public string $promptVersion,
        public string $prompt,
        public array $snapshot = [],
        public array $images = [],
        // 可选覆盖 Provider 默认 max_tokens（用于 length 重试时翻倍）
        public ?int $maxTokens = null,
    ) {}
}
