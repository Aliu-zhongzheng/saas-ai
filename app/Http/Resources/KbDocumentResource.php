<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * KbDocumentResource — 知识库文档列表/详情的序列化。
 * 隐藏 content_hash、file_path、uploaded_by 等内部字段。
 *
 * 列表页（index）：不返回 file_path / content_hash / chunks 全量。
 * 详情页（show）：带 preloaded chunks（最多 20 条）。
 */
class KbDocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'category' => $this->category,
            'doc_type' => $this->doc_type,
            'chunk_count' => $this->chunk_count,
            'token_count' => $this->token_count,
            'status' => $this->status,
            'visibility' => $this->visibility,
            'client_id' => $this->client_id,
            'version' => $this->version,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
