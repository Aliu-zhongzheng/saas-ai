<?php

namespace App\Http\Requests\Document;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /documents/{id}/client — Change document ownership to another client.
 * 归属变更：reason 必填——这是事后对账能解释"为什么换了客户"的唯一字段。
 * 没有理由的归属变更，三个月后没人说得清，对账失去依据。
 */
class ChangeDocumentClientRequest extends FormRequest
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
            'client_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:2', 'max:255'],
        ];
    }

    /**
     * Chinese messages — friendly validation errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'client_id.required' => '请选择目标客户',
            'client_id.integer' => '目标客户选择不正确',
            'reason.required' => '请填写归属变更理由',
            'reason.min' => '理由至少 2 个字符',
            'reason.max' => '理由不得超过 255 个字符',
        ];
    }
}
