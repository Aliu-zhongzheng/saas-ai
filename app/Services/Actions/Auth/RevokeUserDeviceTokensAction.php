<?php

namespace App\Services\Actions\Auth;

use App\Models\PersonalAccessToken;
use App\Models\User;

/**
 * Delete ALL tokens for a user on a specific device — across tenants.
 * 跨租户删除某用户在某设备上的全部 Sanctum token。
 *
 * Called before issuing a fresh token on login. The unique index
 * uniq_pat_tenant_user_device carries tenant_id, so a device logged into
 * Tenant A and Tenant B produces TWO rows. We want ONE device → ONE
 * active token (any tenant), so we clear all.
 * 登录前调用：唯一索引 uniq_pat_tenant_user_device 带 tenant_id，
 * 同一设备在两个租户各登录会生成两条 token。要实现
 * "一设备 → 一个有效 token"，必须跨租户全部清除。
 */
final class RevokeUserDeviceTokensAction
{
    /**
     * @param  User  $user
     * @param  string  $deviceId
     * @return int number of rows deleted
     */
    public function execute(User $user, string $deviceId): int
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->where('device_id', $deviceId)
            ->delete();
    }
}
