<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\AcceptInvitationRequest;
use App\Support\ApiResponse;
use App\Services\Orchestration\Tenant\InvitationService;
use Illuminate\Http\JsonResponse;

/**
 * POST /auth/accept-invitation — public endpoint, no auth required.
 * 公开接口：被邀请人用 code + phone + password 激活加入租户。
 *
 * InvitationService handles all Action dispatch internally via constructor injection.
 * Controller stays thin — one dependency only (InvitationService).
 *
 * Middleware: throttle:5,1 per IP rate limiter.
 * 无 auth、无 tenant context。
 */
final class PublicInvitationController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitationService,
    ) {}

    /**
     * Accept invitation code — resolve membership (new user = account + member in one tx).
     * 公开激活：新用户=账号+成员同一事务，老用户=加成员。
     * 不签发 token——前端拿到响应后提示"请用手机号+密码登录"。
     *
     * @return JsonResponse 201 + {member_id, user_id, tenant_id, role, user_created, is_default}
     */
    public function accept(AcceptInvitationRequest $request): JsonResponse
    {
        $result = $this->invitationService->accept(
            code: $request->validated('code'),
            phone: $request->validated('phone'),
            password: $request->validated('password'),
            name: $request->validated('name'),
        );

        return ApiResponse::success($result, 'Invitation accepted. Please login.', 201);
    }
}
