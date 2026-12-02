<?php

namespace App\Services\Orchestration\Tenant;

use App\Models\TenantMember;
use App\Support\ErrorCode;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Member management (GET/PUT/DELETE /tenant/members/*).
 * 成员管理 3 接口：列表 + 角色变更 + 移除。
 *
 * Permission model (routes gate first, Service re-checks defensively):
 *   GET  /tenant/members        → perm:tenant.view     (any valid role)
 *   PUT  /tenant/members/{id}/role → perm:member.manage (owner + admin)
 *   DELETE /tenant/members/{id}   → perm:member.manage (owner + admin)
 *
 * 权限矩阵（routes 先拦，Service 再防御性校验）：
 *   list()       → 任何角色都能看（perm:tenant.view）
 *   changeRole() → owner/admin 可操作，但有业务约束（不能改 owner/自己，不能越级）
 *   remove()     → owner/admin 可操作，不能移除 owner/自己
 */
final class MemberService
{
    /**
     * List all members of the current tenant — active + removed both visible.
     * 返回当前租户所有成员（活跃 + 已移除都显示，前端可按 status 区分）。
     *
     * BelongsToTenant auto-scopes to current tenant context — safe.
     * with('user') eager-loads user name/phone for MemberResource display.
     *
     * @return Collection<int, TenantMember>
     */
    public function list(int $tenantId): Collection
    {
        return TenantMember::where('tenant_id', $tenantId)
            ->with(['user' => fn ($q) => $q->select('id', 'name', 'phone')])
            ->orderBy('role')
            ->orderBy('id')
            ->get();
    }

    /**
     * Change role of an existing member (soft validation — no side effects if denied).
     * 变更成员角色。权限 + 业务约束双校验：
     *   - 目标必须属于当前租户且存在 → MEMBER_NOT_FOUND
     *   - 不能改 owner 角色 → MEMBER_OPERATION_FORBIDDEN
     *   - 不能改自己 → MEMBER_OPERATION_FORBIDDEN
     *   - actor 必须有 member.manage → 防御性再校验一遍（perm 中间件已拦，这里防测试直接 new）
     *   - admin 不能改其他 admin（只能改 accountant/reviewer/viewer）
     *
     * @throws HttpException(403, FORBIDDEN)    Actor lacks member.manage
     * @throws HttpException(403, ROLE_NOT_ALLOWED) Target member invalid role
     * @throws HttpException(403, MEMBER_NOT_FOUND) Member missing or wrong tenant
     * @throws HttpException(403, MEMBER_OPERATION_FORBIDDEN) Operation denied by business rule
     */
    public function changeRole(int $tenantId, int $memberId, string $newRole, TenantMember $actor): TenantMember
    {
        // 1) Defensive perm check — mirror of perm:member.manage middleware.
        // 防御性权限校验——perm:member.manage 中间件已拦，这里防测试/CLI 绕过；
        // 读取 actor->permissions overlay，与中间件口径一致。
        if (! Permissions::allows($actor->role, 'member.manage', $actor->permissions ?? [])) {
            throw new HttpException(403, 'You do not have permission to manage members.', null, [], ErrorCode::FORBIDDEN);
        }

        // 2) New role must be a valid tenant role.
        //    FormRequest already validated format, but Service guards against callers
        //    that bypass the HTTP layer entirely.
        // 新角色合法性——FormRequest 已校验，Service 防御性再查一遍。
        if (! Permissions::isValidRole($newRole)) {
            throw new HttpException(403, 'Invalid role value.', null, [], ErrorCode::ROLE_NOT_ALLOWED);
        }

        // 3) Resolve target member — must belong to this tenant.
        // 目标成员必须存在且属于当前租户。
        $target = TenantMember::where('tenant_id', $tenantId)->find($memberId);
        if (! $target) {
            throw new HttpException(403, 'Member not found in this tenant.', null, [], ErrorCode::MEMBER_NOT_FOUND);
        }

        // 4) Cannot modify owner — system invariance.
        //    Only owner can modify roles, and even owner cannot touch another owner.
        // 不能修改 owner 角色——系统不变量：owner 是租户创建者，永不被降职。
        if ($target->role === TenantMember::ROLE_OWNER) {
            throw new HttpException(403, 'Cannot modify the tenant owner role.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 5) Cannot modify self.
        // 不能修改自己的角色。
        if ((int) $actor->id === (int) $target->id) {
            throw new HttpException(403, 'Cannot modify your own role.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 6) admin can only change roles below its own — accountant/reviewer/viewer.
        //    admin cannot promote/demote another admin, and cannot touch owner (already covered above).
        // admin 只能改 accountant/reviewer/viewer，不能改其他 admin（也不能改 owner，上一条已拦）。
        if ($actor->role === TenantMember::ROLE_ADMIN && $target->role === TenantMember::ROLE_ADMIN) {
            throw new HttpException(403, 'Admin cannot modify another admin role.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 7) Safe to update — soft-save via Eloquent.
        //    Role change resets identity — overlay granted under the old role must not
        //    carry over, otherwise a demoted member keeps permissions the owner thinks
        //    were revoked. Re-grant explicitly if still needed.
        // 所有约束通过，安全更新。
        // 角色变更即身份重定义——旧角色下授予的 overlay 不得延续，否则被降级的成员
        // 会保留 owner 以为已收回的权限。需要时重新授予。
        $target->role = $newRole;
        $target->permissions = null;
        $target->save();

        return $target->fresh(['user']);
    }

    /**
     * Remove a member from the tenant (soft-delete: status → STATUS_REMOVED).
     * 移除成员：软删除（status→STATUS_REMOVED），保留 tenant_members 历史记录。
     *
     * Constraints:
     *   - Cannot remove owner (system invariance).
     *   - Cannot remove self.
     *   - Target must belong to this tenant.
     *
     * @throws HttpException(403, ...)  Same error space as changeRole()
     */
    public function remove(int $tenantId, int $memberId, TenantMember $actor): void
    {
        // 1) Defensive perm check — read overlay for consistency with middleware.
        // 防御性权限校验——读取 overlay，与 perm 中间件口径一致。
        if (! Permissions::allows($actor->role, 'member.manage', $actor->permissions ?? [])) {
            throw new HttpException(403, 'You do not have permission to manage members.', null, [], ErrorCode::FORBIDDEN);
        }

        // 2) Resolve target.
        $target = TenantMember::where('tenant_id', $tenantId)->find($memberId);
        if (! $target) {
            throw new HttpException(403, 'Member not found in this tenant.', null, [], ErrorCode::MEMBER_NOT_FOUND);
        }

        // 3) Cannot remove owner — system invariance.
        if ($target->role === TenantMember::ROLE_OWNER) {
            throw new HttpException(403, 'Cannot remove the tenant owner.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 4) Cannot remove self (prevents accidental lockout).
        if ((int) $actor->id === (int) $target->id) {
            throw new HttpException(403, 'Cannot remove yourself from the tenant.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 5) Soft-remove — keep the row for audit trail.
        $target->status = TenantMember::STATUS_REMOVED;
        $target->save();
    }

    /**
     * Grant or revoke overlay permission points on a member.
     * 授予 / 撤销成员的 overlay 权限点（tenant_members.permissions JSON 列）。
     *
     * Only the tenant owner can grant — admin having member.manage is still blocked.
     * 仅 owner 可操作——admin 即使有 member.manage 也被 Service 层二次拦截，
     * 避免 admin 自我提权或给其他 admin 叠加 tenant.update/member.manage。
     *
     * Validations (in order, each throws HttpException on failure):
     *   1) perm:member.manage via overlay-aware allows() — FORBIDDEN
     *   2) actor must be ROLE_OWNER — MEMBER_OPERATION_FORBIDDEN
     *   3) target must belong to tenant — MEMBER_NOT_FOUND
     *   4) target must be STATUS_ACTIVE — MEMBER_OPERATION_FORBIDDEN (removed member irrelevant)
     *   5) target must NOT be ROLE_OWNER — MEMBER_OPERATION_FORBIDDEN (owner has '*', overlay meaningless)
     *   6) target must NOT be actor self — MEMBER_OPERATION_FORBIDDEN
     *   7) Every point must pass Permissions::isGrantable() — PARAM_INVALID (CLI 直调时报具体非法点)
     *   8) Empty array → store null (clears overlay entirely).
     *
     * @param  int          $tenantId
     * @param  int          $memberId   Target member to grant permissions on.
     * @param  array<int, string>|null  $permissions  New overlay array; null or [] both clear overlay.
     * @param  TenantMember $actor      The caller — must be owner.
     * @return TenantMember             Freshly reloaded target member.
     *
     * @throws HttpException(403, FORBIDDEN)            actor lacks member.manage
     * @throws HttpException(403, MEMBER_OPERATION_FORBIDDEN)  non-owner actor OR owner-target OR self-target OR removed-target
     * @throws HttpException(403, MEMBER_NOT_FOUND)     target missing / wrong tenant
     * @throws HttpException(400, PARAM_INVALID)       CLI caller passes non-grantable point
     */
    public function changePermissions(
        int $tenantId,
        int $memberId,
        ?array $permissions,
        TenantMember $actor,
    ): TenantMember {
        // 1) Actor has member.manage — defensive (perm middleware already ran).
        // actor 有 member.manage——防御性校验（perm 中间件已拦，这里防 CLI 直调）。
        if (! Permissions::allows($actor->role, 'member.manage', $actor->permissions ?? [])) {
            throw new HttpException(403, 'You do not have permission to manage members.', null, [], ErrorCode::FORBIDDEN);
        }

        // 2) Only owner can actually grant — admin blocked here.
        // 只有 owner 能授予——admin 虽有 member.manage 但不能授叠加权限，否则可自我提权。
        if ($actor->role !== TenantMember::ROLE_OWNER) {
            throw new HttpException(403, 'Only tenant owner can grant permissions.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 3) Target must exist and belong to this tenant.
        // 目标成员必须存在且属于当前租户。
        $target = TenantMember::where('tenant_id', $tenantId)->find($memberId);
        if (! $target) {
            throw new HttpException(403, 'Member not found in this tenant.', null, [], ErrorCode::MEMBER_NOT_FOUND);
        }

        // 4) Cannot grant to a removed member — permission would never take effect.
        // 不能给已移除成员授予——权限写了也不会生效（status=STATUS_REMOVED 的成员已不可用）。
        if ((int) $target->status !== TenantMember::STATUS_ACTIVE) {
            throw new HttpException(403, 'Cannot grant permissions to a removed member.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 5) Cannot grant to owner — overlay has no effect on '*' wildcard.
        // 不能给 owner 授予——owner 是 '*' 通配，overlay 对其无效，等于白给。
        if ($target->role === TenantMember::ROLE_OWNER) {
            throw new HttpException(403, 'Cannot grant permissions to the tenant owner.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 6) Cannot grant to self — defensive lockout prevention.
        // 不能给自己授予——防止 owner 把自己锁出某些角色变更（虽然 owner 不受影响，仍算安全约束）。
        if ((int) $actor->id === (int) $target->id) {
            throw new HttpException(403, 'Cannot grant permissions to yourself.', null, [], ErrorCode::MEMBER_OPERATION_FORBIDDEN);
        }

        // 7) Explicit per-point validation — FormRequest already used Rule::in over HTTP,
        //    but CLI/direct callers bypass it; report the offending point instead of silently dropping.
        // 逐项显式校验——HTTP 层已由 Rule::in 拦截，CLI 直调会绕过；此处报出具体非法点而非静默丢弃。
        foreach ($permissions ?? [] as $point) {
            if (! Permissions::isGrantable($point)) {
                throw new HttpException(400, "Permission point '{$point}' is not grantable.", null, [], ErrorCode::PARAM_INVALID);
            }
        }
        $granted = array_values(array_unique($permissions ?? []));

        // 8) Empty array → store null (clears overlay entirely).
        // 空数组一律存 null——语义统一：null = 无叠加权限，[] 效果相同但 DB 用 null 省空间。
        $target->permissions = $granted === [] ? null : $granted;
        $target->save();

        return $target->fresh(['user']);
    }
}
