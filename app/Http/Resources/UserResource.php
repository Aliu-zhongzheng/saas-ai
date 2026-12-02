<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * DTO for User — no password, no internal auth fields.
 * 用户信息 DTO：暴露给前端的最小字段集，绝不包含 password。
 */
class UserResource extends JsonResource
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
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'avatar' => $this->avatar,
            'status' => (int) $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
