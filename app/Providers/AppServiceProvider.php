<?php

namespace App\Providers;

use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsurePlanActive;
use App\Http\Middleware\ResolveTenant;
use App\Models\PersonalAccessToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // --- Sanctum: use project's custom token model ---
        // 注册自定义 token 模型，让 User::createToken() 和所有 Sanctum
        // internals 写入带 tenant_id + device columns 的扩展模型，
        // 而不是 vendor 默认的 PersonalAccessToken。
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // --- Alias tenant middleware for route groups ---
        // 为 ResolveTenant 注册别名 'tenant'，protected 路由组用
        // ['auth:sanctum', 'tenant'] 即可挂载认证 + 租户上下文校验。
        Route::aliasMiddleware('tenant', ResolveTenant::class);

        // --- Alias permission guard middleware ---
        // 为 EnsurePermission 注册别名 'perm'，路由写法 ->middleware('perm:member.manage')。
        Route::aliasMiddleware('perm', EnsurePermission::class);

        // --- Alias plan-expiry guard middleware ---
        // 为 EnsurePlanActive 注册别名 'plan'，挂在 auth+tenant 之后，
        // 到期后进入只读模式（写操作 403，读/导出/身份相关放行）。
        Route::aliasMiddleware('plan', EnsurePlanActive::class);

        // --- Default API rate limit ---
        // Bucket key = authenticated user_id (preferred) OR client IP.
        RateLimiter::for('api', function (Request $request) {
            /** @var int|string|null $userId */
            $userId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(120)
                ->by((string) ($userId ?? $request->ip()));
        });

        // --- Login rate limit ---
        // Per IP + phone combination — blocks credential stuffing.
        // 按 IP + phone 组合限 5 次/分钟，防撞库/手机号枚举。
        RateLimiter::for('auth-login', function (Request $request) {
            $phone = (string) $request->input('phone', '');

            return Limit::perMinute(5)
                ->by(sprintf('ip=%s|phone=%s', $request->ip(), $phone));
        });

        // --- Register rate limit ---
        // Per IP — blocks automated account farming.
        // 按 IP 限 3 次/分钟，防批量注册垃圾账号。
        RateLimiter::for('auth-register', function (Request $request) {
            return Limit::perMinute(3)
                ->by((string) $request->ip());
        });
    }
}
