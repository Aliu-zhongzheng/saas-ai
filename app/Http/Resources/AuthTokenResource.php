<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * DTO returned by register / login / switch-tenant — token + context summary.
 * 登录成功响应体：包含明文 token（仅此次返回）+ 当前租户摘要 + 当前用户摘要。
 *
 * The plaintext token must be stored client-side immediately and never sent
 * back to the server except as a Bearer Authorization header.
 * token 明文客户端需立即存储，后续请求只通过 Bearer Authorization 发送。
 */
class AuthTokenResource extends JsonResource
{
    /**
     * The plaintext Sanctum token string (set explicitly at build time).
     * 明文 Sanctum token 字符串——构建时显式传入，而非从 $this->resource 取。
     *
     * @var string
     */
    public string $token;

    /**
     * AuthTokenResource constructor.
     *
     * @param  mixed  $resource  token model / null (we only use relationship data)
     * @param  string  $token  plaintext token string
     */
    public function __construct($resource, string $token)
    {
        parent::__construct($resource);
        $this->token = $token;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tokenModel = $this->resource;

        return [
            'token' => $this->token,
            'expires_at' => $tokenModel?->expires_at?->toIso8601String(),

            // Current tenant context (resolved by ResolveTenant middleware
            // or passed during login flow).
            // 当前租户上下文——登录时的默认租户或 switch-tenant 后的新租户。
            'tenant' => new TenantResource($tokenModel?->tenant ?? null),

            // Current user summary.
            // 当前登录用户的基础信息。
            'user' => new UserResource($tokenModel?->tokenable ?? null),
        ];
    }
}
