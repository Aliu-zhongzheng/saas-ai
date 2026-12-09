<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\TenantChannelEvent;
use App\Services\Ai\ChannelGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Switch a tenant's AI data channel — writes tenants 三列 + tenant_channel_events 审计行。
 * 切换租户 AI 数据通道——同时更新租户当前值与写一条变更历史。
 *
 * Usage:
 *   php artisan ai:channel:set {tenant_id} {channel} [--by=user_id] [--reason="..."]
 *
 * Channel values: standard / domestic / airgapped
 *   standard  = 云端标准通道（默认）
 *   domestic  = 境内专属通道
 *   airgapped = 隔离通道（本地部署，allow_model_risk=false）
 */
class SetTenantAiChannelCommand extends Command
{
    protected $signature = 'ai:channel:set
        {tenant : tenant_id}
        {channel : target channel — standard / domestic / airgapped}
        {--by= : operator user_id (users.id)}
        {--reason= : human-readable reason for this change}';

    protected $description = 'Switch a tenant AI channel — updates tenants + writes audit event';

    /** @var list<string> */
    private const VALID_CHANNELS = ['standard', 'domestic', 'airgapped'];

    public function handle(): int
    {
        $tenantId   = (int) $this->argument('tenant');
        $channel    = (string) $this->argument('channel');
        $changedBy  = $this->option('by') !== null ? (int) $this->option('by') : null;
        $reason     = $this->option('reason') !== null ? (string) $this->option('reason') : null;

        // 1) Validate channel
        if (! in_array($channel, self::VALID_CHANNELS, true)) {
            $this->error("Invalid channel '{$channel}'. Must be one of: " . implode(', ', self::VALID_CHANNELS));
            return self::FAILURE;
        }

        // 2) Load tenant
        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            $this->error("Tenant #{$tenantId} not found");
            return self::FAILURE;
        }

        // 3) Old channel value (may be null for tenants never explicitly set)
        // 现网租户迁移后默认值是 'standard'，但首次显式设置仍让 from 等于实际 current 值
        $oldChannel = (string) ($tenant->ai_channel ?? '');
        // 空字符串表示"从未显式设置"——from_channel 也记 null
        $fromChannel = $oldChannel === '' ? null : $oldChannel;

        if ($fromChannel === $channel) {
            $this->info("Tenant #{$tenantId} already on channel '{$channel}' — no-op");
            return self::SUCCESS;
        }

        // 3.5) Airgapped safety self-check — must pass before we touch the DB.
        // 顺序约束：值合法（步骤 1）→ 隔离档自检（这里）→ 写库（步骤 4）。
        // 若 base_url 解析到公网 host，直接拒绝，tenants 表和 tenant_channel_events 都不变。
        if ($channel === 'airgapped') {
            $guard = app(ChannelGuard::class);

            // 先直接拿 base_url 解析——我们即将写入 airgapped，所以
            // resolveBaseUrl('airgapped') 代表切换后的真实 provider 端点。
            // isPrivateBaseUrl 判错则立即 fail。
            try {
                $baseUrl = $guard->resolveBaseUrl('airgapped');
            } catch (\RuntimeException $e) {
                $this->error('Refusing to switch to airgapped: ' . $e->getMessage());
                return self::FAILURE;
            }

            if (! $guard->isPrivateBaseUrl($baseUrl)) {
                $host = (string) (parse_url($baseUrl, PHP_URL_HOST) ?? '(unknown)');
                $this->error(sprintf(
                    "Refusing to switch tenant #{$tenantId} to airgapped — provider base_url host '%s' resolves to a public domain.\n"
                    . "  Airgapped channel requires an internal / private base_url (localhost, 10/172.16/192.168/127, or a domain listed in AI_PRIVATE_HOSTS).\n"
                    . "  Database was NOT modified; tenant #{$tenantId} is still on '{$fromChannel}'.",
                    $host,
                ));
                return self::FAILURE;
            }
        }

        // 4) Atomic update + audit insert
        DB::transaction(function () use ($tenantId, $channel, $changedBy, $reason, $fromChannel) {
            Tenant::query()->where('id', $tenantId)->update([
                'ai_channel'            => $channel,
                'ai_channel_changed_at'  => now(),
                'ai_channel_changed_by' => $changedBy,
            ]);

            TenantChannelEvent::query()->create([
                'tenant_id'      => $tenantId,
                'from_channel'   => $fromChannel,
                'to_channel'     => $channel,
                'changed_by'     => $changedBy,
                'reason'         => $reason,
            ]);
        });

        $oldDisplay = $fromChannel === null ? '(unset)' : $fromChannel;
        $byDisplay  = $changedBy !== null ? "#{$changedBy}" : '(system)';

        $this->info("Tenant #{$tenantId} channel switched: {$oldDisplay} → {$channel} by {$byDisplay}"
            . ($reason ? " — reason: {$reason}" : ''));

        return self::SUCCESS;
    }
}
