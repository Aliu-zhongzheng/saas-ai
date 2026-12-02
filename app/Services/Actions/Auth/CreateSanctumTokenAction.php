<?php

namespace App\Services\Actions\Auth;

use App\Models\User;
use Carbon\Carbon;
use Laravel\Sanctum\NewAccessToken;

/**
 * Wrap Sanctum's User::createToken() so Service layer stays model-free.
 * 封装 Laravel Sanctum 的 User::createToken()——Service 层不直接调框架 API。
 *
 * **Key difference from vanilla Sanctum**: passes project-specific columns
 * (tenant_id, device_id, device_type, device_name, last_ip) as $extra in
 * the 4th parameter, so that the very first INSERT already satisfies all
 * NOT NULL constraints on the expanded personal_access_tokens table.
 * 核心差异：第 4 参数 $extra 传项目扩列字段，
 * 第一次 INSERT 就满足所有 NOT NULL 约束。
 *
 * Token name format: "{device_type}:{device_id}".
 * Token expiry rules: pc = +8h, app = +30d (non-negotiable — Sanctum null = permanent).
 * 过期按 device_type 分档，不可省略（Sanctum 默认 null = 永久有效）。
 */
final class CreateSanctumTokenAction
{
    /**
     * Execute token creation — all expanded columns included in first INSERT.
     *
     * @param  User  $user
     * @param  int  $tenantId  target tenant id (NOT NULL — required at INSERT time)
     * @param  string  $deviceId  stable device fingerprint
     * @param  string  $deviceType  pc or app
     * @param  string|null  $deviceName  optional display name
     * @param  string|null  $lastIp  request IP
     * @return NewAccessToken
     */
    public function execute(
        User $user,
        int $tenantId,
        string $deviceId,
        string $deviceType,
        ?string $deviceName,
        ?string $lastIp,
    ): NewAccessToken {
        $now = Carbon::now(config('app.timezone'));

        $tokenName = "{$deviceType}:{$deviceId}";

        // Expire by device_type.
        $expiresAt = match ($deviceType) {
            'pc' => $now->copy()->addHours(8),
            'app' => $now->copy()->addDays(30),
            default => $now->copy()->addDays(7),
        };

        // ALL project-specific columns must be present in the INSERT —
        // the migration has tenant_id NOT NULL and Sanctum doesn't know
        // about our custom schema. User::createToken override merges
        // this $extra into the first and only INSERT.
        // 所有项目扩列必须在 INSERT 时就存在——迁移定义 tenant_id NOT NULL，
        // Sanctum 不知道我们的自定义 schema。
        return $user->createToken(
            name: $tokenName,
            abilities: ['*'],
            expiresAt: $expiresAt,
            extra: [
                'tenant_id' => $tenantId,
                'device_id' => $deviceId,
                'device_type' => $deviceType,
                'device_name' => $deviceName,
                'last_ip' => $lastIp,
            ],
        );
    }
}
