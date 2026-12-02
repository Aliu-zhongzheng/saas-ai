<?php

declare(strict_types=1);

namespace App\Services\Actions\Auth;

use App\Models\User;

/**
 * Update a user's last login timestamp and IP after a successful auth.
 * 在登录成功后更新用户的最近登录时间和 IP。
 *
 * This must run inside the same transaction as token creation — if it fails,
 * we don't want a token issued without the user record being updated.
 * 必须和 token 签发在同一个事务内执行——若更新失败，不能出现 token 已签发但用户未更新的状态。
 */
final class UpdateUserLastLoginAction
{
    /**
     * Execute the update.
     * 执行登录信息更新。
     *
     * @param  User   $user  The authenticated user model.
     * @param  string $ip    Client IP address (from request()->ip()).
     * @return void
     */
    public function execute(User $user, string $ip): void
    {
        $user->update([
            'last_login_at'  => now(config('app.timezone')),
            'last_login_ip'  => $ip,
        ]);
    }
}
