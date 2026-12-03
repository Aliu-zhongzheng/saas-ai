<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\ApiResponse;
use App\Support\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces read-only mode when the tenant's subscription / trial has expired.
 * 租户订阅/试用到期后进入只读模式：写操作 403，读与导出保留。
 *
 * This middleware MUST run AFTER ResolveTenant — it reads tenant_id from
 * request attributes. It intentionally does NOT revoke tokens because
 * expiry ≠ identity invalidation; the user may still log out, read data,
 * export, or inspect account info.
 * 必须在 ResolveTenant 之后运行（依赖 request attributes 里的 tenant_id）。
 * 与 ResolveTenant 有意不同：到期不是身份失效，不撤销 token；
 * 退出登录、查询、导出、账户检视等路由仍放行。
 *
 * Decision order (strict):
 *   a) No tenant_id in attributes → next()  (defensive; shouldn't happen)
 *   b) Load Tenant → plan_expires_at
 *   c) plan_expires_at is null → next()  (permanent account)
 *   d) expires copy()->endOfDay() is in future → next()  (expiry day still usable)
 *   e) HTTP method ∈ {GET, HEAD, OPTIONS} → next()  (all reads pass)
 *   f) Route name in whitelist → next()
 *      v1.auth.logout, v1.auth.logout-all, v1.auth.me, v1.auth.tenants,
 *      v1.auth.switch-tenant, v1.devices.destroy, v1.documents.export
 *   g) Otherwise → 403 + TENANT_EXPIRED
 *
 * Hard rules:
 *   - NEVER delete tokens here.
 *   - NEVER write usage records here.
 */
class EnsurePlanActive
{
    /**
     * Routes that remain writable (or identity-related) even after expiry.
     * These are the routes a user still needs in order to log out, inspect
     * their account, or export their data before renewing.
     */
    private const WHITELISTED_ROUTE_NAMES = [
        'v1.auth.logout',
        'v1.auth.logout-all',
        'v1.auth.me',
        'v1.auth.tenants',
        'v1.auth.switch-tenant',
        'v1.devices.destroy',
        'v1.documents.export',
    ];

    /**
     * HTTP methods that are inherently read-only.
     */
    private const READ_ONLY_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Handle the incoming request.
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // (a) tenant_id should already be in attributes from ResolveTenant.
        $tenantId = $request->attributes->get('tenant_id');
        if ($tenantId === null) {
            return $next($request);
        }

        // (b) Load tenant + expiry.
        /** @var Tenant|null $tenant */
        $tenant = Tenant::find($tenantId);
        $expires = $tenant?->plan_expires_at;

        // (c) Permanent account — no expiry.
        if ($expires === null) {
            return $next($request);
        }

        // (d) Still within the expiry day? endOfDay keeps the whole calendar day usable.
        if ($expires->copy()->endOfDay()->isFuture()) {
            return $next($request);
        }

        // (e) Read-only HTTP methods always pass.
        if (in_array(strtoupper($request->method()), self::READ_ONLY_METHODS, true)) {
            return $next($request);
        }

        // (f) Whitelisted writable-but-identity/export routes still pass.
        $routeName = $request->route()?->getName();
        if ($routeName !== null && in_array($routeName, self::WHITELISTED_ROUTE_NAMES, true)) {
            return $next($request);
        }

        // (g) Expired + not whitelisted → 403 read-only.
        return ApiResponse::error(
            code: ErrorCode::TENANT_EXPIRED,
            message: '订阅已到期，当前为只读模式：数据可查询与导出，如需继续使用请开通。',
            data: null,
            httpStatus: 403,
        );
    }
}
