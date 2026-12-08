<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit trail for tenant AI-channel switches.
 * 租户 AI 数据通道变更历史——每次通过 ai:channel:set 切换时写一条。
 *
 * 不挂 BelongsToTenant、不做 softDeletes：这是审计表，永远不删。
 * from_channel 可为 null（租户第一次显式设置通道时）。
 */
class TenantChannelEvent extends Model
{
    public const VALID_CHANNELS = ['standard', 'domestic', 'airgapped'];

    /** 审计表只追加，不需要 updated_at；迁移也只建了 created_at。 */
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'from_channel',
        'to_channel',
        'changed_by',
        'reason',
    ];

    public function tenant(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
