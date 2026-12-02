<?php

namespace App\Services\Actions\Client;

use App\Models\Client;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Check tenant client quota — throw if reached.
 * 客户配额检查：数未软删客户，>= limit → 409 + QUOTA_EXCEEDED(20002)。
 *
 * SoftDeletes 默认 scope 只返回未软删行 → 直接 count() 即可，
 * 无需显式排除 deleted_at IS NOT NULL。
 */
final class CheckClientQuotaAction
{
    /**
     * @throws HttpException(409, QUOTA_EXCEEDED)
     */
    public function execute(int $tenantId, int $limit): void
    {
        $activeCount = Client::where('tenant_id', $tenantId)->count();

        if ($activeCount >= $limit) {
            throw new HttpException(409, 'Tenant client quota reached.', null, [], ErrorCode::QUOTA_EXCEEDED);
        }
    }
}
