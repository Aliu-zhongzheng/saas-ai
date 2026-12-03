<?php

namespace App\Services\Actions\Client;

use App\Models\Client;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Check tenant client quota — throw if reached.
 * 客户配额闸门：在服客户数（status=1 且未软删）>= limit → 409 + QUOTA_EXCEEDED(20002)。
 *
 * 语义约定：
 *   - limit <= 0 视为「不限」，直接 return，不拦截。
 *   - 计费口径 = 在服客户（Client::STATUS_ACTIVE + SoftDeletes 自动排除软删）。
 *     与 QuotaUsageQuery::billingClients() 口径必须严格一致，
 *     改一处必须同步改另一处，避免用量面板与实际闸门出现分叉。
 */
final class CheckClientQuotaAction
{
    /**
     * @throws HttpException(409, QUOTA_EXCEEDED)  limit > 0 且在服客户 >= limit 时抛出
     */
    public function execute(int $tenantId, int $limit): void
    {
        // limit <= 0 = 不限，直接放行
        if ($limit <= 0) {
            return;
        }

        // 计费口径：status=1 + SoftDeletes 自动排除软删
        $activeCount = Client::query()
            ->where('tenant_id', $tenantId)
            ->where('status', Client::STATUS_ACTIVE)
            ->count();

        if ($activeCount >= $limit) {
            throw new HttpException(
                409,
                "客户数已达套餐上限（{$limit} 户），请联系服务方升档",
                null,
                [],
                ErrorCode::QUOTA_EXCEEDED
            );
        }
    }
}
