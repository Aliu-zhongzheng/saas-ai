<?php

namespace App\Jobs;

use App\Models\AiTask;
use App\Models\Document;
use App\Services\Actions\Ai\SyncDocumentFromTaskAction;
use App\Services\Actions\Ai\UpdateAiTaskStatusAction;
use App\Services\Orchestration\Ai\AiTaskService;
use App\Support\ErrorCode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Very thin queue job — delegates entirely to AiTaskService::run().
 * 极薄队列 Job——所有逻辑都在 Service 里，Job 不直接碰数据库。
 *
 * retryable provider errors (retryable=true, retry_count<3) will bubble up
 * here and let the queue retry. Everything else is swallowed by Service::run().
 */
class RunAiTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> exponential-ish backoff */
    public array $backoff = [5, 15];

    public function __construct(
        public readonly int $taskId,
    ) {}

    public function handle(AiTaskService $service): void
    {
        // Resolve tenant_id from the task row — AiTask does NOT use BelongsToTenant,
        // so this find() is safe without any scope bypass.
        // 从任务行解析 tenant_id——AiTask 不挂 BelongsToTenant，find() 不受 scope 影响。
        $task = AiTask::query()->find($this->taskId);

        if (! $task) {
            return; // task row was cleaned up elsewhere — no need to blow up the queue.
        }

        // Inject tenant context into container so BelongsToTenant global scope
        // and creating-event auto-fill work inside the queue worker process.
        // 注入租户上下文到容器，让 BelongsToTenant 全局 scope 与 creating 自动填充
        // 在 queue worker 进程内正常生效。
        app()->instance('current_tenant_id', (int) $task->tenant_id);

        try {
            if (! $service->run($this->taskId)) {
                // Concurrency full — hand back to the queue instead of failing the task.
                // 并发已满——重新入队而不是让任务失败。
                $this->release(30);
            }
        } finally {
            // MANDATORY cleanup: long-running workers must not bleed tenant_id
            // into the next job picked from a DIFFERENT tenant.
            // 必须清理：长驻 worker 不能把当前租户的 tenant_id 泄露给下一个不同租户的任务。
            app()->forgetInstance('current_tenant_id');
        }
    }

    /**
     * Last-resort terminal transition: retries exhausted or the job crashed
     * before the Service could set a terminal status. Without this the row
     * stays QUEUED/RUNNING and permanently occupies ai_concurrency quota.
     * 兜底置终态：重试耗尽或 job 崩溃时，任务不能停在排队/执行中，
     * 否则会永久占用 ai_concurrency 配额。
     */
    public function failed(?\Throwable $e): void
    {
        $msg = $e ? mb_substr($e->getMessage(), 0, 255) : 'job failed: max attempts exceeded';
        $action = app(UpdateAiTaskStatusAction::class);
        $taskRow = AiTask::query()->find($this->taskId);

        foreach ([AiTask::STATUS_QUEUED, AiTask::STATUS_RUNNING] as $from) {
            $action->execute($this->taskId, $from, AiTask::STATUS_FAILED, [
                'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                'error_message' => $msg,
                'finished_at'   => now(),
            ]);
        }

        // 同步单据——仅 OCR 类任务打回 FAILED
        // voucher_summary / risk_check / kb_* 等任务是 OCR 后处理或独立链路，
        // 失败不应影响 documents.status——它们没有 PENDING/PARSING 语义。
        if ($taskRow && $taskRow->document_id && $taskRow->type === AiTask::TYPE_OCR_EXTRACT) {
            app(SyncDocumentFromTaskAction::class)->execute(
                (int) $taskRow->document_id,
                Document::STATUS_FAILED,
                [],
                '解析任务失败（重试耗尽）',
            );
        }
    }
}
