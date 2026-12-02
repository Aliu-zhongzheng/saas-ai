<?php

namespace App\Http\Controllers\Api\V1\Kb;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kb\StoreKbDocumentRequest;
use App\Http\Requests\Kb\UpdateKbDocumentRequest;
use App\Http\Resources\KbChunkResource;
use App\Http\Resources\KbDocumentResource;
use App\Support\ApiResponse;
use App\Services\Orchestration\Kb\KbDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * KbDocumentController — 知识库文档 CRUD + 关键词检索。
 *
 * Middleware chain: auth:sanctum → tenant → perm:kb.manage / perm:kb.view
 *
 * POST   /kb/documents            perm:kb.manage
 * GET    /kb/documents            perm:kb.view
 * GET    /kb/documents/{id}       perm:kb.view
 * PUT    /kb/documents/{id}      perm:kb.manage
 * DELETE /kb/documents/{id}      perm:kb.manage
 * GET    /kb/search              perm:kb.view  （可选）
 */
final class KbDocumentController extends Controller
{
    public function __construct(
        private readonly KbDocumentService $kbService,
    ) {}

    /**
     * POST /kb/documents — 创建知识库文档（qa_pair JSON 或 file multipart）。
     */
    public function store(StoreKbDocumentRequest $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $payload = $request->validated();

        // qa_pair 不需要 file，file 类型需要 UploadedFile
        $file = $request->hasFile('file') ? $request->file('file') : null;

        $doc = $this->kbService->store($payload, $file, $tenantId, (int) $member->id);

        return ApiResponse::success(
            (new KbDocumentResource($doc))->resolve(),
            'Knowledge base document created.',
            201,
        );
    }

    /**
     * GET /kb/documents — 列表（category / status / keyword 过滤）。
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['category', 'status', 'keyword']);
        $perPage = (int) min(50, max(1, $request->input('per_page', 15)));

        $paginator = $this->kbService->index($filters, $perPage);

        return ApiResponse::paginated(
            $paginator->through(fn ($d) => (new KbDocumentResource($d))->resolve()),
            'ok',
        );
    }

    /**
     * GET /kb/documents/{id} — 详情（元信息 + 前 20 条 chunk 摘要）。
     */
    public function show(int $id): JsonResponse
    {
        $result = $this->kbService->show($id);

        return ApiResponse::success([
            'document' => (new KbDocumentResource($result['document']))->resolve(),
            'chunks' => KbChunkResource::collection($result['chunks'])->resolve(),
            'total_chunks' => $result['total_chunks'],
        ], 'ok', 200);
    }

    /**
     * PUT /kb/documents/{id} — 部分更新（仅 title/category/visibility/client_id）。
     */
    public function update(UpdateKbDocumentRequest $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $doc = $this->kbService->update($id, $request->validated(), $tenantId);

        return ApiResponse::success(
            (new KbDocumentResource($doc))->resolve(),
            'Knowledge base document updated.',
            200,
        );
    }

    /**
     * DELETE /kb/documents/{id} — 软删文档 + 物理删 chunks。
     * 返回 200 + ApiResponse 信封（与现有 DELETE 端点一致）。
     */
    public function destroy(int $id): JsonResponse
    {
        $this->kbService->destroy($id);

        return ApiResponse::success(
            ['id' => $id, 'deleted' => true],
            'Knowledge base document deleted.',
            200,
        );
    }
}
