<?php

namespace App\Services\Orchestration\Kb;

use App\Models\KbDocument;
use App\Models\KbChunk;
use App\Support\ErrorCode;
use App\Services\Actions\Document\CheckClientBelongsToTenantAction;
use App\Services\Actions\Kb\StoreKbDocumentAction;
use App\Services\Actions\Kb\SearchKnowledgeAction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * KbDocumentService — 知识库文档的 CRUD orchestration + 关键词检索入口。
 * 阶段一：零 AI，切片完成即 status=READY。
 *
 * 允许的可见性组合：
 *   visibility=1 → 全租户可见（client_id 忽略）
 *   visibility=2 → 指定客户可见（必须同时带 client_id）
 */
final class KbDocumentService
{
    public function __construct(
        private readonly StoreKbDocumentAction $storeAction,
        private readonly SearchKnowledgeAction $searchAction,
        private readonly CheckClientBelongsToTenantAction $checkClient,
    ) {}

    /**
     * 创建知识库文档（qa_pair JSON 或 file multipart）。
     *
     * @param  array<string, mixed>  $payload  from FormRequest::validated()
     * @param  UploadedFile|null  $file  file 类型时必传，qa_pair 时 null
     * @param  int  $tenantId
     * @param  int  $uploadedByMemberId
     */
    public function store(array $payload, ?UploadedFile $file, int $tenantId, int $uploadedByMemberId): KbDocument
    {
        return $this->storeAction->execute($tenantId, $uploadedByMemberId, $payload, $file);
    }

    /**
     * 列表查询 — 按 category / status / keyword 过滤，created_at desc。
     *
     * @param  array<string, mixed>  $filters  { category?, status?, keyword?, per_page? }
     */
    public function index(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $perPage = min(50, max(1, $perPage)); // 硬上限 50

        $query = KbDocument::query();

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', (int) $filters['status']);
        }

        if (! empty($filters['keyword'])) {
            $kw = trim((string) $filters['keyword']);
            $query->where(function ($q) use ($kw) {
                $q->where('title', 'like', "%{$kw}%")
                  ->orWhere('content_hash', 'like', "%{$kw}%");
            });
        }

        $query->orderByDesc('created_at');

        return $query->paginate($perPage);
    }

    /**
     * 详情 — 元信息 + 前 20 条 chunk（chunk 全量另给 count）。
     *
     * @return array{document: KbDocument, chunks: array<int, KbChunk>, total_chunks: int}
     * @throws HttpException(404, NOT_FOUND)
     */
    public function show(int $documentId): array
    {
        $doc = KbDocument::findOrFail($documentId);

        $chunks = KbChunk::where('kb_document_id', $documentId)
            ->orderBy('seq')
            ->limit(20)
            ->get()
            ->values()
            ->all();

        $totalChunks = $doc->chunk_count;

        return [
            'document' => $doc,
            'chunks' => $chunks,
            'total_chunks' => $totalChunks,
        ];
    }

    /**
     * 软删文档 + 物理删该文档全部 chunks。
     * 事务保证：文档软删成功才删 chunks；chunks 物理删必须成功。
     * 物理文件不删（归档任务处理）。
     */
    public function destroy(int $documentId): void
    {
        DB::transaction(function () use ($documentId) {
            $doc = KbDocument::findOrFail($documentId);

            // 软删文档（status 不变，BelongsToTenant scope 不影响删除）
            $doc->delete();

            // 物理删 chunks（KB 文档的 chunks 是纯衍生数据，无留存价值）
            KbChunk::where('kb_document_id', $documentId)->delete();
        });
    }

    /**
     * 部分更新 — 只允许改 title / category / visibility / client_id。
     * 切片与 content 不可改（改内容等同于新文档）。
     *
     * @param  array<string, mixed>  $payload
     */
    public function update(int $documentId, array $payload, int $tenantId): KbDocument
    {
        $doc = KbDocument::findOrFail($documentId);

        // 可见性变更校验
        if (array_key_exists('visibility', $payload)) {
            $visibility = (int) $payload['visibility'];
            if ($visibility === KbDocument::VISIBILITY_CLIENT) {
                // visibility=2 必须同时有 client_id
                $newClientId = $payload['client_id'] ?? $doc->client_id;
                if (! $newClientId) {
                    throw new HttpException(422, 'client_id required for visibility=2.', null, [], ErrorCode::PARAM_INVALID);
                }
                // client 必须属于本租户（跨租户/软删 → 404）
                $this->checkClient->execute($tenantId, (int) $newClientId);
            } elseif ($visibility === KbDocument::VISIBILITY_TENANT) {
                // visibility 改回 1：清掉 client_id
                $payload['client_id'] = null;
            }
        }

        // 白名单字段 —— 只允许这四个
        $allowed = ['title', 'category', 'visibility', 'client_id'];
        $filtered = array_intersect_key($payload, array_flip($allowed));

        $doc->update($filtered);

        return $doc->fresh();
    }

    /**
     * 关键词检索入口 — 零 AI。
     *
     * @param  int|null  $clientId  客户级过滤（null = 仅租户级）
     */
    public function search(int $tenantId, string $question, ?int $clientId = null, int $limit = 5): array
    {
        return $this->searchAction->execute($tenantId, $question, $clientId, $limit);
    }
}
