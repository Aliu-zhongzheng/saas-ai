<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate POST /auth/accept-invitation — public endpoint, no auth.
 * 公开接口：被邀请人用 code + phone 激活加入租户。
 *
 * password 双语义（Service 层负责区分）：
 *   - 新用户：作为初始密码，Service 里 CreateUserRecordAction 自动 bcrypt 后入库。
 *   - 老用户：身份校验凭据，Service 里 ValidateUserPasswordAction 校验匹配。
 * name 仅新用户注册时使用，缺省 Service 兜底为 "用户" + 手机号后 4 位。
 *
 * FormRequest 只做格式校验，业务校验在 InvitationService::accept() 里做。
 */
class AcceptInvitationRequest extends FormRequest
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
            'code' => ['required', 'string', 'size:10'],
            'phone' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
            'name' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
