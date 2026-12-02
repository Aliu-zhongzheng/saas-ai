<?php

namespace App\Http\Requests\Kb;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /kb/documents/{id} — 知识库文档部分更新。
 *
 * 只允许改 title / category / visibility / client_id。
 * 切片、content、doc_type 等字段不可修改。
 */
class UpdateKbDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'max:200'],
            'category' => ['sometimes', 'string', 'in:tax,accounting,registration,qa'],
            'visibility' => ['sometimes', 'integer', 'in:1,2'],
            'client_id' => ['nullable', 'integer'],
        ];
    }
}
