<?php

namespace App\Services\Actions\Document;

use App\Models\Document;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Mark a document as reviewed (status 5).
 * 单据复核：只有 SUCCESS(3) 或 FAILED(4) 才能复核——PENDING/PARSING 不允许。
 *
 * Design:
 *   - Already reviewed → idempotent return, no audit log, no touched reviewed_by/at.
 *   - PENDING/PARSING → PARAM_INVALID 10001 "单据尚未解析完成，不能复核".
 *   - Otherwise → transactions writes status + reviewed_by + reviewed_at.
 *   - Returns has_unhandled_high_risk bool (severity=3 AND status=1 flag still exists) —
 *     a hint for the frontend, NEVER a block.
 */
final class ReviewDocumentAction
{
    public function __construct(
        private readonly RecomputeDocumentRiskAction $recompute,
    ) {}

    /**
     * @return array{status:int, risk_level:int, risk_flag_count:int, has_unhandled_high_risk:bool}
     */
    public function execute(int $documentId, int $memberId): array
    {
        $doc = DB::table('documents')->where('id', $documentId)->first();
        if ($doc === null) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException(
                Document::class,
                sprintf('document=%d', $documentId),
            );
        }

        $status = (int) $doc->status;

        // Already reviewed — idempotent return.
        if ($status === Document::STATUS_REVIEWED) {
            return [
                'status' => Document::STATUS_REVIEWED,
                'risk_level' => (int) ($doc->risk_level ?? 0),
                'risk_flag_count' => (int) ($doc->risk_flag_count ?? 0),
                'has_unhandled_high_risk' => $this->hasUnhandledHighRisk($doc->id, (int) $doc->tenant_id),
                'idempotent' => true,
            ];
        }

        // Guard: must be SUCCESS or FAILED — PENDING / PARSING not parse-ready.
        if (! in_array($status, [Document::STATUS_SUCCESS, Document::STATUS_FAILED], true)) {
            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => 10001, 'message' => '单据尚未解析完成，不能复核'],
                    422,
                )
            );
        }

        // TRANSACTION: update status + reviewer columns + recompute.
        DB::transaction(function () use ($documentId, $memberId, $doc) {
            DB::table('documents')
                ->where('id', $documentId)
                ->update([
                    'status'       => Document::STATUS_REVIEWED,
                    'reviewed_by'  => $memberId,
                    'reviewed_at'  => now(),
                    'updated_at'   => now(),
                ]);
        });

        // Read freshed doc + risk recompute (risk_level/flag_count may have been
        // indirectly affected if reviewer also handled some flags, but for pure
        // review we just read current state — recompute won't hurt though).
        $freshed = DB::table('documents')->where('id', $documentId)->first();
        return [
            'status' => Document::STATUS_REVIEWED,
            'risk_level' => (int) ($freshed->risk_level ?? 0),
            'risk_flag_count' => (int) ($freshed->risk_flag_count ?? 0),
            'has_unhandled_high_risk' => $this->hasUnhandledHighRisk($documentId, (int) $doc->tenant_id),
        ];
    }

    /**
     * Any severity=3 + status=1 (pending) flags? Pure hint, never blocking.
     */
    private function hasUnhandledHighRisk(int $documentId, int $tenantId): bool
    {
        return DB::table('risk_flags')
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->where('severity', 3)
            ->where('status', 1) // STATUS_PENDING
            ->exists();
    }
}
