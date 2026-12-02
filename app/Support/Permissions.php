<?php

namespace App\Support;

use App\Models\TenantMember;

/**
 * Static role → permission-point mapping for tenant-scoped authorization.
 * 租户内的角色→权限点静态映射，不装 spatie/laravel-permission；全部权限点以点分隔字符串命名。
 *
 * Design rules:
 *   - ROLES keys MUST be exactly TenantMember::ROLES values (owner/admin/accountant/reviewer/viewer).
 *   - Permission points use "resource.action" format — see POINTS const for full list.
 *   - owner = WILDCARD '*' (all points).
 *   - unknown role → allows() returns false silently (never throws).
 *   - per-member JSON overlay (tenant_members.permissions) → additive-only grants;
 *     GRANTABLE_POINTS is the write-side whitelist (excludes tenant.update + member.manage).
 *
 * 设计约定：
 *   - ROLES 键名必须与 TenantMember::ROLES 完全一致。
 *   - 权限点 = 资源.动作格式，全部列在 POINTS 常量。
 *   - owner 等价 '*' 通配所有点。
 *   - 未知角色 → allows() 静默返回 false，不抛异常。
 *   - tenant_members.permissions JSON 叠加 → 只加不减；可授予白名单在 GRANTABLE_POINTS。
 */
final class Permissions
{
    // ---- Wildcard ----
    public const WILDCARD = '*';

    // ---- All known permission points (resource.action) ----
    // 全部权限点：资源.动作格式。
    public const POINTS = [
        'tenant.view',
        'tenant.update',
        'member.manage',
        'client.view',
        'client.manage',
        'document.view',
        'document.review',
        'document.manage',
        'ai.run',
        'export.run',
        // 批次 09a — 知识库：只有 kb.view / kb.manage（kb.query 放在 09b，避免空转）
        'kb.view',
        'kb.manage',
        // 批次 09b — 知识库问答（消耗 token；viewer 只读，不加 kb.query）
        'kb.query',
        // 批次 10 — 用量统计（成本数据；只给管理者与会计）
        'usage.view',
    ];

    /**
     * Points that may be granted via overlay. Deliberately excludes
     * tenant.update and member.manage — granting those would create
     * a second owner-equivalent or bypass the admin-on-admin guard.
     * 允许通过 overlay 授予的权限点。刻意排除 tenant.update 与 member.manage
     * ——授予它们等于造第二个 owner，或绕过"admin 不能改另一 admin"的约束。
     */
    public const GRANTABLE_POINTS = [
        'client.view',
        'client.manage',
        'document.view',
        'document.review',
        'document.manage',
        'ai.run',
        'export.run',
        // 批次 09a — 知识库不含 tenant.update/member.manage 语义，可授予
        'kb.view',
        'kb.manage',
        // 批次 09b — 问答消耗 token，不含 tenant.update 语义，可授予
        'kb.query',
        // 批次 10 — 只读用量统计，不含 tenant.update / member.manage 语义，可授予
        'usage.view',
    ];

    /**
     * Is this permission point safe to grant via overlay?
     * 判断某个权限点是否允许通过 overlay 授予（白名单在 GRANTABLE_POINTS）。
     */
    public static function isGrantable(string $point): bool
    {
        return in_array($point, self::GRANTABLE_POINTS, true);
    }

