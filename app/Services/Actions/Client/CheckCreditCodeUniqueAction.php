<?php

namespace App\Services\Actions\Client;

use App\Models\Client;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Ensure credit_code is unique within the given tenant — INCLUDING soft-deleted rows.
 * 校验范围包含已软删记录：同租户内 credit_code 全局唯一（含历史），
 * 因为唯一索引不含 deleted_at，软删行仍占索引位。
 * 业务含义：客户停服后重新签约应走"恢复原客户(restore)"，而不是新建一条同码客户。
 */
final class CheckCreditCodeUniqueAction
{
    /**
     * @param  int|null  $excludeClientId  When editing, exclude THIS client from the uniqueness check
     *                                     so that re-submitting the same credit_code isn't a false positive.
     *                                     编辑时排除当前客户自身，避免把原样传回的 credit_code 误判为重复。
     * @throws HttpException(409, CLIENT_CODE_DUPLICATE)
     */
    public function execute(int $tenantId, ?string $code, ?int $excludeClientId = null): void
    {
        if ($code === null || $code === '') {
            return;
        }

        $query = Client::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('credit_code', $code);

        if ($excludeClientId !== null) {
            $query->where('id', '!=', $excludeClientId);
        }

        $exists = $query->exists();

        if ($exists) {
            throw new HttpException(
                409,
                'Credit code already exists within this tenant.',
                null,
                [],
                ErrorCode::CLIENT_CODE_DUPLICATE,
            );
        }
    }
}
