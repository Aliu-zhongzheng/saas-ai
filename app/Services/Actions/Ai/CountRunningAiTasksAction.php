<?php

namespace App\Services\Actions\Ai;

use App\Models\AiTask;

/**
 * Count RUNNING AI tasks for a given tenant.
 * 统计指定租户当前正在执行(RUNNING)的 AI 任务数——并发闸门专用。
 *
 * 仅查 status=2，不包含 QUEUED(1)——闸门只关心"已占用执行位"的任务数。
 */
final class CountRunningAiTasksAction
{
    /**
     * Execute count.
     *
     * @param  int  $tenantId
     * @return int  Number of RUNNING tasks (0..N).
     */
    public function execute(int $tenantId): int
    {
        return AiTask::query()
            ->where('tenant_id', $tenantId)
            ->where('status', AiTask::STATUS_RUNNING)
            ->count();
    }
}
