<?php

namespace App\Services\Orchestration\Tenant;

use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TenantMember;
use App\Models\User;
use App\Support\ErrorCode;
use App\Support\Permissions;
use App\Services\Actions\Auth\CreateUserRecordAction;
use App\Services\Actions\Auth\ValidateUserPasswordAction;
use App\Services\Actions\Tenant\AttachMemberAction;
use App\Services\Actions\Tenant\CheckMemberQuotaAction;
use App\Services\Actions\Tenant\FindInvitationByCodeAction;
use App\Services\Actions\Tenant\MarkInvitationUsedAction;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Invitation code lifecycle (3 issuer endpoints + 1 public accept).
 * 邀请码生命周期：签发 / 列表 / 撤销（签发端）+ 公开 accept。
 *
 * Permission model (routes gate first, Service re-checks defensively):
 *   POST   /tenant/invitations         → perm:member.manage (owner + admin)
 *   GET    /tenant/invitations         → perm:member.manage (owner + admin)
 *   DELETE /tenant/invitations/{id}    → perm:member.manage (owner + admin)
 *   POST   /auth/accept-invitation     → public, throttle 5/min, NO auth
 *
 * 权限矩阵：签发/列表/撤销都是管理动作（member.manage）；accept 公开无鉴权。
 *
 * Accept flow — password 双语义：
 *   新用户 → password 作初始密码，Service 调 CreateUserRecordAction 自动 bcrypt。
 *   老用户 → password 作身份校验，Service 调 ValidateUserPasswordAction 校验匹配。
 *
 * User 创建 + 成员加入 + 邀请码标记 USED 全部放进 DB::transaction，
 * 避免建了账号但加成员失败留下孤儿数据。
 */
final class InvitationService
{
    /** Code charset: excludes 0/O/1/I to reduce transposition confusion. */
    private const CHARSET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** Max retries when generating unique code. */
    private const MAX_RETRIES = 5;

    /** Expiry window: +7 days from generation. */
    private const EXPIRY_DAYS = 7;

    public function __construct(
        private readonly FindInvitationByCodeAction $findInvitationByCodeAction,
        private readonly CheckMemberQuotaAction $checkMemberQuotaAction,
        private readonly AttachMemberAction $attachMemberAction,
        private readonly MarkInvitationUsedAction $markInvitationUsedAction,
        private readonly CreateUserRecordAction $createUserRecordAction,
        private readonly ValidateUserPasswordAction $validateUserPasswordAction,
    ) {}

    // ====================================================================
    // Issuer-side endpoints (require auth + tenant context)
    // ====================================================================

