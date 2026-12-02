<?php

namespace App\Services\Orchestration\Auth;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Actions\Common\WriteAuditLogAction;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Orchestrate logout for one device (current token) or ALL devices.
 * 编排登出：当前设备登出（删当前 token）或全部设备登出（跨租户删用户全部 token）。
 *
 * Both methods are intentionally thin — the real work lives in
 * SessionTokenService (scope management) and WriteAuditLogAction (trail).
 * 故意保持薄壳——实际删 token 的范围管理在 SessionTokenService，
 * 审计留痕在 WriteAuditLogAction。
 */
final class AuthLogoutService
{
    public function __construct(
        private readonly SessionTokenService $sessionToken,
        private readonly WriteAuditLogAction $writeAudit,
    ) {}

    /**
     * Logout the CURRENT device — revoke this single Sanctum token.
     * 当前设备登出：删掉 Bearer header 对应的这条 token。
     *
     * @param  Request  $request  carries auth:sanctum user + currentAccessToken
     * @return array{revoked: int}
     */
    public function logout(Request $request): array
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        $tenantId = $request->attributes?->get('tenant_id', 0);
        $member = $request->attributes?->get('current_member');

        $revoked = 0;
        if ($token instanceof PersonalAccessToken) {
            $this->sessionToken->revokeToken($token);
            $revoked = 1;
        }

        $this->writeAudit->execute([
            'tenant_id' => $tenantId ?? 0,
            'member_id' => $member?->id ?? null,
            'action' => AuditLog::ACTION_LOGOUT,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'request_id' => (string) $request->attributes?->get('request_id', ''),
            'payload' => [
                'user_id' => $user?->id,
                'device_id' => $token?->device_id,
                'device_type' => $token?->device_type,
            ],
        ]);

        return ['revoked' => $revoked];
    }

    /**
     * Logout ALL devices — revoke every token owned by this user
     * across EVERY tenant.
     * 全部设备登出：跨所有租户撤销该用户的全部 Sanctum token。
     *
     * Scope is intentionally cross-tenant: calling logout-all from Tenant A
     * should also invalidate tokens in Tenant B, not only the current one.
     * 故意跨租户：从租户 A 登出应同时撤销租户 B 的 token。
     *
     * @param  Request  $request
     * @return array{revoked: int} number of token rows deleted
     */
    public function logoutAll(Request $request): array
    {
        $user = $request->user();
        $tenantId = $request->attributes?->get('tenant_id', 0);
        $member = $request->attributes?->get('current_member');

        $revoked = $this->sessionToken->revokeAllUserTokens($user ?? new User());

        $this->writeAudit->execute([
            'tenant_id' => $tenantId ?? 0,
            'member_id' => $member?->id ?? null,
            'action' => AuditLog::ACTION_LOGOUT_ALL,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'request_id' => (string) $request->attributes?->get('request_id', ''),
            'payload' => [
                'user_id' => $user?->id,
                'revoked_count' => $revoked,
            ],
        ]);

        return ['revoked' => $revoked];
    }
}
