<?php

namespace App\Http\Requests\Document;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/documents/{id}/risk-flags/{flagId} — review a single risk flag.
 * 复核单条风险项：status 必填 2 或 3，remark 可选 ≤ 255 字符。
 */
class ReviewRiskFlagRequest extends FormRequest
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
        return [
            'status' => ['required', 'integer', 'in:2,3'],
            'remark' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
