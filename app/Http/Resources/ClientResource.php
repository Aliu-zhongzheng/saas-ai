<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Client list / store DTO — the minimum fields needed by the frontend table.
 * 客户资源：仅暴露 id / name / 关键业务字段 / owner / 时间，不泄露 tenant_id。
 */
class ClientResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'credit_code' => $this->credit_code,
            'tax_no' => $this->tax_no,
            'taxpayer_type' => (int) $this->taxpayer_type,
            'accounting_standard' => (int) $this->accounting_standard,
            'industry' => $this->industry,
            'owner_member_id' => (int) $this->owner_member_id,
            'status' => (int) $this->status,
            'monthly_fee' => $this->monthly_fee !== null ? (float) $this->monthly_fee : null,
            'service_start_date' => $this->service_start_date?->format('Y-m-d'),
            'service_end_date' => $this->service_end_date?->format('Y-m-d'),
            'created_at' => $this->created_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(), // null = 正常；非 null = 软删
        ];
    }
}
