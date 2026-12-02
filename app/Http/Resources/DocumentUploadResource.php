<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Single DocumentUpload event row — timeline item for detail view.
 * 事件条目 DTO：只输出前端时间线需要的字段；uploader 预加载以避免 N+1。
 */
class DocumentUploadResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'action' => $this->action,
            'action_label' => $this->label(),
            'client_id' => (int) $this->client_id,
            'from_client_id' => $this->from_client_id !== null ? (int) $this->from_client_id : null,
            'to_client_id' => $this->to_client_id !== null ? (int) $this->to_client_id : null,
            'uploaded_by' => (int) $this->uploaded_by,
            // uploader_name — relation may be missing if member left; use whenLoaded
            // to avoid E-relation errors when uploader wasn't preloaded.
            'uploader_name' => $this->whenLoaded('uploader', fn () => $this->uploader?->user?->name),
            'source' => $this->source,
            'reason' => $this->reason,
            'ip' => $this->ip,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
