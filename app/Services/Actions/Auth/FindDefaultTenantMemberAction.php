<?php

namespace App\Services\Actions\Auth;

use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use App\Support\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Resolve the "default tenant" for a user logging in without explicit context.
 * 登录时为用户解析默认租户：优先 is_default=true 的成员，
 * 其次 status=1 的任意成员（如果用户 is_default 字段异常）。
 *
 * Login flow has NO tenant context yet — BelongsToTenant scope is
 * automatically skipped because resolveCurrentTenantId() returns null.
 * 登录流程尚无租户上下文，TenantMember 的 BelongsToTenant trait
 * 会自动跳过 scope（resolveCurrentTenantId 返回 null），
 * 允许跨租户查"我"的所有 memberships。
 *
 * @return array{tenant: Tenant, member: TenantMember}
 * @throws HttpResponseException 403 + TENANT_ACCESS_DENIED when no active membership
 */
final class FindDefaultTenantMemberAction
{
    /**
     * Execute the lookup.
     *
     * @param  User  $user  authenticated user
     * @return array{tenant: Tenant, member: TenantMember}
     */
    public function execute(User $user): array
    {
        // 1) Preferred: the member row with is_default=true AND status=1.
        $member = TenantMember::withoutTenantScope()
            ->with('tenant')
            ->where('user_id', $user->id)
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->where('is_default', true)
            ->whereIn('role', TenantMember::ROLES)
            ->first();

        // 2) Fallback: any active membership for this user.
        //    Covers edge case: is_default all reset after an admin operation.
        if (! $member) {
            $member = TenantMember::withoutTenantScope()
                ->with('tenant')
                ->where('user_id', $user->id)
                ->where('status', TenantMember::STATUS_ACTIVE)
                ->whereIn('role', TenantMember::ROLES)
                ->first();
        }

        if (! $member) {
            throw new HttpResponseException(response()->json([
                'code' => ErrorCode::TENANT_ACCESS_DENIED,
                'message' => 'Your account has no active tenant membership.',
                'data' => null,
                'request_id' => (string) request()?->attributes?->get('request_id', ''),
                'timestamp' => now(config('app.timezone'))->toIso8601String(),
            ], 403));
        }

        return [
            'member' => $member,
            'tenant' => $member->tenant,
        ];
    }
}
