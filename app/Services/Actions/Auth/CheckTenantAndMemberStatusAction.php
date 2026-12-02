<?php

namespace App\Services\Actions\Auth;

use App\Models\Tenant;
use App\Models\TenantMember;
use App\Support\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Validate tenant.status + tenant_member.status for a known target pair.
 * 校验指定租户 + 成员状态：tenant 必须 status=1，member 必须 status=1
 * 且 role 在合法列表中。
 *
 * Unlike ResolveTenant middleware (which runs post-auth and derives tenant
 * from token), this Action is called BEFORE token creation — e.g. login
 * flow, switch-tenant flow, both of which know the target tenant_id ahead
 * of time.
 * 不同于 ResolveTenant 中间件（认证后从 token 推导租户），本 Action
 * 在 token 创建前调用——登录、switch-tenant 都已知目标 tenant_id。
 *
 * @throws HttpResponseException on any failure (403 + matching error code)
 */
final class CheckTenantAndMemberStatusAction
{
    /**
     * Execute the combined check.
     *
     * @param  int  $tenantId
     * @param  int  $userId
     */
    public function execute(int $tenantId, int $userId): void
    {
        $tenant = Tenant::find($tenantId);

        if (! $tenant || (int) $tenant->status !== Tenant::STATUS_ACTIVE) {
            $message = match ((int) ($tenant?->status ?? -1)) {
                Tenant::STATUS_DISABLED => 'Target tenant is disabled.',
                Tenant::STATUS_FROZEN => 'Target tenant is frozen due to billing.',
                default => 'Target tenant does not exist.',
            };

            throw new HttpResponseException(response()->json([
                'code' => ErrorCode::TENANT_DISABLED,
                'message' => $message,
                'data' => null,
                'request_id' => (string) request()?->attributes?->get('request_id', ''),
                'timestamp' => now(config('app.timezone'))->toIso8601String(),
            ], 403));
        }

        $member = TenantMember::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->whereIn('role', TenantMember::ROLES)
            ->first();

        if (! $member) {
            throw new HttpResponseException(response()->json([
                'code' => ErrorCode::TENANT_ACCESS_DENIED,
                'message' => 'You do not have an active membership in this tenant.',
                'data' => null,
                'request_id' => (string) request()?->attributes?->get('request_id', ''),
                'timestamp' => now(config('app.timezone'))->toIso8601String(),
            ], 403));
        }
    }
}
