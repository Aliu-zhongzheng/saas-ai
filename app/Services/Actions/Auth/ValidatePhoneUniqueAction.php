<?php

namespace App\Services\Actions\Auth;

use App\Models\User;

/**
 * Check whether a phone number is already registered.
 * 查询手机号是否已被注册，返回 bool。
 *
 * Action exists so that the Service layer stays free of raw query
 * constructions — the orchestrator only cares about "can I register this
 * phone?" and delegates the exact WHERE clause to this Action.
 * Action 存在让 Service 层不出现 User::where('phone', ...)，
 * 编排层只关心"这个手机号能不能注册"。
 */
final class ValidatePhoneUniqueAction
{
    /**
     * @param  string  $phone  Chinese mobile number
     * @return bool true = available, false = already taken
     */
    public function execute(string $phone): bool
    {
        return ! User::where('phone', $phone)->exists();
    }
}
