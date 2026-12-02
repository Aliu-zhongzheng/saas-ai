<?php

namespace App\Services\Actions\Auth;

use App\Models\PersonalAccessToken;
use App\Support\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Verify a token belongs to the current logged-in user.
 * 校验目标 token 属于当前登录用户——用于"删除设备"接口。
 *
 * Service handles the actual DELETE; this Action only guards ownership
 * and throws 404 when the token does not exist or belongs to someone else.
 * Service 负责执行 DELETE；本 Action 只做归属校验，
 * 不存在或不属于当前用户时抛 404 NOT_FOUND。
 */
final class FindTokenByIdAndUserAction
{
    /**
     * Execute the lookup.
     *
     * @param  int  $tokenId
     * @param  int  $userId  current logged-in user id
     * @return PersonalAccessToken
     * @throws HttpResponseException 404 + NOT_FOUND on miss
     */
    public function execute(int $tokenId, int $userId): PersonalAccessToken
    {
        $token = PersonalAccessToken::query()
            ->where('id', $tokenId)
            ->where('tokenable_type', \App\Models\User::class)
            ->where('tokenable_id', $userId)
            ->first();

        if (! $token) {
            throw new HttpResponseException(response()->json([
                'code' => ErrorCode::NOT_FOUND,
                'message' => 'Device not found.',
                'data' => null,
                'request_id' => (string) request()?->attributes?->get('request_id', ''),
                'timestamp' => now(config('app.timezone'))->toIso8601String(),
            ], 404));
        }

        return $token;
    }
}
