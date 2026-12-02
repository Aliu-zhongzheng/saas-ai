<?php

namespace App\Services\Orchestration\Tenant;

use App\Models\Tenant;
use App\Models\TenantMember;
use App\Services\Common\QuotaUsageQuery;
use App\Support\ErrorCode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Read + write orchestration for a single tenant (GET/PUT /tenant).
 * 租户详情 Service：读 detail() + 写 update()，都返回统一 stdClass payload，
 * Resource 层（TenantDetailResource）直接消费，不碰 Resource 转换。
 *
 * Permission model:
 *   - GET  /tenant → perm:tenant.view  (any valid role)
 *   - PUT  /tenant → perm:tenant.update (owner only, admin lacks this point)
 * 权限模型：perm 中间件在路由层拦截，Service 层再做一次防御性 owner 校验，
 * 两层双保险——防止有人绕过中间件（如测试环境直接 new Service）。
 *
 * Quota usage aggregation is delegated to QuotaUsageQuery (Common layer),
 * which reads across clients/documents/usage_records/ai_tasks in one pass.
 * 配额用量聚合委托 QuotaUsageQuery（Common 层），跨模块一次性读完。
 */
final class TenantService
{
    public function __construct(
        private readonly QuotaUsageQuery $quotaUsageQuery,
    ) {}
    /**
     * Build the detail payload for GET /tenant.
     * 组装 GET /tenant 的详情 payload：Tenant model + active members count + 6 项配额用量。
     *
     * @param  int  $tenantId  From ResolveTenant middleware request attributes.
     * @return \stdClass  { tenant: Tenant, membersUsed: int, quotaUsage: array<string, int> }
     * @throws ModelNotFoundException  Tenant somehow missing after ResolveTenant passed.
     */
    public function detail(int $tenantId): \stdClass
    {
        $tenant = Tenant::find($tenantId);
        if (! $tenant) {
            throw new ModelNotFoundException("Tenant {$tenantId} not found.");
        }

        $membersUsed = TenantMember::where('tenant_id', $tenantId)
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->count();

        // Cross-module quota usage aggregation — delegated to Common layer.
        // 跨模块配额用量聚合——委托给 Common 层的只读查询服务。
        $quotaUsage = $this->quotaUsageQuery->used($tenantId);

        return (object) [
            'tenant' => $tenant,
            'membersUsed' => $membersUsed,
            'quotaUsage' => $quotaUsage,
        ];
    }

    /**
     * Update tenant basic contact info — owner-only, non-billing fields.
     * 更新租户基础联系信息：仅 owner 可操作，quota/plan/status/billing_cycle
     * 归账单运营层管理，不通过此接口暴露。
     *
     * @param  int  $tenantId
     * @param  array<string, mixed>  $payload  From UpdateTenantRequest::validated()
     * @param  TenantMember  $member  current_member from ResolveTenant attributes
     * @return \stdClass  Same shape as detail() — caller renders through TenantDetailResource
     * @throws HttpException(403)  Non-owner trying to write tenant
     * @throws ModelNotFoundException
     */
    public function update(int $tenantId, array $payload, TenantMember $member): \stdClass
    {
        // 1) Defensive owner check — middleware should have guarded this, but keep the
        //    safety net here so the Service is safe to call from tests / CLI directly.
        // 防御性 owner 校验——中间件已经拦了，这里留安全网防止测试或 CLI 直接 new Service。
        if ($member->role !== TenantMember::ROLE_OWNER) {
            // HttpException(int $statusCode, string $message, ?Throwable $prev, array $headers, int $code)
            // 业务码在第 5 参数 $code，bootstrap/app.php 有 render 器统一读 → ApiResponse::error()。
            throw new HttpException(
                statusCode: 403,
                message: 'Only tenant owner can update tenant information.',
                previous: null,
                headers: [],
                code: ErrorCode::FORBIDDEN,
            );
        }

        $tenant = Tenant::find($tenantId);
        if (! $tenant) {
            throw new ModelNotFoundException("Tenant {$tenantId} not found.");
        }

        // 2) Strip null values — UpdateTenantRequest uses "sometimes" so absent keys
        //    must not clobber existing tenant fields with null.
        //    We also filter to only the whitelist of writable fields.
        // 只保留白名单字段 + 非 null 值——"sometimes" 规则下未提交的 key 不出现，
        // 出现的 null key（如 contact_email=null）也要显式过滤掉，不覆盖原值。
        $whitelist = ['name', 'short_name', 'contact_name', 'contact_phone', 'contact_email'];
        $filtered = array_filter(
            $payload,
            fn ($_, $key) => in_array($key, $whitelist, true) && $payload[$key] !== null,
            ARRAY_FILTER_USE_BOTH,
        );

        if ($filtered !== []) {
            $tenant->update($filtered);
        }

        // 3) Re-run detail() to return consistent shape — controller doesn't care which method
        //    produced the payload, always renders through TenantDetailResource.
        //    owner 人数不变（这里不涉及成员增删），但 detail() 会重新算一遍确保数据新鲜。
        // 统一返回 detail() 风格 payload——Controller 始终走 TenantDetailResource，
        // 不区分 update 和 detail 两个入口。
        return $this->detail($tenantId);
    }
}
