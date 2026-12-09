<?php

namespace App\Services\Actions\Document;

use App\Jobs\RunAiTaskJob;
use App\Models\AiTask;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 单据解析任务派发——查失败次数、建任务、dispatch 队列。
 *
 * 触发时机：
 *   - DocumentService::upload 新单据入库后（自动触发）
 *   - 用户调 reparse 接口手动重试
 */
final class DispatchParseTaskAction
{
    /**
     * @return AiTask|null  新建的任务；返回 null 表示拒绝触发（状态不符 / 失败超限 / 非 JPG）
     */
    public function execute(Document $document): ?AiTask
    {
        // 1) 状态守卫：只有 PENDING 能自动触发；reparse 接口由 Service 层自己判断
        if ((int) $document->status !== Document::STATUS_PENDING) {
            // 自动触发场景：非 PENDING 不触发（已在解析中 / 已成功 / 已失败待人工 / 已复核）
            return null;
        }

        // 2) 不再拒绝 PDF——PDF 走正常链路：run() 里 PdfToImageConverter 转图后交给 provider

        // 3) 绝对路径
        $mime = (string) ($document->mime_type ?? '');
        $absolutePath = Storage::disk('local')->path($document->file_path);
        $mimeType = file_exists($absolutePath) ? (mime_content_type($absolutePath) ?: $mime) : $mime;

        // 4) 查历史失败次数
        $failCount = AiTask::query()
            ->where('document_id', $document->id)
            ->whereIn('status', [
                AiTask::STATUS_FAILED,
                AiTask::STATUS_TIMEOUT,
                AiTask::STATUS_CANCELED,
            ])
            ->count();

        // 5) 失败 >= 3 拒绝
        if ($failCount >= 3) {
            Log::warning('dispatch parse rejected: failure limit reached', [
                'document_id' => $document->id,
                'fail_count' => $failCount,
            ]);
            return null;
        }

        // 6) 幂等键每次不同：避免与历史 task 幂等命中
        $attempt = $failCount + 1;
        $idempotencyKey = "doc:{$document->id}:attempt:{$attempt}";

        // 7) create task — 直接用 CreateAiTaskAction，不绕 Dispatcher
        /** @var \App\Services\Actions\Ai\CreateAiTaskAction $createAction */
        $createAction = app(\App\Services\Actions\Ai\CreateAiTaskAction::class);

        // 查 provider/model 映射（全项目唯一出口）
        ['provider' => $provider, 'model' => $model] = app(\App\Services\Ai\AiRouteResolver::class)
            ->resolve((int) $document->tenant_id, AiTask::TYPE_OCR_EXTRACT);
        $promptVersion = (string) (config("ai.prompts.ocr_extract.version") ?? 'v1');

        // 幂等键 hash
        $h = substr(hash('sha256', "{$document->tenant_id}:{$idempotencyKey}"), 0, 32);
        $key = sprintf('%s-%s-%s-%s-%s',
            substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4),
            substr($h, 16, 4), substr($h, 20, 12));

        // 先查重——同一 attempt 已存在则直接返回
        $existing = AiTask::query()
            ->where('tenant_id', $document->tenant_id)
            ->where('idempotency_key', $key)
            ->first();
        if ($existing instanceof AiTask) {
            return $existing;
        }

        $payload = [
            'tenant_id'        => $document->tenant_id,
            'client_id'        => $document->client_id,
            'document_id'      => $document->id,
            'type'             => AiTask::TYPE_OCR_EXTRACT,
            'provider'         => $provider,
            'model'            => $model,
            'status'           => AiTask::STATUS_QUEUED,
            'priority'         => 0,
            'prompt_version'   => $promptVersion,
            'input_snapshot'   => [
                'source_path' => $absolutePath,
                'mime'        => $mimeType,
                'file_name'   => $document->file_name,
                // run() 读 image_paths——与 source_path 保持一致
                'image_paths' => [$absolutePath],
            ],
            'retry_count'      => 0,
            'idempotency_key'  => $key,
            'requested_by'     => $document->uploaded_by,
            'queued_at'        => now(),
        ];

        try {
            $task = $createAction->execute($payload);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Daily quota hard-cap — 429 + QUOTA_EXCEEDED (20002)
            // Must NOT be swallowed: caller (DocumentController / DocumentService) decides how to surface.
            // 日配额硬闸：必须穿透，由调用方决定暴露方式。
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('dispatch parse failed to create task', [
                'document_id' => $document->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        // 8) enqueue — 排队节奏由 AllocateDispatchSlotAction 管控。
        app(\App\Services\Orchestration\Ai\AiTaskService::class)->enqueue($task);

        // 9) 回写 parse_task_id
        DB::table('documents')
            ->where('id', $document->id)
            ->update([
                'parse_task_id' => $task->id,
                'updated_at'    => now(),
            ]);

        return $task;
    }
}
