<?php

namespace App\Services\Actions\Tenant;

use App\Models\TenantMember;
use App\Models\User;

/**
 * Create tenant_members row for an accepted invitation.
 * 加成员：create + joined_at=now()，isDefault 写 is_default 字段。
 *
 * BelongsToTenant will auto-fill tenant_id via creating event; we pass it explicitly.
 * BelongsToTenant 的 creating 事件会自动填 tenant_id，这里显式传也一样。
 */
final class AttachMemberAction
{
    public function execute(
        int $tenantId,
        User $user,
        string $role,
        ?int $invitedBy,
        bool $isDefault,
    ): TenantMember {
        return TenantMember::create([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'role' => $role,
            'status' => TenantMember::STATUS_ACTIVE,
            'invited_by' => $invitedBy,
            'joined_at' => now(),
            'is_default' => $isDefault,
        ]);
    }
}
