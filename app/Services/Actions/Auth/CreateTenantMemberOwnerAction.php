<?php

namespace App\Services\Actions\Auth;

use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use Carbon\Carbon;

/**
 * Seed the first member of a fresh tenant as role='owner'.
 * 租户刚创建时写入第一个成员，角色 owner，is_default=true。
 *
 * This Action MUST be called AFTER both User and Tenant rows exist — the
 * unique FK on tenant_members(tenant_id, user_id) will enforce single
 * ownership.
 * 必须在 User 和 Tenant 都已创建后调用——tenant_members(tenant_id, user_id)
 * 的唯一索引保证一个 user + tenant 组合只建一次。
 */
final class CreateTenantMemberOwnerAction
{
    /**
     * Execute the insert.
     *
     * @param  Tenant  $tenant
     * @param  User  $user
     * @return TenantMember the freshly created member row
     */
    public function execute(Tenant $tenant, User $user): TenantMember
    {
        return TenantMember::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => TenantMember::ROLE_OWNER,
            'status' => TenantMember::STATUS_ACTIVE,
            'is_default' => true,
            'joined_at' => Carbon::now(config('app.timezone')),
        ]);
    }
}