    // ---- Role defaults (键名 = TenantMember::ROLES 值，顺序对齐) ----
    // owner:     通配 '*' → 所有权限
    // admin:     除 tenant.update 外全部
    // accountant: tenant.view + client.* + document.* + ai.run + export.run
    // reviewer:  tenant.view + client.view + document.view + document.review（只读 + 复核）
    // viewer:    tenant.view + client.view + document.view（纯只读）
    public const ROLE_DEFAULTS = [
        TenantMember::ROLE_OWNER => [self::WILDCARD],
        TenantMember::ROLE_ADMIN => [
            'tenant.view',
            'member.manage',
            'client.view', 'client.manage',
            'document.view', 'document.review', 'document.manage',
            'ai.run', 'export.run',
            // 09a — admin 完整知识库权限
            'kb.view', 'kb.manage',
            // 09b — admin 有问答权限
            'kb.query',
            // 10 — admin 有成本统计
            'usage.view',
        ],
        TenantMember::ROLE_ACCOUNTANT => [
            'tenant.view',
            'client.view', 'client.manage',
            'document.view', 'document.review', 'document.manage',
            'ai.run', 'export.run',
            // 09a — 会计是知识库内容的主要生产者
            'kb.view', 'kb.manage',
            // 09b — 会计是问答的主要使用者
            'kb.query',
            // 10 — 会计需要用量统计来核对成本
            'usage.view',
        ],
        TenantMember::ROLE_REVIEWER => [
            'tenant.view',
            'client.view',
            'document.view', 'document.review',
            // 09a — 只读
            'kb.view',
            // 09b — reviewer 可发起问答（复核员需要 AI 协助判断）
            'kb.query',
        ],
        TenantMember::ROLE_VIEWER => [
            'tenant.view',
            'client.view',
            'document.view',
            // 09a — 只读
            'kb.view',
            // 09b — viewer 只读，问答消耗 token，不加 kb.query
        ],
    ];

    /**
     * Is this a known tenant role?
     * 校验角色值是否在 TenantMember::ROLES 中。
     */
    public static function isValidRole(string $role): bool
    {
        return in_array($role, TenantMember::ROLES, true);
    }

    /**
     * Does this role have the given permission point?
     * 判断角色是否拥有指定权限点。
     *
     * Unknown role → returns false (defensive, never throws).
     * owner with '*' → short-circuits to true (overlay cannot override wildcard).
     *
     * Overlay rules (tenant_members.permissions JSON array):
     *   - overlay hits + is a valid POINTS value → grants (union, only-adds-never-removes).
     *   - overlay value not in POINTS → ignored (no crash on typos).
     *   - overlay cannot strip anything from ROLE_DEFAULTS — it is additive only.
     *   叠加规则：tenant_members.permissions JSON 数组是角色默认权限的可叠加增权，
     *   只加不减；非法值静默忽略；owner 的 '*' 通配不可被剥夺。
     *
     * @param  string           $role       TenantMember role value (owner/admin/...).
     * @param  string           $permission Dot-separated permission point, e.g. "member.manage".
     * @param  array<int, string>  $overlay  Optional overlay points from tenant_members.permissions.
     * @return bool
     */
    public static function allows(string $role, string $permission, array $overlay = []): bool
    {
        // Defensive: unknown role → deny silently.
        if (! self::isValidRole($role)) {
            return false;
        }

        $points = self::ROLE_DEFAULTS[$role] ?? [];

        // Wildcard shortcut — owner carries '*', still takes precedence over overlay.
        if (in_array(self::WILDCARD, $points, true)) {
            return true;
        }

        // Merge overlay (filtered to valid POINTS only) into default points.
        // 叠加只加不减：overlay 中的值过滤到合法 POINTS 后与默认权限做并集。
        $filteredOverlay = array_values(array_intersect($overlay, self::POINTS));
        $effective = array_unique(array_merge($points, $filteredOverlay));

        return in_array($permission, $effective, true);
    }

    /**
     * Return the effective permission-point set for a given role.
     * 返回角色的有效权限点集合（owner 返回全部 10 个，非 owner 返回默认 + 合法 overlay 并集）。
     *
     * @param  string           $role
     * @param  array<int, string>  $overlay  Optional overlay points from tenant_members.permissions.
     * @return array<int, string>
     */
    public static function points(string $role, array $overlay = []): array
    {
        if (! self::isValidRole($role)) {
            return [];
        }

        $points = self::ROLE_DEFAULTS[$role] ?? [];

        // owner with wildcard → expand to every defined point (overlay irrelevant).
        // owner 持有 '*' → 展开为全部 POINTS，overlay 不影响。
        if (in_array(self::WILDCARD, $points, true)) {
            return self::POINTS;
        }

        // Merge overlay (filtered) — only adds, never removes defaults.
        // overlay 过滤到合法 POINTS 后与默认权限做并集，只加不减。
        $filteredOverlay = array_values(array_intersect($overlay, self::POINTS));
        return array_values(array_unique(array_merge($points, $filteredOverlay)));
    }

    private function __construct() {}
}
