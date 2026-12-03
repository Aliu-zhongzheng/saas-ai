<?php

namespace App\Services\Orchestration\Document;

use App\Models\Document;
use App\Models\DocumentUpload;
use App\Models\TenantMember;
use App\Support\DataScope;
use App\Services\Actions\Document\CheckClientBelongsToTenantAction;
use App\Services\Actions\Document\DispatchParseTaskAction;
use App\Services\Actions\Document\ParseInvoiceOfdAction;
use App\Services\Actions\Document\ParseInvoiceXmlAction;
use App\Services\Actions\Document\StoreDocumentFileAction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Document upload orchestration for Unit 04a — batch upload + list.
 * 单据上传服务：批量上传（逐文件 try/catch 降级）+ 列表（五筛 + 排序 + 分页）。
 *
 * Permission model (routed via middleware):
 *   POST /documents → perm:document.manage (owner / admin / accountant)
 *   GET  /documents → perm:document.view   (any valid role)
 *
 * Batch semantics — HTTP 200 always, individual file failure is folded into items[].
 * 批量语义：整个请求恒 200；单文件 failed 不阻断后续，汇总在 items[].status 返回。
 */
final class DocumentService
{
    public function __construct(
        private readonly CheckClientBelongsToTenantAction $checkClient,
        private readonly StoreDocumentFileAction $storeFile,
    ) {}

