<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * DTO for TenantMember — role + status within a specific tenant.
 * 成员信息：该 user 在某租户下的角色/状态/是否默认进入。
 * used by switch-tenant list, me endpoint.
 */
class TenantMemberResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'role' => $this->role,
            'status' => (int) $this->status,
            'is_default' => (bool) $this->is_default,
            'joined_at' => $this->joined_at?->toIso8601String(),

            // Embed tenant summary — caller needs it for display
            // without a second round-trip.
            // 内嵌租户摘要，switch-tenant 列表直接显示"我在 XX 公司是 owner"。
            'tenant' => $this->whenLoaded('tenant', function () {
                return new TenantResource($this->tenant);
            }),
        ];
    }
}
