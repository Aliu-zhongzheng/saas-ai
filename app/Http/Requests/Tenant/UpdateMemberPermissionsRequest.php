<?php

namespace App\Http\Requests\Tenant;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validate PUT /tenant/members/{id}/permissions — format only.
 * 成员 overlay 权限变更请求体校验：只做格式（permissions 必须出现且是数组，元素在 GRANTABLE_POINTS 白名单内），
 * 权限校验 + 业务约束（owner-only、不能授给 owner/自己）在 MemberService 里做。
 *
 * Uses 'present' (not 'sometimes') — field MUST be present (can be null or []).
 * This distinguishes "clear permissions" (pass permissions: []) from
 * "didn't send the field" (which would be a client bug → 422).
 * 使用 present（不是 sometimes）——字段必须出现（可为 null 或 []）。
 * 这样区分"清空权限（发 permissions: []）"和"根本没传这个字段（客户端 bug → 422）"。
 */
class UpdateMemberPermissionsRequest extends FormRequest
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
            'permissions' => ['present', 'nullable', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::GRANTABLE_POINTS)],
        ];
    }
}
