<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate POST /tenant/invitations — format only.
 * 发送邀请码请求体：只做格式校验（phone 必填、role 可选且合法），
 * phone 对应的 user 是否已在租户、配额等业务约束在 Service 层做。
 */
class StoreInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:20'],
            'role' => ['sometimes', 'string', 'in:owner,admin,accountant,reviewer,viewer'],
            'remark' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
