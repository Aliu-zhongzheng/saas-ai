<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\SwitchTenantRequest;
use App\Support\ApiResponse;
use App\Services\Orchestration\Auth\AuthContextService;
use App\Services\Orchestration\Auth\AuthDeviceService;
use App\Services\Orchestration\Auth\AuthLoginService;
use App\Services\Orchestration\Auth\AuthLogoutService;
use App\Services\Orchestration\Auth\AuthRegisterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Single entry for all 9 auth endpoints — register, login, context, devices.
 * 身份与登录模块控制器：9 个接口全部放在一个文件，
 * Controller 层只负责取参数、调 Service、返回 ApiResponse，
 * 业务判断全部下沉到 Service。
 *
 * Public endpoints (no auth required):
 *   POST /v1/auth/register
 *   POST /v1/auth/login
 *
 * Protected endpoints (auth:sanctum + tenant middleware):
 *   POST /v1/auth/logout
 *   POST /v1/auth/logout-all
 *   GET  /v1/auth/me
 *   GET  /v1/auth/tenants
 *   POST /v1/auth/switch-tenant    (body: { tenant_id: int })
 *   GET  /v1/auth/devices
 *   DELETE /v1/auth/devices/{id}
 */
final class AuthController extends Controller
{
    public function __construct(
        private readonly AuthRegisterService $registerService,
        private readonly AuthLoginService $loginService,
        private readonly AuthLogoutService $logoutService,
        private readonly AuthContextService $contextService,
        private readonly AuthDeviceService $deviceService,
    ) {}

    // ---------- Public (no auth) ----------

    /**
     * POST /v1/auth/register — self signup → default trial tenant + token.
     * 自助注册：创建 User + 默认 trial 租户（14 天）+ 签发 token，直接登录态。
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $resource = $this->registerService->handle(
            payload: $request->validated(),
            request: $request,
        );

        return ApiResponse::success($resource, 'Registered successfully.', 201);
    }

    /**
     * POST /v1/auth/login — phone + password → token + default tenant.
     * 手机号 + 密码登录：签发 token + 解析默认租户上下文。
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $resource = $this->loginService->handle(
            payload: $request->validated(),
            request: $request,
        );

        return ApiResponse::success($resource, 'Login successful.', 200);
    }

    // ---------- Protected (auth:sanctum + tenant) ----------

    /**
     * POST /v1/auth/logout — revoke current device token.
     * 当前设备登出：仅撤销 Bearer header 对应的这条 token。
     */
    public function logout(Request $request): JsonResponse
    {
        $result = $this->logoutService->logout($request);

        return ApiResponse::success($result, 'Logged out of current device.', 200);
    }

    /**
     * POST /v1/auth/logout-all — revoke ALL user tokens (cross-tenant).
     * 全部设备登出：跨所有租户撤销当前用户的全部 Sanctum token。
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $result = $this->logoutService->logoutAll($request);

        return ApiResponse::success($result, 'Logged out of all devices.', 200);
    }

    /**
     * GET /v1/auth/me — current user + tenant member + device context.
     * 当前登录用户的身份卡片：用户信息 + 当前租户角色 + 当前设备信息。
     */
    public function me(Request $request): JsonResponse
    {
        $result = $this->contextService->me($request);

        return ApiResponse::success($result, 'ok', 200);
    }

    /**
     * GET /v1/auth/tenants — list all tenant memberships (cross-tenant).
     * 当前用户的全部租户 memberships 列表（跨租户 scope），
     * 带 is_default 标记便于前端展示"默认进入的公司"。
     */
    public function tenants(Request $request): JsonResponse
    {
        $result = $this->contextService->listMyTenants($request);

        return ApiResponse::success($result, 'ok', 200);
    }

    /**
     * POST /v1/auth/switch-tenant — switch current token's tenant context.
     * 切换租户：校验归属 → 撤销旧 token → 签发绑定目标租户的新 token。
     * **不修改 is_default**——下次登录仍进原来的默认租户。
     *
     * @throws \Illuminate\Http\Exceptions\HttpResponseException 403 when no membership in target tenant
     */
    public function switchTenant(SwitchTenantRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $resource = $this->contextService->switchTenant(
            targetTenantId: (int) $validated['tenant_id'],
            deviceId: (string) $validated['device_id'],
            deviceType: (string) $validated['device_type'],
            deviceName: $validated['device_name'] ?? null,
            request: $request,
        );

        return ApiResponse::success($resource, 'Switched tenant.', 200);
    }

    /**
     * GET /v1/auth/devices — list all Sanctum tokens (cross-tenant).
     * 当前用户的全部 Sanctum token 列表（跨租户），
     * 每条即一台"设备会话"，用户可选择性注销。
     */
    public function devices(Request $request): JsonResponse
    {
        $result = $this->deviceService->listMyDevices($request);

        return ApiResponse::success($result, 'ok', 200);
    }

    /**
     * DELETE /v1/auth/devices/{id} — revoke a specific device token.
     * 删除指定设备：按 token id 归属校验 → 撤销 → 审计留痕。
     */
    public function destroyDevice(Request $request, int $tokenId): JsonResponse
    {
        $result = $this->deviceService->removeDevice($tokenId, $request);

        return ApiResponse::success($result, 'Device revoked.', 200);
    }
}
