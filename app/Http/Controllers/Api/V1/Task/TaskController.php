<?php

namespace App\Http\Controllers\Api\V1\Task;

use App\Http\Controllers\Controller;
use App\Models\AiTask;
use App\Support\ApiResponse;
use App\Support\DataScope;
use App\Support\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * AI task status query — single or batch.
 * AI 任务状态查询（单条 / 批量）。
 *
 * Middleware chain:
 *   auth:sanctum → tenant → perm:document.view
 *
 * Design notes:
 *   - AiTask does NOT use BelongsToTenant (queue context has no HTTP scope),
 *     so every query MUST explicitly carry tenant_id.
 *   - Returns only 9 fixed fields — no input_snapshot / output_payload / status_text.
 *     Status text mapping is frontend's job; backend stays data-only.
 *   - Batch mode silently drops tasks not belonging to current tenant (no 404 on missing ids).
 */
final class TaskController extends Controller
{
    /**
     * GET /api/v1/tasks/{id} — single task detail.
     * 单条任务查询。
     *
     * Data scope:
     *   accountant 只看自己客户的单据任务 / 自己发起的 kb_query。
     *   越权 → 统一返回 404（ModelNotFoundException），不泄露任务存在性。
     *
     * @throws HttpException(404, NOT_FOUND)  task missing / cross-tenant / out of scope
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));

        $task = AiTask::query()
            ->where('tenant_id', $tenantId)
            ->find($id);

        if (! $task instanceof AiTask || ! $this->isTaskVisible($task, $scopeOwnerId, $tenantId)) {
            throw new HttpException(
                404,
                '任务不存在',
                null,
                [],
                ErrorCode::NOT_FOUND,
            );
        }

        return ApiResponse::success($this->formatTask($task), 'ok', 200);
    }

    /**
     * GET /api/v1/tasks?ids=1,2,3 — batch task lookup.
     * 批量任务查询——静默过滤跨租户 / 越权 / 不存在的 id，不报错、不出现在结果里。
     *
     * Data scope:
     *   accountant 的越权 ids 被静默跳过，最终只返回可见的任务。
     *
     * Query param: ids = comma-separated positive integers, max 50.
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));
        $memberId = (int) ($request->attributes->get('current_member')?->id ?? 0);
        $raw = (string) $request->input('ids', '');

        if ($raw === '') {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, 'ids 参数缺失', null, 400),
            );
        }

        $parts = array_map('trim', explode(',', $raw));
        $ids = [];
        foreach ($parts as $p) {
            if ($p === '') {
                continue;
            }
            if (! ctype_digit($p) || (int) $p <= 0) {
                throw new HttpResponseException(
                    ApiResponse::error(ErrorCode::PARAM_INVALID, 'ids 每项必须是正整数', null, 400),
                );
            }
            $ids[] = (int) $p;
        }
        $ids = array_values(array_unique($ids));

        if (count($ids) === 0) {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, 'ids 不能为空', null, 400),
            );
        }

        if (count($ids) > 50) {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, '单次最多查询 50 个任务', null, 400),
            );
        }

        // Batch query with tenant filter — AiTask has no BelongsToTenant, explicit tenant_id required.
        $tasks = AiTask::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $ids)
            ->get();

        // Data scope — accountant 的越权任务静默跳过。
        if ($scopeOwnerId !== null) {
            $visibleClientIds = DataScope::clientIds($scopeOwnerId, $tenantId);
            $tasks = $tasks->filter(function ($task) use ($visibleClientIds, $memberId) {
                return $this->isTaskVisibleForScope($task, $visibleClientIds, $memberId);
            })->values();
        }

        $result = [];
        foreach ($ids as $lookupId) {
            $match = $tasks->firstWhere('id', $lookupId);
            if ($match instanceof AiTask) {
                $result[] = $this->formatTask($match);
            }
            // Missing / cross-tenant / out-of-scope → silently skipped, no error
        }

        return ApiResponse::success(['tasks' => $result], 'ok', 200);
    }

    /**
     * Check whether a single task is visible under the current accountant scope.
     * 判断单条任务是否在 accountant 的可见边界内（scopeOwnerId !== null 时才调用）。
     *
     * Rules (越权返回 false，统一走 404 / 静默跳过):
     *   1. document_id 非空 → 通过 document.client_id 是否在 visibleClientIds 白名单
     *   2. document_id 空但 client_id 非空 → client_id 是否在白名单
     *   3. 两者都空（kb_query / kb_embedding）→ requested_by == 当前 member
     */
    private function isTaskVisibleForScope(AiTask $task, array $visibleClientIds, int $memberId): bool
    {
        if ($task->document_id !== null) {
            // Has document → resolve client via documents.client_id
            $clientId = \Illuminate\Support\Facades\DB::table('documents')
                ->where('id', $task->document_id)
                ->value('client_id');
            return $clientId !== null && in_array((int) $clientId, $visibleClientIds, true);
        }

        if ($task->client_id !== null) {
            // Direct client reference
            return in_array((int) $task->client_id, $visibleClientIds, true);
        }

        // Neither document_id nor client_id → kb_query / kb_embedding — must be initiated by this member
        return $memberId > 0 && (int) $task->requested_by === $memberId;
    }

    /**
     * Wrapper: scopeOwnerId null → always visible; non-null → use isTaskVisibleForScope.
     * scopeOwnerId 为 null（owner/admin/reviewer/viewer）→ 全可见。
     */
    private function isTaskVisible(AiTask $task, ?int $scopeOwnerId, int $tenantId): bool
    {
        if ($scopeOwnerId === null) {
            return true;
        }

        return $this->isTaskVisibleForScope(
            $task,
            DataScope::clientIds($scopeOwnerId, $tenantId),
            (int) (\request()->attributes->get('current_member')?->id ?? 0),
        );
    }

    /**
     * Format one AiTask into the 9-field response shape.
     * 固定返回 9 个字段，不暴露 input_snapshot / output_payload / status_text。
     *
     * @return array<string, mixed>
     */
    private function formatTask(AiTask $task): array
    {
        return [
            'id'            => (int) $task->id,
            'type'          => $task->type,
            'status'        => (int) $task->status,
            'document_id'   => $task->document_id !== null ? (int) $task->document_id : null,
            'error_code'    => $task->error_code !== null ? (int) $task->error_code : null,
            'error_message' => $task->error_message,
            'latency_ms'    => $task->latency_ms !== null ? (int) $task->latency_ms : null,
            'cost_amount'   => $task->cost_amount !== null ? (float) $task->cost_amount : null,
            'queued_at'     => $task->queued_at?->toIso8601String(),
            'finished_at'   => $task->finished_at?->toIso8601String(),
        ];
    }
}
