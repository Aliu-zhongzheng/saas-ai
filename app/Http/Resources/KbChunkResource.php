<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * KbChunkResource — 知识库切片序列化（详情页内联前 20 条）。
 */
class KbChunkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'seq' => $this->seq,
            'content' => $this->content,
            'token_count' => $this->token_count,
        ];
    }
}
