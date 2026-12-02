<?php

namespace App\Services\Actions\Auth;

use App\Models\PersonalAccessToken;

/**
 * Back-fill the project-specific device columns on a freshly-created token.
 * 对刚创建的 Sanctum token 回写本项目扩列字段（tenant_id / device_* / last_ip）。
 *
 * Laravel Sanctum does not know about our expanded schema — User::createToken()
 * only writes the vendor columns. We patch the remaining fields here,
 * keeping the Service layer free of Eloquent save() calls.
 * Laravel Sanctum 不知道本项目扩列——User::createToken() 只写 vendor 原始字段。
 * 本 Action 补写剩余字段，让 Service 层不出现 Eloquent save()。
 */
final class SetTokenDeviceColumnsAction
{
    /**
     * Execute the fill + save.
     *
     * @param  PersonalAccessToken  $token
     * @param  array<string, mixed>  $columns  tenant_id, device_id, device_type, device_name, last_ip
     */
    public function execute(PersonalAccessToken $token, array $columns): void
    {
        $token->forceFill($columns)->save();
    }
}
