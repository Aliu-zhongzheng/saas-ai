<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateMemberPermissionsRequest;
use App\Http\Requests\Tenant\UpdateMemberRoleRequest;
use App\Http\Resources\MemberResource;
use App\Support\ApiResponse;
use App\Services\Orchestration\Tenant\MemberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Member management endpoints — list / role change / remove.
 * 成员管理：列表 / 改角色 / 移除。
 *
 * Middleware chain:
 *   auth:sanctum → tenant → perm:tenant.view (list only) or perm:member.manage (write ops).
 */
final class MemberController extends Controller
{
    public function __construct(
        private readonly MemberService $memberService,
    ) {}

    /**
     * GET /api/v1/tenant/members — full roster incl. removed (status=0).
     * 列出当前租户所有成员（活跃 + 已移除），perm:tenant.view 守卫。
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');

        $members = $this->memberService->list($tenantId);

        return ApiResponse::success(
            MemberResource::collection($members),
            'ok',
            200,
        );
    }

    /**
     * PUT /api/v1/tenant/members/{id}/role — change member role.
     * 改成员角色，perm:member.manage 守卫（owner/admin 才能调），
     * MemberService 再做业务约束（不能改 owner/自己、admin 不能改其他 admin）。
     */
    public function updateRole(UpdateMemberRoleRequest $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');

        $target = $this->memberService->changeRole(
            tenantId: $tenantId,
            memberId: $id,
            newRole: $request->validated('role'),
            actor: $member,
        );

        return ApiResponse::success(
            new MemberResource($target),
            'role updated',
            200,
        );
    }

    /**
     * PUT /api/v1/tenant/members/{id}/permissions — grant or revoke overlay points.
     * 变更成员 overlay 权限点（tenant_members.permissions JSON 列）。
     * perm:member.manage 守卫；MemberService 强制 owner-only（防 admin 自我提权）。
     *
     * Send permissions: [] to clear the overlay entirely.
     * 传 permissions: [] 清空 overlay。
     */
    public function updatePermissions(UpdateMemberPermissionsRequest $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $actor    = $request->attributes->get('current_member');

        $target = $this->memberService->changePermissions(
            tenantId: $tenantId,
            memberId: $id,
            permissions: $request->validated('permissions'),
            actor: $actor,
        );

        return ApiResponse::success(
            new MemberResource($target),
            'permissions updated',
            200,
        );
    }

    /**
     * DELETE /api/v1/tenant/members/{id} — soft-remove a member.
     * 移除成员（软删除 status→0），perm:member.manage 守卫，
     * MemberService 拦 owner 移除 / 自移除。
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');

        $this->memberService->remove(
            tenantId: $tenantId,
            memberId: $id,
            actor: $member,
        );

        // 200 + 信封：项目统一外壳约定，与单元 01 DELETE /auth/devices/{id} 一致。
        return ApiResponse::success(['id' => $id], 'member removed', 200);
    }
}
