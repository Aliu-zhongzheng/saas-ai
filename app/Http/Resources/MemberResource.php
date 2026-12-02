<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Member list DTO — includes user summary for display in the tenant members table.
 * 成员列表 DTO：带 user 摘要（name/phone），用于成员管理页面显示。
 *
 * Differs from TenantMemberResource (used by switch-tenant):
 *   TenantMemberResource → me/switch-tenant 复用，内嵌 tenant 摘要。
 *   MemberResource        → 本接口专用，内嵌 user 摘要（成员列表需要显示是谁）。
 * 语义区分：TenantMemberResource 是"我在租户 X 的身份"（switch-tenant 用），
 * MemberResource 是"租户里的成员 Y 是谁"（成员列表用），两者方向相反。
 */
class MemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'role' => $this->role,
            'status' => (int) $this->status,
            'joined_at' => $this->joined_at?->toIso8601String(),

            // Overlay points granted on top of role defaults; empty array when none.
            // overlay 授予的额外权限点；无授予时返回空数组。
            'permissions' => $this->permissions ?? [],

            // User summary — eager-loaded by MemberService::list() to avoid N+1.
            // 内嵌用户摘要，MemberService::list() 里 ->with('user') 预加载，避免 N+1。
            'user' => $this->whenLoaded('user', function () {
                return [
                    'id' => (int) $this->user->id,
                    'name' => $this->user->name,
                    'phone' => $this->user->phone,
                ];
            }),
        ];
    }
}
