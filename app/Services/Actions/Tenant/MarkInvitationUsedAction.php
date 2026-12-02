<?php

namespace App\Services\Actions\Tenant;

use App\Models\TenantInvitation;
use App\Models\User;

/**
 * Mark an accepted invitation as USED.
 * 标记邀请码已使用：status→USED + used_at + used_by。
 */
final class MarkInvitationUsedAction
{
    public function execute(TenantInvitation $inv, User $user): void
    {
        $inv->status = TenantInvitation::STATUS_USED;
        $inv->used_at = now();
        $inv->used_by = $user->id;
        $inv->save();
    }
}
