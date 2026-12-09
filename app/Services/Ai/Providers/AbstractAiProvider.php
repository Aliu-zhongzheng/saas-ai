<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\Contracts\AiProviderInterface;
use App\Services\Ai\Dto\AiRequest;
use App\Services\Ai\Dto\AiResult;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Support\ErrorCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Base class for real HTTP AI providers.
 * 真实 HTTP Provider 基类——封装 token 认证、超时、HTTP 错误映射、围栏剥离、capabilities 断言。
 *
 * 子类只需实现三个钩子：
 *   - buildPayload(AiRequest): array      HTTP POST body
 *   - extractText(array body): string      原始文本（可能带 ```json 围栏）
 *   - extractUsage(array body): array{input:int, output:int}
 *
 * Provider 层不参与定价——价格由 writeUsage 按 ai.models.{provider}.{model}.pricing 读取。
 */
abstract class AbstractAiProvider implements AiProviderInterface
{
    /**
     * @param  array<string, mixed>  $providerConfig  完整 provider config（由 AiTaskDispatcher 注入 _provider 键标识 provider 名）
     */
    public function __construct(
        protected array $providerConfig,
    ) {}

    /** Build the HTTP POST body. */
    abstract protected function buildPayload(AiRequest $request): array;

    /** Extract raw content string from JSON response body. */
    abstract protected function extractText(array $body): string;

    /** Extract token counts from JSON response body. */
    /** @return array{input:int, output:int, cache_hit?:int, cache_miss?:int, reasoning?:int} */
    abstract protected function extractUsage(array $body): array;

    final public function execute(AiRequest $request): AiResult
    {
        $this->assertCapabilities($request);

        $payload = $this->buildPayload($request);
        $started = microtime(true);

        try {
            $response = Http::withToken((string) ($this->providerConfig['api_key'] ?? ''))
                ->timeout((int) ($this->providerConfig['timeout'] ?? 60))
                ->acceptJson()
                ->post(
                    rtrim((string) $this->providerConfig['base_url'], '/') . $this->providerConfig['path'],
                    $payload
                );
        } catch (ConnectionException $e) {
            throw new AiProviderException(
                'connection failed: ' . $e->getMessage(),
                retryable: true,
                timeout: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->mapHttpError($response);
        }

        $body  = $response->json() ?? [];
        $text  = $this->extractText($body);
        $usage = $this->extractUsage($body);

        // finish_reason 透传——Provider 层只做如实上报，不在这里做 length 重试或降级。
        // 编排层根据 finish_reason 分流 error_code 和决定是否重试。
        $finishReason = $body['choices'][0]['finish_reason'] ?? null;

        // JSON 解析：先剥围栏再 decode；失败按 05a 既有行为包装 raw 键
        $decoded = json_decode($this->stripFences($text), true);
        if (! is_array($decoded)) {
            $payloadResult = ['raw' => $text];
        } else {
            $payloadResult = $decoded;
        }

        $requestId = $this->extractRequestId($body, $response);
        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        return new AiResult(
            content: $text,
            payload: $payloadResult,
            inputTokens: $usage['input'],
            outputTokens: $usage['output'],
            requestId: $requestId,
            latencyMs: $latencyMs,
            finishReason: $finishReason,
            // v12: 缓存/推理 token 采集——缺失键一律取 0，兼容不支持的 provider（FakeProvider 无 extractUsage 走直写 AiResult，字段自然为 0）
            cacheHitTokens:  (int) ($usage['cache_hit']  ?? 0),
            cacheMissTokens: (int) ($usage['cache_miss'] ?? 0),
            reasoningTokens: (int) ($usage['reasoning']  ?? 0),
        );
    }

    /** Map failed HTTP response to AiProviderException with correct retryable/timeout flags. */
    protected function mapHttpError(Response $response): AiProviderException
    {
        $status = $response->status();
        // 只有限流和服务端故障值得退避重试；
        // 400/413/422 是请求本身有问题，重试三次还是同一个错，纯烧钱。
        $retryable = $status === 429 || $status >= 500;
        $bodyStr = $response->body();

        return new AiProviderException(
            "provider http {$status}: " . mb_substr($bodyStr, 0, 200),
            retryable: $retryable,
            timeout: false,
        );
    }

    /** Strip optional ```json ... ``` code fence. */
    protected function stripFences(string $text): string
    {
        $trimmed = trim($text);
        if (preg_match('/^```(?:json)?\s*(\{.*?\}|\[.*?\])\s*```$/s', $trimmed, $m)) {
            return $m[1];
        }
        return $trimmed;
    }

    /** Prefer x-request-id header, fall back to body.id. */
    protected function extractRequestId(array $body, Response $response): ?string
    {
        // 必须保留 !empty() 判断：header 返回空串时 ?? 不生效（这是 05a 修过的 bug）
        $header = $response->header('x-request-id');
        return ! empty($header) ? $header : ($body['id'] ?? null);
    }

    /**
     * 合并 provider 基线 capabilities 与 model 级 capabilities（model 优先覆盖）。
     * _provider 键由 AiTaskDispatcher 注入，标识当前 provider 名。
     */
    protected function effectiveCapabilities(AiRequest $request): array
    {
        $providerName = (string) ($this->providerConfig['_provider'] ?? '');
        $base  = (array) ($this->providerConfig['capabilities'] ?? []);

        // 安全读取 model 级 capabilities：先取 provider 顶层数组，再用字面量键取 model 段。
        // 不能直接 config("ai.models.{$provider}.{$model}.capabilities") ——
        // qwen3.5-ocr 这种含点的 model ID 会被 Laravel dot notation 当成层级分隔符。
        $providerModels = config("ai.models.{$providerName}", []);
        $modelCfg = is_array($providerModels) ? ($providerModels[$request->model] ?? []) : [];
        $model = is_array($modelCfg) ? ($modelCfg['capabilities'] ?? []) : [];

        return array_merge($base, (array) $model);
    }

    /** Assert provider+model has required capabilities for the request. */
    protected function assertCapabilities(AiRequest $request): void
    {
        if ($request->images === []) {
            return;
        }
        $caps = $this->effectiveCapabilities($request);
        if (empty($caps['vision'])) {
            throw new AiProviderException('provider does not support vision', retryable: false);
        }
        if (count($request->images) > (int) ($caps['max_images'] ?? 1)) {
            throw new AiProviderException('too many images for provider', retryable: false);
        }
    }
}
