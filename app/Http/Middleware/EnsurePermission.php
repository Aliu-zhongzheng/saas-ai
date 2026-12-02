<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use App\Support\ErrorCode;
use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guard route access by tenant-scoped role permissions.
 * 按租户内角色权限守卫路由访问；走别名 'perm'，路由写法 ->middleware(['tenant', 'perm:member.manage'])。
 *
 * Resolution chain:
 *   1) Fetch current_member from request attributes (ResolveTenant MUST run before this —
 *      middleware order ['auth:sanctum', 'tenant', 'perm:...'] is critical).
 *      null → 403 + FORBIDDEN(10003) — config error masked as permission error.
 *   2) Validate role is one of the five known values (owner/admin/accountant/reviewer/viewer).
 *      Unknown → 403 + ROLE_NOT_ALLOWED(20009).
 *   3) Split permission parameter by comma → ALL must pass ("全部满足" semantics).
 *      Missing → 403 + FORBIDDEN(10003).
 *
 * 解析链：
 *   1) 从 request attributes 取 current_member（必须在 tenant 中间件之后运行）。
 *      null → 配置错误，对外统一 403 + 10003。
 *   2) 角色值合法性校验（必须是五个已知角色之一）。非法 → 403 + 20009。
 *   3) 按逗号拆分多权限点 → "全部满足" 语义，缺任何一个都拒绝。
 */
class EnsurePermission
{
    /**
     * Handle the incoming request.
     *
     * @param  \Closure(Request): Response  $next
     * @param  string  $permission  Single dot.permission OR comma-separated list, e.g. "member.manage" or "member.manage,tenant.view".
     */
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $member = $request->attributes->get('current_member');

        // ResolveTenant must have set current_member; if null the middleware order
        // is wrong (e.g. 'perm:...' appears before 'tenant' in the group).
        // Mask as 403 + FORBIDDEN — externally same as a real permission denial;
        // admins can diff 10003 vs 20009 in logs to spot misconfiguration.
        if ($member === null) {
            return ApiResponse::error(
                code: ErrorCode::FORBIDDEN,
                message: 'Permission guard cannot resolve member context.',
                data: null,
                httpStatus: 403,
            );
        }

        /** @var string $role */
        $role = (string) $member->role;

        // --- Role must be one of the five known tenant roles ---
        // 角色非法：独立错误码 20009，让前端区分"角色配置脏数据" vs "单纯无权限"。
        if (! Permissions::isValidRole($role)) {
            return ApiResponse::error(
                code: ErrorCode::ROLE_NOT_ALLOWED,
                message: "Role '{$role}' is not a valid tenant role.",
                data: null,
                httpStatus: 403,
            );
        }

        // --- Parse permission(s) — comma-separated → ALL must be satisfied ---
        // 逗号分隔 → "全部满足" 语义；缺任何一个权限点都返回 403。
        // overlay 来自 tenant_members.permissions JSON 列，成员级临时扩权（只加不减）。
        $overlay = is_array($member->permissions) ? $member->permissions : [];

        $requiredPoints = array_map('trim', explode(',', $permission));
        foreach ($requiredPoints as $point) {
            if (! Permissions::allows($role, $point, $overlay)) {
                return ApiResponse::error(
                    code: ErrorCode::FORBIDDEN,
                    message: 'You do not have permission to perform this action.',
                    data: null,
                    httpStatus: 403,
                );
            }
        }

        return $next($request);
    }
}
