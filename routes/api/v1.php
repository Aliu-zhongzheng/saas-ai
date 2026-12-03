<?php

use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

/**
 * v1 API routes — grouped under prefix("v1") and name("v1.") by routes/api.php.
 *
 * Add new endpoints here. All routes in this file are implicitly:
 * - HTTP verb + relative path (framework prepends /api/v1)
 * - Returning ApiResponse envelopes (see App\Support\ApiResponse)
 * - Able to assume AssignRequestId middleware has already run
 */

// Health check — used by frontend readiness probe / load balancer.
Route::get('/ping', function () {
    return ApiResponse::success(['pong' => now()->toIso8601String()], 'ok', 200);
})->name('ping');

// ============================================================
// Identity & Auth — Unit 01 (9 endpoints)
// ============================================================

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Client\ClientController;
use App\Http\Controllers\Api\V1\Document\DocumentController;
use App\Http\Controllers\Api\V1\Kb\KbDocumentController;
use App\Http\Controllers\Api\V1\Kb\KbQueryController;
use App\Http\Controllers\Api\V1\Task\TaskController;
use App\Http\Controllers\Api\V1\Tenant\InvitationController;
use App\Http\Controllers\Api\V1\Tenant\MemberController;
use App\Http\Controllers\Api\V1\Tenant\PublicInvitationController;
use App\Http\Controllers\Api\V1\Tenant\TenantController;
use App\Http\Controllers\Api\V1\Usage\UsageController;

// --- Public (no auth, per-endpoint rate limits) ---
// 公开路由：register 3/min per IP、login 5/min per IP+phone、accept 5/min per IP。
Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:auth-register')
        ->name('register');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:auth-login')
        ->name('login');

    // Invitation accept — public, no auth, throttle 5/min per IP (abuse prevention).
    // 邀请码接受：公开接口，无 auth，5/min per IP 限流（防批量试码）。
    Route::post('/accept-invitation', [PublicInvitationController::class, 'accept'])
        ->middleware('throttle:5,1')
        ->name('accept-invitation');
});

