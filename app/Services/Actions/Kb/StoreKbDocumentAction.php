<?php

namespace App\Services\Actions\Kb;

use App\Models\KbDocument;
use App\Models\KbChunk;
use App\Support\ErrorCode;
use App\Support\TokenEstimator;
use App\Services\Actions\Document\CheckClientBelongsToTenantAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * StoreKbDocumentAction — 知识库文档入库（阶段一：纯切片 + 关键词检索）。
 *
 * 两种 doc_type：
 *   A) qa_pair：JSON 提交，合成 content = "问：...\n答：..."
 *   B) file：multipart 提交，读取 txt / md 文件内容转 UTF-8
 *
 * 全程事务：查重 → 切片 → 写 kb_documents → 写 kb_chunks。
 * 物理文件存储路径：storage/app/private/tenants/{tenant_id}/kb/{uuid}.{ext}
 *
 * 阶段一不调用任何 AI provider，不写 usage_records / ai_tasks。
 */
final class StoreKbDocumentAction
{
    public function __construct(
        private readonly ChunkTextAction $chunkAction,
        private readonly CheckClientBelongsToTenantAction $checkClient,
    ) {}

    /**
     * @param  int  $tenantId
     * @param  int  $uploadedByMemberId
     * @param  array<string, mixed>  $payload  validated input from FormRequest
     * @param  UploadedFile|null  $file  null for qa_pair
     * @throws HttpException
     */
    public function execute(
        int $tenantId,
        int $uploadedByMemberId,
        array $payload,
        ?UploadedFile $file,
    ): KbDocument {
        $docType = $payload['doc_type'] ?? null;

        // ── 1) 构建 content ──
        // qa_pair vs file 两条路径，分别处理。
        $filePath = null;
        $fileExt = null;
        $fileSize = null;

        if ($docType === 'qa_pair') {
            $content = $this->buildQaContent($payload);
        } else {
            // file 类型
            if (! $file) {
                throw new HttpException(422, 'file is required for doc_type=file.', null, [], ErrorCode::PARAM_INVALID);
            }
            $this->validateFile($file);
            $content = $this->readFileContent($file);
            $fileExt = strtolower($file->getClientOriginalExtension());
            $fileSize = $file->getSize();
        }

        $content = trim($content);
        if (mb_strlen($content, 'UTF-8') < 30) {
            throw new HttpException(400, 'Content too short (min 30 chars).', null, [], ErrorCode::KB_CONTENT_EMPTY);
        }

        // ── 2) content_hash 查重 ──
        $contentHash = hash('sha256', $content);
        $dup = KbDocument::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('content_hash', $contentHash)
            ->where('status', '!=', KbDocument::STATUS_FAILED)
            ->first();

        if ($dup) {
            throw new HttpException(409, 'Duplicate knowledge content.', null, [], ErrorCode::KB_DOCUMENT_DUPLICATE);
        }

        // ── 3) 切片 ──
        $chunks = $this->chunkAction->execute($content);
        if ($chunks === []) {
            throw new HttpException(400, 'Content too short or only whitespace.', null, [], ErrorCode::KB_CONTENT_EMPTY);
        }

        // ── 4) visibility + client 校验 ──
        $visibility = (int) ($payload['visibility'] ?? KbDocument::VISIBILITY_TENANT);
        $clientId = $payload['client_id'] ?? null;
        if ($visibility === KbDocument::VISIBILITY_CLIENT) {
            if (! $clientId) {
                throw new HttpException(422, 'client_id is required when visibility=2.', null, [], ErrorCode::PARAM_INVALID);
            }
            // 复用现有 Action —— 跨租户 / 软删客户 → 404
            $this->checkClient->execute($tenantId, (int) $clientId);
        }

        // ── 5) 事务落库 ──
        return DB::transaction(function () use (
            $tenantId,
            $uploadedByMemberId,
            $payload,
            $content,
            $contentHash,
            $chunks,
            $file,
            $filePath,
            $fileExt,
            $fileSize,
            $visibility,
            $clientId,
        ) {
            // 先存物理文件（file 类型）
            if ($file) {
                $uuid = bin2hex(random_bytes(16));
                $relPath = "tenants/{$tenantId}/kb/{$uuid}.{$fileExt}";
                Storage::disk('local')->put($relPath, file_get_contents($file->getRealPath()));
                $filePath = $relPath;
            }

            // 汇总 token_count
            $totalTokens = 0;
            $chunkRows = [];
            foreach ($chunks as $seq => $chunkText) {
                $chunkTok = TokenEstimator::estimate($chunkText);
                $totalTokens += $chunkTok;
                $chunkRows[] = [
                    'tenant_id' => $tenantId,
                    'kb_document_id' => 0, // 占位，稍后替换
                    'seq' => $seq,
                    'content' => $chunkText,
                    'content_hash' => hash('sha256', $chunkText),
                    'token_count' => $chunkTok,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            // 创建 KbDocument（status=3 READY —— 阶段一无 embedding 环节）
            $doc = KbDocument::create([
                'tenant_id' => $tenantId,
                'title' => $payload['title'],
                'category' => $payload['category'],
                'doc_type' => $payload['doc_type'],
                'file_path' => $filePath,
                'file_ext' => $fileExt,
                'file_size' => $fileSize,
                'content_hash' => $contentHash,
                'chunk_count' => count($chunks),
                'token_count' => $totalTokens,
                'status' => KbDocument::STATUS_READY,
                'visibility' => $visibility,
                'client_id' => $visibility === KbDocument::VISIBILITY_CLIENT ? (int) $clientId : null,
                'version' => 1,
                'uploaded_by' => $uploadedByMemberId,
            ]);

            // 写 kb_chunks（bulk insert）
            foreach ($chunkRows as &$row) {
                $row['kb_document_id'] = $doc->id;
            }
            unset($row);
            KbChunk::insert($chunkRows);

            return $doc->fresh();
        });
    }

    /**
     * 构建 qa_pair 的 content 字段。
     */
    private function buildQaContent(array $payload): string
    {
        $question = trim((string) ($payload['question'] ?? ''));
        $answer = trim((string) ($payload['answer'] ?? ''));

        if ($question === '' || $answer === '') {
            throw new HttpException(400, 'question and answer must be non-empty.', null, [], ErrorCode::KB_CONTENT_EMPTY);
        }

        $combined = $question . $answer;
        if (mb_strlen($combined, 'UTF-8') < 30) {
            throw new HttpException(400, 'question + answer must be at least 30 chars combined.', null, [], ErrorCode::KB_CONTENT_EMPTY);
        }

        return "问：{$question}\n答：{$answer}";
    }

    /**
     * 校验文件：扩展名 + 体积。
     */
    private function validateFile(UploadedFile $file): void
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['txt', 'md'], true)) {
            throw new HttpException(400, "Unsupported file type .{$ext}. Only .txt / .md allowed.", null, [], ErrorCode::KB_FILE_TYPE_UNSUPPORTED);
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            throw new HttpException(400, 'File exceeds 5MB limit.', null, [], ErrorCode::PARAM_INVALID);
        }
    }

    /**
     * 读取文件内容并转 UTF-8。
     */
    private function readFileContent(UploadedFile $file): string
    {
        $raw = file_get_contents($file->getRealPath());
        if (! mb_check_encoding($raw, 'UTF-8')) {
            // 非 UTF-8 编码：尝试从常见编码转
            $encoding = mb_detect_encoding($raw, ['UTF-8', 'GB18030', 'GBK', 'BIG5', 'ISO-8859-1'], true);
            if ($encoding && $encoding !== 'UTF-8') {
                $raw = mb_convert_encoding($raw, 'UTF-8', $encoding);
            }
        }
        return $raw;
    }
}
