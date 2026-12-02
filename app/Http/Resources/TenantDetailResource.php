<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detailed tenant view for the management dashboard (owner/admin perspective).
 * 租户详情 DTO：管理视角，包含基础信息 + 套餐 + 联系人 + 配额。
 *
 * Consumes a stdClass with two properties:
 *   - tenant:    Tenant model (BelongsToTenant scoped — safe for read).
 *   - membersUsed: int (active member count under this tenant).
 * 消费 stdClass：tenant 属性是 Tenant model、membersUsed 是 int。
 *
 * Differs from TenantResource in purpose:
 *   TenantResource     = "who am I / which tenant am I in" (identity card).
 *   TenantDetailResource = "manage this tenant" (full admin view with quotas).
 * 语义区分：TenantResource 是身份卡简版（me/switch-tenant 复用），
 * TenantDetailResource 是管理视角详情（本接口专用，带完整 quotas）。
 */
class TenantDetailResource extends JsonResource
{
    /**
     * Transform the stdClass payload into the API response array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var \App\Models\Tenant $tenant */
        $tenant = $this->tenant;

        return [
            'id' => (int) $tenant->id,
            'code' => $tenant->code,
            'name' => $tenant->name,
            'short_name' => $tenant->short_name,
            'status' => (int) $tenant->status,
            'plan_code' => $tenant->plan_code,
            'billing_cycle' => (int) $tenant->billing_cycle,
            'plan_started_at' => $tenant->plan_started_at?->toIso8601String(),
            'plan_expires_at' => $tenant->plan_expires_at?->toIso8601String(),

            // Contact block — only present in this "management view" resource.
            // 联系人块：只有管理视角详情才暴露 contact_name/phone/email，
            // TenantResource（身份卡简版）不含这些敏感字段。
            'contact' => [
                'contact_name' => $tenant->contact_name,
                'contact_phone' => $tenant->contact_phone,
                'contact_email' => $tenant->contact_email,
            ],

            // Quotas block — members count + cross-module aggregated usage.
            // 配额块：members 由 TenantService 直接算（复用旧值），其余 5 项由
            // QuotaUsageQuery（Common 只读查询层）跨模块聚合。
            'quotas' => [
                'members' => [
                    'limit' => (int) $tenant->quota_members,
                    'used' => (int) $this->membersUsed,
                ],
                'clients' => [
                    'limit' => (int) $tenant->quota_clients,
                    'used' => (int) $this->quotaUsage['clients'],
                ],
                'documents' => [
                    'limit' => (int) $tenant->quota_docs_monthly,
                    // 当月单据数：created_at 属当前自然月，SoftDeletes 自动排除软删。
                    'used' => (int) $this->quotaUsage['documents'],
                ],
                'tokens' => [
                    'limit' => (int) $tenant->quota_tokens_monthly,
                    // 当月 token 总量：usage_records.billing_period = 当月，sum(total_tokens)。
                    'used' => (int) $this->quotaUsage['tokens'],
                ],
                'ai_concurrency' => [
                    'limit' => (int) $tenant->quota_ai_concurrency,
                    // 执行中 + 排队中：status in (1, 2)——活跃任务总数，旧值保持不变。
                    'used' => (int) $this->quotaUsage['ai_concurrency'],
                    // 细分口径：闸门只放行 running，queued 是纯排队。
                    'running' => (int) ($this->quotaUsage['ai_running'] ?? 0),
                    'queued'  => (int) ($this->quotaUsage['ai_queued'] ?? 0),
                ],
                'storage_mb' => [
                    'limit' => (int) $tenant->quota_storage_mb,
                    // 存储用量（MB，向上取整）：documents.file_size 求和 / 1048576 后 ceil。
                    'used' => (int) $this->quotaUsage['storage_mb'],
                ],
            ],
        ];
    }
}
