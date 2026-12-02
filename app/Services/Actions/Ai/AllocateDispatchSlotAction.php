<?php

namespace App\Services\Actions\Ai;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Allocate a dispatch slot for the next queued AI task of a tenant.
 * 为租户的下一个 AI 派发任务分配一个秒级时间槽。
 *
 * Design / 设计:
 * - 每分钟 rate 被翻译成"秒级间隔 interval = 60 / rate"；
 *   60/分钟 → 1 秒一个槽；30/分钟 → 2 秒一个槽。
 * - 同一租户同一秒只有一个任务能占到这个槽——用 Cache::add 原子抢占：
 *     file store → file lock；redis → SETNX；array → direct boolean。
 * - 不会拒绝——任务永远排到某个未来秒，最多向后看 1 小时（3600 秒）；
 *   找不到空位时退化为 now() + 3600，避免死循环。
 * - 超过 backlog_warn_seconds 的排队长度会写 warning 日志，方便运维监控。
 * - sync queue 驱动会忽略 delay 立即执行——生产必须用 redis / database。
 *
 * Why not RateLimiter?
 *   RateLimiter 是固定窗口/滑动窗口语义，边界会突发，和"排队到下一个空位"
 *   这条契约天然冲突；我们需要的是"每 interval 秒 1 个 token"的严格节奏。
 */
final class AllocateDispatchSlotAction
{
    public function execute(int $tenantId): CarbonInterface
    {
        $max = max(1, (int) config('ai.rate_per_minute', 60));
        $interval = max(1, intdiv(60, $max));   // 60/分钟 → 1 秒；30/分钟 → 2 秒
        $base = now()->getTimestamp();
        $ttl = 3600;

        for ($offset = 0; $offset < 3600; $offset += $interval) {
            $at = $base + $offset;
            if (Cache::add("ai:slot:{$tenantId}:{$at}", 1, $ttl)) {
                if ($at - $base >= (int) config('ai.backlog_warn_seconds', 300)) {
                    Log::warning('ai dispatch backlog high', [
                        'tenant_id' => $tenantId,
                        'backlog_seconds' => $at - $base,
                    ]);
                }
                return Carbon::createFromTimestamp($at);
            }
        }

        return Carbon::createFromTimestamp($base + 3600);
    }
}
