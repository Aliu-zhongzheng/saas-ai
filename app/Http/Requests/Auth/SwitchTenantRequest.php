<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate switch-tenant request body — format only, NO DB checks.
 * 切换租户请求体校验：只做字段格式校验，不做数据库查询。
 *
 * Ownership checks (does this tenant belong to current user?) happen
 * inside AuthContextService::switchTenant via CheckTenantAndMemberStatusAction.
 * 租户归属校验（该租户是否属于当前用户）在 Service 层通过
 * CheckTenantAndMemberStatusAction 执行，Request 只负责格式。
 *
 * device fields are required because SessionTokenService re-issues a
 * fresh token for the target tenant — we want to bind it to the same
 * physical device so that GetMe can display current_device correctly.
 * 需要 device 字段因为 SessionTokenService 要为目标租户重新签发 token，
 * 绑定到同一物理设备上让 me.current_device 能正确展示。
 */
class SwitchTenantRequest extends FormRequest
{
    /**
     * Authenticated route — auth:sanctum has already run.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Validation rules.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'tenant_id' => ['required', 'integer', 'min:1'],
            'device_id' => ['required', 'string', 'max:64'],
            'device_type' => ['required', 'string', 'in:pc,app'],
        ];
    }

    /**
     * Custom error messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'device_type.in' => 'Device type must be pc or app.',
        ];
    }
}
