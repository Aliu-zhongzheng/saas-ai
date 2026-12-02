<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Risk rule configuration — both platform built-in (tenant_id=NULL) and tenant-owned.
 * 风险规则配置表：tenant_id=NULL 表示平台内置规则，对所有租户生效；
 * tenant_id 非空表示租户自建规则，只对所属租户生效。
 *
 * Design notes (deliberate):
 * - NO BelongsToTenant trait. The platform rules (tenant_id=NULL) must be visible
 *   to every tenant — a global tenant scope would hide them entirely.
 *   刻意不挂 BelongsToTenant：平台规则 tenant_id=NULL，全局 tenant scope 会把它们过滤掉。
 * - Use scopeVisibleToTenant() to fetch the effective rule set for a given tenant —
 *   platform rules + the tenant's own rules, ordered by priority asc.
 *   取有效规则集用 scopeVisibleToTenant()——平台规则 + 当前租户自建规则，按 priority 升序。
 *
 * match_value JSON schema (engine dispatches on the "check" key):
 *   threshold         → {check, op, value}
 *   not_in            → {check, values:[...]}
 *   regex             → {check, pattern}
 *   keyword           → {check, keywords:[...], mode:"contains"}
 *   tax_mismatch      → {check, tolerance}
 *   date_future       → {check}
 *   date_out_of_period→ {check, max_days}
 *   duplicate_invoice_no → {check}
 *
 * 严禁把 match_value 当 PHP 代码 eval —— 只按 check 键走预制分支。
 */
class RiskRule extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'category',
        'scope',
        'match_type',
        'match_field',
        'match_value',
        'severity',
        'action',
        'prompt_hint',
        'is_enabled',
        'priority',
        'source',
        'version',
        'effective_from',
        'effective_to',
        'created_by',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'match_value' => 'array',
            'is_enabled'  => 'boolean',
            'effective_from' => 'date',
            'effective_to'   => 'date',
        ];
    }

    /**
     * Effective rule set visible to a tenant: platform rules (tenant_id=NULL)
     * plus the tenant's own custom rules.
     * 某个租户可见的规则集：平台内置规则 + 该租户自建规则。
     */
    public function scopeVisibleToTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where(function ($q) use ($tenantId) {
            $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
        });
    }
}
