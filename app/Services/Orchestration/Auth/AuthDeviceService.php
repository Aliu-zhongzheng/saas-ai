<?php

namespace App\Services\Orchestration\Auth;

use App\Http\Resources\DeviceResource;
use App\Models\AuditLog;
use App\Models\PersonalAccessToken;
use App\Services\Actions\Auth\FindTokenByIdAndUserAction;
use App\Services\Actions\Common\WriteAuditLogAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * List and revoke Sanctum tokens (devices) for the authenticated user.
 * 列出和撤销当前登录用户的 Sanctum token（设备视角）。
 *
 * Scope: cross-tenant. Logout-all and GET devices both operate on ALL
 * tokens owned by this user, not only the current tenant's tokens.
 * 故意跨租户范围——logout-all 和 GET devices 都应返回该用户的全部 token，
 * 不只当前租户的。
 */
final class AuthDeviceService
{
    public function __construct(
        private readonly FindTokenByIdAndUserAction $findTokenById,
        private readonly SessionTokenService $sessionToken,
        private readonly WriteAuditLogAction $writeAudit,
    ) {}

    /**
     * List all Sanctum tokens for this user — across every tenant.
     * 列出当前用户的全部 Sanctum token（跨租户）。
     *
     * The resolved PersonalAccessToken model does NOT use BelongsToTenant,
     * so no scope is applied automatically — we already see everything.
     * PersonalAccessToken 本身不挂 BelongsToTenant，
     * 查询时自动看到全部 token，无需额外 scope 旁路。
     *
     * @return AnonymousResourceCollection<int, DeviceResource>
     */
    public function listMyDevices(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', \App\Models\User::class)
            ->where('tokenable_id', $user->getAuthIdentifier())
            ->orderByDesc('last_used_at')
            ->orderByDesc('created_at')
            ->get();

        return DeviceResource::collection($tokens);
    }

    /**
     * Revoke a specific Sanctum token by id — must belong to current user.
     * 按 id 删除指定 token——必须属于当前登录用户。
     *
     * @param  int  $tokenId
     * @param  Request  $request
     * @return array{revoked: bool}
     */
    public function removeDevice(int $tokenId, Request $request): array
    {
        $user = $request->user();
        $tenantId = $request->attributes?->get('tenant_id', 0);
        $member = $request->attributes?->get('current_member');

        // Ownership guard — throws 404 if token does not belong to current user.
        // 归属校验——不属于当前用户时抛 404 NOT_FOUND。
        $token = $this->findTokenById->execute(
            tokenId: $tokenId,
            userId: (int) $user->getAuthIdentifier(),
        );

        $this->sessionToken->revokeToken($token);

        $this->writeAudit->execute([
            'tenant_id' => $tenantId ?? 0,
            'member_id' => $member?->id ?? null,
            'action' => AuditLog::ACTION_REMOVE_DEVICE,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'request_id' => (string) $request->attributes?->get('request_id', ''),
            'payload' => [
                'removed_token_id' => $token->id,
                'removed_tenant_id' => $token->tenant_id,
                'device_id' => $token->device_id,
                'device_type' => $token->device_type,
            ],
        ]);

        return ['revoked' => true];
    }
}
