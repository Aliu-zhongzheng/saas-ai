<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate PUT /tenant request body — format only, NO DB checks.
 * 租户更新请求体校验：只做字段格式，不查 DB。
 *
 * Writable fields = basic contact info only. Quotas, plan, status, billing_cycle
 * are owned by the billing/ops layer — NOT exposed through this endpoint.
 * 可写字段只有基础联系信息。quota/plan/status/billing_cycle 属于账单运营层，
 * 此接口不暴露。
 *
 * @see TenantService::update() for the owner-only permission guard.
 */
class UpdateTenantRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'max:100'],
            'short_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'contact_name' => ['sometimes', 'string', 'max:50'],
            'contact_phone' => ['sometimes', 'string', 'max:20'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:120'],
        ];
    }
}
