<?php

namespace App\Services\Orchestration\Auth;

use App\Models\User;
use App\Services\Actions\Auth\CreateSanctumTokenAction;
use App\Services\Actions\Auth\RevokeTokenAction;
use App\Services\Actions\Auth\RevokeUserDeviceTokensAction;
use App\Services\Actions\Auth\RevokeUserTokensAction;

/**
 * Single entry point for creating and revoking Sanctum tokens.
 * token 签发与撤销的唯一入口——Register / Login / SwitchTenant 都调它。
 *
 * **All expanded columns (tenant_id, device_*) are written in the FIRST
 * INSERT** via CreateSanctumTokenAction → User::createToken($extra).
 * No post-create forceFill needed anymore — the INSERT is complete.
 * 首次 INSERT 就写全所有扩列——不需要事后 forceFill。
 *
 * Expiry: pc = +8h, app = +30d (enforced by CreateSanctumTokenAction).
 * 过期不可省略——Sanctum 默认 null = 永久有效。
 */
final class SessionTokenService
{
    public function __construct(
        private readonly CreateSanctumTokenAction $createSanctumToken,
        private readonly RevokeTokenAction $revokeToken,
        private readonly RevokeUserTokensAction $revokeAllUserTokens,
        private readonly RevokeUserDeviceTokensAction $revokeUserDeviceTokens,
    ) {}

    /**
     * Create a new Sanctum token bound to tenant + device.
     * 创建绑定租户 + 设备的 Sanctum token（扩列一次性写全）。
     *
     * @return array{token: string, model: \App\Models\PersonalAccessToken}
     */
    public function createToken(
        User $user,
        int $tenantId,
        string $deviceId,
        string $deviceType,
        ?string $deviceName = null,
        ?string $lastIp = null,
    ): array {
        $newAccessToken = $this->createSanctumToken->execute(
            user: $user,
            tenantId: $tenantId,
            deviceId: $deviceId,
            deviceType: $deviceType,
            deviceName: $deviceName,
            lastIp: $lastIp,
        );

        return [
            'token' => $newAccessToken->plainTextToken,
            'model' => $newAccessToken->accessToken,
        ];
    }

    /**
     * Revoke one token row.
     */
    public function revokeToken(\App\Models\PersonalAccessToken $token): void
    {
        $this->revokeToken->execute($token);
    }

    /**
     * Revoke ALL tokens owned by a user — cross-tenant.
     */
    public function revokeAllUserTokens(User $user): int
    {
        return $this->revokeAllUserTokens->execute($user);
    }

    /**
     * Revoke all tokens for a user on a specific device — cross-tenant.
     */
    public function revokeAllUserTokensForDevice(User $user, string $deviceId): int
    {
        return $this->revokeUserDeviceTokens->execute($user, $deviceId);
    }
}
