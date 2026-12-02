<?php

namespace App\Support;

use App\Models\Client;
use App\Models\TenantMember;
use Illuminate\Database\Eloquent\Builder;

/**
 * Data visibility boundary for the accountant role.
 * 数据可见性边界：accountant 角色只看自己名下的客户及其单据/任务。
 *
 * Why only accountant is restricted?
 *
 *   - owner / admin = 经营者/管理员，必须看到全租户数据才能对账、排障。
 *   - accountant     = 执行者，被分配到具体客户做代账；owner_member_id 就是他的"工作队列"。
 *   - reviewer / viewer = 只读岗，需要全局上下文才能交叉复核、只读浏览。
 *
 *   只限制 accountant 的理由：
 *     owner/admin 是经营者/管理员，需要看全租户数据；
 *     reviewer/viewer 是只读岗，需要全局上下文才能交叉复核；
 *     只有 accountant 是"被分配到具体客户做代账"的执行者，owner_member_id 就是他的工作队列。
 *
 * How callers use this:
 *   1) Controller 拿到 current_member，调用 ownerMemberId() → ?int.
 *   2) null = 不限制（owner/admin/reviewer/viewer 全租户可见）。
 *   3) int  = accountant 的 member id，后续所有查询必须走 applyClients/applyDocuments。
 *
 *   调用约定：
 *     null 代表不限制（owner/admin/reviewer/viewer）；
 *     非空 int 代表 accountant 的 member id，所有查询都走 applyClients/applyDocuments。
 *
 * Safety guarantee:
 *   - clientIds() 必须 withTrashed() — 软删客户仍属于会计的工作边界，单据要可见。
 *   - applyDocuments() 当白名单为空时用 whereRaw('1=0') 拒查，禁止退化成不过滤。
 *   安全保证：
 *     clientIds 必须 withTrashed（软删客户仍属于会计的工作边界，单据要可见）；
 *     applyDocuments 白名单为空时拒查，永不退化成全量。
 */
final class DataScope
{
    /** @var array<int, string> Roles whose data visibility is restricted. */
    public const RESTRICTED_ROLES = [
        TenantMember::ROLE_ACCOUNTANT,
    ];

    /**
     * Return the member id that acts as the data-visibility boundary, or null if unrestricted.
     * 返回作为数据可见性边界的 member id，null 表示不限制。
     */
    public static function ownerMemberId(TenantMember $member): ?int
    {
        if (! in_array($member->role, self::RESTRICTED_ROLES, true)) {
            return null;
        }

        return (int) $member->id;
    }

    /**
     * Resolve the full list of visible client ids for a restricted accountant.
     * 解析 accountant 可见的全部 client_id 列表（含软删客户）。
     *
     * @param  ?int  $ownerId  null = caller is unrestricted, returns empty array (should not happen).
     * @param  int   $tenantId 当前租户 id（显式传入更安全，不依赖 BelongsToTenant scope）。
     * @return array<int, int>  Client id list; may be empty if accountant has no clients.
     */
    public static function clientIds(?int $ownerId, int $tenantId): array
    {
        if ($ownerId === null) {
            return [];
        }

        return Client::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('owner_member_id', $ownerId)
            ->pluck('id')
            ->all();
    }

    /**
     * Apply owner_member_id filter to a Client query builder.
     * 给 Client 查询附加 owner_member_id 过滤；null 原样返回。
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function applyClients($query, ?int $ownerId)
    {
        if ($ownerId === null) {
            return $query;
        }

        return $query->where('owner_member_id', $ownerId);
    }

    /**
     * Apply client-owner filter to a Document query builder — via client_id IN (...).
     * 给 Document 查询附加 client_id IN (accountant 可见客户) 过滤。
     *
     * When the accountant has NO clients yet, we MUST short-circuit to 1=0 so that
     * nothing leaks — a new accountant joining should see an empty list, not everyone else's docs.
     * 当 accountant 没有客户时，必须短路到 1=0，防止新加入的会计能看到别人的单据。
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function applyDocuments($query, ?int $ownerId, int $tenantId)
    {
        if ($ownerId === null) {
            return $query;
        }

        $clientIds = self::clientIds($ownerId, $tenantId);

        if ($clientIds === []) {
            // Short-circuit: no visible clients → reject everything.
            // 白名单为空 → 全拒，严禁退化成不过滤。
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('client_id', $clientIds);
    }

    private function __construct() {}
}
