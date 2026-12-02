<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detailed client archive view — includes document_count + owner name.
 * 客户详情专用：document_count 来自 withCount('documents')，
 * owner_name 预加载到 owner.user.name；列表仍用 ClientResource 保持精简。
 */
class ClientDetailResource extends JsonResource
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
            'legal_person' => $this->legal_person,
            'contact_name' => $this->contact_name,
            'contact_phone' => $this->contact_phone,
            'service_items' => $this->service_items,
            'monthly_fee' => $this->monthly_fee !== null ? (float) $this->monthly_fee : null,
            'service_start_date' => $this->service_start_date?->format('Y-m-d'),
            'service_end_date' => $this->service_end_date?->format('Y-m-d'),
            'owner_member_id' => (int) $this->owner_member_id,
            'owner_name' => $this->whenLoaded('owner', fn () => $this->owner?->user?->name),
            'status' => (int) $this->status,
            'remark' => $this->remark,
            'document_count' => (int) ($this->documents_count ?? 0),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
