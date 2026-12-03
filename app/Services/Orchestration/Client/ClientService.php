<?php

namespace App\Services\Orchestration\Client;

use App\Models\Client;
use App\Models\TenantMember;
use App\Support\DataScope;
use App\Services\Actions\Client\CheckClientQuotaAction;
use App\Services\Actions\Client\CheckCreditCodeUniqueAction;
use App\Services\Actions\Client\CheckMemberBelongsToTenantAction;
use App\Services\Common\QuotaService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Client create + list orchestration for Unit 03 — minimal version.
 * 客户模块最小版：create 建客户、list 列表查询（仅 GET/POST，无 PUT/DELETE/详情）。
 *
 * Permission model (routed via middleware):
 *   POST /clients → perm:client.manage (owner / admin / accountant)
 *   GET  /clients → perm:client.view   (any valid role)
 */
final class ClientService
{
    public function __construct(
        private readonly CheckClientQuotaAction $checkQuota,
        private readonly CheckCreditCodeUniqueAction $checkCodeUnique,
        private readonly CheckMemberBelongsToTenantAction $checkMember,
        private readonly QuotaService $quota,
    ) {}

    /**
     * Create a new client under the current tenant.
     * 建客户：先做配额 + credit_code 唯一校验，再补 owner_member_id / service_start_date 缺省。
     *
     * @param  array<string, mixed>  $payload  From StoreClientRequest::validated()
     * @param  TenantMember  $actor  current_member from request attributes (service_start_date 缺省 today)
     * @param  int  $tenantId
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException(409, QUOTA_EXCEEDED|CLIENT_CODE_DUPLICATE)
     */
    public function create(array $payload, TenantMember $actor, int $tenantId): Client
    {
        // 1) Quota check — QuotaService (Common layer) resolves the plan's client limit by tenant.
        // 配额上限由 QuotaService（Common 层只读查询）统一解析，QuotaService 内部抛 ModelNotFoundException。
        $this->checkQuota->execute($tenantId, $this->quota->limit($tenantId, QuotaService::RES_CLIENTS));

        // 2) Credit code uniqueness — skip if null.
        $this->checkCodeUnique->execute($tenantId, $payload['credit_code'] ?? null);

        // 3) Fill defaults: owner_member_id defaults to the actor; service_start_date defaults to today.
        //    tenant_id is auto-filled by BelongsToTenant creating event, but explicit here for safety.
        $payload['tenant_id'] = $tenantId;
        $payload['owner_member_id'] = $payload['owner_member_id'] ?? $actor->id;
        $payload['service_start_date'] = $payload['service_start_date'] ?? today();
        $payload['status'] ??= 1; // DB default is 1 (active); keep service-side fill so create() + refresh() match.

        // Always refresh after create: ClientResource casts (int)$this->status,
        // and if payload lacks status, Eloquent sets it to null → (int)null = 0 ≠ DB default(1).
        // create() does NOT hydrate DB DEFAULT values into the model instance — refresh() fixes that.
        return Client::create($payload)->refresh();
    }

    /**
     * List clients for the current tenant — filtered + sorted + paginated.
     * 客户列表：支持 status / taxpayer_type / keyword 三筛，按 created_at desc。
     * 可选 include_trashed=true 同时返回软删客户（用于停服客户台账查看 / 恢复入口）。
     *
     * @param  array<string, mixed>  $filters  { status?, taxpayer_type?, keyword? }
     * @param  bool  $includeTrashed  默认 false，为 true 时追加 withTrashed()
     * @param  ?int  $scopeOwnerId  accountant owner member id；null = 全租户可见
     */
    public function list(array $filters = [], int $perPage = 15, bool $includeTrashed = false, ?int $scopeOwnerId = null): LengthAwarePaginator
    {
        $query = $includeTrashed ? Client::withTrashed() : Client::query();

        // 预加载 owner.user：列表接口一次查出负责人姓名，避免 ClientResource 里 N+1。
        // owner 是 TenantMember，user 是 User 真实姓名。
        $query->with(['owner.user']);

        // Data scope — accountant 只看自己名下客户；null 原样返回。
        $query = DataScope::applyClients($query, $scopeOwnerId);

        if (! empty($filters['status'])) {
            $query->where('status', (int) $filters['status']);
        }

        if (! empty($filters['taxpayer_type'])) {
            $query->where('taxpayer_type', (int) $filters['taxpayer_type']);
        }

        if (! empty($filters['keyword'])) {
            // 模糊匹配 name / credit_code — 不区分大小写。
            $kw = trim((string) $filters['keyword']);
            $query->where(function ($q) use ($kw) {
                $q->where('name', 'like', "%{$kw}%")
                  ->orWhere('credit_code', 'like', "%{$kw}%");
            });
        }

        $query->orderByDesc('created_at');

        return $query->paginate($perPage);
    }

