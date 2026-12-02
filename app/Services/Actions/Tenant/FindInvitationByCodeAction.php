<?php

namespace App\Services\Actions\Tenant;

use App\Models\TenantInvitation;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Resolve invitation by code — bypass BelongsToTenant (public endpoint no tenant context).
 * 按邀请码查记录：绕过 BelongsToTenant scope（公开接口无 tenant context）。
 *
 * Unified 403 + INVITATION_INVALID for ALL failure modes (not found / wrong status / expired).
 * 三种失败条件合并一个错误码，防枚举——不区分原因给攻击者不同信号。
 */
final class FindInvitationByCodeAction
{
    /**
     * @throws HttpException(403, INVITATION_INVALID)
     */
    public function execute(string $code): TenantInvitation
    {
        $invitation = TenantInvitation::withoutTenantScope()->where('code', $code)->first();

        if (! $invitation
            || $invitation->status !== TenantInvitation::STATUS_UNUSED
            || $invitation->expires_at < now()
        ) {
            throw new HttpException(403, 'Invitation code is invalid or expired.', null, [], ErrorCode::INVITATION_INVALID);
        }

        return $invitation;
    }
}
