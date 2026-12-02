<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateTenantRequest;
use App\Http\Resources\TenantDetailResource;
use App\Support\ApiResponse;
use App\Services\Orchestration\Tenant\TenantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /tenant + PUT /tenant — current tenant management.
 * 租户详情（GET）+ 基础信息更新（PUT）。
 *
 * Middleware order guarantees:
 *   auth:sanctum  → user authenticated via Bearer Sanctum token.
 *   tenant        → ResolveTenant validates tenant_id + injects request attributes.
 *   perm:tenant.view    → any valid role can view (GET).
 *   perm:tenant.update  → owner only (PUT — admin lacks this point).
 */
final class TenantController extends Controller
{
    public function __construct(
        private readonly TenantService $tenantService,
    ) {}

    /**
     * GET /api/v1/tenant — current tenant management detail.
     */
    public function show(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');

        $payload = $this->tenantService->detail($tenantId);

        return ApiResponse::success(
            new TenantDetailResource($payload),
            'ok',
            200,
        );
    }

    /**
     * PUT /api/v1/tenant — update tenant basic contact info (owner only).
     * 仅 owner 可调用。perm:tenant.update 已经在路由层拦截，
     * Service 层再做一次角色校验作为安全网。
     */
    public function update(UpdateTenantRequest $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $payload = $request->validated();

        $result = $this->tenantService->update($tenantId, $payload, $member);

        return ApiResponse::success(
            new TenantDetailResource($result),
            'ok',
            200,
        );
    }
}
