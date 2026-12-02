<?php

namespace App\Services\Actions\Ai;

use App\Jobs\RunAiTaskJob;
use App\Models\AiTask;
use App\Models\Document;
use Illuminate\Support\Facades\DB;

/**
 * Dispatch a voucher_summary AI task for a successfully parsed document.
 * 单据 OCR 成功后，为其派发凭证摘要生成 AI 任务。
 *
 * Idempotency (revised 2026-12-01):
 *   a)  Status guard relaxed to SUCCESS(3) or REVIEWED(5) — both are valid post-OCR states.
 *   b)  Idempotency is now based on the ACTUAL status of the existing summary_task_id:
 *       - QUEUED/RUNNING → return that task (true idempotency, someone is already working on it)
 *       - FAILED/TIMEOUT/CANCELED → allow re-dispatch with a suffixed idempotency_key
 *       - SUCCESS AND summary is non-empty → return that task (already produced useful output)
 *       - SUCCESS but summary is null/empty → allow re-dispatch (prior run produced nothing useful)
 *   c)  Re-dispatches use doc:{id}:summary:r{n} where n = count of existing voucher_summary tasks
 *       for this document. First dispatch uses plain doc:{id}:summary to avoid historical breakage.
 *
 * Failure to create/dispatch is silently swallowed — voucher summary is best-effort,
 * it must never block or roll back the OCR parse result.
 *
 * This Action owns AiTask insertion + queue dispatch + summary_task_id backfill.
 * Service (AiTaskService) owns the decision WHEN to call it (right after OCR syncDocument returns true).
 */
final class DispatchSummaryTaskAction
{
    /**
     * Dispatch a voucher_summary task for the given document.
     * 为指定单据派发 voucher_summary 任务。
     *
     * @return AiTask|null  The newly created or already-active task, or null when rejected
     *                      (document not in [SUCCESS, REVIEWED] status, or queue dispatch failed)
     */
    public function execute(int $documentId): ?AiTask
    {
        // 1) Load document — BelongsToTenant global scope applies.
        $doc = Document::query()->find($documentId);
        if (! $doc instanceof Document) {
            return null;
        }

        // 2) Guard: must be SUCCESS(3) or REVIEWED(5) — both valid post-OCR states.
        //    REVIEWED means a human has already approved the parse result; summary is still useful.
        if (! in_array((int) $doc->status, [Document::STATUS_SUCCESS, Document::STATUS_REVIEWED], true)) {
            return null;
        }

        // 3) Idempotency by actual task status — not by mere presence of summary_task_id.
        //    If a previous task is still QUEUED/RUNNING, we return it (true idempotency).
        //    If it's FAILED/TIMEOUT/CANCELED or SUCCESS-with-empty-summary, we proceed to re-dispatch.
        if (! empty($doc->summary_task_id)) {
            $existing = AiTask::query()->find($doc->summary_task_id);
            if ($existing instanceof AiTask) {
                $st = (int) $existing->status;

                // Case A: someone is already working on it — return as-is.
                if (in_array($st, [AiTask::STATUS_QUEUED, AiTask::STATUS_RUNNING], true)) {
                    return $existing;
                }

                // Case B: SUCCESS with a non-empty summary — useful result exists, don't re-run.
                if ($st === AiTask::STATUS_SUCCESS && ! empty($doc->summary)) {
                    return $existing;
                }

                // Case C: FAILED / TIMEOUT / CANCELED / SUCCESS-but-empty-summary → fall through to re-dispatch.
                // The old summary_task_id will be overwritten with the new task's id below.
            }
        }

        // 4) Count existing voucher_summary tasks for this document — used to build suffixed idempotency_key.
        //    First dispatch (count=0) uses plain doc:{id}:summary; re-dispatches use doc:{id}:summary:r{N}.
        $existingSummaryCount = (int) AiTask::query()
            ->where('document_id', $doc->id)
            ->where('type', AiTask::TYPE_VOUCHER_SUMMARY)
            ->count();

        // 5) Resolve provider/model from ai.task_map.voucher_summary.
        $taskMap = (array) config('ai.task_map.voucher_summary', []);
        $provider = $taskMap['provider'] ?? 'deepseek';
        $model    = $taskMap['model'] ?? 'deepseek-flash';
        $promptVersion = (string) (config('ai.prompts.voucher_summary.version') ?? 'v1');

        // 6) Snapshot: carry the parsed fields the AI will use to draft the summary.
        $snapshot = [
            'counterparty' => $doc->counterparty,
            'item_name'    => $doc->item_name,
            'amount'       => $doc->amount,
        ];

        // 7) Idempotency key — first dispatch: doc:{id}:summary; re-dispatches: doc:{id}:summary:r{N}.
        //    This avoids UNIQUE constraint collisions when a prior task failed and we re-dispatch.
        if ($existingSummaryCount === 0) {
            $rawKey = "doc:{$doc->id}:summary";
        } else {
            $rawKey = "doc:{$doc->id}:summary:r{$existingSummaryCount}";
        }
        $h = substr(hash('sha256', "{$doc->tenant_id}:{$rawKey}"), 0, 32);
        $idempotencyKey = sprintf('%s-%s-%s-%s-%s',
            substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4),
            substr($h, 16, 4), substr($h, 20, 12));

        // 7.1) Pre-check — another worker may have beaten us to it with the same suffixed key.
        $keyCheck = AiTask::query()
            ->where('tenant_id', $doc->tenant_id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($keyCheck instanceof AiTask) {
            return $keyCheck;
        }

        // 8) Build payload — all fields explicit per CreateAiTaskAction convention.
        $payload = [
            'tenant_id'        => $doc->tenant_id,
            'client_id'        => $doc->client_id,
            'document_id'      => $doc->id,
            'type'             => AiTask::TYPE_VOUCHER_SUMMARY,
            'provider'         => $provider,
            'model'            => $model,
            'status'           => AiTask::STATUS_QUEUED,
            'priority'         => 0,
            'prompt_version'   => $promptVersion,
            'input_snapshot'   => $snapshot,
            'retry_count'      => 0,
            'idempotency_key'  => $idempotencyKey,
            'requested_by'     => $doc->uploaded_by,
            'queued_at'        => now(),
        ];

        // 9) Insert — use CreateAiTaskAction to keep consistency.
        try {
            $task = app(CreateAiTaskAction::class)->execute($payload);
        } catch (\Throwable $e) {
            // Best-effort — don't let this break the OCR success flow.
            return null;
        }

        // 10) enqueue — 排队节奏由 AllocateDispatchSlotAction 管控。
        try {
            app(\App\Services\Orchestration\Ai\AiTaskService::class)->enqueue($task);
        } catch (\Throwable) {
            // Queue dispatch failed — task row stays QUEUED but never gets picked up.
            // Acceptable: operator can manually retry or we can add a reap later.
        }

        // 11) Backfill summary_task_id on documents — overwrite any prior failed task pointer.
        DB::table('documents')
            ->where('id', $doc->id)
            ->update([
                'summary_task_id' => $task->id,
                'updated_at'      => now(),
            ]);

        return $task;
    }
}
