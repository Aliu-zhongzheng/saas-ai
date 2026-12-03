<?php

namespace App\Services\Actions\Document;

use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentUpload;
use App\Models\TenantMember;
use App\Support\ErrorCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use App\Services\Actions\Document\CheckDocumentQuotaAction;

/**
 * Store ONE document file — single-file transaction, non-blocking for batch.
 * 单文件上传动作：一个文件一个事务，不阻断整批（失败只返回该条 failed + 原因）。
 *
 * Execution order — MUST NOT be reordered:
 *   1) Validate ext/size (early return failed)
 *   2) Compute sha256 (streaming — no file_get_contents)
 *   3) Check for existing document with same hash (withTrashed — unique index lacks deleted_at)
 *      3a) Live row → write duplicate_hit event → return duplicate
 *          (write intent-to-reassign in event rows; don't execute client change)
 *      3b) Soft-deleted row → restore + update client/period → write restored event → return restored
 *   4) Not found → store file → ONE DB transaction: insert documents row + insert created event row
 *      together. Either both commit or both roll back — no "document exists but no event" split.
 *      任一失败整体回滚，并清理已落盘文件，不留孤儿文件/断裂轨迹。
 *   5) Catch QueryException 23000 (concurrent unique hit) → Storage::delete → re-duplicate → handle as 3a
 *   6) Any other DB error → Storage::delete → return failed (or rethrow non-DB Throwable after cleanup)
 *
 * 顺序强制：查重 (3) 必须在落盘 (4) 之前，不允许"先落盘后查重"。
 * 并发撞唯一索引（步骤 5）是极端情况——本进程查重通过、另一进程抢先 insert，
 * 捕获后清文件 + 重查重回 3a 逻辑返回 duplicate，禁止让 1062 冒成 500。
 */
final class StoreDocumentFileAction
{
    private const ALLOWED_EXTS = ['pdf', 'jpg', 'jpeg', 'png', 'xml', 'ofd'];
    private const MAX_FILE_BYTES = 20 * 1024 * 1024; // 20 MB

