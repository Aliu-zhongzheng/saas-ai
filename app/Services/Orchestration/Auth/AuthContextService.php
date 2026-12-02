<?php

namespace App\Services\Orchestration\Auth;

use App\Http\Resources\DeviceResource;
use App\Http\Resources\TenantMemberResource;
use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use App\Models\TenantMember;
use App\Services\Actions\Auth\CheckTenantAndMemberStatusAction;
use App\Services\Actions\Common\WriteAuditLogAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Identity and tenancy context for the authenticated user.
 * 当前登录用户的身份与租户上下文：me（查自己）+ list-my-tenants + switch-tenant。
 *
 * All three are read from / modify the SAME context — ResolveTenant middleware
 * has already set $request->attributes->tenant_id and ->current_member.
 * 三个入口都基于 ResolveTenant 已经注入的 request attributes。
 */
final class AuthContextService
{
    public function __construct(
        private readonly CheckTenantAndMemberStatusAction $checkTenantMember,
        private readonly SessionTokenService $sessionToken,
        private readonly WriteAuditLogAction $writeAudit,
    ) {}

    /**
     * Return the authenticated user's identity + current tenant context + device.
     * 返回当前登录用户的身份信息 + 当前租户成员信息 + 当前设备信息。
     *
     * @return array{user: UserResource, member: TenantMemberResource, current_device: DeviceResource|null}
     */
    public function me(Request $request): array
    {
        $user = $request->user();
        $tenantId = (int) $request->attributes?->get('tenant_id');
        $member = $request->attributes?->get('current_member');

        // Current device = the Sanctum token that resolved this request.
        // 当前设备 = 解析本次请求的 Sanctum token。
        $currentToken = $user?->currentAccessToken();

        // Ensure the tenant relationship is loaded so TenantMemberResource
        // includes tenant data (it uses whenLoaded). Without this,
        // member.tenant is omitted from the response.
        $member?->loadMissing('tenant');

        return [
            'user' => new UserResource($user),
            'member' => new TenantMemberResource($member),
            'current_device' => $currentToken ? new DeviceResource($currentToken) : null,
        ];
    }

    /**
     * List all tenant memberships for the authenticated user — cross-tenant.
     * 列出当前用户的全部租户 memberships（跨租户 scope，因为 ResolveTenant
     * 已注入 tenant_id，BelongsToTenant trait 会自动加过滤）。
     *
     * We use withoutTenantScope() because BelongsToTenant would otherwise
     * return only the current token's tenant — not all tenants this user
     * belongs to.
     * 必须用 withoutTenantScope() 跨租户查，否则只返回当前 token 所属租户。
     *
     * @return AnonymousResourceCollection<int, TenantMemberResource>
     */
    public function listMyTenants(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        // Cross-tenant membership lookup — BelongsToTenant scope is bypassed.
        // 跨租户查 members，with('tenant') 预加载租户摘要。
        $memberships = TenantMember::withoutTenantScope()
            ->with('tenant')
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->whereIn('role', TenantMember::ROLES)
            ->orderBy('is_default', 'desc') // default tenant first
            ->orderBy('joined_at', 'asc')
            ->get();

        return TenantMemberResource::collection($memberships);
    }

    /**
     * Switch the current token's tenant context and re-issue a fresh token.
     * 切换租户上下文：校验目标 tenant 归属 → 撤销旧 token → 签发新 token。
     *
     * IMPORTANT: does NOT change tenant_members.is_default.
     * is_default means "which tenant to enter on NEXT login". Switching is a
     * one-time context change — the user's default should remain their
     * originally configured entry point, otherwise they'd find themselves in
     * the wrong company next time they log in fresh.
     * **不修改 is_default**——is_default 语义是"下次登录进哪家"，
     * 切换只是本次请求的临时上下文，改了会让用户下次登录进错公司。
     *
     * deviceId/deviceType are passed explicitly from SwitchTenantRequest so
     * that the re-issued token has client-confirmed device identifiers,
     * not whatever the current token happened to carry.
     * deviceId/deviceType 由 SwitchTenantRequest 显式传入——
     * 让新签发的 token 使用客户端确认的设备标识。
     *
     * @param  int  $targetTenantId
     * @param  string  $deviceId  from SwitchTenantRequest
     * @param  string  $deviceType  pc or app
     * @param  string|null  $deviceName  optional
     * @param  Request  $request
     * @return \App\Http\Resources\AuthTokenResource
     */
    public function switchTenant(
        int $targetTenantId,
        string $deviceId,
        string $deviceType,
        ?string $deviceName,
        Request $request,
    ): \App\Http\Resources\AuthTokenResource {
        $user = $request->user();
        $currentToken = $user?->currentAccessToken();
        $currentTenantId = (int) $request->attributes?->get('tenant_id');

        // Same tenant — no-op.
        if ($targetTenantId === $currentTenantId) {
            $currentToken?->load(['tenant', 'tokenable']);
            return new \App\Http\Resources\AuthTokenResource($currentToken, '');
        }

        // Pre-flight: validate user actually belongs to target tenant.
        $this->checkTenantMember->execute($targetTenantId, (int) $user->getAuthIdentifier());

        // --- Atomic revoke + reissue ---
        [$tokenPlain, $tokenModel] = DB::transaction(function () use (
            $user,
            $targetTenantId,
            $deviceId,
            $deviceType,
            $deviceName,
            $currentToken,
        ) {
            // Revoke old token — then issue a fresh one bound to target tenant.
            if ($currentToken instanceof PersonalAccessToken) {
                $this->sessionToken->revokeToken($currentToken);
            }

            $tokenResult = $this->sessionToken->createToken(
                user: $user,
                tenantId: $targetTenantId,
                deviceId: $deviceId,
                deviceType: $deviceType,
                deviceName: $deviceName,
                lastIp: request()?->ip(),
            );

            return [$tokenResult['token'], $tokenResult['model']];
        });

        // --- Audit trail ---
        $this->writeAudit->execute([
            'tenant_id' => $targetTenantId,
            'member_id' => $request->attributes?->get('current_member')?->id ?? null,
            'action' => AuditLog::ACTION_SWITCH_TENANT,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'request_id' => (string) $request->attributes?->get('request_id', ''),
            'payload' => [
                'from_tenant_id' => $currentTenantId,
                'to_tenant_id' => $targetTenantId,
                'device_id' => $deviceId,
            ],
        ]);

        $tokenModel->load(['tenant', 'tokenable']);

        return new \App\Http\Resources\AuthTokenResource($tokenModel, $tokenPlain);
    }
}
