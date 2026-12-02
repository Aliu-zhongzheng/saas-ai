<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit log — records every action regardless of tenant context.
 * 只追加审计表：零外键、无 updated_at / deleted_at、tenant_id 由应用层显式传入。
 *
 * Design exceptions for this model (see 2026-11-28-migration-batch-3):
 *   - NO BelongsToTenant: login failure has no tenant context; auto-fill
 *     would produce INSERT errors. tenant_id is set explicitly by
 *     WriteAuditLogAction — 0 when tenant cannot be resolved (e.g. phone
 *     does not exist).
 *   - $timestamps = true but UPDATED_AT = null: only created_at is auto-filled
 *     by Eloquent; updated_at column does not exist in the table.
 *   - SoftDeletes deliberately NOT used: audit trails must never disappear.
 *   三个设计例外（见第 3 批迁移约定）：
 *   1. 不挂 BelongsToTenant：登录失败时无租户上下文，自动填充会导致 INSERT 报错。
 *      tenant_id 由 WriteAuditLogAction 显式传入，定位不到租户时传 0。
 *   2. $timestamps = true 但 UPDATED_AT = null：created_at 仍自动填，
 *      updated_at 列在表中不存在，必须禁用。
 *   3. 不挂 SoftDeletes：审计痕迹永不可删。
 */
class AuditLog extends Model
{
    /**
     * Tell Eloquent there is NO updated_at column.
     * 告诉 Eloquent 表中没有 updated_at 列，只保留 created_at 自动填充。
     */
    public const UPDATED_AT = null;

    // --- Action name constants (partial; extend as needed) ---
    // 审计动作常量（非穷举，按需新增）。
    public const ACTION_REGISTER = 'register';
    public const ACTION_LOGIN = 'login';
    public const ACTION_LOGOUT = 'logout';
    public const ACTION_LOGOUT_ALL = 'logout_all';
    public const ACTION_SWITCH_TENANT = 'switch_tenant';
    public const ACTION_REMOVE_DEVICE = 'remove_device';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'member_id',
        'action',
        'target_type',
        'target_id',
        'ip',
        'user_agent',
        'request_id',
        'payload',
        'created_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }
}
