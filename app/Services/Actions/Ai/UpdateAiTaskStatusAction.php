<?php

namespace App\Services\Actions\Ai;

use App\Models\AiTask;
use Illuminate\Support\Facades\DB;

/**
 * Atomic CAS status transition — prevents lost updates under concurrency.
 * 原子条件更新（CAS）：状态机迁移必须经过此 Action，先查后写被禁止。
 *
 * Returns false when the row's status has already been moved by another worker —
 * the caller MUST abort further actions in that case.
 */
final class UpdateAiTaskStatusAction
{
    /**
     * Execute CAS transition.
     *
     * @param  int  $taskId
     * @param  int  $fromStatus  expected current status
     * @param  int  $toStatus    target status
     * @param  array<string, mixed>  $attributes  extra columns to write alongside status
     */
    public function execute(int $taskId, int $fromStatus, int $toStatus, array $attributes = []): bool
    {
        $affected = AiTask::query()
            ->where('id', $taskId)
            ->where('status', $fromStatus)
            ->update(
                array_merge($attributes, [
                    'status'     => $toStatus,
                    'updated_at' => now(),
                ])
            );

        return $affected > 0;
    }
}
