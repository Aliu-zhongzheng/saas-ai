<?php

namespace App\Services\Actions\Document;

use Illuminate\Support\Facades\DB;

/**
 * Recompute documents.risk_level + risk_flag_count from risk_flags rows.
 * 唯一口径源：根据 risk_flags 当前状态重新算出 documents 的两列，不碰 documents.status。
 *
 * 三条口径（07b 核心）：
 *   1. risk_flag_count = 未忽略 flag 总数（source=1 或 2，status=1 或 2）—— 含 confidence
 *   2. risk_level      = 未忽略的票据类规则 flag（source=1 且规则 category != 'confidence'）的最大 severity；没有则 0。
 *      识别质量类（confidence）与模型 flag（source=2）永不参与 level。
 *   3. 本 Action 不碰 documents.status、不写 usage_records、不写 audit_logs
 *
 * 被谁调：
 *   - EvaluateDocumentRiskAction（规则引擎跑完、人工复核前后，都要重算）
 *   - ReviewRiskFlagAction（复核完一个 flag，立即回写）
 *   - ReviewDocumentAction（可选，但复核完再算一次成本可以忽略）
 *   - runRiskCheck() 成功后（模型 flag 写入后）
 */
final class RecomputeDocumentRiskAction
{
    /**
     * Recompute and persist the two columns in one transaction.
     *
     * @return array{risk_level:int, risk_flag_count:int}
     */
    public function execute(int $documentId): array
    {
        // We need tenant_id — risk_flags has it, documents has it. Use documents because
        // if both tables are empty we still get the doc's tenantId for potential future use.
        // 用 documents 拿 tenant_id（如果单据本身不存在就没必要重算）。
        $tenantId = DB::table('documents')
            ->where('id', $documentId)
            ->value('tenant_id');

        if ($tenantId === null) {
            return ['risk_level' => 0, 'risk_flag_count' => 0];
        }

        DB::transaction(function () use ($documentId, $tenantId, &$riskLevel, &$flagCount) {
            // 口径 1：未忽略 flag（status IN 1,2）总数，不分 source。
            // 规则引擎和模型 flag 都算进 count，只有"忽略"不算。
            $flagCount = DB::table('risk_flags')
                ->where('tenant_id', $tenantId)
                ->where('document_id', $documentId)
                ->whereIn('status', [1, 2]) // STATUS_PENDING + STATUS_CONFIRMED
                ->count();

            // 口径 2：risk_level 只看 source=1（规则引擎）且未忽略的"票据类"flag 的 severity 最大值。
            // 识别质量类规则（category='confidence'）不计入 —— 置信度低是模型没看清，不是票有问题；
            // 若计入，列表和导出都会向客户谎报"中风险"。
            // 历史 flag 的 rule_code 若已不在 risk_rules（规则退役），查不到 category，仍按票据风险算（保守）。
            $confidenceCodes = DB::table('risk_rules')
                ->where('category', 'confidence')
                ->pluck('code')
                ->all();

            $max = DB::table('risk_flags')
                ->where('tenant_id', $tenantId)
                ->where('document_id', $documentId)
                ->where('source', 1)          // 规则引擎 flag only
                ->whereIn('status', [1, 2])   // 未忽略
                ->when($confidenceCodes !== [], fn ($q) => $q->whereNotIn('rule_code', $confidenceCodes))
                ->max('severity');

            $riskLevel = (int) ($max ?? 0);

            DB::table('documents')
                ->where('id', $documentId)
                ->update([
                    'risk_level'       => $riskLevel,
                    'risk_flag_count'  => $flagCount,
                    'updated_at'       => now(),
                ]);
        });

        return ['risk_level' => $riskLevel ?? 0, 'risk_flag_count' => $flagCount ?? 0];
    }
}
