<?php

namespace App\Services\Actions\Auth;

use App\Models\User;
use App\Support\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Guard against disabled users before they can log in.
 * 用户账号状态守卫：status != 1 时直接拦截。
 *
 * Separate from tenant-level checks — a disabled user has NO right to
 * any action across the platform, regardless of tenant context.
 * 独立于租户检查——被禁用的用户在整个平台都无权操作。
 */
final class CheckUserStatusAction
{
    /**
     * Execute the status check.
     *
     * @throws HttpResponseException 403 + ACCOUNT_DISABLED when user.status != 1
     */
    public function execute(User $user): void
    {
        if ((int) $user->status !== User::STATUS_NORMAL) {
            throw new HttpResponseException(response()->json([
                'code' => ErrorCode::ACCOUNT_DISABLED,
                'message' => 'This account has been disabled.',
                'data' => null,
                'request_id' => (string) request()?->attributes?->get('request_id', ''),
                'timestamp' => now(config('app.timezone'))->toIso8601String(),
            ], 403));
        }
    }
}
