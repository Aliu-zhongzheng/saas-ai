<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Custom Sanctum token model with tenant-scoped device columns.
 * 在 Laravel Sanctum 原始 PersonalAccessToken 基础上，
 * 增加 tenant_id 与设备识别字段（device_id / device_type / device_name / last_ip）。
 *
 * This model MUST be registered via Sanctum::usePersonalAccessTokenModel()
 * in AppServiceProvider so that User::createToken() and all Sanctum internals
 * write to this model instead of the vendor default.
 * 必须通过 AppServiceProvider 里的 Sanctum::usePersonalAccessTokenModel() 注册，
 * 否则 User::createToken() 仍会走 vendor 默认的 PersonalAccessToken。
 *
 * Device columns guarantee "one device → one token per tenant" semantics
 * via the unique index on (tenant_id, tokenable_type, tokenable_id, device_id).
 * 设备列配合唯一索引 uniq_pat_tenant_user_device 实现"一设备一租户一 token"约束。
 */
class PersonalAccessToken extends SanctumToken
{
    /**
     * The attributes that are mass assignable, including Sanctum originals.
     * 可批量赋值字段——覆盖 vendor 默认，补全本项目扩列。
     *
     * @var list<string>
     */
    protected $fillable = [
        // Sanctum originals — 原始字段
        'name',
        'token',
        'abilities',

        // Project expansions — 本项目扩列
        'tenant_id',
        'device_id',
        'device_type',
        'device_name',
        'last_ip',
        'last_used_at',
        'expires_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        // Merge parent casts (last_used_at / expires_at / abilities) with own.
        // 合并父类 casts 与本类扩列字段的 cast。
        return array_merge(parent::casts(), [
            'abilities' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'tenant_id' => 'integer',
        ]);
    }

    /**
     * Override the tokenable relation signature to keep Laravel's morphTo.
     * 保持 Sanctum 原始的 morphTo 关联不变。
     */
    public function tokenable(): MorphTo
    {
        return parent::tokenable();
    }

    /**
     * Owner user — convenience method; tokenable morph is polymorphic,
     * but in this project only User ever creates Sanctum tokens.
     * 便捷方法：本项目 token 的 tokenable 永远是 User。
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'tokenable_id');
    }

    /**
     * The tenant this token is bound to.
     */
    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
