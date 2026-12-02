<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\Contracts\AiProviderInterface;
use App\Services\Ai\Dto\AiRequest;
use App\Services\Ai\Dto\AiResult;
use App\Services\Ai\Exceptions\AiProviderException;

/**
 * In-memory fake provider — used by tests (HTTP::fake + AI_FORCE_FAKE=true).
 * 内存假 Provider——测试期强制启用，不发真实 HTTP。
 *
 * Modes:
 *   - success        → AiResult {ok:true} 或自定义 payload（config ai.fake.payload）
 *   - fail_retryable → AiProviderException retryable=true
 *   - fail_fatal     → AiProviderException retryable=false
 *   - timeout        → AiProviderException timeout=true, retryable=true
 *   - length_empty   → AiResult finishReason=length, payload=[], content=''
 *                      模拟推理预算耗尽导致正文为空的真实场景（用于空结果分支测试）
 */
final class FakeProvider implements AiProviderInterface
{
    /**
     * @param  array<string, mixed>  $fakeConfig  ai.fake 段完整配置
     */
    public function __construct(
        private readonly array $fakeConfig = [],
    ) {}

    public function name(): string
    {
        return 'fake';
    }

    public function execute(AiRequest $request): AiResult
    {
        $start = microtime(true);
        $mode = (string) ($this->fakeConfig['mode'] ?? 'success');
        $inputTokens  = (int) ($this->fakeConfig['input_tokens'] ?? 100);
        $outputTokens = (int) ($this->fakeConfig['output_tokens'] ?? 50);

        return match ($mode) {
            'fail_retryable' => throw new AiProviderException(
                'fake retryable failure',
                retryable: true,
            ),
            'fail_fatal' => throw new AiProviderException(
                'fake fatal failure',
                retryable: false,
            ),
            'timeout' => throw new AiProviderException(
                'fake timeout',
                retryable: true,
                timeout: true,
            ),
            // 模拟 finish_reason=length 但正文空的截断场景
            'length_empty' => new AiResult(
                content: '',
                payload: [],
                inputTokens: 1500,
                outputTokens: 2048,
                requestId: 'fake-length-' . uniqid('', true),
                latencyMs: 1800,
                finishReason: 'length',
            ),
            default => $this->successResult($start, $inputTokens, $outputTokens),
        };
    }

    private function successResult(float $start, int $inputTokens, int $outputTokens): AiResult
    {
        // 自定义 payload（测试用）
        $payload = $this->fakeConfig['payload'] ?? ['ok' => true];
        $content = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return new AiResult(
            content: $content,
            payload: $payload,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            requestId: 'fake-' . uniqid('', true),
            latencyMs: (int) round((microtime(true) - $start) * 1000),
        );
    }
}
