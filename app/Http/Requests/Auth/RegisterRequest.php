<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate auth/register request body — format only, NO DB checks.
 * 注册请求体校验：只做字段格式校验，不做数据库查询。
 *
 * DB checks (phone uniqueness) are performed inside Service/Actions
 * to keep FormRequest lightweight and skippable in command-line contexts.
 * 手机号重复等数据库校验在 Service 层执行，FormRequest 只负责格式。
 */
class RegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * 注册是公开接口，不要求认证。
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     * 规则见注释：phone 中国 11 位，password 8-72 字符无 confirmed。
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            // --- Account ---
            // 登录账号字段
            'name' => ['required', 'string', 'max:50'],
            'phone' => ['required', 'string', 'regex:/^1[3-9]\d{9}$/'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
            'email' => ['nullable', 'string', 'email', 'max:120'],

            // --- Company (becomes tenants.name) ---
            // 公司名称，注册时自动创建默认租户（trial 套餐 14 天）。
            'company_name' => ['required', 'string', 'max:100'],

            // --- Device token ---
            // 设备识别信息，配合 personal_access_tokens 扩列实现"一设备一租户一 token"。
            'device_id' => ['required', 'string', 'max:64'],
            'device_type' => ['required', 'string', 'in:pc,app'],
            'device_name' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Phone must be a valid 11-digit Chinese mobile number.',
            'password.min' => 'Password must be at least 8 characters.',
            'password.max' => 'Password must not exceed 72 characters.',
            'device_type.in' => 'Device type must be pc or app.',
        ];
    }
}
