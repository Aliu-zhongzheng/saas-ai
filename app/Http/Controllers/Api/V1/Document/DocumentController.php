<?php

namespace App\Http\Controllers\Api\V1\Document;

use App\Http\Controllers\Controller;
use App\Http\Requests\Document\ChangeDocumentClientRequest;
use App\Http\Requests\Document\ReviewRiskFlagRequest;
use App\Http\Requests\Document\StoreDocumentRequest;
use App\Http\Requests\Document\UpdateDocumentSummaryRequest;
use App\Http\Resources\DocumentDetailResource;
use App\Http\Resources\DocumentResource;
use App\Jobs\RunAiTaskJob;
use App\Models\AiTask;
use App\Models\Document;
use App\Support\ApiResponse;
use App\Support\DataScope;
use App\Support\ErrorCode;
use App\Services\Actions\Ai\DispatchSummaryTaskAction;
use App\Services\Actions\Common\WriteAuditLogAction;
use App\Services\Actions\Document\BuildDocumentExportAction;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use App\Services\Actions\Document\ReviewDocumentAction;
use App\Services\Actions\Document\ReviewRiskFlagAction;
use App\Services\Orchestration\Document\DocumentService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Document management: upload, list, detail, parse, summary, risk, review, export.
 * 单据管理：上传、列表、详情、解析、摘要、风险筛查、人工复核、Excel 导出。
 *
 * Middleware chain:
 *   auth:sanctum → tenant → perm:document.manage / perm:document.view / perm:document.review
 */
final class DocumentController extends Controller
{
    public function __construct(
        private readonly DocumentService $documentService,
        private readonly EvaluateDocumentRiskAction $riskAction,
        private readonly ReviewRiskFlagAction $reviewFlagAction,
        private readonly ReviewDocumentAction $reviewDocAction,
        private readonly WriteAuditLogAction $writeAudit,
        private readonly DispatchSummaryTaskAction $summaryAction,
    ) {}

    /**
     * POST /api/v1/documents — batch upload, per-file status folding.
     */
    public function store(StoreDocumentRequest $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $files = $request->file('files', []);
        $payload = $request->only(['client_id', 'period', 'doc_type', 'source']);

        $result = $this->documentService->upload(
            files: $files,
            payload: $payload,
            actor: $member,
            tenantId: $tenantId,
            ip: $request->ip(),
        );

        return ApiResponse::success($result, 'ok', 200);
    }

    /**
     * GET /api/v1/documents — paginated filtered list.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['client_id', 'period', 'status', 'doc_type', 'keyword']);
        $perPage = (int) $request->input('per_page', 15);
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));

        $paginator = $this->documentService->list($filters, $perPage, $scopeOwnerId, $tenantId);

        return ApiResponse::paginated(
            $paginator->through(fn ($d) => (new DocumentResource($d))->resolve()),
            'ok',
        );
    }

    /**
     * GET /api/v1/documents/{id} — detail + full upload event timeline.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));
        $doc = $this->documentService->show($id, $scopeOwnerId, $tenantId);

        return ApiResponse::success(
            (new DocumentDetailResource($doc))->resolve(),
            'ok',
            200,
        );
    }

    /**
     * DELETE /api/v1/documents/{id} — soft-delete + 'deleted' event in same transaction.
     * 软删单据 + deleted 事件同事务；物理文件保留（对账证据）。
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $member = $request->attributes->get('current_member');
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($member);
        $source = $request->input('source', 'pc');

        $this->documentService->assertVisible($id, $scopeOwnerId, $tenantId);

        $this->documentService->destroy(
            documentId: $id,
            actor: $member,
            source: $source,
            ip: $request->ip(),
        );

        return ApiResponse::success(
            ['id' => $id, 'deleted' => true],
            'Document deleted.',
            200,
        );
    }

    /**
     * PUT /api/v1/documents/{id}/client — reassign ownership to a different client.
     * 归属变更：同事务更新 client_id + reassigned 事件；reason 必填。
     */
    public function changeClient(ChangeDocumentClientRequest $request, int $id): JsonResponse
    {
        $member = $request->attributes->get('current_member');
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($member);

        $this->documentService->assertVisible($id, $scopeOwnerId, $tenantId);

        $doc = $this->documentService->changeClient(
            documentId: $id,
            newClientId: (int) $request->input('client_id'),
            reason: (string) $request->input('reason', ''),
            actor: $member,
            source: $request->input('source', 'pc'),
            ip: $request->ip(),
        );

        return ApiResponse::success(
            (new DocumentResource($doc))->resolve(),
            'Document ownership changed.',
            200,
        );
    }

