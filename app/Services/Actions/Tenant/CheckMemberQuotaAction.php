<?php

namespace App\Services\Actions\Tenant;

use App\Models\TenantMember;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Check tenant member quota — throw if reached.
 * 配额检查：数 active 成员，>= limit 抛 409 + MEMBER_LIMIT_EXCEEDED(20005)。
 */
final class CheckMemberQuotaAction
{
    /**
     * @throws HttpException(409, MEMBER_LIMIT_EXCEEDED)
     */
    public function execute(int $tenantId, int $limit): void
    {
        $activeCount = TenantMember::where('tenant_id', $tenantId)
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->count();

        if ($activeCount >= $limit) {
            throw new HttpException(409, 'Tenant member quota reached.', null, [], ErrorCode::MEMBER_LIMIT_EXCEEDED);
        }
    }
}
