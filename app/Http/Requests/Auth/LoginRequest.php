<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate auth/login request body — format only.
 * 登录请求体校验：只做字段格式校验，不做数据库查询。
 *
 * DB checks (find user, verify password, check tenant membership) happen
 * inside the Service/Actions layer. FormRequest stays lightweight so it
 * can be reused from console commands if needed.
 * 查用户、验密码、查租户 membership 等数据库校验在 Service/Actions 层执行。
 */
class LoginRequest extends FormRequest
{
    /**
     * Login is public — no auth required.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:/^1[3-9]\d{9}$/'],
            'password' => ['required', 'string'],

            // Device identification — Sanctum token carries these columns
            // so that each physical device can be traced and revoked.
            // 设备识别字段：Sanctum token 扩列携带这些值，
            // 实现"一设备一租户一 token"语义。
            'device_id' => ['required', 'string', 'max:64'],
            'device_type' => ['required', 'string', 'in:pc,app'],
            'device_name' => ['nullable', 'string', 'max:50'],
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
            'phone.regex' => 'Phone must be a valid 11-digit Chinese mobile number.',
            'device_type.in' => 'Device type must be pc or app.',
        ];
    }
}
