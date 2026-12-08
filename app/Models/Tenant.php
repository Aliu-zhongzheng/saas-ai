<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tenant = 代账公司 / 租户 — the top-level isolation boundary.
 * 代账公司（租户）主表：SaaS 平台的顶级隔离边界。
 *
 * This model does NOT use BelongsToTenant — it IS the tenant,
 * it has no tenant_id column. Every other business model references
 * it via tenant_id and relies on BelongsToTenant for automatic scope.
 * 本模型不挂 BelongsToTenant —— 它自身没有 tenant_id 列，
 * 是所有其他业务表 tenant_id 外键的被引用方。
 */
class Tenant extends Model
{
    use HasFactory, SoftDeletes;

    // --- Status constants ---
    // 状态常量：迁移注释已定 1 正常 / 0 停用 / 2 欠费冻结。
    public const STATUS_ACTIVE = 1;
    public const STATUS_DISABLED = 0;
    public const STATUS_FROZEN = 2;

    // --- Plan code constants ---
    // 套餐编码：迁移默认 'trial'。
    public const PLAN_TRIAL = 'trial';
    public const PLAN_BASIC = 'basic';
    public const PLAN_PRO = 'pro';
    public const PLAN_ENTERPRISE = 'enterprise';

    // --- AI channel constants ---
    /** 云端标准通道（默认，走 DeepSeek 公有云）。 */
    public const CHANNEL_STANDARD = 'standard';
    /** 境内专属通道（暂与 standard 同 provider，待接入第二家厂商后区分）。 */
    public const CHANNEL_DOMESTIC = 'domestic';
    /** 隔离通道（本地部署，通过 base_url 指向内网实现，allow_model_risk=false 跳过模型风险复核）。 */
    public const CHANNEL_AIRGAPPED = 'airgapped';

    /** @var list<string> */
    public const VALID_CHANNELS = [self::CHANNEL_STANDARD, self::CHANNEL_DOMESTIC, self::CHANNEL_AIRGAPPED];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'short_name',
        'contact_name',
        'contact_phone',
        'contact_email',
        'status',
        'plan_code',
        'billing_cycle',
        'plan_started_at',
        'plan_expires_at',
        'quota_tokens_monthly',
        'quota_docs_monthly',
        'quota_ai_concurrency',
        'quota_members',
        'quota_clients',
        'quota_storage_mb',
        'settings',
        'remark',
        'ai_channel',
        'ai_channel_changed_at',
        'ai_channel_changed_by',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'plan_started_at' => 'date',
            'plan_expires_at' => 'date',
            'settings' => 'array',
            'status' => 'integer',
            'billing_cycle' => 'integer',
            'quota_tokens_monthly' => 'integer',
            'quota_docs_monthly' => 'integer',
            'quota_ai_concurrency' => 'integer',
            'quota_members' => 'integer',
            'quota_clients' => 'integer',
            'quota_storage_mb' => 'integer',
            'ai_channel_changed_at' => 'datetime',
        ];
    }

    /**
     * All membership rows under this tenant.
     * 租户下所有成员关系（包括非 owner 的其他用户）。
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMember::class, 'tenant_id');
    }

    /**
     * Primary owner — the member with role='owner'.
     * 租户 owner 成员（每个租户只有一个 owner）。
     */
    public function owner(): HasOne
    {
        return $this->hasOne(TenantMember::class, 'tenant_id')->where('role', 'owner');
    }
}
