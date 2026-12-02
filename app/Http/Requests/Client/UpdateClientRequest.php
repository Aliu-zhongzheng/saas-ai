<?php

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /clients/{id} — partial client update (all fields sometimes).
 * 部分更新：rules 全用 sometimes，只校验请求里实际出现的字段。
 * 日期一致性交叉校验放在 Service 层——表单里可能只有一个日期，
 * 依赖 FormRequest after_or_equal 会漏掉。
 */
class UpdateClientRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'credit_code' => ['sometimes', 'nullable', 'string', 'size:18'],
            'tax_no' => ['sometimes', 'nullable', 'string', 'max:30'],
            'taxpayer_type' => ['sometimes', 'required', 'integer', 'in:1,2'],
            'industry' => ['sometimes', 'nullable', 'string', 'max:50'],
            'accounting_standard' => ['sometimes', 'required', 'integer', 'in:1,2'],
            'legal_person' => ['sometimes', 'nullable', 'string', 'max:50'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'service_items' => ['sometimes', 'nullable', 'array'],
            'service_items.*' => ['in:bookkeeping,annual_report,tax_filing'],
            'monthly_fee' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'service_start_date' => ['sometimes', 'nullable', 'date'],
            'service_end_date' => ['sometimes', 'nullable', 'date'],
            'owner_member_id' => ['sometimes', 'required', 'integer'],
            'status' => ['sometimes', 'required', 'integer', 'in:0,1,2'],
            'remark' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.sometimes' => 'name invalid',
            'name.required' => '请填写客户名称',
            'name.max' => '客户名称不得超过 120 个字符',
            'credit_code.size' => '统一社会信用代码必须是 18 位',
            'taxpayer_type.required' => '请选择纳税人类型',
            'taxpayer_type.in' => '纳税人类型不支持',
            'accounting_standard.required' => '请选择会计准则',
            'accounting_standard.in' => '会计准则不支持',
            'service_items.*.in' => '服务项目不支持',
            'monthly_fee.min' => '月度费用不能为负数',
            'status.required' => '请选择客户状态',
            'status.in' => '客户状态不支持',
        ];
    }
}
