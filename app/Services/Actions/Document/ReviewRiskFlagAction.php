<?php

namespace App\Services\Actions\Document;

use App\Models\RiskFlag;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Confirm or ignore one risk flag + recompute document-level risk columns.
 * 把单条 risk flag 标为已确认 (2) 或已忽略 (3)，然后重算 documents 两列。
 *
 * Flow:
 *   1. Locate flag by tenant_id + document_id + id — 3-way composite, not leaked.
 *      跨租户或不存在统一抛 NotFoundHttpException → 对外 10004 + 404。
 *   2. Validate target status (2 or 3 only) — 复用 PARAM_INVALID 10001。
 *   3. If already in target status → return current values idempotently (no audit, no touched_at).
 *   4. Otherwise UPDATE + recompute in one transaction.
 *   5. Return flag snapshot + recomputed risk_level / risk_flag_count.
 */
final class ReviewRiskFlagAction
{
    public function __construct(
        private readonly RecomputeDocumentRiskAction $recompute,
    ) {}

    /**
     * @return array{flag:array, risk_level:int, risk_flag_count:int}
     */
    public function execute(
        int $documentId,
        int $flagId,
        int $tenantId,
        int $memberId,
        int $status,
        ?string $remark,
    ): array {
        $reopened = false;

        // 1) Validate target status — 复用 PARAM_INVALID 10001。
        if (! in_array($status, [RiskFlag::STATUS_CONFIRMED, RiskFlag::STATUS_IGNORED], true)) {
            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => 10001, 'message' => 'Invalid flag status'],
                    422,
                )
            );
        }

        // 2) Locate — 3-way composite, not found → 404 (PARAM_INVALID-free, 不泄露存在性).
        //    跨租户 BelongsToTenant 全局 scope 会自动拦；但为了明确条件 triple check 更安全。
        $flag = DB::table('risk_flags')
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->where('id', $flagId)
            ->first();

        if ($flag === null) {
            // NotFoundHttpException — 由 Handler 统一转为 404 + 10004。
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException(
                RiskFlag::class,
                sprintf('flag=%d tenant=%d doc=%d', $flagId, $tenantId, $documentId),
            );
        }

        $fromStatus = (int) $flag->status;

        // 3) Already at target → idempotent, no-op.
        if ($fromStatus === $status) {
            return [
                'flag' => [
                    'id' => (int) $flag->id,
                    'rule_code' => $flag->rule_code,
                    'rule_name' => DB::table('risk_rules')->where('code', $flag->rule_code)->value('name'),
                    'status' => $fromStatus,
                    'handled_at' => $flag->handled_at,
                    'remark' => $flag->remark,
                ],
                'risk_level' => (int) $flag->severity, // caller 实际用重算结果，这里只占位
                'risk_flag_count' => 0,
                'idempotent' => true,
                'reopened' => false,
            ];
        }

        // 4) Update + recompute in one transaction.
        DB::transaction(function () use ($flagId, $tenantId, $documentId, $status, $memberId, $remark, &$reopened) {
            $update = [
                'status'     => $status,
                'handled_by' => $memberId,
                'handled_at' => now(),
                'updated_at' => now(),
            ];
            // remark: null means keep existing, non-null (incl empty string) overwrite.
            // 空字符串也要存——用户显式清空备注有意义。
            if ($remark !== null) {
                $update['remark'] = $remark;
            }
            DB::table('risk_flags')
                ->where('tenant_id', $tenantId)
                ->where('document_id', $documentId)
                ->where('id', $flagId)
                ->update($update);

            // Recompute document-level columns.
            $this->recompute->execute($documentId);

            // If document was already reviewed (status=5), any risk disposition invalidates
            // the review conclusion — roll back to SUCCESS (3) and clear reviewed fields.
            // 单据已复核后，再处置任何风险项 → 复核结论失效，退回已解析状态。
            $docStatus = (int) DB::table('documents')->where('id', $documentId)->value('status');
            if ($docStatus === 5) {
                DB::table('documents')->where('id', $documentId)->update([
                    'status' => 3,
                    'reviewed_at' => null,
                    'reviewed_by' => null,
                    'updated_at' => now(),
                ]);
                $reopened = true;
            }
        });

        // 5) Return freshed flag + recomputed columns.
        $fresh = DB::table('risk_flags')
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->where('id', $flagId)
            ->first();

        $doc = DB::table('documents')->where('id', $documentId)->first();

        return [
            'flag' => [
                'id' => (int) $fresh->id,
                'rule_code' => $fresh->rule_code,
                'rule_name' => DB::table('risk_rules')->where('code', $fresh->rule_code)->value('name'),
                'severity' => (int) $fresh->severity,
                'source' => (int) $fresh->source,
                'status' => (int) $fresh->status,
                'handled_at' => $fresh->handled_at,
                'remark' => $fresh->remark,
            ],
            'risk_level' => (int) ($doc->risk_level ?? 0),
            'risk_flag_count' => (int) ($doc->risk_flag_count ?? 0),
            'from_status' => $fromStatus,
            'to_status' => $status,
            'reopened' => $reopened,
        ];
    }
}