    public function __construct(
        private readonly CheckDocumentQuotaAction $quotaAction,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  { client_id, period, doc_type?, source }
     * @return array<string, mixed>  { status, document_id?, code, message? }
     */
    public function execute(UploadedFile $file, array $payload, TenantMember $actor, int $tenantId, string $ip): array
    {
        // ── 1) Per-file validation ──────────────────────────
        // 优先 getClientOriginalExtension()（文件名后缀，上传端真实意图），
        // 取不到再回退 extension()（按 mime 猜，对 XML 不可靠）。两者都小写比较。
        $clientExt = $file->getClientOriginalExtension();
        $ext = strtolower($clientExt !== '' && $clientExt !== false
            ? (string) $clientExt
            : (string) $file->extension());
        if (! in_array($ext, self::ALLOWED_EXTS, true)) {
            return [
                'status' => 'failed',
                'document_id' => null,
                'code' => ErrorCode::DOCUMENT_FILE_INVALID,
                'message' => '文件类型不支持，仅允许 PDF / JPG / PNG / XML / OFD',
            ];
        }
        if ($file->getSize() > self::MAX_FILE_BYTES) {
            return [
                'status' => 'failed',
                'document_id' => null,
                'code' => ErrorCode::DOCUMENT_FILE_INVALID,
                'message' => '单个文件不得超过 20MB',
            ];
        }
        $mime = $file->getMimeType();

        // ── 2) Compute sha256 (streaming) ───────────────────
        $hash = hash_file('sha256', $file->getRealPath());
        if ($hash === false) {
            return [
                'status' => 'failed',
                'document_id' => null,
                'code' => ErrorCode::DOCUMENT_FILE_INVALID,
                'message' => '无法计算文件哈希',
            ];
        }

        // ── 3) Check existing (WITH trashed — unique index lacks deleted_at) ──
        $existing = Document::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('file_hash', $hash)
            ->first();

        if ($existing) {
            if ($existing->deleted_at === null) {
                // 3a) LIVE row → write duplicate_hit event
                return $this->handleDuplicateHit($existing, $payload, $actor, $tenantId, $ip, $hash);
            }

            // 3b) SOFT-DELETED row → restore + update
            return $this->handleRestore($existing, $payload, $actor, $tenantId, $ip);
        }

        // ── 3.5) Monthly document quota gate — only for NEW documents ──
        // duplicate_hit / restore 是早退分支，不占额度；只有走到 handleCreate
        // 要新建 documents 行时才检查。HttpException 直接向上冒泡，让整批返回 409。
        $this->quotaAction->execute($tenantId);

        // ── 4) Not found → store file + create document + event ────────
        return $this->handleCreate($file, $ext, $mime, $hash, $payload, $actor, $tenantId, $ip);
    }

    /**
     * 3a) Duplicate hit — document exists and is not soft-deleted.
     * Write a duplicate_hit event row. If current payload's client_id differs from
     * existing doc's client_id, record both in from/to columns (intent to reassign).
     * Don't actually reassign the document's client_id — that belongs to the
     * explicit reassignment endpoint (not implemented in 04a).
     */
    private function handleDuplicateHit(Document $existing, array $payload, TenantMember $actor, int $tenantId, string $ip, string $hash): array
    {
        DB::transaction(function () use ($existing, $payload, $actor, $tenantId, $ip, $hash) {
            DocumentUpload::create([
                'tenant_id' => $tenantId,
                'document_id' => $existing->id,
                'file_hash' => $hash,
                'client_id' => (int) $payload['client_id'],
                'period' => $payload['period'],
                'action' => DocumentUpload::ACTION_DUPLICATE_HIT,
                'from_client_id' => ((int) $existing->client_id !== (int) $payload['client_id']) ? $existing->client_id : null,
                'to_client_id' => ((int) $existing->client_id !== (int) $payload['client_id']) ? (int) $payload['client_id'] : null,
                'uploaded_by' => $actor->id,
                'source' => $payload['source'],
                'reason' => 'duplicate upload attempt',
                'ip' => $ip,
            ]);
        });

        // Build friendly message: show existing client name if we can resolve it
        $clientName = null;
        try {
            $clientName = Client::where('tenant_id', $tenantId)->whereKey($existing->client_id)->value('name');
        } catch (\Throwable) {
            // ignore — $clientName stays null
        }
        $message = $clientName
            ? "该票据已存在，当前挂在客户 {$clientName} 名下"
            : '该票据已存在';

        return [
            'status' => 'duplicate',
            'document_id' => (int) $existing->id,
            'code' => ErrorCode::DOCUMENT_DUPLICATE,
            'message' => $message,
        ];
    }

    /**
     * 3b) Soft-deleted row → restore, update client/period to current values,
     * write a restored event. from/to record the before/after client change.
     */
    private function handleRestore(Document $existing, array $payload, TenantMember $actor, int $tenantId, string $ip): array
    {
        DB::transaction(function () use ($existing, $payload, $actor, $tenantId, $ip) {
            $oldClientId = $existing->client_id;
            $existing->restore();
            $existing->update([
                'client_id' => (int) $payload['client_id'],
                'period' => $payload['period'],
            ]);

            DocumentUpload::create([
                'tenant_id' => $tenantId,
                'document_id' => $existing->id,
                'file_hash' => $existing->file_hash,
                'client_id' => (int) $payload['client_id'],
                'period' => $payload['period'],
                'action' => DocumentUpload::ACTION_RESTORED,
                'from_client_id' => $oldClientId,
                'to_client_id' => (int) $payload['client_id'],
                'uploaded_by' => $actor->id,
                'source' => $payload['source'],
                'reason' => 're-upload after soft-delete',
                'ip' => $ip,
            ]);
        });

        return [
            'status' => 'restored',
            'document_id' => (int) $existing->id,
            'code' => ErrorCode::SUCCESS,
            'message' => null,
        ];
    }

    /**
     * 4) New document — store file, then ONE transaction for both:
     *    Document insert + created DocumentUpload event insert.
     *    Either both commit or both roll back — FK RESTRICT is satisfied because
     *    both writes happen inside the SAME transaction in correct order
     *    (document first, then event referencing document_id).
     *    同事务内先插 documents、再插 document_uploads，外键完全满足——
     *    不存在"先有单据后有事件"或"有单据无事件"的断裂风险。
     *
     *    Cleanup on failure: Storage::delete() always runs before returning,
     *    so no orphan file is left behind regardless of which branch fails.
     */
    private function handleCreate(UploadedFile $file, string $ext, string $mime, string $hash, array $payload, TenantMember $actor, int $tenantId, string $ip): array
    {
        // Compute relative storage path BEFORE putting the file — so cleanup always knows where to find it.
        $relDir = "tenants/{$tenantId}/documents/" . now()->format('Y/m');
        $fileName = Str::uuid() . ".{$ext}";
        $fullRelPath = $relDir . '/' . $fileName;

        $storeResult = Storage::disk('local')->putFileAs($relDir, $file, $fileName);
        if ($storeResult === false) {
            return [
                'status' => 'failed',
                'document_id' => null,
                'code' => ErrorCode::DOCUMENT_STORE_FAILED,
                'message' => '文件落盘失败',
            ];
        }

        try {
            $doc = DB::transaction(function () use ($tenantId, $payload, $actor, $hash, $ext, $mime, $file, $fullRelPath, $ip) {
                // 同事务先插 documents —— 为后续 DocumentUpload FK RESTRICT 提供父行。
                $doc = Document::create([
                    'tenant_id' => $tenantId,
                    'client_id' => (int) $payload['client_id'],
                    'uploaded_by' => $actor->id,
                    'doc_type' => $payload['doc_type'] ?? Document::DOC_TYPE_OTHER,
                    'period' => $payload['period'],
                    'file_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                    'file_path' => $fullRelPath,
                    'file_ext' => $ext,
                    'mime_type' => $mime,
                    'file_size' => $file->getSize(),
                    'file_hash' => $hash,
                    'source' => $payload['source'],
                    'status' => Document::STATUS_PENDING,
                ]);

                // 同事务立即插 created 事件行 —— documents 和 document_uploads 原子提交。
                // FK RESTRICT 在同一事务内不构成障碍——父行已在事务上下文里。
                DocumentUpload::create([
                    'tenant_id' => $tenantId,
                    'document_id' => $doc->id,
                    'file_hash' => $doc->file_hash,
                    'client_id' => (int) $payload['client_id'],
                    'period' => $payload['period'],
                    'action' => DocumentUpload::ACTION_CREATED,
                    'uploaded_by' => $actor->id,
                    'source' => $payload['source'],
                    'reason' => null,
                    'ip' => $ip,
                ]);

                return $doc;
            });
        } catch (QueryException $e) {
            // Concurrent unique-key collision — another process beat us.
            // 撞唯一索引：清文件 + 重查重 → 走 duplicate_hit / restore 路径。
            Storage::disk('local')->delete($fullRelPath);

            if (in_array($e->getCode(), ['23000', '1062'], true)) {
                $existing = Document::withTrashed()
                    ->where('tenant_id', $tenantId)
                    ->where('file_hash', $hash)
                    ->first();

                if ($existing && $existing->deleted_at === null) {
                    return $this->handleDuplicateHit($existing, $payload, $actor, $tenantId, $ip, $hash);
                }
                if ($existing && $existing->deleted_at !== null) {
                    return $this->handleRestore($existing, $payload, $actor, $tenantId, $ip);
                }
                // Shouldn't get here — 23000 means there IS a row. Fallback generic fail.
                return [
                    'status' => 'failed',
                    'document_id' => null,
                    'code' => ErrorCode::DOCUMENT_STORE_FAILED,
                    'message' => 'Concurrent upload conflict, please retry.',
                ];
            }

            // Other DB error (e.g. FK violation on document_uploads — should not happen
            // inside one transaction, but defensive). Clean up then report failure.
            Storage::disk('local')->delete($fullRelPath);

            return [
                'status' => 'failed',
                'document_id' => null,
                'code' => ErrorCode::DOCUMENT_STORE_FAILED,
                'message' => '数据库写入失败',
            ];
        } catch (\Throwable $e) {
            // Non-DB throwable inside the transaction closure (should be rare — DB::transaction
            // already swallows SQL exceptions). Clean up orphaned file and let it propagate so
            // the outer Service layer can fold it into a "failed" item for the batch.
            Storage::disk('local')->delete($fullRelPath);
            throw $e;
        }

        return [
            'status' => 'created',
            'document_id' => (int) $doc->id,
            'code' => ErrorCode::SUCCESS,
            'message' => null,
        ];
    }
}
