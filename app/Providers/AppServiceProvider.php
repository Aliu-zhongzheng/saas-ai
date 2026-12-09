<?php

namespace App\Providers;

use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsurePlanActive;
use App\Http\Middleware\ResolveTenant;
use App\Models\PersonalAccessToken;
use App\Services\Ai\ChannelGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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

        // --- Production AI boot self-check ---
        // 两种错配都会导致 AI 全线异常，启动时写 error 日志留证（不抛异常不阻断启动）：
        //   ① production 且 force_fake=true       → OCR 返回 TEST-0001 假数据，客户完全看不见；
        //   ② production 且 force_fake=false 但 api_key 为空 → 所有 AI Provider 调用 401 失败。
        // 配置缓存后 env() 读不到值，必须用 config() 读取 ai.* 键。
        if ((string) config('app.env', 'local') === 'production') {
            if (config('ai.force_fake', false)) {
                Log::error('CRITICAL: production environment is running with AI_FORCE_FAKE=true —— all OCR results are test dummy data (TEST-0001). Set AI_FORCE_FAKE=false in .env immediately.');
            }
            if (! config('ai.force_fake', false) && empty(config('ai.providers.deepseek.api_key'))) {
                Log::error('CRITICAL: production environment has AI_FORCE_FAKE=false (real provider) but DEEPSEEK_API_KEY is empty —— all AI tasks will fail with HTTP 401. Set DEEPSEEK_API_KEY in .env immediately.');
            }

            // Airgapped tenant(s) with public base_url — deliberate safety failure.
            // boot() runs DB is ready; ChannelGuard::airgappedTenantIds() catches
            // missing-table gracefully, returning [].
            try {
                $guard = new ChannelGuard();
                $failure = $guard->checkAirgapped();
                if ($failure !== null) {
                    // failure 文本里已包含 tenant ids 和 host（仅 host，不含完整 URL）。
                    Log::error('CRITICAL: airgapped tenant channel misconfiguration — ' . $failure);
                }
            } catch (\Throwable $e) {
                // Boot 自检绝不抛异常阻断启动——日志里记一笔就够。
                Log::warning('ChannelGuard boot self-check crashed', ['error' => $e->getMessage()]);
            }
        }
    }
}
