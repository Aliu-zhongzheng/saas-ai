<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * DTO for Tenant — identity card of a tenant/subscription.
 * 租户基础信息：核心标识 + 状态 + 套餐概要，
 * 给 my-tenants / switch-tenant / me 接口复用。
 */
class TenantResource extends JsonResource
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
            'code' => $this->code,
            'name' => $this->name,
            'short_name' => $this->short_name,
            'status' => (int) $this->status,
            'plan_code' => $this->plan_code,
            'plan_expires_at' => $this->plan_expires_at?->toIso8601String(),
        ];
    }
}
