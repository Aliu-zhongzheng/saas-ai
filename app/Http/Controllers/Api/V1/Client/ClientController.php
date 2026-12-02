<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\StoreClientRequest;
use App\Http\Requests\Client\UpdateClientRequest;
use App\Http\Resources\ClientDetailResource;
use App\Http\Resources\ClientResource;
use App\Support\ApiResponse;
use App\Support\DataScope;
use App\Services\Orchestration\Client\ClientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /clients + GET /clients — minimal client archive endpoints.
 * 客户模块最小版：POST 建客户、GET 列表，不做编辑/删除/详情。
 *
 * Middleware chain:
 *   auth:sanctum → tenant → perm:client.manage / perm:client.view
 */
final class ClientController extends Controller
{
    public function __construct(
        private readonly ClientService $clientService,
    ) {}

    /**
     * POST /api/v1/clients — create a new client under current tenant.
     */
    public function store(StoreClientRequest $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $payload = $request->validated();

        $client = $this->clientService->create($payload, $member, $tenantId);

        return ApiResponse::success(
            (new ClientResource($client))->resolve(),
            'Client created.',
            201,
        );
    }

    /**
     * GET /api/v1/clients — paginated list, filtered by status / taxpayer_type / keyword.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'taxpayer_type', 'keyword']);
        $perPage = (int) $request->input('per_page', 15);
        $includeTrashed = filter_var($request->input('include_trashed', 0), FILTER_VALIDATE_BOOLEAN);
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));

        $paginator = $this->clientService->list($filters, $perPage, $includeTrashed, $scopeOwnerId);

        return ApiResponse::paginated(
            $paginator->through(fn ($c) => (new ClientResource($c))->resolve()),
            'ok',
        );
    }

    /**
     * GET /api/v1/clients/{id} — detail view with document_count + owner info.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));
        $client = $this->clientService->show($id, $scopeOwnerId);

        return ApiResponse::success(
            (new ClientDetailResource($client))->resolve(),
            'ok',
            200,
        );
    }

    /**
     * PUT /api/v1/clients/{id} — partial update (only fields present in body).
     */
    public function update(UpdateClientRequest $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));
        $client = $this->clientService->update($id, $request->validated(), $tenantId, $scopeOwnerId);

        return ApiResponse::success(
            (new ClientDetailResource($client))->resolve(),
            'Client updated.',
            200,
        );
    }

    /**
     * DELETE /api/v1/clients/{id} — soft-delete only (no cascade).
     * 只软删客户档案，历史票据保留作为法定留存证据。
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));
        $this->clientService->destroy($id, $scopeOwnerId);

        return ApiResponse::success(
            ['id' => $id, 'deleted' => true],
            'Client deleted.',
            200,
        );
    }

    /**
     * POST /api/v1/clients/{id}/restore — restore a soft-deleted client.
     * 停服客户重新签约的路径，不走新建同码客户。
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));
        $client = $this->clientService->restore($id, $scopeOwnerId);

        return ApiResponse::success(
            (new ClientDetailResource($client))->resolve(),
            'Client restored.',
            200,
        );
    }
}
