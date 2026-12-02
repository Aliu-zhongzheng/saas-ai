<?php

namespace App\Services\Actions\Auth;

use App\Models\PersonalAccessToken;
use App\Models\User;

/**
 * Delete ALL Sanctum tokens owned by a user — across all tenants.
 * 跨租户删除某用户的全部 Sanctum token。
 *
 * Called by logout-all. Purposefully cross-tenant scope so that logging out
 * from Tenant A also invalidates tokens in Tenant B.
 * 故意跨租户范围，保证在租户 A logout-all 同时撤销租户 B 的 token。
 */
final class RevokeUserTokensAction
{
    /**
     * @param  User  $user
     * @return int number of rows deleted
     */
    public function execute(User $user): int
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->delete();
    }
}
