<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // Intentionally omit the 'web' key — this project is pure API.
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // AssignRequestId MUST run as early as possible so that 404/405,
        // health-check, session-less Sanctum, and any other request shape
        // all carry a trace id. prepend() pushes it to the FRONT of the
        // global middleware stack — before HandleCors, TrustProxies, etc.
        // This guarantees request_id exists even when no route matches.
        $middleware->prepend([
            \App\Http\Middleware\AssignRequestId::class,
        ]);

        // Laravel 12 api 组默认只有 SubstituteBindings — throttle:api 不会
        // 自动挂载。RateLimiter::for('api')（AppServiceProvider）只有当
        // 路由显式挂了 throttle:api 中间件才会生效。这里对 api 组统
        // 一 prepend，让所有 /api/* 路由默认带上 120/min 分桶（按
        // user_id 或 IP），避免每个业务路由手工写一次。
        $middleware->api(prepend: ['throttle:api']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Pure API — force JSON rendering for every path.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        // 1) Validation failure → 422, business code 10001.
        $exceptions->render(function (ValidationException $e, Request $request): JsonResponse {
            $first = collect($e->errors())->first();
            $message = is_array($first) ? (string) ($first[0] ?? 'Validation failed.') : (string) $first;

            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::PARAM_INVALID,
                message: $message,
                data: ['errors' => $e->errors()],
                httpStatus: 422,
            );
        });

        // 2) Missing / expired Bearer token → 401, business code 10002.
        $exceptions->render(function (AuthenticationException $e, Request $request): JsonResponse {
            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::UNAUTHENTICATED,
                message: 'Unauthenticated.',
                httpStatus: 401,
            );
        });

        // 3) Route not found → 404, business code 10004.
        $exceptions->render(function (NotFoundHttpException $e, Request $request): JsonResponse {
            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::NOT_FOUND,
                message: 'Resource not found.',
                httpStatus: 404,
            );
        });

        // 4) HTTP method not allowed → 405, business code 10006.
        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request): JsonResponse {
            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::METHOD_NOT_ALLOWED,
                message: 'Method not allowed.',
                httpStatus: 405,
            );
        });

        // 5) Rate limit → 429, business code 10005.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request): JsonResponse {
            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::TOO_MANY_REQUESTS,
                message: $e->getMessage() ?: 'Too many requests.',
                httpStatus: 429,
            );
        });

        // 6) Implicit model binding failure → 404, business code 10004.
        $exceptions->render(function (ModelNotFoundException $e, Request $request): JsonResponse {
            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::NOT_FOUND,
                message: 'Resource not found.',
                httpStatus: 404,
            );
        });

        // 7) Request body exceeds post_max_size — 413, business code 10009.
        //    MUST be registered BEFORE HttpException catch-all (step 8), because
        //    render callbacks match in registration order and PostTooLargeException
        //    extends HttpException. If placed after, it would be swallowed by step 8
        //    and render as 500 + 90001 (misleading server error).
        //    请求体超限 → 413 + 10009，必须放在 HttpException catch-all 之前，
        //    否则会被误渲染成 500 + 90001。
        $exceptions->render(function (PostTooLargeException $e, Request $request): JsonResponse {
            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::REQUEST_TOO_LARGE,
                message: 'Request body too large. Reduce file count or size.',
                data: ['post_max_size' => ini_get('post_max_size')],
                httpStatus: 413,
            );
        });

        // 7) Symfony HttpException — catch-all for 4xx/5xx thrown by Services.
        //    Reads $e->getCode() as business error code (set via 5th param of HttpException).
        // 所有 Service 里抛的 Symfony HttpException 统一渲染——
        // 业务码走 HttpException 第 5 参数 $code，HTTP status 走 getStatusCode()。
        $exceptions->render(function (HttpException $e, Request $request): JsonResponse {
            $statusCode = $e->getStatusCode();
            $businessCode = $e->getCode() !== 0 ? $e->getCode() : \App\Support\ErrorCode::SERVER_ERROR;

            return \App\Support\ApiResponse::error(
                code: $businessCode,
                message: $e->getMessage() ?: match ($statusCode) {
                    400 => 'Bad Request.',
                    401 => 'Unauthenticated.',
                    403 => 'Forbidden.',
                    404 => 'Not Found.',
                    405 => 'Method Not Allowed.',
                    409 => 'Conflict.',
                    422 => 'Unprocessable Entity.',
                    default => 'HTTP ' . $statusCode,
                },
                httpStatus: $statusCode,
            );
        });

        // 7) Any other throwable → fallback, business code 90001.
        $exceptions->render(function (Throwable $e, Request $request): JsonResponse {
            // Read from config('app.debug') — env() stops working after
            // config:cache. The framework itself loads env into config/app.php,
            // so config('app.debug') always reflects the current APP_DEBUG.
            $isDebug = (bool) config('app.debug');

            return \App\Support\ApiResponse::error(
                code: \App\Support\ErrorCode::SERVER_ERROR,
                message: $isDebug ? $e->getMessage() : 'Server Error',
                data: $isDebug ? [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => array_slice($e->getTrace(), 0, 8),
                ] : null,
                httpStatus: 500,
            );
        });
    })->create();
