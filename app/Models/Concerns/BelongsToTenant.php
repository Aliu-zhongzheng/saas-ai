<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Apply tenant isolation to every Eloquent query for this model.
 * 为模型注入多租户隔离能力：自动追加全局 WHERE tenant_id = ? 作用域，
 * 并在 creating 事件中自动写入当前请求的 tenant_id。
 *
 * When to skip:
 *   Registration (no tenant context yet), platform built-in rules
 *   (risk_rules.tenant_id = NULL), and audit_logs (zero FK, written
 *   before ResolveTenant). Call Model::withoutTenantScope()->get()
 *   or pass an explicit tenant_id when querying outside auth flow.
 *   跳过场景：注册（尚无租户上下文）、risk_rules 内置规则（tenant_id=NULL）、
 *   audit_logs（零外键，登录失败时 ResolveTenant 尚未运行）。
 *
 * Use Model::withoutTenantScope() to bypass ONLY the global scope filter
 * for a single query. The creating event auto-fill still fires — it checks
 * resolveCurrentTenantId() and is independent of scope removal.
 * withoutTenantScope() 只移除全局 scope（WHERE tenant_id = ?）
 * 用于跨租户查询（如查用户全部 memberships、logout-all 删所有租户的 token）。
 * 注意：creating 事件里的 tenant_id 自动填充仍会触发——scope 和 event 是两条独立链路。
 */
trait BelongsToTenant
{
    /**
     * Boot the trait on each model that uses it.
     * 挂载全局 scope 与 creating 自动填充事件。
     */
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            $tenantId = self::resolveCurrentTenantId();

            // Skip scope when no tenant context is available — registration,
            // platform-level queries, or middleware not yet executed.
            // 无租户上下文时跳过 scope：注册流程、平台级查询、或中间件尚未执行。
            if ($tenantId === null) {
                return;
            }

            $query->where($query->getModel()->getTable().'.tenant_id', $tenantId);
        });

        static::creating(function ($model) {
            if ($model->attributeIsTenant()) {
                $tenantId = self::resolveCurrentTenantId();

                // Auto-fill tenant_id when context is present; let the caller
                // set it explicitly when there is no context (e.g. seeders).
                // 上下文存在则自动填充；无上下文时由调用方显式传入（如 Seeder）。
                if ($tenantId !== null && $model->tenant_id === null) {
                    $model->tenant_id = $tenantId;
                }
            }
        });
    }

    /**
     * Resolve tenant_id from request attributes or Sanctum token.
     * 优先从 request attributes（ResolveTenant 中间件注入）读取，
     * 其次回退到 Sanctum token 的 tenant_id 扩列字段。
     */
    protected static function resolveCurrentTenantId(): ?int
    {
        // 1) ResolveTenant middleware puts tenant_id into request attributes
        if (function_exists('request')) {
            $request = request();

            // Request object may not have attributes in console context
            if ($request && $request->attributes) {
                /** @var int|null $tenantId */
                $tenantId = $request->attributes->get('tenant_id');
                if ($tenantId !== null) {
                    return (int) $tenantId;
                }
            }

            // 2) Fallback: current Sanctum access token's tenant_id
            if ($request && method_exists($request, 'user')) {
                $token = $request->user()?->currentAccessToken();
                if ($token && ! empty($token->tenant_id)) {
                    return (int) $token->tenant_id;
                }
            }
        }

        // 3) Fallback: container binding — set by queue jobs / CLI bootstrappers.
        //    队列 Job 与 CLI 引导必须成对设置/清理，见 RunAiTaskJob。
        //    放在最后兜底：request attributes 优先级最高，避免长驻进程残留值覆盖真实请求。
        //    Residual risk: long-running workers forgetting to clean up will bleed
        //    tenant_id into subsequent jobs — hence try/finally cleanup is MANDATORY.
        if (function_exists('app') && app()->bound('current_tenant_id')) {
            $bound = app('current_tenant_id');
            if ($bound !== null && $bound !== '') {
                return (int) $bound;
            }
        }

        return null;
    }

    /**
     * Check whether the model has a tenant_id column that BelongsToTenant
     * should manage. Models without tenant_id (User, Tenant, TenantMember
     * already covered) or models that deliberately opt out override this.
     * 判断模型是否有 tenant_id 列需要本 trait 管理。
     * 无 tenant_id 的模型（User、Tenant 自身、TenantMember 已单独覆盖）
     * 或主动选择不隔离的模型可覆写此方法返回 false。
     */
    protected function attributeIsTenant(): bool
    {
        return in_array('tenant_id', $this->getFillable(), true);
    }

    /**
     * Convenience wrapper to run a single query without tenant filtering.
     * 返回一个已移除 tenant 全局 scope 的 Builder，用于跨租户查询
     * （如 logout-all 删除用户在所有租户下的 token）。
     */
    public static function withoutTenantScope(): Builder
    {
        return static::withoutGlobalScope('tenant');
    }
}