    /**
     * POST /tenant/invitations — generate a new invitation code.
     * 签发邀请码：校验 member.manage 权限 + 配额 + 已在租户内（仅当 user 已存在时）。
     *
     * 放开"手机号必须已注册"——未注册也能签发，accept 时再创建账号。
     * 仅当 targetUser 存在时才检查"已是本租户成员"——不存在直接跳过。
     *
     * quota check happens at accept-time (that's when membership actually joins),
     * but we still pre-check here to fail fast for obvious over-limit cases.
     */
    public function send(int $tenantId, array $payload, TenantMember $actor): TenantInvitation
    {
        // 1) Defensive perm check — read overlay for consistency with perm middleware.
        // 防御性权限校验——perm 中间件已 overlay，Service 同步读取保证口径一致。
        if (! Permissions::allows($actor->role, 'member.manage', $actor->permissions ?? [])) {
            throw new HttpException(403, 'You do not have permission to issue invitations.', null, [], ErrorCode::FORBIDDEN);
        }

        // 2) Resolve tenant for quota check.
        $tenant = Tenant::find($tenantId);
        if (! $tenant) {
            throw new HttpException(404, 'Tenant not found.', null, [], ErrorCode::NOT_FOUND);
        }

        $phone = $payload['phone'];
        $role = $payload['role'] ?? TenantMember::ROLE_ACCOUNTANT;

        // 3) New role must be valid.
        if (! Permissions::isValidRole($role)) {
            throw new HttpException(400, 'Invalid role value.', null, [], ErrorCode::ROLE_NOT_ALLOWED);
        }

        // 4) Resolve user if exists — INVITE AN UNREGISTERED PHONE IS ALLOWED.
        $targetUser = User::where('phone', $phone)->first();

        // 5) Check user NOT already a member of this tenant — ONLY if user exists.
        //    未注册手机号 → 不存在 existing 行 → 无需检查 → 直接签发。
        if ($targetUser) {
            $existing = TenantMember::where('tenant_id', $tenantId)
                ->where('user_id', $targetUser->id)
                ->where('status', TenantMember::STATUS_ACTIVE)
                ->first();
            if ($existing) {
                throw new HttpException(409, 'This user is already a member of the tenant.', null, [], ErrorCode::USER_ALREADY_MEMBER);
            }
        }

        // 6) Pre-check quota — fail fast if already at limit.
        $activeCount = TenantMember::where('tenant_id', $tenantId)
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->count();
        if ($activeCount >= (int) $tenant->quota_members) {
            throw new HttpException(409, 'Tenant member quota reached.', null, [], ErrorCode::MEMBER_LIMIT_EXCEEDED);
        }

        // 7) Generate code + insert.
        $code = $this->generateCode();
        $invitation = TenantInvitation::create([
            'tenant_id' => $tenantId,
            'code' => $code,
            'role' => $role,
            'phone' => $phone,
            'invited_by' => $actor->id,
            'status' => TenantInvitation::STATUS_UNUSED,
            'expires_at' => now()->addDays(self::EXPIRY_DAYS),
            'remark' => $payload['remark'] ?? null,
        ]);

        return $invitation;
    }

