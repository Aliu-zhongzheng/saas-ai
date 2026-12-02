<?php

namespace App\Services\Actions\Auth;

use App\Models\User;

/**
 * Look up a user by phone — returns null when the number is not registered.
 * 按手机号查 User，未注册返回 null。
 */
final class FindUserByPhoneAction
{
    /**
     * @param  string  $phone
     * @return User|null
     */
    public function execute(string $phone): ?User
    {
        return User::where('phone', $phone)->first();
    }
}
