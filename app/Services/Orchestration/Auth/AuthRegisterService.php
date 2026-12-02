<?php

namespace App\Services\Orchestration\Auth;

use App\Http\Resources\AuthTokenResource;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Actions\Auth\CreateTenantMemberOwnerAction;
use App\Services\Actions\Auth\CreateTenantRecordAction;
use App\Services\Actions\Auth\CreateUserRecordAction;
use App\Services\Actions\Auth\GenerateTenantCodeAction;
use App\Services\Actions\Auth\ValidatePhoneUniqueAction;
use App\Services\Actions\Common\WriteAuditLogAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Orchestrate the full self-registration pipeline — 0 → User + Tenant + Token.
 * 编排自助注册全流程：从 0 创建 User + 默认 Tenant(owner) + 签发 token。
 *
 * Transaction wraps steps 3-5; steps 1-2 are pre-flight checks that do not
 * need rollback protection (phone lookup and code generation are read-only).
 * 步骤 1-2（phone 判重、code 生成）是只读预检，不进事务；
 * 步骤 3-5（User/Tenant/Member 写入）包在事务内保证原子性。
 *
 * Flow:
 *   1) phone unique?
 *   2) generate T+6-char tenant_code (retry ≤ 5)
 *   3) INSERT users
 *   4) INSERT tenants (trial, 14 days)
 *   5) INSERT tenant_members (owner, is_default)
 *   6) create Sanctum token with tenant + device columns
 *   7) write audit log (tenant_id = 0 is fine here)
 *   8) return AuthTokenResource
 */
final class AuthRegisterService
{
    public function __construct(
        private readonly ValidatePhoneUniqueAction $validatePhoneUnique,
        private readonly GenerateTenantCodeAction $generateTenantCode,
        private readonly CreateUserRecordAction $createUser,
        private readonly CreateTenantRecordAction $createTenant,
        private readonly CreateTenantMemberOwnerAction $createOwner,
        private readonly SessionTokenService $sessionToken,
        private readonly WriteAuditLogAction $writeAudit,
    ) {}

    /**
     * Execute the full registration pipeline.
     *
     * @param  array<string, mixed>  $payload  validated RegisterRequest body
     * @param  Request  $request  for audit fields (ip, ua, request_id)
     * @return AuthTokenResource  token + tenant + user summary
     */
    public function handle(array $payload, Request $request): AuthTokenResource
    {
        // --- Pre-flight checks (read-only, no transaction needed) ---
        if (! $this->validatePhoneUnique->execute($payload['phone'])) {
            // Duplicate phone — FormRequest would have caught format;
            // Service catches the DB-level uniqueness.
            // 格式校验已过，DB 级唯一性在 Service 层捕获。
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                response()->json([
                    'code' => \App\Support\ErrorCode::PARAM_INVALID,
                    'message' => 'Phone number is already registered.',
                    'data' => null,
                    'request_id' => (string) $request->attributes?->get('request_id', ''),
                    'timestamp' => now(config('app.timezone'))->toIso8601String(),
                ], 422),
            );
        }

        $tenantCode = $this->generateTenantCode->execute();

        // --- Atomic writes inside one transaction ---
        [$tokenPlain, $tokenModel] = DB::transaction(function () use ($payload, $tenantCode) {
            // 3) Create the user account
            // 写入 users 表，password 由 casts('hashed') 自动 bcrypt。
            $user = $this->createUser->execute($payload);

            // 4) Create default trial tenant
            // 联系人直接取注册人 name/phone/email，注册流程不单独收集。
            $tenant = $this->createTenant->execute([
                'code' => $tenantCode,
                'company_name' => $payload['company_name'],
                'contact_name' => $payload['name'],
                'contact_phone' => $payload['phone'],
                'contact_email' => $payload['email'] ?? null,
            ]);

            // 5) Create owner membership
            // 租户刚创建，写入 owner 成员 + is_default=true。
            $this->createOwner->execute($tenant, $user);

            // 6) Issue token — bind it to the new tenant + device
            // token 绑定刚创建的租户 + 客户端设备信息。
            $tokenResult = $this->sessionToken->createToken(
                user: $user,
                tenantId: $tenant->id,
                deviceId: $payload['device_id'],
                deviceType: $payload['device_type'],
                deviceName: $payload['device_name'] ?? null,
                lastIp: request()?->ip(),
            );

            return [$tokenResult['token'], $tokenResult['model']];
        });

        // --- Post-commit: write audit log (outside transaction — append-only) ---
        // 事务提交后写审计日志——append-only 表，独立于主流程事务。
        $this->writeAudit->execute([
            'tenant_id' => $tokenModel->tenant_id,
            'member_id' => $tokenModel->tokenable_id,
            'action' => AuditLog::ACTION_REGISTER,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'request_id' => (string) $request->attributes?->get('request_id', ''),
            'payload' => [
                'phone' => $payload['phone'],
                'company_name' => $payload['company_name'],
                'tenant_id' => $tokenModel->tenant_id,
            ],
        ]);

        // Load tenant relationship so AuthTokenResource can render it.
        $tokenModel->load(['tenant', 'tokenable']);

        return new AuthTokenResource($tokenModel, $tokenPlain);
    }
}
