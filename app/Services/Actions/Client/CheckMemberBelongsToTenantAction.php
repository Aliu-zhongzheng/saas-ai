<?php

namespace App\Services\Actions\Client;

use App\Models\TenantMember;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Verify a member belongs to the given tenant — used when transferring client ownership.
 * 编辑客户 owner_member_id 时必须确认新负责人属于本租户（会计交接场景）。
 * 不存在 / 跨租户 → 一律 404，不泄露成员是否存在。
 */
final class CheckMemberBelongsToTenantAction
{
    /**
     * @throws HttpException(404, NOT_FOUND)
     */
    public function execute(int $tenantId, int $memberId): void
    {
        $exists = TenantMember::where('tenant_id', $tenantId)->whereKey($memberId)->exists();

        if (! $exists) {
            throw new HttpException(
                404,
                'Member not found.',
                null,
                [],
                ErrorCode::NOT_FOUND,
            );
        }
    }
}
