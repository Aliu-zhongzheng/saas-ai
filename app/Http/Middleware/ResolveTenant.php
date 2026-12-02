<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\TenantMember;
use App\Support\ApiResponse;
use App\Support\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve and validate tenant context from the authenticated Sanctum token.
 * 从已认证的 Sanctum token 中解析租户上下文，依次校验租户状态与成员状态。
 *
 * Checks performed in order:
 *   1) Token must carry a non-empty tenant_id (expanded column).
 *   2) tenants.status must be 1 (active) — block 0 (disabled) and 2 (frozen).
 *   3) tenant_members must link this user to this tenant with status=1
 *      and role ∈ {owner, admin, accountant, reviewer, viewer}.
 *
 * On any failure the token is immediately revoked and the client receives
 * a structured 4xx error via ApiResponse::error(). On success the tenant_id
 * is injected BOTH into $request->attributes (middleware convention) AND
 * into the Laravel container via app()->instance('current_tenant_id', $id),
 * so that code outside the request pipeline (queue workers, CLI commands
 * that bootstrap from an existing token) can also resolve tenant context.
 * 任一校验失败立即撤销 token 并返回 ApiResponse 结构化错误；
 * 校验通过后 tenant_id 同时写入 request attributes 和 Laravel 容器，
 * 让 pipeline 外的代码也能解析租户上下文。
 */
class ResolveTenant
{
    /**
     * Handle the incoming request.
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        // auth:sanctum must have run before this middleware; if it did not,
        // the framework returns 401 before we are ever invoked.
        if (! $token instanceof PersonalAccessToken) {
            return $next($request);
        }

        $tenantId = $this->extractTenantId($token);

        if ($tenantId === null) {
            $this->revokeToken($token);

            return ApiResponse::error(
                code: ErrorCode::FORBIDDEN,
                message: 'Token is missing tenant context.',
                data: null,
                httpStatus: 403,
            );
        }

        // --- Check tenant status ---
        $tenant = Tenant::find($tenantId);
        if (! $tenant || $tenant->status !== 1) {
            $this->revokeToken($token);

            $message = match ((int) ($tenant?->status ?? -1)) {
                Tenant::STATUS_DISABLED => 'Tenant is disabled.',
                Tenant::STATUS_FROZEN => 'Tenant is frozen due to billing.',
                default => 'Tenant not found.',
            };

            return ApiResponse::error(
                code: ErrorCode::TENANT_DISABLED,
                message: $message,
                data: null,
                httpStatus: 403,
            );
        }

        // --- Check tenant member status & role ---
        $member = TenantMember::where('tenant_id', $tenantId)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->whereIn('role', TenantMember::ROLES)
            ->first();

        if (! $member) {
            $this->revokeToken($token);

            return ApiResponse::error(
                code: ErrorCode::TENANT_ACCESS_DENIED,
                message: 'Current user has no active membership in this tenant.',
                data: null,
                httpStatus: 403,
            );
        }

        // --- Resolve passed; inject tenant context into BOTH carriers ---
        // 双写：request attributes（中间件链内）+ Laravel 容器（全局可解析）。
        $request->attributes->set('tenant_id', $tenantId);
        $request->attributes->set('current_member', $member);
        app()->instance('current_tenant_id', $tenantId);

        return $next($request);
    }

    /**
     * Safely extract tenant_id from the token's expanded column.
     */
    private function extractTenantId(PersonalAccessToken $token): ?int
    {
        $tenantId = $token->getAttribute('tenant_id');

        if ($tenantId === null || $tenantId === '') {
            return null;
        }

        return (int) $tenantId;
    }

    /**
     * Revoke the current Sanctum token immediately.
     */
    private function revokeToken(PersonalAccessToken $token): void
    {
        $token->delete();
    }
}
