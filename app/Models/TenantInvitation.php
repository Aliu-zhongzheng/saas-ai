<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Invitation codes that grant role-based membership into a tenant.
 * 租户邀请码：owner/admin 签发 10 位码并绑定手机号，被邀请人用手机号+码激活后加入租户。
 *
 * Uses BelongsToTenant because tenant_invitations.tenant_id is a real FK column
 * and all reads/writes must stay scoped to the issuing tenant — codes from tenant A
 * must never be usable inside tenant B, even if a member has cross-tenant access.
 * 挂 BelongsToTenant：所有读写必须限定在发行该码的租户作用域内，防止跨租户冒用。
 */
class TenantInvitation extends Model
{
    use BelongsToTenant;

    // --- Status constants (供 Service 引用，禁止裸数字) ---
    // 状态：1 未使用 / 2 已使用 / 3 已撤销。
    public const STATUS_UNUSED = 1;
    public const STATUS_USED = 2;
    public const STATUS_REVOKED = 3;

    /**
     * Mass-assignable columns.
     *
     * tenant_id MUST be first in fillable — BelongsToTenant trait checks
     * attributeIsTenant() via in_array('tenant_id', $this->getFillable(), true)
     * to decide whether the creating-event auto-fill fires. Omitting it here
     * means inserts would NOT auto-fill tenant_id and throw a NOT NULL error.
     * fillable 首列必须是 tenant_id——BelongsToTenant 通过 getFillable() 判断
     * 是否需要自动填充 tenant_id；缺了会导致 creating 事件不跑、INSERT 直接报错。
     *
     * created_at / updated_at 由 Eloquent 自动维护，不放 fillable。
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'code',
        'role',
        'phone',
        'invited_by',
        'status',
        'expires_at',
        'used_at',
        'used_by',
        'remark',
    ];

    /**
     * Attribute cast declarations.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * The issuing tenant — FK tenant_invitations.tenant_id → tenants.id.
     * 签发此邀请码的租户。
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * The member who issued this invitation.
     * 签发人 member_id；tenant_invitations.invited_by → tenant_members.id（无 FK 约束）。
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(TenantMember::class, 'invited_by');
    }
}
