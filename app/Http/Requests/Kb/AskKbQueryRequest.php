<?php

namespace App\Http\Requests\Kb;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /kb/query — 知识库问答参数。
 *
 * FormRequest 只做格式校验；
 *   - client_id 属于本租户由 SearchKnowledgeAction 的可见性过滤兜住
 *     （跨租户 ID → 0 命中，返回 hit=false，不报错）
 *   - 业务校验（长度）由 AskKnowledgeAction 再兜底 422 + 10001
 */
class AskKbQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'question'   => ['required', 'string', 'min:4', 'max:500'],
            'client_id'  => ['nullable', 'integer'],
            'limit'      => ['nullable', 'integer', 'min:1', 'max:5'],
        ];
    }
}
