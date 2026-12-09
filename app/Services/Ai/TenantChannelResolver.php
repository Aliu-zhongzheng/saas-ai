<?php

namespace App\Services\Ai;

use App\Models\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Resolve per-tenant AI channel and its provider configuration.
 * 租户 AI 通道解析器：输入 tenant_id，输出该租户的 channel 与对应 provider 配置。
 *
 * 回退策略（fail-safe）：
 *   租户不存在 / ai_channel 为空 / ai_channel 非法 → 一律回落 standard，不抛异常。
 *   保证队列表、cron 脚本等无人值守调用不因租户异常而崩溃。
 */
final class TenantChannelResolver
{
    /** 默认通道（回退目标）。 */
    public const DEFAULT_CHANNEL = 'standard';

    /** @var list<string> 所有合法通道名。 */
    public const VALID_CHANNELS = ['standard', 'domestic', 'airgapped'];

    /**
     * Resolve channel config for a given tenant.
     *
     * @return array{channel:string, provider:string, allow_model_risk:bool, label:string, routes:array<string, array{provider:string, model:string}>}
     */
    public function resolve(int $tenantId): array
    {
        $channel = self::DEFAULT_CHANNEL;
        $reason  = null;

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant instanceof Tenant) {
            $candidate = (string) ($tenant->ai_channel ?? '');
            if ($candidate !== '' && in_array($candidate, self::VALID_CHANNELS, true)) {
                $channel = $candidate;
            } elseif ($candidate !== '') {
                $reason = "invalid ai_channel '{$candidate}' for tenant {$tenantId}, fallback to standard";
            }
        } else {
            $reason = "tenant {$tenantId} not found, fallback to standard";
        }

        if ($reason !== null) {
            // info 级别：正常回退，不告警；只给运维留一条可追踪的痕迹
            Log::info('TenantChannelResolver fallback', [
                'tenant_id' => $tenantId,
                'reason'    => $reason,
            ]);
        }

        return $this->channelConfig($channel);
    }

    /**
     * Resolve directly from a tenant row (already loaded).
     * 已加载租户行时直接解析——省一次 DB 查询。
     *
     * @return array{channel:string, provider:string, allow_model_risk:bool, label:string, routes:array<string, array{provider:string, model:string}>}
     */
    public function resolveFromTenant(Tenant $tenant): array
    {
        $channel = (string) ($tenant->ai_channel ?? '');
        if ($channel === '' || ! in_array($channel, self::VALID_CHANNELS, true)) {
            $channel = self::DEFAULT_CHANNEL;
        }

        return $this->channelConfig($channel);
    }

    /**
     * Raw config read for a known-valid channel name.
     *
     * @return array{channel:string, provider:string, allow_model_risk:bool, label:string, routes:array<string, array{provider:string, model:string}>}
     */
    public function channelConfig(string $channel): array
    {
        $cfg = (array) config("ai.channels.{$channel}", []);

        // fail-closed on allow_model_risk: airgapped 配置段缺失时默认为 false，
        // 其余通道默认为 true。理由：宁可少跑一次模型复核，
        // 也不能在隔离通道（本地部署）下偷偷调了云端模型而不自知。
        // Fail-closed: when channels.<channel>.allow_model_risk is missing,
        // airgapped defaults to false (never call cloud model unintentionally on an isolated channel),
        // everything else defaults to true.
        $allowModelRisk = (bool) ($cfg['allow_model_risk'] ?? ($channel !== 'airgapped'));

        // routes 是可选的"按任务类型覆盖 provider/model"的路由表——
        // domestic 通道用它把 ocr_extract 单独指向阿里云 OCR 模型；
        // standard / airgapped 不配就是空数组，全部回落 task_map 默认值。
        $routes = (array) ($cfg['routes'] ?? []);

        return [
            'channel'          => $channel,
            'provider'         => (string) ($cfg['provider'] ?? 'deepseek'),
            'allow_model_risk' => $allowModelRisk,
            'label'            => (string) ($cfg['label'] ?? $channel),
            'routes'           => $routes,
        ];
    }
}
