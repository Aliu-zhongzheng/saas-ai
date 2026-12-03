<?php

namespace App\Services\Common;

use App\Models\Client;
use App\Models\Document;
use App\Models\TenantMember;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY QUERY LAYER — writes forbidden
 * 只读查询层：禁止任何写操作（create/save/update/delete/DB::statement）
 *
 * Cross-module quota usage aggregation.
 * 跨模块配额用量聚合查询：单次调用返回 6 个用量指标（members / clients / documents / tokens / ai_concurrency / storage_mb）。
 *
 * 所有查询显式带 tenant_id 条件——本层不在中间件链上，
 * BelongsToTenant 的全局 scope 不会自动注入 tenant 上下文。
 *
 * 当月口径统一 now()->format('Y-m')，即 billing_period / created_at 均按当前自然月归期。
 *
 * 依赖关系：无。本服务可以被 TenantService / ClientService / 未来 BillingService 等任意业务 Service 注入。
 */
final class QuotaUsageQuery
{
    /**
     * Aggregate all six quota usage metrics for a given tenant.
     * 聚合指定租户的用量指标，返回 map<resource, int>，绝不返回 null。
     *
     * ai_concurrency 口径细分：
     *   ai_concurrency = status in (1, 2)  — 活跃任务总数（旧值保持不变，前端兼容）
     *   ai_running     = status = 2         — 真正占执行位
     *   ai_queued      = status = 1         — 纯排队，不占执行位
     * 三处口径不同是刻意设计，不要合并。
     *
     * @param  int  $tenantId
     * @return array<string, int>
     */
    public function used(int $tenantId): array
    {
        $currentMonth = now()->format('Y-m');

        return [
            'members'        => $this->countActiveMembers($tenantId),
            'clients'        => $this->countActiveClients($tenantId),
            'documents'      => $this->countMonthlyDocuments($tenantId, $currentMonth),
            'tokens'         => $this->sumMonthlyTokens($tenantId, $currentMonth),
            'ai_concurrency' => $this->countAiUsed($tenantId),
            'ai_running'     => $this->countAiRunning($tenantId),
            'ai_queued'      => $this->countAiQueued($tenantId),
            'storage_mb'     => $this->sumStorageMb($tenantId),
        ];
    }

    /**
     * Active members = status = 1 under this tenant.
     * 活跃成员数：tenant_members 中 status=1（未移除）的成员数。
     *
     * TenantMember 挂了 BelongsToTenant，但显式带 where tenant_id 保证安全——
     * 本层不在 ResolveTenant 之后，全局 scope 依赖 request context。
     */
    private function countActiveMembers(int $tenantId): int
    {
        return TenantMember::query()
            ->where('tenant_id', $tenantId)
            ->where('status', TenantMember::STATUS_ACTIVE)
            ->count();
    }

    /**
     * Active clients = SoftDeletes auto-excludes deleted rows.
     * 活跃客户数：Client 挂了 SoftDeletes，软删行自动排除。
     */
    private function countActiveClients(int $tenantId): int
    {
        return Client::query()
            ->where('tenant_id', $tenantId)
            ->count();
    }

    /**
     * Monthly documents = created_at belongs to current month.
     * 当月单据数：按 created_at 归属自然月——单据上传即创建，和当月计费口径一致。
     *
     * Documents 有 BelongsToTenant + SoftDeletes，显式 tenant_id + 自动排除软删。
     */
    private function countMonthlyDocuments(int $tenantId, string $month): int
    {
        return Document::query()
            ->where('tenant_id', $tenantId)
            ->whereRaw("DATE_FORMAT(created_at, '%Y-%m') = ?", [$month])
            ->count();
    }

    /**
     * Monthly tokens = SUM(total_tokens) where billing_period = YYYY-MM.
     * 当月 token 用量：usage_records 的 billing_period 是 char(7)，与当月格式直接等值匹配。
     *
     * 用 DB::table 直接查——usage_records 没有 Eloquent 模型（本批 UsageRecord.php 虽已创建但不挂 BelongsToTenant），
     * 显式 where tenant_id 即可，无需考虑全局 scope。
     */
    private function sumMonthlyTokens(int $tenantId, string $month): int
    {
        $sum = DB::table('usage_records')
            ->where('tenant_id', $tenantId)
            ->where('billing_period', $month)
            ->sum('total_tokens');

        return (int) ($sum ?? 0);
    }

    /**
     * AI concurrency used = queued(1) + running(2) tasks.
     * 活跃任务总数：面板展示口径，与旧逻辑完全一致。
     *
     * ai_tasks 挂了 BelongsToTenant，同样显式 tenant_id 保证安全。
     */
    private function countAiUsed(int $tenantId): int
    {
        return DB::table('ai_tasks')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', [1, 2])
            ->count();
    }

    /**
     * Running only = status = 2.
     * 真正占执行位的任务数——并发闸门只用这个口径。
     */
    private function countAiRunning(int $tenantId): int
    {
        return DB::table('ai_tasks')
            ->where('tenant_id', $tenantId)
            ->where('status', 2)
            ->count();
    }

    /**
     * Queued only = status = 1.
     * 纯排队任务数——不占执行位，超限排队时就是这个桶。
     */
    private function countAiQueued(int $tenantId): int
    {
        return DB::table('ai_tasks')
            ->where('tenant_id', $tenantId)
            ->where('status', 1)
            ->count();
    }

    /**
     * Storage in MB = SUM(file_size bytes) / 1,048,576 rounded up.
     * 存储用量（MB）：documents.file_size 是字节数，除以 1048576（= 1024 * 1024）后 ceil 向上取整。
     *
     * 注意：SoftDeletes 自动排除软删单据，符合"已删除单据不计入存储"语义。
     */
    private function sumStorageMb(int $tenantId): int
    {
        $bytes = Document::query()
            ->where('tenant_id', $tenantId)
            ->sum('file_size');

        if ($bytes === null || $bytes == 0) {
            return 0;
        }

        return (int) ceil((float) $bytes / 1048576);
    }

    /**
     * Billing clients = Client::STATUS_ACTIVE (1) and not soft-deleted.
     * 计费户数口径 = 在服客户（status=1），与 used()['clients']（全部未软删客户，status 任意）是两个独立指标。
     *
     * used()['clients'] 供额度闸门 CheckClientQuotaAction 等模块依赖，语义不能改；
     * 本方法供用量 summary 的 billing 块使用，严禁与 used() 合并或互改口径。
     *
     * SoftDeletes 自动排除软删行，额外显式 where status 避免暂停/终止客户计入计费。
     *
     * @param  int  $tenantId
     * @return int
     */
    public function billingClients(int $tenantId): int
    {
        return Client::query()
            ->where('tenant_id', $tenantId)
            ->where('status', Client::STATUS_ACTIVE)
            ->count();
    }
}
