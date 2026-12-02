<?php

namespace App\Services\Ai\Contracts;

use App\Services\Ai\Dto\AiRequest;
use App\Services\Ai\Dto\AiResult;

/**
 * AI provider contract — every provider (Fake / DeepSeek / Aliyun…) implements this.
 * Provider 抽象：所有实现类必须提供 name() + execute()。
 */
interface AiProviderInterface
{
    /**
     * Unique provider name — matches the key under config('ai.providers').
     */
    public function name(): string;

    /**
     * Execute an AI call and return a result, or throw AiProviderException.
     */
    public function execute(AiRequest $request): AiResult;
}
