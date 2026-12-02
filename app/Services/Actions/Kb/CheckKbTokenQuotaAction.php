<?php

namespace App\Services\Actions\Kb;

use App\Services\Common\QuotaService;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * CheckKbTokenQuotaAction — KB 问答前置额度检查（只读，不写任何表）。
 *
 * 逻辑：
 *   1) limit = QuotaService::limit($tenantId, RES_TOKENS)
 *   2) used  = 本月 usage_records 的 SUM(total_tokens)
 *   3) 若 used + estimatedInput + estimatedOutput > limit → 429 + QUOTA_EXCEEDED (20002)
 *
 * 必须在 create ai_task 之前调用，避免额度已耗尽时仍然创建任务占位。
 */
final class CheckKbTokenQuotaAction
{
    public function __construct(
        private readonly QuotaService $quotaService,
    ) {}

    /**
     * @param  int  $tenantId
     * @param  int  $estimatedInputTokens  预估输入 token（question + chunks）
     * @param  int  $estimatedOutputTokens  预估输出 token（answer）；默认 400 对应约 300 中文字
     * @throws HttpException(429, QUOTA_EXCEEDED)
     */
    public function execute(int $tenantId, int $estimatedInputTokens, int $estimatedOutputTokens = 400): void
    {
        $limit = (int) $this->quotaService->limit($tenantId, QuotaService::RES_TOKENS);

        // 本月已消耗 token（仅统计本月 created_at）
        // Only scans usage_records. No writes — quota check is pure read.
        $used = (int) DB::table('usage_records')
            ->where('tenant_id', $tenantId)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('total_tokens');

        $projected = $used + $estimatedInputTokens + $estimatedOutputTokens;

        if ($projected > $limit) {
            $msg = sprintf(
                'Token quota exceeded: used=%d + estimated_input=%d + estimated_output=%d = %d > limit=%d',
                $used, $estimatedInputTokens, $estimatedOutputTokens, $projected, $limit,
            );
            throw new HttpException(429, $msg, null, [], ErrorCode::QUOTA_EXCEEDED);
        }
    }
}
