<?php

namespace App\Http\Requests\Kb;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /kb/documents — 知识库文档创建。
 *
 * 支持两种形态：
 *   doc_type=qa_pair  → JSON 提交，必填 title/category/question/answer
 *   doc_type=file     → multipart 提交，必填 file/title/category
 *
 * category 白名单：tax / accounting / registration / qa
 * 注：FormRequest 只做格式校验；业务校验（文件大小/类型、content 空/长度、查重、visibility+client_id 组合）在 StoreKbDocumentAction 里。
 */
class StoreKbDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'doc_type' => ['required', 'string', 'in:file,qa_pair'],
            'title' => ['required', 'string', 'max:200'],
            'category' => ['required', 'string', 'in:tax,accounting,registration,qa'],

            // qa_pair 字段
            'question' => ['nullable', 'string', 'required_if:doc_type,qa_pair'],
            'answer' => ['nullable', 'string', 'required_if:doc_type,qa_pair'],

            // file 字段（multipart）
            // 注意：mimes / max 都由 StoreKbDocumentAction 的业务校验覆盖并返回 400，不在这里拦截
            'file' => ['nullable', 'file', 'required_if:doc_type,file'],

            // 可见性
            'visibility' => ['nullable', 'integer', 'in:1,2'],
            'client_id' => ['nullable', 'integer', 'required_if:visibility,2'],
        ];
    }
}
