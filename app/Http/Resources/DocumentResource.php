<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Document list DTO — 15 fields, no internal paths/hashes leaked.
 * 不输出 file_path / file_hash（内部字段），只给前端业务关心的信息。
 */
class DocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'client_id' => (int) $this->client_id,
            'client_name' => $this->whenLoaded('client', fn () => $this->client?->name),
            'doc_type' => $this->doc_type,
            'period' => $this->period,
            'file_name' => $this->file_name,
            'file_ext' => $this->file_ext,
            'mime_type' => $this->mime_type,
            'file_size' => (int) $this->file_size,
            'source' => $this->source,
            'status' => (int) $this->status,
            'risk_level' => (int) $this->risk_level,
            'risk_flag_count' => (int) $this->risk_flag_count,
            'ocr_confidence'  => $this->ocr_confidence !== null ? (float) $this->ocr_confidence : null,
            'missing_fields' => $this->missing_fields ?? [],
            'needs_completion' => ! empty($this->missing_fields),
            'invoice_no' => $this->invoice_no,
            'created_at' => $this->created_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at
                ? \Illuminate\Support\Carbon::parse($this->reviewed_at)->toIso8601String()
                : null,
        ];
    }
}
