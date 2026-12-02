<?php

namespace App\Services\Actions\Document;

use App\Models\Client;
use App\Support\ErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Verify client belongs to the requesting tenant — otherwise 404.
 * 跨租户一律 404（不用 403）——避免泄露客户是否存在。
 * SoftDeletes 默认 scope 排除软删行，软删客户也会被视为"不存在"。
 */
final class CheckClientBelongsToTenantAction
{
    /**
     * @throws HttpException(404, NOT_FOUND)
     */
    public function execute(int $tenantId, int $clientId): void
    {
        $exists = Client::where('tenant_id', $tenantId)->whereKey($clientId)->exists();

        if (! $exists) {
            throw new HttpException(404, 'Client not found.', null, [], ErrorCode::NOT_FOUND);
        }
    }
}
