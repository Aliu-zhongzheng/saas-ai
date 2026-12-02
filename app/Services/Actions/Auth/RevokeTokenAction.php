<?php

namespace App\Services\Actions\Auth;

use App\Models\PersonalAccessToken;

/**
 * Delete one Sanctum token row.
 * 删除单条 Sanctum token 记录。
 */
final class RevokeTokenAction
{
    public function execute(PersonalAccessToken $token): void
    {
        $token->delete();
    }
}