    /**
     * GET /api/v1/documents/{id}/file — download or inline preview.
     * 全项目唯一返回二进制文件流的接口（ApiResponse 信封例外，二进制无法被信封包裹）。
     * 但文件不存在 / 单据不存在 / 无权 —— 仍返回标准 JSON 信封 + 错误码。
     */
    public function file(Request $request, int $id): BinaryFileResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));

        $this->documentService->assertVisible($id, $scopeOwnerId, $tenantId);

        ['document' => $doc, 'absolute' => $absolute] = $this->documentService->resolveFile($id);

        $disposition = $request->query('disposition') === 'attachment'
            ? ResponseHeaderBag::DISPOSITION_ATTACHMENT
            : ResponseHeaderBag::DISPOSITION_INLINE;

        $contentDisposition = (new ResponseHeaderBag())
            ->makeDisposition($disposition, $doc->file_name, 'document.' . $doc->file_ext);

        return response()->file($absolute, [
            'Content-Type' => $doc->mime_type,
            'Content-Disposition' => $contentDisposition,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * POST /api/v1/documents/{id}/parse — 手动触发解析（失败重试）。
     */
    public function parse(Request $request, int $id): JsonResponse
    {
        $member = $request->attributes->get('current_member');
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($member);

        $this->documentService->assertVisible($id, $scopeOwnerId, $tenantId);

        $task = $this->documentService->reparse($id, $member);

        return ApiResponse::success(
            ['task_id' => $task->id, 'status' => $task->status],
            '解析任务已创建',
            200,
        );
    }

    /**
     * POST /api/v1/documents/summary — 批量触发 AI 凭证摘要生成。
     * 批量触发摘要——逐条独立执行，一条失败不影响其他。
     *
     * perm: document.manage
     * body: { document_ids: int[] }  上限 50
     *
     * @throws HttpResponseException  400 when document_ids invalid / exceeds limit
     */
    public function dispatchSummaryBatch(Request $request): JsonResponse
    {
        $ids = $request->input('document_ids', []);

        if (! is_array($ids) || $ids === []) {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, 'document_ids 必须是非空数组', null, 400),
            );
        }

        foreach ($ids as $id) {
            if (! is_numeric($id) || (int) $id <= 0 || (string) $id !== (string) (int) $id) {
                throw new HttpResponseException(
                    ApiResponse::error(ErrorCode::PARAM_INVALID, 'document_ids 每项必须是正整数', null, 400),
                );
            }
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        if (count($ids) > 50) {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, '单次最多处理 50 条单据', null, 400),
            );
        }

        $results = [];
        $okCount = 0;
        $skipCount = 0;

        foreach ($ids as $docId) {
            try {
                $task = $this->summaryAction->execute($docId);
                if ($task instanceof AiTask) {
                    $results[] = [
                        'document_id' => $docId,
                        'task_id'     => (int) $task->id,
                        'error_code'  => null,
                    ];
                    $okCount++;
                } else {
                    // Action returned null — document not in valid state or not found.
                    $results[] = [
                        'document_id' => $docId,
                        'task_id'     => null,
                        'error_code'  => ErrorCode::PARAM_INVALID,
                    ];
                    $skipCount++;
                }
            } catch (\Throwable $e) {
                $results[] = [
                    'document_id' => $docId,
                    'task_id'     => null,
                    'error_code'  => ErrorCode::SERVER_ERROR,
                ];
                $skipCount++;
            }
        }

        return ApiResponse::success(
            [
                'results'   => $results,
                'ok_count'  => $okCount,
                'skip_count' => $skipCount,
            ],
            '摘要派发完成',
            200,
        );
    }

    /**
     * POST /api/v1/documents/{id}/summary — 单条触发 AI 凭证摘要生成。
     * perm: document.manage
     */
    public function dispatchSummary(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));
        $this->documentService->assertVisible($id, $scopeOwnerId, $tenantId);

        $task = $this->summaryAction->execute($id);

        if ($task === null) {
            // Document not found / not in SUCCESS or REVIEWED state.
            return ApiResponse::error(
                ErrorCode::PARAM_INVALID,
                '当前单据状态不允许生成摘要',
                null,
                400,
            );
        }

        return ApiResponse::success(
            ['task_id' => (int) $task->id, 'status' => (int) $task->status],
            '摘要任务已创建',
            200,
        );
    }

    /**
     * PATCH /api/v1/documents/{id}/summary — 人工编辑或撤销 AI 摘要。
     * perm: document.review
     *
     * - summary 非空 → 写入数据库（mb_strlen ≤ 1000 由 FormRequest 校验）
     * - summary 为 null 或空串 → 置 null（撤销 AI 摘要）
     * - 写审计日志（含 before / after 长度 + 前值截断 200 字）
     *
     * 注意：不写 summary_edited_at 列（表无此列），返回该字段恒 null。
     */
    public function updateSummary(UpdateDocumentSummaryRequest $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $scopeOwnerId = DataScope::ownerMemberId($member);

        // BelongsToTenant → 跨租户 / 软删 / 不存在 → 404
        $doc = $this->documentService->show($id, $scopeOwnerId, $tenantId);

        $oldSummary = $doc->summary;
        $newSummary = $request->input('summary');

        // Normalize: empty string → null
        if (is_string($newSummary) && trim($newSummary) === '') {
            $newSummary = null;
        }

        $beforeLen = mb_strlen((string) ($oldSummary ?? ''));
        $afterLen  = $newSummary !== null ? mb_strlen($newSummary) : 0;

        // Update via direct table write (avoids touching other columns via Model update).
        DB::table('documents')
            ->where('id', $id)
            ->update([
                'summary'    => $newSummary,
                'updated_at' => now(),
            ]);

        // Audit log — payload carries before/after context for reconciliation.
        $this->writeAudit->execute([
            'tenant_id'   => $tenantId,
            'member_id'   => $member?->id,
            'action'      => 'document.summary_edited',
            'target_type' => 'document',
            'target_id'   => $id,
            'ip'          => $request->ip(),
            'user_agent'  => $request->userAgent(),
            'request_id'  => $request->headers->get('X-Request-Id'),
            'payload'     => [
                'before_len'  => $beforeLen,
                'after_len'   => $afterLen,
                'before'      => $oldSummary !== null ? mb_substr($oldSummary, 0, 200) : null,
            ],
        ]);

        return ApiResponse::success(
            [
                'id'                => (int) $id,
                'summary'           => $newSummary,
                'summary_edited_at' => null,
            ],
            '摘要已更新',
            200,
        );
    }

    /**
     * POST /api/v1/documents/parse — 批量手动触发解析。
     * 批量解析——逐条独立执行，单条异常就地捕获记为 error_code，不中断整批。
     *
     * perm: document.manage
     * body: { document_ids: int[] }  上限 50
     *
     * @throws HttpResponseException  400 when document_ids invalid / exceeds limit
     */
    public function parseBatch(Request $request): JsonResponse
    {
        $member = $request->attributes->get('current_member');
        $ids = $request->input('document_ids', []);

        if (! is_array($ids) || $ids === []) {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, 'document_ids 必须是非空数组', null, 400),
            );
        }

        foreach ($ids as $id) {
            if (! is_numeric($id) || (int) $id <= 0 || (string) $id !== (string) (int) $id) {
                throw new HttpResponseException(
                    ApiResponse::error(ErrorCode::PARAM_INVALID, 'document_ids 每项必须是正整数', null, 400),
                );
            }
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        if (count($ids) > 50) {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, '单次最多处理 50 条单据', null, 400),
            );
        }

        $results = [];
        $okCount = 0;
        $skipCount = 0;

        foreach ($ids as $docId) {
            try {
                $task = $this->documentService->reparse($docId, $member);
                $results[] = [
                    'document_id' => $docId,
                    'task_id'     => (int) $task->id,
                    'error_code'  => null,
                ];
                $okCount++;
            } catch (HttpResponseException $hRE) {
                // Business guard (404 / 409 / 403) — extract code from response envelope.
                $resp = $hRE->getResponse();
                $code = ErrorCode::SERVER_ERROR;
                if ($resp instanceof \Illuminate\Http\JsonResponse) {
                    $data = $resp->getData(true);
                    if (isset($data['code']) && is_int($data['code'])) {
                        $code = $data['code'];
                    }
                }
                $results[] = [
                    'document_id' => $docId,
                    'task_id'     => null,
                    'error_code'  => $code,
                ];
                $skipCount++;
            } catch (ThrottleRequestsException $e) {
                // Should NOT trigger — CreateAiTaskAction no longer throws ThrottleRequestsException.
                // Kept as defense for any future rate-guard reintroduction.
                // 不应触发——CreateAiTaskAction 已不抛 ThrottleRequestsException；保留以备将来重引入 guard。
                $results[] = [
                    'document_id' => $docId,
                    'task_id'     => null,
                    'error_code'  => ErrorCode::TOO_MANY_REQUESTS,
                ];
                $skipCount++;
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                // Daily quota hard-cap (429 + QUOTA_EXCEEDED) — must surface to caller.
                // 日配额硬闸——直接穿透到全局异常处理器走 ApiResponse 信封。
                throw $e;
            } catch (\Throwable $e) {
                $results[] = [
                    'document_id' => $docId,
                    'task_id'     => null,
                    'error_code'  => ErrorCode::SERVER_ERROR,
                ];
                $skipCount++;
            }
        }

        return ApiResponse::success(
            [
                'results'   => $results,
                'ok_count'  => $okCount,
                'skip_count' => $skipCount,
            ],
            '批量解析已提交',
            200,
        );
    }

    // ────────────────────────────────────────────────────────────
    //  Export (Stream xlsx)
    // ────────────────────────────────────────────────────────────

    /**
     * POST /api/v1/documents/export — stream xlsx export, hard cap + no silent truncation.
     * 单据 Excel 导出：流式写 OpenSpout xlsx，防滥用硬上限 max_rows 拒绝 + 精确错误提示，不做任何静默截断。
     */
    public function export(Request $request, BuildDocumentExportAction $buildAction, WriteAuditLogAction $writeAudit): BinaryFileResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $maxRows = (int) config('export.max_rows', 50000);
        $maxSelection = (int) config('export.max_selection', 5000);

        // ── mode validation ─────────────────────────────────
        $mode = (string) $request->input('mode', '');
        if (! in_array($mode, ['filter', 'selection'], true)) {
            throw new HttpResponseException(
                ApiResponse::error(ErrorCode::PARAM_INVALID, 'mode 必须是 filter 或 selection', null, 400),
            );
        }

        // ── Build source descriptor + count ────────────────
        $scopeOwnerId = DataScope::ownerMemberId($member);
        $scopeClientIds = $scopeOwnerId !== null ? DataScope::clientIds($scopeOwnerId, $tenantId) : null;

        if ($mode === 'filter') {
            $filters = $request->only(['client_id', 'period', 'status', 'doc_type', 'keyword']);

            $query = Document::query();
            // Data scope — accountant 只看其所属客户。
            if ($scopeClientIds !== null) {
                if ($scopeClientIds === []) {
                    $query->whereRaw('1 = 0'); // 无可见客户 → 全部拒查
                } else {
                    $query->whereIn('client_id', $scopeClientIds);
                }
            }
            if (! empty($filters['client_id'])) { $query->where('client_id', (int) $filters['client_id']); }
            if (! empty($filters['period']))     { $query->where('period', $filters['period']); }
            if (! empty($filters['status']))     { $query->where('status', (int) $filters['status']); }
            if (! empty($filters['doc_type']))   { $query->where('doc_type', $filters['doc_type']); }
            if (! empty($filters['keyword'])) {
                $kw = trim((string) $filters['keyword']);
                $query->where(function ($q) use ($kw) {
                    $q->where('file_name', 'like', "%{$kw}%")->orWhere('invoice_no', 'like', "%{$kw}%");
                });
            }

            $total = $query->count();
            $source = ['mode' => 'filter', 'filters' => $filters, 'scope_client_ids' => $scopeClientIds];
        } else {
            $ids = $request->input('document_ids', []);

            if (! is_array($ids) || $ids === []) {
                throw new HttpResponseException(
                    ApiResponse::error(ErrorCode::PARAM_INVALID, 'document_ids 必须是非空数组', null, 400),
                );
            }

            // Validate every id is a positive integer
            foreach ($ids as $id) {
                if (! is_numeric($id) || (int) $id <= 0 || (string) $id !== (string) (int) $id) {
                    throw new HttpResponseException(
                        ApiResponse::error(ErrorCode::PARAM_INVALID, 'document_ids 每项必须是正整数', null, 400),
                    );
                }
            }

            $ids = array_values(array_unique(array_map('intval', $ids)));

            if (count($ids) > $maxSelection) {
                throw new HttpResponseException(
                    ApiResponse::error(
                        ErrorCode::PARAM_INVALID,
                        "单次勾选最多 {$maxSelection} 条，请分批导出",
                        null,
                        400,
                    ),
                );
            }

            // BelongsToTenant scope 自动过滤跨租户 + SoftDeletes 过滤软删
            $query = Document::query()->whereIn('id', $ids);
            // Data scope — accountant 只能导出其所属客户的单据；越权 ids 静默跳过。
            if ($scopeClientIds !== null) {
                if ($scopeClientIds === []) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('client_id', $scopeClientIds);
                }
            }
            $found = $query->count();

            // 精确匹配校验——请求 id 数与可见 id 数不等直接 400，不静默截断。
            // 按 scope 分措辞：owner 可见全部租户单据，用"不存在或已删除"；
            // accountant 可能越权选到非自己客户的单据，用中性"不可导出"避免泄露归属。
            if ($found !== count($ids)) {
                $missing = count($ids) - $found;
                $msg = $scopeClientIds === null
                    ? "选中的 " . count($ids) . " 条中有 {$missing} 条不存在或已删除，请刷新列表后重试"
                    : "选中的 " . count($ids) . " 条中有 {$missing} 条不可导出，请刷新列表后重试";
                throw new HttpResponseException(
                    ApiResponse::error(ErrorCode::EXPORT_SELECTION_INVALID, $msg, null, 400),
                );
            }

            // Hard-limit first — even selection can't exceed max_rows
            if ($found > $maxRows) {
                throw new HttpResponseException(
                    ApiResponse::error(
                        ErrorCode::EXPORT_ROW_LIMIT_EXCEEDED,
                        "当前选中命中 {$found} 条，超过单次上限 {$maxRows} 条，请按期段或客户拆分后导出",
                        null,
                        400,
                    ),
                );
            }

            $total = $found;
            $source = ['mode' => 'selection', 'document_ids' => $ids, 'scope_client_ids' => $scopeClientIds];
        }

        // ── Hard row cap ─────────────────────────────────────
        if ($total > $maxRows) {
            throw new HttpResponseException(
                ApiResponse::error(
                    ErrorCode::EXPORT_ROW_LIMIT_EXCEEDED,
                    "当前筛选命中 {$total} 条，超过单次上限 {$maxRows} 条，请按期段或客户拆分后导出",
                    null,
                    400,
                ),
            );
        }

        // ── Build file ───────────────────────────────────────
        $result = $buildAction->execute($source);

        // ── Audit log ────────────────────────────────────────
        $auditPayload = [
            'mode'      => $mode,
            'row_count' => $result['rows'],
        ];
        if ($mode === 'filter') {
            $auditPayload['filters'] = $source['filters'];
        } else {
            $auditPayload['selection_count'] = count($source['document_ids']);
        }

        $writeAudit->execute([
            'tenant_id'   => $tenantId,
            'member_id'   => $member?->id,
            'action'      => 'export',
            'target_type' => 'document',
            'target_id'   => null,
            'ip'          => $request->ip(),
            'user_agent'  => $request->userAgent(),
            'request_id'  => $request->headers->get('X-Request-Id'),
            'payload'     => $auditPayload,
        ]);

        // ── Stream download ───────────────────────────────────
        // Download name comes from the action, not from a second now() call:
        // one generation point keeps disk name == Content-Disposition name.
        // 下载名取自 Action 回报的真实文件名，不在这里二次生成，避免磁盘名与下载名对不上。
        $filename = $result['file_name'] ?? basename($result['path']);

        return response()->download($result['path'], $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    // ────────────────────────────────────────────────────────────
    //  Risk screening endpoints (Unit 07 — pure rule engine)
    // ────────────────────────────────────────────────────────────

    /**
     * GET /api/v1/documents/{id}/risk-flags — list risk hits + summary.
     */
    public function riskFlags(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $scopeOwnerId = DataScope::ownerMemberId($request->attributes->get('current_member'));

        $doc = $this->documentService->show($id, $scopeOwnerId, $tenantId);

        $flags = DB::table('risk_flags')
            ->leftJoin('risk_rules', 'risk_rules.code', '=', 'risk_flags.rule_code')
            ->where('risk_flags.tenant_id', $tenantId)
            ->where('risk_flags.document_id', $id)
            ->select([
                'risk_flags.id', 'risk_flags.rule_code', 'risk_flags.severity', 'risk_flags.source',
                'risk_flags.matched_field', 'risk_flags.matched_content', 'risk_flags.status',
                'risk_flags.handled_at', 'risk_flags.remark', 'risk_flags.created_at',
                'risk_rules.name as rule_name',
                'risk_rules.category as category',
            ])
            ->orderByDesc('risk_flags.severity')
            ->orderBy('risk_flags.id')
            ->get();

        $byCategory = [];
        foreach ($flags as $f) {
            $cat = $f->category ?? 'unknown';
            $byCategory[$cat] = ($byCategory[$cat] ?? 0) + 1;
        }

        [$modelRisk, $skipReason] = $this->resolveModelRisk($tenantId, $id);

        return ApiResponse::success([
            'summary' => [
                'risk_level'        => (int) $doc->risk_level,
                'risk_flag_count'   => (int) $doc->risk_flag_count,
                // 空集合必须序列化为 {} 而非 []——前端类型是 Record<string, number>，
                // [] 在运行时会让 Object.keys / 键索引访问错位（0 个 flag 时前端会当成数组）。
                'flags_by_category' => (object) $byCategory,
                'model_risk'        => $modelRisk,
                'skip_reason'       => $skipReason,
            ],
            'flags' => $flags->map(fn ($f) => [
                'id'              => (int) $f->id,
                'rule_code'       => $f->rule_code,
                'rule_name'       => $f->rule_name,
                'category'        => $f->category ?? null,
                'severity'        => (int) $f->severity,
                'source'          => (int) $f->source,
                'matched_field'   => $f->matched_field,
                'matched_content' => $f->matched_content,
                'status'          => (int) $f->status,
                'handled_at'      => $f->handled_at ? \Illuminate\Support\Carbon::parse($f->handled_at)->toIso8601String() : null,
                'remark'          => $f->remark,
                'created_at'      => $f->created_at,
            ])->values()->all(),
        ], 'ok', 200);
    }

    /**
     * POST /api/v1/documents/{id}/risk-check — trigger rule engine + optional model assist.
     */
    public function riskCheck(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $scopeOwnerId = DataScope::ownerMemberId($member);

        $doc = $this->documentService->show($id, $scopeOwnerId, $tenantId);

        // Rule engine — always runs, zero AI cost.
        $result = $this->riskAction->execute($id);

        // Audit log
        $this->writeAudit->execute([
            'tenant_id'   => $tenantId,
            'member_id'   => $member?->id,
            'action'      => 'risk_check',
            'target_type' => 'document',
            'target_id'   => $id,
            'ip'          => $request->ip(),
            'user_agent'  => $request->userAgent(),
            'request_id'  => $request->headers->get('X-Request-Id'),
            'payload'     => [
                'document_id'   => $id,
                'flag_count'    => $result['flags'],
                'risk_level'    => $result['risk_level'],
            ],
        ]);

        // Model-assisted branch — best-effort, behind config gate.
        $withModel = filter_var($request->input('with_model', false), FILTER_VALIDATE_BOOLEAN);
        $modelEnabled = (bool) config('ai.risk.model_enabled', false);

        $resp = $result;

        if ($withModel && ! $modelEnabled) {
            $resp['model_skipped'] = true;
            $resp['model_skip_reason'] = 'disabled';
        } elseif ($withModel && $modelEnabled) {
            $taskId = $this->dispatchRiskCheckTask($doc, $member?->id);
            if ($taskId !== null) {
                $resp['model_task_id'] = $taskId;
            }
        }

        return ApiResponse::success($resp, '风险初筛完成', 200);
    }

    /**
     * Derive the model-assisted risk check state for one document.
     * 只看这个单据最近一条 risk_check 任务：没跑过 / 跑着 / 跑完有记录 /
     * 跑过但历史版本没记录，四种情况对用户是完全不同的信息。
     *
     * @return array{0: string, 1: ?string}  [model_risk, skip_reason]
     */
    private function resolveModelRisk(int $tenantId, int $documentId): array
    {
        $task = DB::table('ai_tasks')
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->where('type', AiTask::TYPE_RISK_CHECK)
            ->orderByDesc('id')
            ->first(['status', 'output_payload']);

        if ($task === null) {
            return ['not_run', null];
        }

        $status = (int) $task->status;
        if ($status === AiTask::STATUS_QUEUED
            || $status === AiTask::STATUS_RUNNING) {
            return ['pending', null];
        }

        if ($status === AiTask::STATUS_CANCELED) {
            return ['failed', 'canceled'];
        }

        $payload = json_decode((string) ($task->output_payload ?? ''), true);
        $payload = is_array($payload) ? $payload : [];

        if (isset($payload['model_risk']) && is_string($payload['model_risk'])) {
            return [$payload['model_risk'], $payload['skip_reason'] ?? null];
        }

        // Task finished but the payload predates the four-state contract (before 2026-12-08).
        return ['unrecorded', null];
    }

    /**
     * Dispatch a risk_check AI task for this document. Returns task id or null on failure.
     */
    private function dispatchRiskCheckTask($doc, ?int $requestedBy): ?int
    {
        try {
            $snapshot = [
                'invoice_no'   => $doc->invoice_no,
                'invoice_date' => $doc->invoice_date,
                'amount'       => $doc->amount,
                'tax_amount'   => $doc->tax_amount,
                'tax_rate'     => $doc->tax_rate,
                'counterparty' => $doc->counterparty,
                'item_name'    => $doc->item_name ?? null,
            ];

            $rawKey = "doc:{$doc->id}:risk-check:model";
            $h = substr(hash('sha256', "{$doc->tenant_id}:{$rawKey}"), 0, 32);
            $idempotencyKey = sprintf('%s-%s-%s-%s-%s',
                substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4),
                substr($h, 16, 4), substr($h, 20, 12));

            // Pre-check: already exists?
            $existing = AiTask::query()
                ->where('tenant_id', $doc->tenant_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing instanceof AiTask) {
                return (int) $existing->id;
            }

            ['provider' => $provider, 'model' => $model] = app(\App\Services\Ai\AiRouteResolver::class)
                ->resolve((int) $doc->tenant_id, AiTask::TYPE_RISK_CHECK);
            $promptVersion = (string) (config('ai.prompts.risk_check.version') ?? 'v1');

            $payload = [
                'tenant_id'        => $doc->tenant_id,
                'client_id'        => $doc->client_id,
                'document_id'      => $doc->id,
                'type'             => AiTask::TYPE_RISK_CHECK,
                'provider'         => $provider,
                'model'            => $model,
                'status'           => AiTask::STATUS_QUEUED,
                'priority'         => 0,
                'prompt_version'   => $promptVersion,
                'input_snapshot'   => $snapshot,
                'retry_count'      => 0,
                'idempotency_key'  => $idempotencyKey,
                'requested_by'     => $requestedBy ?? $doc->uploaded_by,
                'queued_at'        => now(),
            ];

            $task = app(\App\Services\Actions\Ai\CreateAiTaskAction::class)->execute($payload);
            app(\App\Services\Orchestration\Ai\AiTaskService::class)->enqueue($task);
            return (int) $task->id;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Daily quota hard-cap — surface to caller as 429.
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('risk-check model dispatch failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    // ────────────────────────────────────────────────────────────
    //  07b: 复核接口
    // ────────────────────────────────────────────────────────────

    /**
     * PUT /api/v1/documents/{id}/risk-flags/{flagId} — confirm or ignore one flag.
     */
    public function reviewRiskFlag(ReviewRiskFlagRequest $request, int $id, int $flagId): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $scopeOwnerId = DataScope::ownerMemberId($member);

        $doc = $this->documentService->show($id, $scopeOwnerId, $tenantId);

        $actionResult = $this->reviewFlagAction->execute(
            documentId: $id,
            flagId: $flagId,
            tenantId: $tenantId,
            memberId: (int) $member->id,
            status: (int) $request->input('status'),
            remark: $request->input('remark'),
        );

        // Audit log — 幂等路径不写审计
        if (empty($actionResult['idempotent'])) {
            $this->writeAudit->execute([
                'tenant_id'   => $tenantId,
                'member_id'   => (int) $member->id,
                'action'      => 'risk_flag_review',
                'target_type' => 'document',
                'target_id'   => $id,
                'ip'          => $request->ip(),
                'user_agent'  => $request->userAgent(),
                'request_id'  => $request->headers->get('X-Request-Id'),
                'payload'     => [
                    'document_id'   => $id,
                    'flag_id'       => $flagId,
                    'from_status'   => $actionResult['from_status'] ?? null,
                    'to_status'     => $actionResult['to_status'] ?? $request->input('status'),
                    'reopened'      => $actionResult['reopened'] ?? false,
                ],
            ]);
        }

        return ApiResponse::success($actionResult, '风险项已处理', 200);
    }

    /**
     * PUT /api/v1/documents/{id}/review — mark document as reviewed (status=5).
     */
    public function review(Request $request, int $id): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $member = $request->attributes->get('current_member');
        $scopeOwnerId = DataScope::ownerMemberId($member);

        $doc = $this->documentService->show($id, $scopeOwnerId, $tenantId);

        $result = $this->reviewDocAction->execute($id, (int) $member->id);

        // Audit log — 幂等路径不写审计
        if (empty($result['idempotent'])) {
            $this->writeAudit->execute([
                'tenant_id'   => $tenantId,
                'member_id'   => (int) $member->id,
                'action'      => 'document_review',
                'target_type' => 'document',
                'target_id'   => $id,
                'ip'          => $request->ip(),
                'user_agent'  => $request->userAgent(),
                'request_id'  => $request->headers->get('X-Request-Id'),
                'payload'     => [
                    'document_id' => $id,
                    'status'      => $result['status'],
                ],
            ]);
        }

        return ApiResponse::success($result, '单据已复核', 200);
    }
}
