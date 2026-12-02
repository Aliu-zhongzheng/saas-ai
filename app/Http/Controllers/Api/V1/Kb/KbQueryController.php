<?php

namespace App\Http\Controllers\Api\V1\Kb;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kb\AskKbQueryRequest;
use App\Support\ApiResponse;
use App\Services\Actions\Kb\AskKnowledgeAction;
use Illuminate\Http\JsonResponse;

/**
 * POST /kb/query — 知识库问答（同步执行，零批处理）。
 *
 *   权限：perm:kb.query（admin / accountant / reviewer 有）
 *   流程：Controller 只做参数传递 + 调用 AskKnowledgeAction；
 *          业务逻辑全部下沉到 Action（检索 / 额度 / 模型 / 引用反查 / audit）。
 *   四种返回路径：
 *     ① 无命中 — 200 hit=false reason=no_match
 *     ② 并发满 或 任务 RUNNING — 429 + 50005（AskKnowledgeAction 抛 HttpException）
 *     ③ 模型失败 — 500 + 50001（AskKnowledgeAction 抛 HttpException）
 *     ④ 成功 — 200 hit=true answer+citations
 */
final class KbQueryController extends Controller
{
    public function __construct(
        private readonly AskKnowledgeAction $askAction,
    ) {}

    /**
     * Execute a KB query.
     *
     * limit 由 Request 传入；Action 内部 clamp 1..5 不信任外层。
     */
    public function query(AskKbQueryRequest $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member   = $request->attributes->get('current_member');
        $memberId = (int) ($member->id ?? 0);
        $userId   = (int) ($member->user_id ?? 0);

        $question  = (string) $request->input('question', '');
        $clientId  = $request->input('client_id') !== null ? (int) $request->input('client_id') : null;
        $limit     = (int) $request->input('limit', 5);

        $result = $this->askAction->execute($tenantId, $memberId, $userId, $question, $clientId, $limit);

        return ApiResponse::success($result, 'ok', 200);
    }
}
