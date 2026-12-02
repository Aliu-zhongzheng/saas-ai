<?php

namespace App\Services\Common;

use App\Models\Tenant;
use InvalidArgumentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * READ-ONLY QUERY LAYER — writes forbidden
 * 只读查询层：禁止任何写操作（create/save/update/delete/DB::statement）
 *
 * Cross-module quota limit resolver.
 * 跨模块配额上限解析器：根据租户与资源名返回该租户在该资源上的配额上限。
 *
 * 本服务属于 Common 层，不属于任何业务模块。
 * 仅读取 Tenant 的 quota_* 字段，不查 clients/documents/usage_records/ai_tasks 任何业务表。
 * 用量查询由 QuotaUsageQuery 负责，本服务只管上限。
 */
final class QuotaService
{
    // ---- Resource constants — must match Tenant quota_* field suffixes ----
    // 资源常量：与 Tenant::quota_* 字段后缀一致。
    public const RES_MEMBERS       = 'members';
    public const RES_CLIENTS       = 'clients';
    public const RES_DOCUMENTS     = 'documents';
    public const RES_TOKENS        = 'tokens';
    public const RES_AI_CONCURRENCY = 'ai_concurrency';
    public const RES_STORAGE_MB    = 'storage_mb';

    /**
     * Resolve the quota limit for a given tenant + resource pair.
     * 查询指定租户在指定资源上的配额上限。
     *
     * @param  int     $tenantId  Tenant ID.
     * @param  string  $resource  One of the RES_* constants.
     * @return int                  Quota limit (never 0 under normal plans).
     * @throws ModelNotFoundException    Tenant missing after ResolveTenant passed.
     * @throws InvalidArgumentException Unknown $resource — prevents silent 0 on typo.
     */
    public function limit(int $tenantId, string $resource): int
    {
        $tenant = Tenant::find($tenantId);
        if (! $tenant) {
            throw new ModelNotFoundException("Tenant {$tenantId} not found.");
        }

        return match ($resource) {
            self::RES_MEMBERS          => (int) $tenant->quota_members,
            self::RES_CLIENTS          => (int) $tenant->quota_clients,
            self::RES_DOCUMENTS        => (int) $tenant->quota_docs_monthly,
            self::RES_TOKENS           => (int) $tenant->quota_tokens_monthly,
            self::RES_AI_CONCURRENCY   => (int) $tenant->quota_ai_concurrency,
            self::RES_STORAGE_MB       => (int) $tenant->quota_storage_mb,
            default => throw new InvalidArgumentException(
                "Unknown resource '{$resource}'. Valid values: members, clients, documents, tokens, ai_concurrency, storage_mb."
            ),
        };
    }

    /**
     * Validate whether a resource name is one of the known RES_* constants.
     * 校验资源名是否为已知常量，供调用方在需要时预校验。
     */
    public static function isValidResource(string $resource): bool
    {
        return in_array($resource, [
            self::RES_MEMBERS,
            self::RES_CLIENTS,
            self::RES_DOCUMENTS,
            self::RES_TOKENS,
            self::RES_AI_CONCURRENCY,
            self::RES_STORAGE_MB,
        ], true);
    }
}
