<?php

namespace App\Services\Orchestration\Auth;

use App\Http\Resources\AuthTokenResource;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Actions\Auth\CheckTenantAndMemberStatusAction;
use App\Services\Actions\Auth\CheckUserStatusAction;
use App\Services\Actions\Auth\FindDefaultTenantMemberAction;
use App\Services\Actions\Auth\FindTokensByUserAndDeviceAction;
use App\Services\Actions\Auth\FindUserByPhoneAction;
use App\Services\Actions\Auth\UpdateUserLastLoginAction;
use App\Services\Actions\Auth\ValidateUserPasswordAction;
use App\Services\Actions\Common\WriteAuditLogAction;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Orchestrate phone + password login → token + default tenant context.
 * 编排手机号 + 密码登录：签发 token + 解析默认租户上下文。
 *
 * Audit trail is written on BOTH success and failure paths.
 * 审计在成功和失败两条路径都落 audit_logs。
 *
 * Failure audit rules:
 *   - tenant_id = 0 (NOT NULL — audit_logs 零外键，登录失败时无租户)
 *   - member_id = null (登录失败前尚未确立成员关系)
 *   - phone → 打码 138****0001
 *   - payload 含失败原因枚举：user_not_found / bad_password /
 *     account_disabled / tenant_invalid
 *   - 绝不写密码
 *
 * Flow:
 *   1-5) pre-flight (lookup user, verify password, check status,
 *        resolve default tenant, check tenant.member status)
 *        — any failure → audit then throw
 *   6-10) transactional writes + post-commit success audit
 */
final class AuthLoginService
{
    public function __construct(
        private readonly FindUserByPhoneAction $findUser,
        private readonly ValidateUserPasswordAction $validatePassword,
        private readonly CheckUserStatusAction $checkUserStatus,
        private readonly FindDefaultTenantMemberAction $findDefaultMember,
        private readonly CheckTenantAndMemberStatusAction $checkTenantMember,
        private readonly FindTokensByUserAndDeviceAction $findDeviceTokens,
        private readonly UpdateUserLastLoginAction $updateLastLogin,
        private readonly SessionTokenService $sessionToken,
        private readonly WriteAuditLogAction $writeAudit,
    ) {}

    /**
     * Execute login with audit on every outcome.
     *
     * @param  array<string, mixed>  $payload  validated LoginRequest body
     * @param  Request  $request  for audit fields
     * @return AuthTokenResource
     */
    public function handle(array $payload, Request $request): AuthTokenResource
    {
        // --- Pre-flight wrapped for audit-on-failure ---
        // 用 try/catch 包裹预检段——任意 HttpResponseException 都 catch 住
        // 写审计后再 rethrow，保证成功/失败都留痕。
        try {
            return $this->executePreFlightAndIssue($payload, $request);
        } catch (HttpResponseException $e) {
            // Extract failure reason from exception context
            // 从抛异常的上下文推断失败原因枚举。
            $failureReason = $this->detectFailureReason($e, $payload['phone']);

            // Write failure audit — tenant_id=0 because login failure has no tenant.
            // 登录失败时 tenant_id 传 0（表 NOT NULL，零外键），member_id 可空。
            $this->writeAudit->execute([
                'tenant_id' => 0,
                'member_id' => null,
                'action' => AuditLog::ACTION_LOGIN,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'request_id' => (string) $request->attributes?->get('request_id', ''),
                'payload' => [
                    'phone_masked' => $this->maskPhone($payload['phone']),
                    'device_id' => $payload['device_id'],
                    'device_type' => $payload['device_type'],
                    'failure' => $failureReason,
                ],
            ]);

            // Re-throw so the exception handler renders the structured response.
            throw $e;
        }
    }