// --- Protected (auth:sanctum + tenant middleware) ---
// 受保护路由：auth:sanctum 认证 + tenant（ResolveTenant）租户上下文校验 + plan（到期只读拦截）。
Route::middleware(['auth:sanctum', 'tenant', 'plan'])->group(function () {
    Route::prefix('auth')->name('auth.')->group(function () {
        // Logout
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::post('/logout-all', [AuthController::class, 'logoutAll'])->name('logout-all');

        // Identity / context
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::get('/tenants', [AuthController::class, 'tenants'])->name('tenants');
        Route::post('/switch-tenant', [AuthController::class, 'switchTenant'])->name('switch-tenant');

        // Device management (cross-tenant scope)
        Route::get('/devices', [AuthController::class, 'devices'])->name('devices');
        Route::delete('/devices/{id}', [AuthController::class, 'destroyDevice'])->name('devices.destroy');
    });

    // ============================================================
    // Tenant & Member — Unit 02
    // ============================================================

    // GET  → perm:tenant.view (any valid role)
    // PUT  → perm:tenant.update (owner only)
    Route::prefix('tenant')->name('tenant.')->group(function () {
        Route::get('/', [TenantController::class, 'show'])
            ->middleware('perm:tenant.view')
            ->name('show');
        Route::put('/', [TenantController::class, 'update'])
            ->middleware('perm:tenant.update')
            ->name('update');

        // Members sub-group
        // GET    → perm:tenant.view  (any valid role can see roster)
        // PUT/DELETE → perm:member.manage (owner + admin only)
        Route::prefix('members')->name('members.')->group(function () {
            Route::get('/', [MemberController::class, 'index'])
                ->middleware('perm:tenant.view')
                ->name('index');
            Route::put('{id}/role', [MemberController::class, 'updateRole'])
                ->middleware('perm:member.manage')
                ->name('update-role');
            Route::put('{id}/permissions', [MemberController::class, 'updatePermissions'])
                ->middleware('perm:member.manage')
                ->name('update-permissions');
            Route::delete('{id}', [MemberController::class, 'destroy'])
                ->middleware('perm:member.manage')
                ->name('destroy');
        });

        // Invitations sub-group (issuer-side)
        // POST/GET/DELETE → perm:member.manage (owner + admin only)
        // POST /auth/accept-invitation is in the PUBLIC group — no auth needed.
        Route::prefix('invitations')->name('invitations.')->group(function () {
            Route::post('/', [InvitationController::class, 'store'])
                ->middleware('perm:member.manage')
                ->name('store');
            Route::get('/', [InvitationController::class, 'index'])
                ->middleware('perm:member.manage')
                ->name('index');
            Route::delete('{id}', [InvitationController::class, 'destroy'])
                ->middleware('perm:member.manage')
                ->name('destroy');
        });
    });

    // ============================================================
    // Client — Unit 03 (full: POST/GET/show/update/destroy/restore)
    // ============================================================
    // POST /               → perm:client.manage (create)
    // GET  /               → perm:client.view   (list)
    // GET  /{id}           → perm:client.view   (detail)
    // PUT  /{id}           → perm:client.manage (update)
    // DELETE /{id}         → perm:client.manage (soft-delete)
    // POST /{id}/restore   → perm:client.manage (restore)
    Route::prefix('clients')->name('clients.')->group(function () {
        Route::post('/', [ClientController::class, 'store'])
            ->middleware('perm:client.manage')
            ->name('store');
        Route::get('/', [ClientController::class, 'index'])
            ->middleware('perm:client.view')
            ->name('index');
        Route::get('/{id}', [ClientController::class, 'show'])
            ->whereNumber('id')
            ->middleware('perm:client.view')
            ->name('show');
        Route::put('/{id}', [ClientController::class, 'update'])
            ->whereNumber('id')
            ->middleware('perm:client.manage')
            ->name('update');
        Route::delete('/{id}', [ClientController::class, 'destroy'])
            ->whereNumber('id')
            ->middleware('perm:client.manage')
            ->name('destroy');
        Route::post('/{id}/restore', [ClientController::class, 'restore'])
            ->whereNumber('id')
            ->middleware('perm:client.manage')
            ->name('restore');
    });

    // ============================================================
    // Documents — Unit 04a/b/c (upload + list + detail + soft-delete + reassign + summary + parse)
    // ============================================================
    // POST           → perm:document.manage (owner / admin / accountant)
    // GET  /         → perm:document.view   (any valid role)
    // GET  /{id}     → perm:document.view   (detail + timeline)
    // DELETE /{id}   → perm:document.manage (soft-delete + deleted event)
    // PUT  /{id}/client → perm:document.manage (reassign ownership + reassigned event)
    //
    // 顺序硬要求——静态段必须在 /{id} 之前注册，否则会被捕获为 id 数字参数：
    //   POST /documents/summary        (批量派发摘要 —— 静态段 "summary")
    //   POST /documents/parse          (批量解析 —— 静态段 "parse")
    //   POST /documents/export         (导出 —— 静态段 "export")
    //   GET  /documents/{id}/risk-flags / POST /documents/{id}/risk-check  (risk-flags / risk-check 静态段)
    //   PUT  /documents/{id}/risk-flags/{flagId} / PUT /documents/{id}/review  (risk-flags / review 静态段)
    //   GET /documents/{id} / DELETE /documents/{id} / ... / POST /documents/{id}/parse / POST /documents/{id}/summary / PATCH /documents/{id}/summary
    Route::prefix('documents')->name('documents.')->group(function () {
        Route::post('/', [DocumentController::class, 'store'])
            ->middleware('perm:document.manage')
            ->name('store');
        Route::get('/', [DocumentController::class, 'index'])
            ->middleware('perm:document.view')
            ->name('index');

        // ── 批量派发摘要 + 批量解析 ── MUST before /{id} (segment "summary" / "parse" not numeric).
        Route::post('/summary', [DocumentController::class, 'dispatchSummaryBatch'])
            ->middleware('perm:document.manage')
            ->name('summary.batch');
        Route::post('/parse', [DocumentController::class, 'parseBatch'])
            ->middleware('perm:document.manage')
            ->name('parse.batch');

        // export MUST be before /{id} otherwise "export" gets captured as id
        Route::post('/export', [DocumentController::class, 'export'])
            ->middleware('perm:export.run')
            ->name('export');

        // Risk screening — MUST be before /{id} (segment "risk-flags" / "risk-check" not numeric).
        Route::get('/{id}/risk-flags', [DocumentController::class, 'riskFlags'])
            ->whereNumber('id')
            ->middleware('perm:document.view')
            ->name('risk-flags');
        Route::post('/{id}/risk-check', [DocumentController::class, 'riskCheck'])
            ->whereNumber('id')
            ->middleware('perm:document.manage')
            ->name('risk-check');

        // 07b: Risk flag review + document review — MUST before /{id}.
        Route::put('/{id}/risk-flags/{flagId}', [DocumentController::class, 'reviewRiskFlag'])
            ->whereNumber('id')
            ->whereNumber('flagId')
            ->middleware('perm:document.review')
            ->name('risk-flags.review');
        Route::put('/{id}/review', [DocumentController::class, 'review'])
            ->whereNumber('id')
            ->middleware('perm:document.review')
            ->name('review');

        // ── /{id} 系列 ──────────────────────────────────────────
        Route::get('/{id}', [DocumentController::class, 'show'])
            ->whereNumber('id')
            ->middleware('perm:document.view')
            ->name('show');
        Route::delete('/{id}', [DocumentController::class, 'destroy'])
            ->whereNumber('id')
            ->middleware('perm:document.manage')
            ->name('destroy');
        Route::put('/{id}/client', [DocumentController::class, 'changeClient'])
            ->whereNumber('id')
            ->middleware('perm:document.manage')
            ->name('change-client');
        Route::get('/{id}/file', [DocumentController::class, 'file'])
            ->whereNumber('id')
            ->middleware('perm:document.view')
            ->name('file');

        // 手动触发解析——POST /documents/{id}/parse
        Route::post('/{id}/parse', [DocumentController::class, 'parse'])
            ->whereNumber('id')
            ->middleware('perm:document.manage')
            ->name('parse');

        // ── 摘要相关（带 whereNumber → 在 /{id} 之后无妨）──────────
        Route::post('/{id}/summary', [DocumentController::class, 'dispatchSummary'])
            ->whereNumber('id')
            ->middleware('perm:document.manage')
            ->name('summary');
        Route::patch('/{id}/summary', [DocumentController::class, 'updateSummary'])
            ->whereNumber('id')
            ->middleware('perm:document.review')
            ->name('summary.update');
    });

    // ============================================================
    // AI Tasks — 任务状态查询（单条 / 批量）
    // ============================================================
    // 全部只读，perm:document.view（任何有效角色）。
    // AiTask 不挂 BelongsToTenant，查询显式带 tenant_id。
    Route::prefix('tasks')->name('tasks.')->group(function () {
        Route::get('/', [TaskController::class, 'index'])
            ->middleware('perm:document.view')
            ->name('index');
        Route::get('/{id}', [TaskController::class, 'show'])
            ->whereNumber('id')
            ->middleware('perm:document.view')
            ->name('show');
    });

    // ============================================================
    // Knowledge Base — Unit 09a (Phase 1 keyword-only, zero AI)
    // ============================================================
    // POST               → perm:kb.manage (owner / admin / accountant)
    // GET  /             → perm:kb.view   (any valid role)
    // GET  /{id}         → perm:kb.view
    // PUT  /{id}         → perm:kb.manage (title/category/visibility only)
    // DELETE /{id}       → perm:kb.manage (soft-delete doc + physical chunks)
    Route::prefix('kb')->name('kb.')->group(function () {
        Route::post('/documents', [KbDocumentController::class, 'store'])
            ->middleware('perm:kb.manage')
            ->name('documents.store');
        Route::get('/documents', [KbDocumentController::class, 'index'])
            ->middleware('perm:kb.view')
            ->name('documents.index');
        Route::get('/documents/{id}', [KbDocumentController::class, 'show'])
            ->whereNumber('id')
            ->middleware('perm:kb.view')
            ->name('documents.show');
        Route::put('/documents/{id}', [KbDocumentController::class, 'update'])
            ->whereNumber('id')
            ->middleware('perm:kb.manage')
            ->name('documents.update');
        Route::delete('/documents/{id}', [KbDocumentController::class, 'destroy'])
            ->whereNumber('id')
            ->middleware('perm:kb.manage')
            ->name('documents.destroy');
        // 批次 09b — KB 问答（同步执行，零批处理）
        Route::post('/query', [KbQueryController::class, 'query'])
            ->middleware('perm:kb.query')
            ->name('query');
    });

    // ============================================================
    // Usage — Batch 10 (read-only analytics)
    // ============================================================
    // 全部只读，perm:usage.view（owner/admin/accountant 有，reviewer/viewer 无）。
    Route::prefix('usage')->name('usage.')->group(function () {
        Route::get('/summary', [UsageController::class, 'summary'])
            ->middleware('perm:usage.view')
            ->name('summary');
        Route::get('/trend', [UsageController::class, 'trend'])
            ->middleware('perm:usage.view')
            ->name('trend');
        Route::get('/tasks', [UsageController::class, 'tasks'])
            ->middleware('perm:usage.view')
            ->name('tasks');
    });
});
