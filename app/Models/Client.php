<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Client = 代账公司所服务的被代理企业 — 客户档案主表。
 * 多租户隔离：BelongsToTenant 自动追加 tenant_id scope。
 */
class Client extends Model
{
    use BelongsToTenant, SoftDeletes;

    // --- Taxpayer type constants (迁移注释已定) ---
    public const TAXPAYER_SMALL = 1;
    public const TAXPAYER_GENERAL = 2;

    // --- Accounting standard constants ---
    public const STD_SMALL = 1;
    public const STD_GENERAL = 2;

    // --- Status constants ---
    public const STATUS_TERMINATED = 0;
    public const STATUS_ACTIVE = 1;
    public const STATUS_PAUSED = 2;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'credit_code',
        'tax_no',
        'taxpayer_type',
        'industry',
        'accounting_standard',
        'legal_person',
        'contact_name',
        'contact_phone',
        'service_items',
        'monthly_fee',
        'service_start_date',
        'service_end_date',
        'owner_member_id',
        'status',
        'remark',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'taxpayer_type' => 'integer',
            'accounting_standard' => 'integer',
            'status' => 'integer',
            'service_start_date' => 'date',
            'service_end_date' => 'date',
            'monthly_fee' => 'decimal:2',
            'service_items' => 'array',
        ];
    }

    /**
     * The member who owns / is responsible for this client.
     * 负责会计 member —— 权限边界（accountant 只看自己负责的客户）。
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(TenantMember::class, 'owner_member_id');
    }

    /**
     * All documents belonging to this client — for detail page document_count.
     * 客户名下所有单据，withCount('documents') 可直接取数量。
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'client_id');
    }
}