    /**
     * Run all pre-flight checks and issue token on success.
     * 预检全部通过后签发 token + 写成功审计。
     */
    private function executePreFlightAndIssue(array $payload, Request $request): AuthTokenResource
    {
        // --- 1) find user ---
        $user = $this->findUser->execute($payload['phone']);

        if (! $user) {
            throw new HttpResponseException(response()->json([
                'code' => \App\Support\ErrorCode::INVALID_CREDENTIALS,
                'message' => 'Phone or password is incorrect.',
                'data' => null,
                'request_id' => (string) $request->attributes?->get('request_id', ''),
                'timestamp' => now(config('app.timezone'))->toIso8601String(),
            ], 401));
        }

        // --- 2) verify password ---
        $this->validatePassword->execute($user->password, $payload['password']);

        // --- 3) guard user status ---
        $this->checkUserStatus->execute($user);

        // --- 4) resolve default tenant (cross-tenant, no scope) ---
        ['member' => $member, 'tenant' => $tenant] = $this->findDefaultMember->execute($user);

        // --- 5) validate tenant + member status ---
        $this->checkTenantMember->execute($tenant->id, $user->id);

        // --- Atomic writes inside transaction ---
        [$tokenPlain, $tokenModel] = DB::transaction(function () use (
            $user, $tenant, $member, $payload,
        ) {
            // 6) Cross-tenant revoke OLD tokens for this device
            $oldTokens = $this->findDeviceTokens->execute($user, $payload['device_id']);
            foreach ($oldTokens as $oldToken) {
                $this->sessionToken->revokeToken($oldToken);
            }

            // 7) Create new token bound to resolved tenant + device
            $tokenResult = $this->sessionToken->createToken(
                user: $user,
                tenantId: $tenant->id,
                deviceId: $payload['device_id'],
                deviceType: $payload['device_type'],
                deviceName: $payload['device_name'] ?? null,
                lastIp: request()?->ip(),
            );

            // 8) Record last login on the user row (moved to Action)
            // 将 last_login 写入移到 Action，Service 层不再直接操作模型
            $this->updateLastLogin->execute($user, request()?->ip() ?? '');

            return [$tokenResult['token'], $tokenResult['model']];
        });

        // --- Success audit ---
        $this->writeAudit->execute([
            'tenant_id' => $tenant->id,
            'member_id' => $member->id,
            'action' => AuditLog::ACTION_LOGIN,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'request_id' => (string) $request->attributes?->get('request_id', ''),
            'payload' => [
                'success' => true,
                'tenant_id' => $tenant->id,
                'member_role' => $member->role,
                'device_id' => $payload['device_id'],
                'device_type' => $payload['device_type'],
            ],
        ]);

        $tokenModel->load(['tenant', 'tokenable']);

        return new AuthTokenResource($tokenModel, $tokenPlain);
    }

    /**
     * Map HTTP status + error code from the exception to a readable reason.
     * 从 HttpResponseException 的响应里读 code 字段，推断失败原因枚举。
     */
    private function detectFailureReason(HttpResponseException $e, string $phone): string
    {
        $content = $e->getResponse()->getContent();
        $data = json_decode((string) $content, true);
        $code = (int) ($data['code'] ?? 0);

        return match ($code) {
            \App\Support\ErrorCode::INVALID_CREDENTIALS => 'bad_password_or_user_not_found',
            \App\Support\ErrorCode::ACCOUNT_DISABLED => 'account_disabled',
            \App\Support\ErrorCode::TENANT_DISABLED, \App\Support\ErrorCode::TENANT_ACCESS_DENIED => 'tenant_invalid',
            default => 'unknown',
        };
    }

    /**
     * Mask a Chinese mobile number: 138****0001.
     * 手机号脱敏：中间 4 位打 ****，绝不写密码/明文 phone。
     */
    private function maskPhone(string $phone): string
    {
        if (strlen($phone) !== 11) {
            return substr($phone, 0, 3).'****'.substr($phone, -4);
        }

        return substr($phone, 0, 3).'****'.substr($phone, 7, 4);
    }
}
