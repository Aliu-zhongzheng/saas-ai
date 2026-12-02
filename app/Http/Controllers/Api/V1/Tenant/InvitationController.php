<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreInvitationRequest;
use App\Http\Resources\InvitationResource;
use App\Support\ApiResponse;
use App\Services\Orchestration\Tenant\InvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Issuer-side invitation management (POST/GET/DELETE /tenant/invitations).
 * 签发端邀请管理：签发 / 列表 / 撤销，perm:member.manage 守卫。
 */
final class InvitationController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitationService,
    ) {}

    /**
     * POST /api/v1/tenant/invitations — issue a new invitation code.
     * 签发邀请码：member.manage 权限 + 配额 + user 存在 + 不在租户内 四重校验。
     */
    public function store(StoreInvitationRequest $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $payload = $request->validated();

        $invitation = $this->invitationService->send(
            tenantId: $tenantId,
            payload: $payload,
            actor: $member,
        );

        return ApiResponse::success(
            new InvitationResource($invitation),
            'invitation issued',
            201,
        );
    }

    /**
     * GET /api/v1/tenant/invitations — list all invitations for current tenant.
     * 列出当前租户的邀请码（BelongsToTenant 自动 scope）。
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');

        $invitations = $this->invitationService->list($tenantId);

        return ApiResponse::success(
            InvitationResource::collection($invitations),
            'ok',
            200,
        );
    }

    /**
     * DELETE /api/v1/tenant/invitations/{id} — revoke an unused invitation.
     * 撤销未使用的邀请码（已使用的历史保留）。
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');

        // revoke() 返回 TenantInvitation（status 已更新为 REVOKED）。
        $revoked = $this->invitationService->revoke(
            tenantId: $tenantId,
            invitationId: $id,
            actor: $member,
        );

        // 200 + 信封：项目统一外壳约定。
        return ApiResponse::success(['id' => (int) $revoked->id], 'invitation revoked', 200);
    }
}
