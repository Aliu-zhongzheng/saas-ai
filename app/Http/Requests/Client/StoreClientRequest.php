<?php

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate POST /clients — create a new client record under the current tenant.
 * FormRequest 只做格式校验；业务校验（配额、credit_code 唯一性）在 ClientService 里做。
 */
class StoreClientRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'credit_code' => ['nullable', 'string', 'size:18'],
            'tax_no' => ['nullable', 'string', 'max:30'],
            'taxpayer_type' => ['required', 'integer', 'in:1,2'],
            'industry' => ['nullable', 'string', 'max:50'],
            'accounting_standard' => ['required', 'integer', 'in:1,2'],
            'legal_person' => ['nullable', 'string', 'max:50'],
            'contact_name' => ['nullable', 'string', 'max:50'],
            'contact_phone' => ['nullable', 'string', 'max:20'],
            'service_items' => ['nullable', 'array'],
            'service_items.*' => ['in:bookkeeping,annual_report,tax_filing'],
            'monthly_fee' => ['nullable', 'numeric', 'min:0'],
            'service_start_date' => ['nullable', 'date'],
            'service_end_date' => ['nullable', 'date', 'after_or_equal:service_start_date'],
            'status' => ['nullable', 'integer', 'in:0,1,2'],
            'remark' => ['nullable', 'string'],
        ];
    }
}