    /**
     * GET /tenant/invitations — list all invitations for current tenant.
     * BelongsToTenant auto-scopes by current tenant context — safe.
     *
     * @return Collection<int, TenantInvitation>
     */
    public function list(int $tenantId): Collection
    {
        return TenantInvitation::where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * DELETE /tenant/invitations/{id} — revoke an unused invitation.
     * 撤销邀请码：只能撤销未使用/已过期的，已使用的不能撤销（历史保留）。
     */
    public function revoke(int $tenantId, int $invitationId, TenantMember $actor): TenantInvitation
    {
        // Read overlay for consistency with perm middleware.
        // 防御性权限校验——同步读取 overlay，与 perm 中间件口径一致。
        if (! Permissions::allows($actor->role, 'member.manage', $actor->permissions ?? [])) {
            throw new HttpException(403, 'You do not have permission to revoke invitations.', null, [], ErrorCode::FORBIDDEN);
        }

        $invitation = TenantInvitation::where('tenant_id', $tenantId)->find($invitationId);
        if (! $invitation) {
            throw new HttpException(404, 'Invitation not found.', null, [], ErrorCode::NOT_FOUND);
        }

        if ($invitation->status === TenantInvitation::STATUS_USED) {
            throw new HttpException(409, 'Cannot revoke a used invitation.', null, [], ErrorCode::INVITATION_INVALID);
        }

        $invitation->status = TenantInvitation::STATUS_REVOKED;
        $invitation->save();

        return $invitation;
    }

    // ====================================================================
    // Public endpoint (NO auth, NO tenant context)
    // ====================================================================

    /**
     * POST /auth/accept-invitation — public activation.
     * 公开接受：无 auth 无 tenant context，走 AcceptInvitationRequest + throttle 5/min。
     *
     * password 双语义：
     *   - 新用户 → 作为初始密码，CreateUserRecordAction 自动 bcrypt 入库，
     *     该账号作为邀请创建，is_default=1。
     *   - 老用户 → 身份校验凭据，ValidateUserPasswordAction 校验匹配，
     *     加入新租户，is_default=0（保留原有默认租户）。
     *
     * 不签发 token：本批 accept 只加成员，公开接口没有 device_id/device_type，
     * 硬塞 token 会破坏设备会话模型。前端拿到响应后，提示"请用手机号+密码登录"。
     *
     * User 创建必须放进 transaction（含 AttachMember + MarkInvitationUsed），
     * 避免建了账号但加成员失败留下孤儿。
     *
     * @return array{member_id:int, user_id:int, tenant_id:int, role:string, user_created:bool, is_default:bool}
     */
    public function accept(
        string $code,
        string $phone,
        string $password,
        ?string $name = null,
    ): array {
        // 1) Find invitation — bypass BelongsToTenant scope (public, no tenant context).
        $inv = $this->findInvitationByCodeAction->execute($code);

        // 2) Phone must match the one bound at issuance (prevents code forwarding).
        if ($inv->phone !== $phone) {
            throw new HttpException(403, 'Invitation code does not match this phone.', null, [], ErrorCode::INVITATION_INVALID);
        }

        // 3) Resolve user — may or may not exist (invite can go to unregistered phone).
        $user = User::where('phone', $phone)->first();
        $isDefault = false;
        $userCreated = false;

        // 4) Branch by whether user exists.
        if ($user) {
            // Old user — verify password.
            $this->validateUserPasswordAction->execute($user->password, $password);

            // Already member of this tenant → reject (only active check needed here;
            // removed members can re-accept invitation but we don't re-activate them).
            $existing = TenantMember::where('tenant_id', $inv->tenant_id)
                ->where('user_id', $user->id)
                ->where('status', TenantMember::STATUS_ACTIVE)
                ->first();
            if ($existing) {
                throw new HttpException(409, 'Already a member of this tenant.', null, [], ErrorCode::USER_ALREADY_MEMBER);
            }
        } else {
            // New user — create account inside the transaction later.
            $isDefault = true;
            $userCreated = true;
            $name ??= '用户' . substr($phone, -4);
        }

        // 5) Quota check (must happen after user-exists branch — quota uses invitee tenant context).
        $tenant = Tenant::find($inv->tenant_id);
        if (! $tenant) {
            throw new HttpException(403, 'Tenant no longer exists.', null, [], ErrorCode::INVITATION_INVALID);
        }
        $this->checkMemberQuotaAction->execute($inv->tenant_id, (int) $tenant->quota_members);

        // 6) Transaction: create user (if new) + attach member + mark invitation used.
        $result = \Illuminate\Support\Facades\DB::transaction(function () use (
            $inv,
            $phone,
            $password,
            $name,
            $user,
            $isDefault,
            $userCreated,
        ) {
            if ($userCreated) {
                $user = $this->createUserRecordAction->execute([
                    'name' => $name,
                    'phone' => $phone,
                    'password' => $password,
                ]);
            }

            $member = $this->attachMemberAction->execute(
                tenantId: $inv->tenant_id,
                user: $user,
                role: $inv->role,
                invitedBy: $inv->invited_by,
                isDefault: $isDefault,
            );

            $this->markInvitationUsedAction->execute($inv, $user);

            return compact('member', 'user');
        });

        return [
            'member_id' => (int) $result['member']->id,
            'user_id' => (int) $result['user']->id,
            'tenant_id' => (int) $inv->tenant_id,
            'role' => $inv->role,
            'user_created' => $userCreated,
            'is_default' => $isDefault,
        ];
    }

    // ====================================================================
    // Private helpers
    // ====================================================================

    /**
     * Generate unique 10-char invitation code (excludes 0/O/1/I).
     * 生成唯一 10 位邀请码——random_int 替代 str_shuffle，密码学安全。
     * 最多重试 MAX_RETRIES 次。
     */
    private function generateCode(): string
    {
        for ($i = 0; $i < self::MAX_RETRIES; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= self::CHARSET[random_int(0, strlen(self::CHARSET) - 1)];
            }
            if (! TenantInvitation::where('code', $code)->exists()) {
                return $code;
            }
        }
        throw new HttpException(500, 'Failed to generate unique invitation code.', null, [], ErrorCode::SERVER_ERROR);
    }
}
