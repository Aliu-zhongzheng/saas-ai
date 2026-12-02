<?php

namespace App\Services\Actions\Auth;

use App\Support\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;

/**
 * Verify that the supplied password matches the user's bcrypt hash.
 * 校验登录密码是否匹配——失败直接抛 INVALID_CREDENTIALS 让统一异常渲染。
 *
 * Rationale: we throw here rather than return bool because the HTTP response
 * shape is always the same (401 + ErrorCode::INVALID_CREDENTIALS), so having
 * Service code handle the response adds noise without flexibility.
 * 直接抛异常而非返回 bool——HTTP 响应格式固定（401 + 10008），
 * Service 层处理响应反而增加噪音。
 */
final class ValidateUserPasswordAction
{
    /**
     * Execute password verification.
     *
     * @param  mixed  $hashedPassword  bcrypt hash from users.password column
     * @param  string  $plainPassword  client-supplied plaintext
     * @throws HttpResponseException when password does not match (401 + 10008)
     */
    public function execute(mixed $hashedPassword, string $plainPassword): void
    {
        if (! Hash::check($plainPassword, (string) $hashedPassword)) {
            throw new HttpResponseException(response()->json([
                'code' => ErrorCode::INVALID_CREDENTIALS,
                'message' => 'Phone or password is incorrect.',
                'data' => null,
                'request_id' => (string) request()?->attributes?->get('request_id', ''),
                'timestamp' => now(config('app.timezone'))->toIso8601String(),
            ], 401));
        }
    }
}