    /**
     * Detail view — owner info + document_count (withCount).
     * 客户详情：owner.user 预加载 + documents_count（withCount）。
     * 软删客户 → BelongsToTenant + SoftDeletes 自动 404。
     *
     * @param  ?int  $scopeOwnerId  accountant owner member id；不匹配则 404。
     */
    public function show(int $clientId, ?int $scopeOwnerId = null): Client
    {
        $client = Client::with(['owner.user'])
            ->withCount('documents')
            ->findOrFail($clientId);

        $this->assertVisible($client, $scopeOwnerId);

        return $client;
    }

    /**
     * Partial update — only fields present in $payload are changed.
     * 部分更新语义：只改 payload 里出现的字段，其余保持原值。
     *
     * Validation rules applied here (NOT in FormRequest):
     *   - credit_code 唯一性校验要排除自身（$excludeClientId 参数）
     *   - owner_member_id 必须属于本租户（会计交接时新负责人不能跨租户）
     *   - service_end_date >= service_start_date（合并 payload + DB 值后比较）
     *     原因：FormRequest sometimes 场景下只传了一个日期，after_or_equal 会漏掉
     *
     * @param  ?int  $scopeOwnerId  accountant owner member id；不匹配则 404。
     */
    public function update(int $clientId, array $payload, int $tenantId, ?int $scopeOwnerId = null): Client
    {
        $client = Client::findOrFail($clientId);
        $this->assertVisible($client, $scopeOwnerId);

        // 2) Credit code uniqueness — exclude THIS client so re-submitting same code isn't a false positive.
        if (array_key_exists('credit_code', $payload)) {
            $this->checkCodeUnique->execute($tenantId, $payload['credit_code'], $clientId);
        }

        // 3) New owner must belong to this tenant.
        if (array_key_exists('owner_member_id', $payload)) {
            $this->checkMember->execute($tenantId, (int) $payload['owner_member_id']);
        }

        // 4) Date consistency — merge payload with existing DB values before comparing.
        $merged = array_merge($client->only(['service_start_date', 'service_end_date']), $payload);
        if (! empty($merged['service_start_date']) && ! empty($merged['service_end_date'])
            && $merged['service_end_date'] < $merged['service_start_date']) {
            throw new HttpException(
                422,
                'service_end_date must be >= service_start_date.',
                null,
                [],
                \App\Support\ErrorCode::PARAM_INVALID,
            );
        }

        // 5) Partial update — only fillable fields in $payload get updated.
        $client->update($payload);

        return $client->fresh(['owner.user']);
    }

    /**
     * Soft-delete a client.
     * 客户停服是常态，历史票据是法定留存证据：
     *   - 不级联删单据
     *   - 不拦"有单据的客户"
     *   - 不删物理文件
     * 客户软删后，其历史单据在单据列表里仍可查，
     * 且 Document::client() 加了 withTrashed，client_name 不会变 null。
     *
     * @param  ?int  $scopeOwnerId  accountant owner member id；不匹配则 404。
     */
    public function destroy(int $clientId, ?int $scopeOwnerId = null): Client
    {
        $client = Client::findOrFail($clientId);
        $this->assertVisible($client, $scopeOwnerId);
        $client->delete(); // SoftDeletes — sets deleted_at
        return $client;
    }

    /**
     * Restore a soft-deleted client.
     * 客户停服后重新签约走 restore，不走"新建同码客户"。
     * 不重校验 credit_code — 软删行一直占着唯一索引位，
     * 期间不可能有人用同码建客户（create 的唯一校验带 withTrashed）。
     *
     * @param  ?int  $scopeOwnerId  accountant owner member id；不匹配则 404。
     */
    public function restore(int $clientId, ?int $scopeOwnerId = null): Client
    {
        $client = Client::withTrashed()->findOrFail($clientId);
        $this->assertVisible($client, $scopeOwnerId);

        if (! $client->trashed()) {
            throw new HttpException(
                409,
                'Client is not deleted.',
                null,
                [],
                \App\Support\ErrorCode::PARAM_INVALID,
            );
        }

        $client->restore();

        return $client->fresh(['owner.user']);
    }

    /**
     * Verify a client is visible to the current accountant scope.
     * 校验客户是否在当前 accountant 的可见边界内；
     * 越权一律抛 ModelNotFoundException → 全局异常处理器统一 404。
     *
     * @throws ModelNotFoundException
     */
    private function assertVisible(Client $client, ?int $scopeOwnerId): void
    {
        if ($scopeOwnerId === null) {
            return;
        }

        // Soft-deleted clients still carry their owner_member_id — no need for withTrashed here.
        // 软删客户仍保留 owner_member_id — 直接比较即可。
        if ((int) $client->owner_member_id !== $scopeOwnerId) {
            $e = new ModelNotFoundException();
            $e->setModel(Client::class, [$client->id]);
            throw $e;
        }
    }
}
