<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate PUT /tenant/members/{id}/role — format only.
 * 成员角色变更请求体校验：只做格式（role 必填且在合法值内），
 * 权限校验 + 业务约束（不能改 owner、不能改自己）在 MemberService 里做。
 */
class UpdateMemberRoleRequest extends FormRequest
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
            'role' => [
                'required',
                'string',
                'in:owner,admin,accountant,reviewer,viewer',
            ],
        ];
    }
}
