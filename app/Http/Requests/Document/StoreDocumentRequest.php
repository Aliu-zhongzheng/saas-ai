<?php

namespace App\Http\Requests\Document;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate POST /documents batch structure only.
 * 只校验批次结构（文件数量 + 必填字段）——单文件类型/大小校验在
 * StoreDocumentFileAction 里做，这样一条不合格不会让整批 422，
 * 而是逐条返回 failed + 原因（整批语义）。
 */
class StoreDocumentRequest extends FormRequest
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
            'files' => ['required', 'array', 'min:1', 'max:4'],
            'files.*' => ['required', 'file'],
            'client_id' => ['required', 'integer'],
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'doc_type' => ['nullable', 'in:invoice,bank_receipt,expense,voucher,other'],
            'source' => ['required', 'in:pc,app,app_camera,api'],
        ];
    }

    /**
     * Chinese messages — friendly errors for validation failures.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'files.required' => '请至少上传一个文件',
            'files.min' => '请至少上传一个文件',
            'files.max' => '单次最多上传 4 个文件，请分批提交',
            'files.*.required' => '文件项不能为空',
            'files.*.file' => '文件项格式不正确',
            'client_id.required' => '请选择归属客户',
            'client_id.integer' => '客户选择不正确',
            'period.required' => '请指定账期',
            'period.regex' => '账期格式必须为 YYYY-MM',
            'doc_type.in' => '单据类型不支持',
            'source.required' => '请指定上传渠道',
            'source.in' => '上传渠道只能是 pc / app / app_camera / api',
        ];
    }
}
