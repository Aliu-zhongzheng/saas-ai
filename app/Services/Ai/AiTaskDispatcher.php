<?php

namespace App\Services\Ai;

use App\Services\Ai\Contracts\AiProviderInterface;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Providers\FakeProvider;
use App\Support\ErrorCode;

/**
 * Resolves task_map → provider/model and instantiates providers.
 * 调度器：查 task_map 决定 provider/model，实例化 Provider。
 *
 * 不做"按描述动态选模型"，只查表。
 * config('ai.force_fake') === true → 一律返回 FakeProvider。
 */
final class AiTaskDispatcher
{
    /**
     * Look up task_map for a given type.
     *
     * @return array{provider:string, model:string}
     * @throws AiProviderException  When no mapping exists for the type.
     */
    public function taskMap(string $type): array
    {
        $map = config('ai.task_map.' . $type);

        if (! is_array($map) || ! isset($map['provider'], $map['model'])) {
            throw new AiProviderException(
                "No ai.task_map entry for type '{$type}'",
                retryable: false,
                code: ErrorCode::AI_CONFIG_MISSING,
            );
        }

        return ['provider' => $map['provider'], 'model' => $map['model']];
    }

    /**
     * Resolve a provider instance.
     *
     * - force_fake === true → FakeProvider (params from ai.fake)
     * - otherwise → 读 driver_class 并 app() 容器解析
     *
     * @throws AiProviderException  Unknown provider or missing config.
     */
    public function providerFor(string $providerName): AiProviderInterface
    {
        if (config('ai.force_fake')) {
            $fakeConfig = (array) config('ai.fake', []);
            return new FakeProvider($fakeConfig);
        }

        $config = config('ai.providers.' . $providerName);
        if (! is_array($config)) {
            throw new AiProviderException(
                "Unknown provider '{$providerName}'",
                retryable: false,
                code: ErrorCode::AI_CONFIG_MISSING,
            );
        }

        $driverClass = (string) ($config['driver_class'] ?? '');
        if ($driverClass === '' || ! class_exists($driverClass)) {
            throw new AiProviderException(
                "Unknown provider driver_class '{$driverClass}' for '{$providerName}'",
                retryable: false,
                code: ErrorCode::AI_CONFIG_MISSING,
            );
        }

        // 注入 _provider 键，让 AbstractAiProvider::effectiveCapabilities 知道当前 provider 名
        $config['_provider'] = $providerName;
        return app($driverClass, ['config' => $config]);
    }
}
