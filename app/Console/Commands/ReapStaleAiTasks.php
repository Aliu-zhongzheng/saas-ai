<?php

namespace App\Console\Commands;

use App\Models\AiTask;
use App\Models\Document;
use App\Services\Actions\Ai\SyncDocumentFromTaskAction;
use App\Support\ErrorCode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reap stale RUNNING AI tasks whose worker process died without setting a terminal state.
 * 僵尸任务回收：RUNNING 超过 N 分钟且 worker 已死掉的任务，强制置 TIMEOUT。
 *
 * 只回收 RUNNING——QUEUED 是合法排队态，绝对不能碰。
 *
 * 本批新增：两步式——先取 id 列表，再逐条 CAS update（因为要逐条同步单据）。
 */
class ReapStaleAiTasks extends Command
{
    protected $signature = 'ai:tasks:reap {--minutes=15}';

    protected $description = 'Mark RUNNING tasks whose worker died as TIMEOUT';

    public function handle(): int
    {
        $cutoff = now()->subMinutes((int) $this->option('minutes'));

        // 第一步：取 id 列表（符合条件的 RUNNING + 超时的）
        $staleIds = AiTask::query()
            ->where('status', AiTask::STATUS_RUNNING)
            ->where('started_at', '<', $cutoff)
            ->pluck('id')
            ->all();

        if ($staleIds === []) {
            $this->info('no stale running tasks');
            return self::SUCCESS;
        }

        // 第二步：逐条 CAS update（再带 status=RUNNING 条件防并发）+ 同步单据
        $affected = 0;
        $docSync = app(SyncDocumentFromTaskAction::class);

        foreach ($staleIds as $id) {
            $task = AiTask::query()->find($id);
            if (! $task || (int) $task->status !== AiTask::STATUS_RUNNING) {
                continue; // 并发下已被其他 worker 处理
            }

            // CAS: 先 UPDATE 再检查影响行数，避免竞态
            $updated = DB::table('ai_tasks')
                ->where('id', $id)
                ->where('status', AiTask::STATUS_RUNNING)
                ->where('started_at', '<', $cutoff)
                ->update([
                    'status'        => AiTask::STATUS_TIMEOUT,
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => 'Task abandoned: worker died or timed out at queue level',
                    'finished_at'   => now(),
                    'updated_at'    => now(),
                ]);

            if ($updated > 0) {
                $affected++;
                // 同步单据：有 document_id → FAILED + 超时说明
                if ($task->document_id) {
                    $docSync->execute(
                        (int) $task->document_id,
                        Document::STATUS_FAILED,
                        [],
                        '解析超时（worker 中断）',
                    );
                }
            }
        }

        $this->info("reaped {$affected} stale running task(s)");

        return self::SUCCESS;
    }
}
