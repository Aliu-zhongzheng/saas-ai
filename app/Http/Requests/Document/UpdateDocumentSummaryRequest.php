<?php

namespace App\Http\Requests\Document;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/v1/documents/{id}/summary — manually edit or clear the AI-generated summary.
 * 人工编辑或撤销 AI 摘要——会计复核时可以覆盖 AI 建议，或清空后重新生成。
 *
 * summary 字段约束：
 *   - null / 空串 → 置 null（撤销 AI 摘要）
 *   - 非空字符串 → mb_strlen ≤ 1000（与 documents.summary varchar(1000) 对齐）
 */
class UpdateDocumentSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Permissions middleware enforces perm:document.review.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // 'present' — field MUST be in request body (so we can differentiate "not sent" from "sent null")
        // 'nullable' — allows null or empty string (both mean "clear AI summary")
        // 'string' — when non-null, must be string
        return [
            'summary' => ['present', 'nullable', 'string', 'max:1000'],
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
            'summary.present' => '请传入 summary 字段（可为 null 清空摘要）',
            'summary.string'  => '摘要必须是字符串或 null',
            'summary.max'     => '摘要不得超过 1000 个字符',
        ];
    }
}
