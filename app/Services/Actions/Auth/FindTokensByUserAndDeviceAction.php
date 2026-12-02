<?php

namespace App\Services\Actions\Auth;

use App\Models\PersonalAccessToken;
use App\Models\User;

/**
 * Find ALL Sanctum tokens for a given user + device pair — across tenants.
 * 查询某用户在某设备上的全部 Sanctum token（跨所有租户）。
 *
 * Why cross-tenant? The unique index uniq_pat_tenant_user_device carries
 * tenant_id, so a device that previously logged into Tenant A will have a
 * separate row than the same device logged into Tenant B. If we only
 * delete by (tenant_id + user_id + device_id), switching tenants would leave
 * stale tokens from the old tenant alive — they can still make API calls
 * until they expire, bypassing "one device → one token" intent.
 * 为什么要跨租户删？唯一索引 uniq_pat_tenant_user_device 带 tenant_id，
 * 同一设备在不同租户登录会创建两条独立 token。
 * 若只按当前租户删，切租户后旧租户 token 残留继续可用，
 * 违反"一设备一 token"语义。
 *
 * Returns an Eloquent Collection — Service decides what to do with them.
 */
final class FindTokensByUserAndDeviceAction
{
    /**
     * Execute the lookup.
     *
     * @param  User  $user
     * @param  string  $deviceId  stable device fingerprint
     * @return \Illuminate\Database\Eloquent\Collection<int, PersonalAccessToken>
     */
    public function execute(User $user, string $deviceId)
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->where('device_id', $deviceId)
            ->get();
    }
}