    /**
     * Upload a batch of document files — each file isolated, failures non-blocking.
     * 批量上传：整批前置校验 client_id 归属（失败直接 404），
     * 然后逐文件 try/catch 降级为该条 failed + 对应 code。
     *
     * @param  array<int, UploadedFile>  $files
     * @param  array<string, mixed>  $payload  { client_id, period, doc_type?, source }
     * @param  TenantMember  $actor  current_member from request attributes
     * @param  int  $tenantId
     * @param  string  $ip  $request->ip()
     * @return array<string, mixed>  { total, created, duplicate, restored, failed, items[] }
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException(404, NOT_FOUND)
     */
    public function upload(array $files, array $payload, TenantMember $actor, int $tenantId, string $ip): array
    {
        //整批前置：client 必须属于当前租户（SoftDeletes 默认 scope 排除软删客户）。
        // 不把这检查放进循环——如果客户错了，整批都不该处理。
        $this->checkClient->execute($tenantId, (int) $payload['client_id']);

        $summary = [
            'total' => count($files),
            'created' => 0,
            'duplicate' => 0,
            'restored' => 0,
            'failed' => 0,
            'skipped_quota' => 0,
            'items' => [],
        ];

        foreach ($files as $index => $file) {
            $originalName = $file instanceof UploadedFile ? basename($file->getClientOriginalName()) : 'unknown';

            try {
                $result = $this->storeFile->execute($file, $payload, $actor, $tenantId, $ip);
            } catch (HttpException $e) {
                // Hard quota gates (monthly document quota, etc.) — bubble up so
                // the whole batch returns 409 instead of being swallowed as a single failed item.
                // 硬额度闸门的 HttpException 直接穿透——整批 409，不降成单条 failed。
                throw $e;
            } catch (\Throwable $e) {
                // Catch-all — 任何未被 Action 内部捕获的异常（DB 层、Storage 层等）
                // 降级为单条 failed，不中断整批。
                $result = [
                    'status' => 'failed',
                    'document_id' => null,
                    'code' => \App\Support\ErrorCode::DOCUMENT_STORE_FAILED,
                    'message' => '系统内部错误，请稍后重试',
                ];
            }

            // 自动触发解析——事务已提交（storeFile 内部 handleCreate 有事务）
            if (($result['status'] ?? '') === 'created' && ! empty($result['document_id'])) {
                try {
                    $doc = Document::find($result['document_id']);
                    if ($doc) {
                        // 三路分流：xml → Xml Action，ofd → Ofd Action，其余 → DispatchParseTaskAction。
                        $ext = strtolower((string) $doc->file_ext);
                        if ($ext === 'xml') {
                            app(ParseInvoiceXmlAction::class)->execute((int) $doc->id);
                        } elseif ($ext === 'ofd') {
                            app(ParseInvoiceOfdAction::class)->execute((int) $doc->id);
                        } else {
                            app(DispatchParseTaskAction::class)->execute($doc);
                        }
                    }
                } catch (ThrottleRequestsException $e) {
                    // Defense guard — should NOT trigger (CreateAiTaskAction no longer uses RateLimiter).
                    // 防御式兜底——正常路径不再触发；保留以备将来重新引入其他 guard。
                    $result['status']  = 'skipped_quota';
                    $result['code']    = \App\Support\ErrorCode::TOO_MANY_REQUESTS;
                    $result['message'] = 'AI 配额已满（租户每分钟上限），文件已保存但未触发解析，请稍后手动重新解析';
                    Log::warning('auto-dispatch skipped by ai quota', [
                        'document_id' => $result['document_id'],
                        'tenant_id'   => $tenantId,
                    ]);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    // Daily quota hard-cap — treat same as skipped_quota (doc saved, parse deferred).
                    // 日配额硬闸——降级为 skipped_quota，文档已保存、解析延后。
                    $result['status']  = 'skipped_quota';
                    $result['code']    = \App\Support\ErrorCode::QUOTA_EXCEEDED;
                    $result['message'] = 'AI 日配额已达上限（每日 '.(int) config('ai.daily_task_limit', 2000).' 次），文件已保存但未触发解析';
                    Log::warning('auto-dispatch skipped by daily ai quota', [
                        'document_id' => $result['document_id'],
                        'tenant_id'   => $tenantId,
                        'limit'       => (int) config('ai.daily_task_limit', 2000),
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('auto-dispatch parse failed after upload', [
                        'document_id' => $result['document_id'],
                        'error' => $e->getMessage(),
                    ]);
                    // 触发失败不影响上传结果
                }
            }

            // restored 也触发解析（软删恢复的单据需要重新解析）
            if (($result['status'] ?? '') === 'restored' && ! empty($result['document_id'])) {
                try {
                    $doc = Document::find($result['document_id']);
                    if ($doc) {
                        // 三路分流（同 created 处）：软删恢复的单据也要重新解析。
                        $ext = strtolower((string) $doc->file_ext);
                        if ($ext === 'xml') {
                            app(ParseInvoiceXmlAction::class)->execute((int) $doc->id);
                        } elseif ($ext === 'ofd') {
                            app(ParseInvoiceOfdAction::class)->execute((int) $doc->id);
                        } else {
                            app(DispatchParseTaskAction::class)->execute($doc);
                        }
                    }
                } catch (ThrottleRequestsException $e) {
                    // Defense guard — should NOT trigger (CreateAiTaskAction no longer uses RateLimiter).
                    // 防御式兜底——正常路径不再触发；保留以备将来重新引入其他 guard。
                    $result['status']  = 'skipped_quota';
                    $result['code']    = \App\Support\ErrorCode::TOO_MANY_REQUESTS;
                    $result['message'] = 'AI 配额已满（租户每分钟上限），文件已保存但未触发解析，请稍后手动重新解析';
                    Log::warning('auto-dispatch skipped by ai quota (restored)', [
                        'document_id' => $result['document_id'],
                        'tenant_id'   => $tenantId,
                    ]);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    // Daily quota hard-cap — treat same as skipped_quota (doc saved, parse deferred).
                    // 日配额硬闸——降级为 skipped_quota，文档已恢复、解析延后。
                    $result['status']  = 'skipped_quota';
                    $result['code']    = \App\Support\ErrorCode::QUOTA_EXCEEDED;
                    $result['message'] = 'AI 日配额已达上限（每日 '.(int) config('ai.daily_task_limit', 2000).' 次），文件已保存但未触发解析';
                    Log::warning('auto-dispatch skipped by daily ai quota (restored)', [
                        'document_id' => $result['document_id'],
                        'tenant_id'   => $tenantId,
                        'limit'       => (int) config('ai.daily_task_limit', 2000),
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('auto-dispatch parse failed after restore', [
                        'document_id' => $result['document_id'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Tally summary
            $summary[$result['status']]++;

            $summary['items'][] = [
                'index' => $index,
                'file_name' => $originalName,
                'status' => $result['status'],
                'document_id' => $result['document_id'],
                'code' => $result['code'],
                'message' => $result['message'],
            ];
        }

        return $summary;
    }

    /**
     * List documents for the current tenant — filtered + sorted + paginated.
     *
     * @param  array<string, mixed>  $filters  { client_id?, period?, status?, doc_type?, keyword? }
     * @param  ?int  $scopeOwnerId  accountant owner member id；null = 全租户可见
     * @param  int   $tenantId      当前租户 id（显式传入更安全）
     */
    public function list(array $filters = [], int $perPage = 15, ?int $scopeOwnerId = null, int $tenantId = 0): LengthAwarePaginator
    {
        $query = Document::query();

        // Data scope — accountant 只看其所属客户；null 原样返回。
        $query = DataScope::applyDocuments($query, $scopeOwnerId, $tenantId);

        if (! empty($filters['client_id'])) {
            $query->where('client_id', (int) $filters['client_id']);
        }
        if (! empty($filters['period'])) {
            $query->where('period', $filters['period']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (int) $filters['status']);
        }
        if (! empty($filters['doc_type'])) {
            $query->where('doc_type', $filters['doc_type']);
        }

        if (! empty($filters['keyword'])) {
            $kw = trim((string) $filters['keyword']);
            $query->where(function ($q) use ($kw) {
                $q->where('file_name', 'like', "%{$kw}%")
                  ->orWhere('invoice_no', 'like', "%{$kw}%");
            });
        }

        $query->with(['client:id,name'])->orderByDesc('created_at');

        return $query->paginate($perPage);
    }

    /**
     * Get a single document with its full upload event timeline.
     * 单据详情：Document + client + uploadEvents（含 uploader 预加载，避免 Resource 里 N+1）。
     * BelongsToTenant scope 自动限定当前租户 → 跨租户必 404。
     * 【明确不查软删】已删除单据查详情应当 404，恢复是显式重传的路径。
     *
     * @param  ?int  $scopeOwnerId  accountant owner member id；不匹配则 404。
     * @param  int   $tenantId      当前租户 id（显式传入更安全）。
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public function show(int $documentId, ?int $scopeOwnerId = null, int $tenantId = 0): Document
    {
        $doc = Document::with(['client', 'uploadEvents.uploader.user'])
            ->findOrFail($documentId);

        $this->assertVisible($documentId, $scopeOwnerId, $tenantId);

        return $doc;
    }

    /**
     * Verify a document is visible to the current accountant scope.
     * 校验单据是否在当前 accountant 的可见边界内；
     * 越权一律抛 ModelNotFoundException → 全局异常处理器统一 404。
     *
     * Implementation:
     *   We load the document + its (possibly soft-deleted) client, then compare
     *   client.owner_member_id to $scopeOwnerId. Soft-deleted clients keep their
     *   owner_member_id, so this check never misses.
     *   通过 withTrashed 预加载客户，确保软删客户的 owner_member_id 也能取到。
     *
     * @throws ModelNotFoundException
     */
    public function assertVisible(int $documentId, ?int $scopeOwnerId, int $tenantId): void
    {
        if ($scopeOwnerId === null) {
            return;
        }

        // We MUST use withTrashed() on the client — a soft-deleted client still
        // belongs to an accountant, and their documents must remain visible.
        // 必须 withTrashed 客户——软删客户的单据仍要可见。
        $doc = Document::with(['client' => function ($q) {
            $q->withTrashed();
        }])->find($documentId);

        if (! $doc instanceof Document) {
            $e = new \Illuminate\Database\Eloquent\ModelNotFoundException();
            $e->setModel(Document::class, [$documentId]);
            throw $e;
        }

        if ($doc->client === null) {
            // Document orphaned — never happens in production schema, but guard anyway.
            $e = new \Illuminate\Database\Eloquent\ModelNotFoundException();
            $e->setModel(Document::class, [$documentId]);
            throw $e;
        }

        if ((int) $doc->client->owner_member_id !== $scopeOwnerId) {
            $e = new \Illuminate\Database\Eloquent\ModelNotFoundException();
            $e->setModel(Document::class, [$documentId]);
            throw $e;
        }
    }

    /**
     * Soft-delete a document AND write a 'deleted' event row in ONE transaction.
     * 单据软删：Document::delete() + deleted 事件行同事务提交——
     * 事件写失败则单据不删，不留"删了但查不到谁删的"断裂轨迹。
     *
     * 【明确不做】不删除物理文件——软删可恢复，票据影像是对账证据。
     * 物理清理属于归档任务，不在本接口内。
     */
    public function destroy(int $documentId, TenantMember $actor, string $source, ?string $ip): Document
    {
        return DB::transaction(function () use ($documentId, $actor, $source, $ip) {
            $doc = Document::findOrFail($documentId);
            $doc->delete(); // SoftDeletes — sets deleted_at, row stays

            DocumentUpload::create([
                'tenant_id' => $doc->tenant_id,
                'document_id' => $doc->id,
                'file_hash' => $doc->file_hash,
                'client_id' => $doc->client_id,
                'period' => $doc->period,
                'action' => DocumentUpload::ACTION_DELETED,
                'uploaded_by' => $actor->id,
                'source' => $source,
                'reason' => null,
                'ip' => $ip,
            ]);

            return $doc;
        });
    }

    /**
     * Reassign a document to a different client — document.client_id update + reassigned event,
     * both in one transaction. No-op (409) if target client equals current owner.
     * 归属变更：同事务内更新 client_id + 写 reassigned 事件；
     * 不处理 period / file_hash / file_path — 同一张票只是换了归属，身份未变。
     *
     * reason is REQUIRED — this is the only audit trail explaining why this document moved.
     * 理由必填——事后对账唯一能解释"这张票为什么换了客户"的字段。
     *
     * @throws HttpException(409, DOCUMENT_CLIENT_UNCHANGED)  when target == current
     * @throws HttpException(404, NOT_FOUND)                  when doc missing / cross-tenant / soft-deleted
     */
    public function changeClient(
        int $documentId,
        int $newClientId,
        string $reason,
        TenantMember $actor,
        string $source,
        ?string $ip,
    ): Document {
        return DB::transaction(function () use ($documentId, $newClientId, $reason, $actor, $source, $ip) {
            // 1) BelongsToTenant + SoftDeletes → 跨租户 / 软删 / 不存在 自动 404。
            $doc = Document::findOrFail($documentId);

            // 2) No-op if target equals current — don't write a noise event.
            if ((int) $doc->client_id === $newClientId) {
                throw new HttpException(
                    409,
                    'Target client is the same as current owner.',
                    null,
                    [],
                    \App\Support\ErrorCode::DOCUMENT_CLIENT_UNCHANGED,
                );
            }

            // 3) Target client must belong to THIS tenant (and not be soft-deleted).
            //    Cross-tenant → 404, never 403 — don't leak client existence.
            $this->checkClient->execute((int) $doc->tenant_id, $newClientId);

            // 4) Update client_id + write reassigned event.
            $oldClientId = (int) $doc->client_id;
            $doc->update(['client_id' => $newClientId]);

            DocumentUpload::create([
                'tenant_id' => $doc->tenant_id,
                'document_id' => $doc->id,
                'file_hash' => $doc->file_hash,
                'client_id' => $newClientId,
                'period' => $doc->period,
                'action' => DocumentUpload::ACTION_REASSIGNED,
                'from_client_id' => $oldClientId,
                'to_client_id' => $newClientId,
                'uploaded_by' => $actor->id,
                'source' => $source,
                'reason' => $reason,
                'ip' => $ip,
            ]);

            return $doc->fresh(['client']);
        });
    }

    /**
     * Resolve a document's on-disk file path for download/preview.
     * 解析单据的磁盘文件路径，供下载/预览接口使用。
     *
     * Returns ['document' => Document, 'absolute' => realpath string] on success.
     * 成功返回文档实例 + 磁盘真实路径；失败一律抛 HttpException(404, NOT_FOUND)：
     *   - 单据不存在 / 跨租户 / 软删  →  findOrFail → ModelNotFoundException → 404
     *   - 磁盘文件缺失                 →  is_file check → 404
     *   - 目录穿越 / realpath 不在 private 下 →  str_starts_with check → 404
     * 三种情况对外统一 404，不泄露内部路径。
     */
    public function resolveFile(int $documentId): array
    {
        // BelongsToTenant + SoftDeletes → 跨租户 / 软删 / 不存在 → 404。
        $doc = Document::findOrFail($documentId);

        $absolute = Storage::disk('local')->path($doc->file_path);

        // File actually present on disk?
        if (! is_file($absolute)) {
            throw new HttpException(
                404,
                'Stored file is missing on disk.',
                null,
                [],
                \App\Support\ErrorCode::NOT_FOUND,
            );
        }

        // Directory traversal defense — verify realpath resolves INSIDE our storage root.
        // file_path comes from DB (inserted by us), but belt-and-suspenders:
        // even if somehow DB got tampered with, we never serve a file outside private/.
        $base = realpath(Storage::disk('local')->path(''));
        $real = realpath($absolute);
        if ($base === false || $real === false
            || ! str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            throw new HttpException(
                404,
                'Stored file is missing on disk.',
                null,
                [],
                \App\Support\ErrorCode::NOT_FOUND,
            );
        }

        return ['document' => $doc, 'absolute' => $real];
    }

    /**
     * 手动重试解析——POST /documents/{id}/parse。
     *
     * 规则：
     *   - 单据必须属当前租户（BelongsToTenant scope 自动 404）
     *   - status 必须是 PENDING(1) 或 FAILED(4)；REVIEWED(5) 拒绝
     *   - 累计失败 >= 3 → 返回拒绝
     *
     * @return AiTask  新建的解析任务
     * @throws HttpResponseException  404/403/409
     */
    public function reparse(int $documentId, TenantMember $actor): \App\Models\AiTask
    {
        // BelongsToTenant → 跨租户 / 软删 / 不存在 → 404
        $doc = Document::findOrFail($documentId);

        // REVIEWED(5) 拒绝——人工已复核终态
        if ((int) $doc->status === Document::STATUS_REVIEWED) {
            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => \App\Support\ErrorCode::DOCUMENT_ALREADY_REVIEWED, 'message' => '单据已复核，无法重新解析'],
                    403,
                )
            );
        }

        // 只有 PENDING / FAILED 才能解析
        if (! in_array((int) $doc->status, [Document::STATUS_PENDING, Document::STATUS_FAILED], true)) {
            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => \App\Support\ErrorCode::AI_TASK_INVALID_STATE, 'message' => '单据当前状态无法解析'],
                    409,
                )
            );
        }

        // ── 格式守卫：XML / OFD 走本地解析，不走 AI ─────────────────
        // XML / OFD 单据由 ParseInvoiceXmlAction / ParseInvoiceOfdAction 在上传时同步完成解析，
        // 不走 DispatchParseTaskAction（AI 队列）。这里拦住错误路径：
        //   对 .ofd/.xml 点 reparse = 建 AI 任务让 OCR 读版式文件 = 必然失败 + 白记账。
        // 本批只做"拦住错误路径"，不做"本地重跑"；将来若要支持解析器升级后重跑，
        // 另开独立接口（POST /documents/{id}/reparse-local），不要混进 AI 的 reparse 语义。
        $ext = strtolower((string) $doc->file_ext);
        if (in_array($ext, ['xml', 'ofd'], true)) {
            throw new HttpResponseException(
                new JsonResponse([
                    'code'    => \App\Support\ErrorCode::DOCUMENT_PARSE_UNSUPPORTED_FORMAT,
                    'message' => 'XML/OFD 单据为本地解析，无需 AI 重试；如需重新解析请重新上传文件',
                ], 409));
        }

        // 先把单据重置为 PENDING（如果当前是 FAILED），让 DispatchParseTaskAction 能进入
        if ((int) $doc->status === Document::STATUS_FAILED) {
            DB::table('documents')
                ->where('id', $doc->id)
                ->where('status', Document::STATUS_FAILED)
                ->update([
                    'status' => Document::STATUS_PENDING,
                    'error_message' => null,
                    'updated_at' => now(),
                ]);
            $doc->refresh();
        }

        $task = app(DispatchParseTaskAction::class)->execute($doc);

        if (! $task) {
            // 返回 null 意味着失败超限 / 非 JPG / 状态不符
            // 重新查一次失败次数确认
            $failCount = \App\Models\AiTask::query()
                ->where('document_id', $doc->id)
                ->whereIn('status', [
                    \App\Models\AiTask::STATUS_FAILED,
                    \App\Models\AiTask::STATUS_TIMEOUT,
                    \App\Models\AiTask::STATUS_CANCELED,
                ])
                ->count();

            if ($failCount >= 3) {
                throw new HttpResponseException(
                    new JsonResponse(
                        ['code' => \App\Support\ErrorCode::DOCUMENT_PARSE_LIMIT_EXCEEDED, 'message' => '该单据解析失败次数超限（>=3），请人工处理'],
                        409,
                    )
                );
            }

            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => \App\Support\ErrorCode::DOCUMENT_STORE_FAILED, 'message' => '无法触发解析，请稍后重试'],
                    400,
                )
            );
        }

        return $task;
    }
}
