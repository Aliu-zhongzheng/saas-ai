<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * DTO for a Sanctum access token as a "device record".
 * 设备信息：一个 token 即一台设备，used by GET devices + me.current_device。
 *
 * Does NOT expose the plaintext token — that is only returned at creation
 * time (see AuthTokenResource). Subsequent device listings only show metadata.
 * 绝不暴露 token 明文——明文只在创建时返回一次（AuthTokenResource），
 * 后续设备列表只返回元数据。
 */
class DeviceResource extends JsonResource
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
            'device_type' => $this->device_type,
            'device_name' => $this->device_name,
            'last_ip' => $this->last_ip,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
