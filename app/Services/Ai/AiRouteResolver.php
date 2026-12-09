<?php

namespace App\Services\Ai;

use App\Services\Ai\Exceptions\AiProviderException;
use App\Support\ErrorCode;

/**
 * 全项目唯一的 provider/model 解析出口。
 *
 * 输入 tenant_id + task type，输出最终 provider/model 对。
 * 优先级：通道 routes 表（按类型覆盖）> 通道默认 provider + task_map 默认 model。
 *
 * 新代码不得再自行读 ai.task_map 拼路由——一律调这个类。
 * This is the single authoritative provider/model resolution point for the entire project.
 * All new code MUST go through here — do NOT read ai.task_map directly.
 */
final class AiRouteResolver
{
    public function __construct(
        private readonly TenantChannelResolver $channels,
        private readonly AiTaskDispatcher $dispatcher,
    ) {}

    /**
     * Resolve provider/model for a given tenant + task type.
     *
     * @return array{provider:string, model:string}
     * @throws AiProviderException  When type has no task_map entry, or routes entry is partial.
     */
    public function resolve(int $tenantId, string $type): array
    {
        // 1) 查 task_map 拿默认映射——顺便做 type 存在性校验
        $map = $this->dispatcher->taskMap($type);

        // 2) 租户通道解析（不存在/非法 → 回落 standard，行为不变）
        $cfg = $this->channels->resolve($tenantId);

        // 3) 查该类型在当前通道 routes 里有没有显式覆盖
        $routes = (array) ($cfg['routes'] ?? []);
        $route  = (array) ($routes[$type] ?? []);

        // 4) routes 命中 → 必须 provider/model 成对，否则硬报错
        if ($route !== []) {
            $hasProvider = array_key_exists('provider', $route);
            $hasModel    = array_key_exists('model',    $route);

            if ($hasProvider !== $hasModel) {
                throw new AiProviderException(
                    "channel routes entry for '{$type}' must have both provider and model, got partial: " . json_encode($route, JSON_UNESCAPED_UNICODE),
                    retryable: false,
                    code: ErrorCode::AI_CONFIG_MISSING,
                );
            }

            return [
                'provider' => (string) $route['provider'],
                'model'    => (string) $route['model'],
            ];
        }

        // 5) routes 未命中 → provider 回落通道默认值，model 回落 task_map
        return [
            'provider' => (string) $cfg['provider'],
            'model'    => (string) $map['model'],
        ];
    }
}
