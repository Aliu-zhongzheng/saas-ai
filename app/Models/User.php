<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;

/**
 * Auth account — the top-level person behind login & device tokens.
 * 登录账号主表：手机号是本项目主登录方式，邮箱可选用于 PC 备用登录与密码重置。
 *
 * This model does NOT use BelongsToTenant — users table has no tenant_id.
 * The relationship between a user and their tenants goes through the
 * tenant_members pivot (User ↔ TenantMember ↔ Tenant).
 * 本模型不挂 BelongsToTenant —— users 表本身没有 tenant_id。
 * 用户与租户的关系通过 tenant_members 中间表承载。
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    // --- Status ---
    public const STATUS_NORMAL = 1;
    public const STATUS_DISABLED = 0;

    /**
     * The attributes that are mass assignable.
     * 补全迁移定义的真实字段（phone 是主登录方式，之前的骨架只留了 name/email/password）。
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'phone',
        'email',
        'password',
        'avatar',
        'status',
        'last_login_at',
        'last_login_ip',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => 'integer',
            'last_login_at' => 'datetime',
        ];
    }

    // ---------- Relationships ----------

    /**
     * All membership rows for this user across all tenants.
     * 用户在所有租户下的成员关系（含 owner/admin/accountant 等）。
     *
     * When there is NO tenant context yet (e.g. login, looking up default
     * membership), BelongsToTenant on TenantMember is skipped automatically —
     * resolveCurrentTenantId() returns null and no scope is applied.
     * 无租户上下文时（如登录查默认租户），TenantMember 的 BelongsToTenant
     * trait 会自动跳过 scope，允许跨租户查询。
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMember::class, 'user_id');
    }

    /**
     * Tenants this user is a member of, traversing through tenant_members.
     * 用户所属的所有租户（穿透 tenant_members 中间表）。
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(
            Tenant::class,
            'tenant_members',
            'user_id',
            'tenant_id',
        );
    }

    /**
     * Convenience: primary owner tenant (role='owner').
     * 便捷方法：用户作为 owner 的租户（每个用户最多一个 owner 角色）。
     */
    public function ownerTenants(): BelongsToMany
    {
        return $this->tenants()->wherePivot('role', TenantMember::ROLE_OWNER);
    }

    // ---------- Sanctum token override ----------

    /**
     * Override HasApiTokens::createToken to accept extra columns for the
     * expanded PersonalAccessToken (tenant_id, device_id, device_type, etc.).
     * 覆盖 Sanctum 的 createToken 方法——本项目 PersonalAccessToken 有
     * tenant_id / device_id / device_type / device_name / last_ip 等扩列，
     * 必须在第一次 INSERT 时就写入，不能事后再 forceFill（Sanctum 原版
     * createToken 只写 name/token/abilities/expires_at，其余列缺失直接
     * 违反 NOT NULL 约束）。
     *
     * @param  array<string, mixed>  $extra  columns to merge into INSERT
     */
    public function createToken(
        string $name,
        array $abilities = ['*'],
        ?Carbon $expiresAt = null,
        array $extra = [],
    ): NewAccessToken {
        $plainTextToken = sprintf(
            '%s%s%s',
            config('sanctum.token_prefix', ''),
            $tokenHash = hash('sha256', Str::random(40)),
            static::getKey(),
        );

        // Merge Sanctum defaults with project-specific extra columns
        // 合并 Sanctum 原始字段 + 本项目扩列。
        $payload = array_merge([
            'name' => $name,
            'token' => hash('sha256', $plainTextToken),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ], $extra);

        $this->tokens()->create($payload);

        /** @var \Laravel\Sanctum\PersonalAccessToken $tokenModel */
        $tokenModel = $this->tokens()->where('token', hash('sha256', $plainTextToken))->first();

        return new NewAccessToken($tokenModel, $plainTextToken);
    }
}
