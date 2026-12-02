<?php

namespace App\Services\Actions\Ai;

use App\Models\AiTask;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Insert a new ai_tasks row, enforcing hard caps before creation.
 * 创建 AI 任务行——先过日配额硬闸再落库。
 *
 * Two-layer throttling / 双层节流:
 * ─────────────────────────────────────────────────────────────
 *   Per-minute rate = 节奏控制，排队，永不拒绝
 *     * 由 AllocateDispatchSlotAction + RunAiTaskJob::dispatch()->delay() 实现；
 *     * rate_per_minute 配置调到 60 以上时 interval 退化为 1 秒（实际上限仍是 60/分钟），
 *       这是有意的：亚秒精度的队列做不到，config/ai.php 有注释说明。
 *
 *   Daily limit = 总量硬闸，拒绝，ErrorCode::QUOTA_EXCEEDED (20002)
 *     * 在 create 阶段执行——超了直接 429 抛异常，任务根本不入库；
 *     * daily_task_limit 配 0 表示关闭日闸；但默认值必须是 2000，不是 0。
 * ─────────────────────────────────────────────────────────────
 *
 * Guard design / 守卫设计:
 * - tenant_id 必须从 $attrs['tenant_id'] 取，禁止从 request context 取，
 *   因为队列 Worker 里没有 HTTP request；
 * - tenant_id 缺失或 <= 0 时不拦（保持原有行为，避免误伤非多租户场景）。
 */
final class CreateAiTaskAction
{
    /**
     * @param  array<string, mixed>  $attrs  All columns except id/created_at/updated_at
     */
    public function execute(array $attrs): AiTask
    {
        // --- Daily hard cap: total AI tasks per tenant per day ---
        // 日配额硬闸：租户每日 AI 任务总量。
        $tenantId = (int) ($attrs['tenant_id'] ?? 0);
        if ($tenantId > 0) {
            $dailyLimit = (int) config('ai.daily_task_limit', 2000);
            if ($dailyLimit > 0) {
                $used = AiTask::query()
                    ->where('tenant_id', $tenantId)
                    ->where('created_at', '>=', now()->startOfDay())
                    ->count();
                if ($used >= $dailyLimit) {
                    throw new HttpException(
                        429,
                        "AI daily quota exceeded: this tenant is limited to {$dailyLimit} AI tasks per day.",
                        null, [], ErrorCode::QUOTA_EXCEEDED
                    );
                }
            }
        }

        return AiTask::create($attrs);
    }
}
