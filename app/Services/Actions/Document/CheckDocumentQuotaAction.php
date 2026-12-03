<?php

namespace App\Services\Actions\Document;

use App\Services\Common\QuotaService;
use App\Services\Common\QuotaUsageQuery;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Check tenant monthly document quota — throw if reached.
 * 月度单据额度闸门：当月 created_at 归期的单据数 >= limit → 409 + QUOTA_EXCEEDED(20002)。
 *
 * 语义约定：
 *   - limit <= 0 视为「不限」，直接 return，不拦截。
 *   - 用量口径 = QuotaUsageQuery::used($tenantId)['documents']，
 *     即 created_at 属当前自然月、SoftDeletes 自动排除软删。
 *   - 本闸门只拦"要新建 documents 行"的路径，duplicate_hit / restore 早退分支不占额度。
 *   - 与 token 额度（QuotaService::RES_TOKENS）无关，是独立的单据数硬闸。
 */
final class CheckDocumentQuotaAction
{
    public function __construct(
        private readonly QuotaService $quotaService,
        private readonly QuotaUsageQuery $usageQuery,
    ) {}

    /**
     * @throws HttpException(409, QUOTA_EXCEEDED)  limit > 0 且当月单据数 >= limit 时抛出
     */
    public function execute(int $tenantId): void
    {
        $limit = $this->quotaService->limit($tenantId, QuotaService::RES_DOCUMENTS);

        // limit <= 0 = 不限，直接放行
        if ($limit <= 0) {
            return;
        }

        $used = $this->usageQuery->used($tenantId)['documents'];

        if ($used >= $limit) {
            throw new HttpException(
                409,
                "本月单据数已达套餐上限（{$limit} 张），可升档或等下月重置",
                null,
                [],
                ErrorCode::QUOTA_EXCEEDED
            );
        }
    }
}
