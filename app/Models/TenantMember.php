<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Join table linking User ↔ Tenant, carrying role & status.
 * User 与 Tenant 的中间关联表，同时承载该成员在此租户下的角色与状态。
 *
 * Uses BelongsToTenant because tenant_members.tenant_id is a real column
 * and queries such as "my memberships" must still be scoped by tenant when
 * a context is present. However, when a user first logs in and we look
 * up their default tenant, there IS no tenant context yet — the trait's
 * global scope will be skipped (resolveCurrentTenantId returns null),
 * allowing cross-tenant "find me" queries.
 * 挂 BelongsToTenant：tenant_members.tenant_id 是真实列，正常查询时
 * 按当前租户 scope 隔离。但用户登录时查默认租户尚无租户上下文，
 * trait 会自动跳过 scope（resolveCurrentTenantId 返回 null），
 * 允许跨租户查"我"的所有 memberships。
 */
class TenantMember extends Model
{
    use BelongsToTenant;

    // --- Role string constants (表注释已定) ---
    // 角色：字符串值，每个成员只有一个角色。
    public const ROLE_OWNER = 'owner';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_ACCOUNTANT = 'accountant';
    public const ROLE_REVIEWER = 'reviewer';
    public const ROLE_VIEWER = 'viewer';

    /** @var array<int, string> */
    public const ROLES = [
        self::ROLE_OWNER,
        self::ROLE_ADMIN,
        self::ROLE_ACCOUNTANT,
        self::ROLE_REVIEWER,
        self::ROLE_VIEWER,
    ];

    // --- Status ---
    public const STATUS_ACTIVE = 1;
    public const STATUS_REMOVED = 0;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'user_id',
        'role',
        'status',
        'is_default',
        'permissions',
        'invited_by',
        'joined_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'status' => 'integer',
            'permissions' => 'array',
            'joined_at' => 'datetime',
        ];
    }

    /**
     * The owning tenant.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * The owning user.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
