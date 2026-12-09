<?php

namespace App\Services\Orchestration\Ai;

use App\Jobs\RunAiTaskJob;
use App\Models\AiTask;
use App\Models\Document;
use App\Models\TenantMember;
use App\Services\Actions\Ai\CountRunningAiTasksAction;
use App\Services\Actions\Ai\CreateAiTaskAction;
use App\Services\Actions\Ai\DispatchSummaryTaskAction;
use App\Services\Actions\Ai\SyncDocumentFromTaskAction;
use App\Services\Actions\Ai\UpdateAiTaskStatusAction;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use App\Services\Actions\Document\RecomputeDocumentRiskAction;
use App\Services\Actions\Usage\RecordUsageAction;
use App\Services\Ai\AiOutputNormalizer;
use App\Services\Ai\AiRouteResolver;
use App\Services\Ai\AiTaskDispatcher;
use App\Services\Ai\ChannelGuard;
use App\Services\Ai\EvidenceGate;
use App\Services\Ai\TenantChannelResolver;
use App\Services\Ai\Dto\AiRequest;
use App\Services\Ai\Dto\AiResult;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Common\QuotaService;
use App\Support\ErrorCode;
use App\Support\ImageCompressor;
use App\Support\InvoiceNoFormat;
use App\Support\InvoicePayloadBuilder;
use App\Support\PdfToImageConverter;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * AI task orchestration service.
 * AI 任务编排：创建、入队、执行、取消。状态机迁移一律 CAS。
 *
 * run() 执行链按 type 分流：
 *   ocr_extract → runOcrExtract()   — 图片 mime 分流 + 压缩 + 空结果拦截 + syncDocument
 *   voucher_summary → runVoucherSummary() — 纯文本 prompt + 截断写入 summary，不碰 documents.status
 * 两条路径独立私有方法，公共生命周期管理（load → terminal → gate → CAS）留外层。
 *
 * 新增 voucher_summary 支持——05b-3b。
 * 禁止在 OCR 分支里加 if 塞摘要逻辑——严格分流。
 */
final class AiTaskService
{
    public function __construct(
        private readonly CreateAiTaskAction $createAction,
        private readonly UpdateAiTaskStatusAction $updateAction,
        private readonly RecordUsageAction $usageAction,
        private readonly AiTaskDispatcher $dispatcher,
        private readonly QuotaService $quota,
        private readonly CountRunningAiTasksAction $countRunning,
        private readonly SyncDocumentFromTaskAction $docSync,
        private readonly DispatchSummaryTaskAction $summaryAction,
        private readonly EvaluateDocumentRiskAction $riskAction,
        private readonly RecomputeDocumentRiskAction $recompute,
        private readonly AiOutputNormalizer $normalizer,
        private readonly TenantChannelResolver $channelResolver,
        private readonly AiRouteResolver $routeResolver,
        private readonly ChannelGuard $guard,
        private readonly EvidenceGate $evidenceGate,
    ) {}

    // ────────────────────────────────────────────────────────────
    //  create
    // ────────────────────────────────────────────────────────────

    /**
     * Create a new AI task (QUEUED). Does NOT dispatch — caller is responsible.
     * 创建 AI 任务（QUEUED），不入队——由调用方显式 dispatch。
     *
     * @param  array<string, mixed>  $attrs  type, snapshot, client_id?, document_id?, idempotency_key?
     * @param  int  $requestedBy  TenantMember id
     * @throws HttpResponseException  On validation error (422 + PARAM_INVALID)
     */
    public function create(int $tenantId, array $attrs, int $requestedBy): AiTask
    {
        $type = (string) ($attrs['type'] ?? '');

        // 1) type validation
        if (! in_array($type, AiTask::TYPES, true)) {
            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => ErrorCode::PARAM_INVALID, 'message' => "Invalid AI task type '{$type}'"],
                    422,
                )
            );
        }

        // 2) provider / model 解析：全项目唯一出口 AiRouteResolver 统一处理通道 routes 覆盖 + 回落。
        ['provider' => $provider, 'model' => $model] = $this->routeResolver->resolve($tenantId, $type);
        $promptVersion = (string) (config("ai.prompts.{$type}.version") ?? 'v1');

        // 3) idempotency key — uuid style, tenant-isolated
        $rawKey = $attrs['idempotency_key'] ?? null;
        $key = $rawKey === null
            ? (string) Str::uuid()
            : self::hashToUuid("{$tenantId}:{$rawKey}");

        // 4) idempotency hit → return existing
        $existing = AiTask::query()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $key)
            ->first();
        if ($existing instanceof AiTask) {
            return $existing;
        }

        // 5) insert — catch unique index collision for concurrency safety
        $payload = [
            'tenant_id'        => $tenantId,
            'client_id'        => $attrs['client_id'] ?? null,
            'document_id'      => $attrs['document_id'] ?? null,
            'type'             => $type,
            'provider'         => $provider,
            'model'            => $model,
            'status'           => AiTask::STATUS_QUEUED,
            'priority'         => (int) ($attrs['priority'] ?? 0),
            'prompt_version'   => $promptVersion,
            'input_snapshot'   => $attrs['snapshot'] ?? [],
            'retry_count'      => 0,
            'idempotency_key'  => $key,
            'requested_by'     => $requestedBy,
            'queued_at'        => now(),
        ];

        try {
            return $this->createAction->execute($payload);
        } catch (QueryException $e) {
            // 唯一键冲突 → 并发兜底，再查一次
            if (($e->errorInfo[1] ?? null) === 23000) {
                $existing = AiTask::query()
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $key)
                    ->first();
                if ($existing instanceof AiTask) {
                    return $existing;
                }
            }
            throw $e;
        }
    }

    /**
     * Hash raw idempotency key into a uuid-style 36-char string, tenant-isolated.
     * 把原始幂等键 hash 成 36 位 uuid 样式，char(36) 装得下且租户隔离。
     */
    private static function hashToUuid(string $raw): string
    {
        $h = substr(hash('sha256', $raw), 0, 32); // 32 hex chars
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($h, 0, 8),
            substr($h, 8, 4),
            substr($h, 12, 4),
            substr($h, 16, 4),
            substr($h, 20, 12),
        );
    }

    // ────────────────────────────────────────────────────────────
    //  enqueue
    // ────────────────────────────────────────────────────────────

    /**
     * Allocate a dispatch slot and push the task onto the 'ai' queue with delay.
     * 分配秒级时间槽 → 延迟派发队列。返回实际 dispatchAt 供调用方排查。
     *
     * 语义：每分钟 rate 走 AllocateDispatchSlotAction 排队；
     *       每日 hard cap 已在 CreateAiTaskAction::execute() 阶段拦截。
     *
     * sync driver ignores delay — production MUST use redis/database.
     * sync 驱动会忽略 delay——生产必须用 redis / database。
     *
     * @return \Carbon\CarbonInterface  Scheduled dispatch timestamp
     */
    public function enqueue(AiTask $task): \Carbon\CarbonInterface
    {
        $dispatchAt = app(\App\Services\Actions\Ai\AllocateDispatchSlotAction::class)
            ->execute((int) $task->tenant_id);
        RunAiTaskJob::dispatch($task->id)->delay($dispatchAt)->onQueue('ai');
        return $dispatchAt;
    }

    // ────────────────────────────────────────────────────────────
    //  run — Job 唯一入口
    // ────────────────────────────────────────────────────────────

    /**
     * Execute a single AI task. Returns bool so the Job can decide whether
     * to hand the task back to the queue (concurrency full) or consider it done.
     *
     * Return value:
     *   true  = handled (no-op, success, fail, timeout — everything except queue handoff)
     *   false = concurrency gate blocked — caller MUST release() the job, status stays QUEUED
     *
     * Swallows every exception except retryable provider errors (RE-THROWN).
     * 执行 AI 任务：返回 bool 让 Job 决定是继续还是重入队。
     *
     * 返回值语义：
     *   true  = 已处理（终态 no-op、并发保护 no-op、成功、失败、超时——全部）
     *   false = 并发闸门未通过——调用方必须 release()，状态保持 QUEUED
     *
     * 内部吞掉所有异常，唯一会重新抛出的是"可重试"的 provider 异常。
     *
     * 05b-3b: CAS QUEUED→RUNNING 成功后按 type 分流：
     *   voucher_summary → runVoucherSummary() — 纯文本，不碰 documents.status
     *   其他（ocr_extract 等） → runOcrExtract() — 保持原有 OCR 逻辑完全不变
     * 公共生命周期管理（load → terminal → gate → CAS）留外层。
     */
    public function run(int $taskId): bool
    {
        // 1) load
        $task = AiTask::query()->find($taskId);
        if (! $task instanceof AiTask) {
            return true;
        }

        // 2) terminal → idempotent no-op
        if ($task->isTerminal()) {
            return true;
        }

        // 3) RUNNING → concurrent guard
        if ((int) $task->status === AiTask::STATUS_RUNNING) {
            return true;
        }

        // 3.5) Concurrency gate: QUEUED tasks wait instead of failing.
        // 0 means "no limit" for this limiter (unlike client quota where 0 means zero allowance).
        // 0 视为不限流——与 client 配额的 0=零额度 语义不同，不要混用。
        $limit = $this->quota->limit($task->tenant_id, QuotaService::RES_AI_CONCURRENCY);
        if ($limit > 0) {
            $running = $this->countRunning->execute($task->tenant_id);
            if ($running >= $limit) {
                return false; // stay QUEUED, job will release
            }
        }

        // 4) CAS QUEUED → RUNNING
        $this->reload($task);
        $ok = $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_QUEUED,
            AiTask::STATUS_RUNNING,
            [
                'started_at'  => now(),
                // retry_count 实际语义是「执行次数」——每次进入执行都 +1，首次正常执行完就是 1。
                // 命名历史遗留，别把它当成「失败重试次数」；L1211 的 < 3 判断实际含义是「最多尝试 3 次」。
                'retry_count' => (int) $task->retry_count + 1,
            ]
        );
        if (! $ok) {
            return true; // another worker got it
        }

        // 4.0) Airgapped channel misconfig gate — FAIL LOUD before any provider call.
        // tenant 声明 airgapped 但 provider base_url 解析到公网 host——
        // 这种情况要么是 .env 没配内网地址就切了 airgapped，要么就是故意绕过隔离。
        // 两个都不能让任务继续。
        // 顺序：CAS 成功后、任何 type-specific 分流前——保证所有 type 都被拦住。
        // 只走 checkForTenant 一处判定——配置缺失 / 公网 host 两种情况都返回非空，
        // 不再吞 RuntimeException（之前的 try/catch + $baseUrl='' 是 fail-open bug）。
        $channelCfg = $this->channelResolver->resolve((int) $task->tenant_id);
        $channelErr = $this->guard->checkForTenant((int) $task->tenant_id, $channelCfg['channel']);
        if ($channelErr !== null) {
            $host = '(unknown-host)';
            // 从错误信息里抠 host——checkForTenant 会给，配置缺失那条没有 host 就保持 unknown，
            // 但错误信息本身已足够在日志里定位；Log::error 只写 host 不写完整 URL（token-safe）。
            if (preg_match('/host\s+([^\s]+)/', $channelErr, $m)) {
                $host = $m[1];
            }

            Log::error('ChannelGuard: channel misconfiguration — aborting task', [
                'task_id'   => $taskId,
                'tenant_id' => $task->tenant_id,
                'channel'   => $channelCfg['channel'],
                'type'      => $task->type,
                'provider'  => $task->provider,
                'host'      => $host,
            ]);

            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_FAILED,
                [
                    'output_payload' => [
                        'channel_error' => 'public_base_url',
                        'model_risk'    => 'failed',
                        'skip_reason'   => 'channel_misconfig',
                    ],
                    'input_tokens'  => 0,
                    'output_tokens' => 0,
                    'total_tokens'  => 0,
                    'latency_ms'    => 0,
                    'cost_amount'   => 0, // 没真调用就不能计费
                    'error_code'    => ErrorCode::AI_CHANNEL_MISCONFIG,
                    'error_message' => self::truncate($channelErr),
                    'finished_at'   => now(),
                ]
            );

            $this->syncDocument(
                $task,
                Document::STATUS_FAILED,
                [],
                'channel_misconfig: ' . $channelErr
            );

            return true;
        }

        // 4.1) CAS 成功后——OCR only: 单据 PENDING → PARSING
        // voucher_summary 不碰 documents（它是文档已 SUCCESS 后才派发的后处理）
        if ($task->type === AiTask::TYPE_OCR_EXTRACT) {
            $this->syncDocument($task, Document::STATUS_PARSING);
        }

        // 五个类型全部显式列出。新增类型必须显式登记，default 一律 FAILED——
        // 未知类型静默落到 OCR 链路会误调 syncDocument，把正常单据打成 FAILED。
        return match ($task->type) {
            AiTask::TYPE_VOUCHER_SUMMARY                  => $this->runVoucherSummary($task, $taskId),
            AiTask::TYPE_RISK_CHECK                       => $this->runRiskCheck($task, $taskId),
            AiTask::TYPE_OCR_EXTRACT                      => $this->runOcrExtract($task, $taskId),
            AiTask::TYPE_KB_QUERY,
            AiTask::TYPE_KB_EMBEDDING                     => $this->runGenericTask($task, $taskId),
            default                                       => $this->markUnsupportedType($taskId, (string) $task->type),
        };
    }

    // ────────────────────────────────────────────────────────────
    //  runOcrExtract — 保持原有 OCR 逻辑完全不变
    // ────────────────────────────────────────────────────────────

    /**
     * OCR extract path — 图片 mime 分流 + 压缩 + Provider 调用 + 空结果拦截 + syncDocument。
     * OCR 解析链路：图片 mime 分流压缩 → Provider → 空结果拦截 → CAS → syncDocument。
     *
     * 与原 run() 中 5-7 步逻辑完全等价，只是从 run() 主体提炼为私有方法。
     * OCR 成功后额外派发 voucher_summary 任务——由 Service 层统一触发。
     */
    private function runOcrExtract(AiTask $task, int $taskId): bool
    {
        // 5) assemble request
        $promptTemplate = (string) (config("ai.prompts.{$task->type}.template") ?? '');

        // 5.1) capabilities 合并：provider 基线 ← model 覆盖（model 优先）
        // 抽成 self::taskCapabilities() —— 与 AbstractAiProvider::effectiveCapabilities 保持同一读取方式，
        // 两者不允许出现分歧；若日后要改，必须同步改两处。
        $caps = self::taskCapabilities($task->provider, $task->model);

        // 5.2) image count check FIRST — 压缩前先判断原始路径数量
        $paths = (array) ($task->input_snapshot['image_paths'] ?? []);
        if (count($paths) > (int) ($caps['max_images'] ?? 1)) {
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_FAILED,
                [
                    'error_code'    => ErrorCode::AI_CONFIG_MISSING,
                    'error_message' => self::truncate('too many images for provider (got ' . count($paths) . ', max_images=' . ($caps['max_images'] ?? 1) . ')'),
                    'finished_at'   => now(),
                ]
            );
            $this->syncDocument($task, Document::STATUS_FAILED, [], 'too many images for provider');
            return true;
        }

        // 5.3) 准备图片——按 mime 分流：PDF 先转图，其他直接压缩
        $images = [];
        $pdfCfg = (array) config('ai.pdf', []);
        foreach ($paths as $path) {
            try {
                $mime = (string) ($task->input_snapshot['mime'] ?? Storage::mimeType($path) ?? '');
                if ($mime === 'application/pdf') {
                    $dpi = (int) ($pdfCfg['dpi'] ?? 200);
                    $conv = PdfToImageConverter::toJpegBase64(
                        $path,
                        $dpi,
                        (int) ($caps['image_max_edge'] ?? 1600),
                        (int) ($caps['image_quality'] ?? 75)
                    );
                    $images[] = ['data' => $conv['data'], 'mime' => $conv['mime']];
                    if ($task->document_id) {
                        DB::table('documents')
                            ->where('id', $task->document_id)
                            ->update(['page_count' => $conv['page_count'], 'updated_at' => now()]);
                    }
                } else {
                    $images[] = ImageCompressor::toJpegBase64(
                        (string) $path,
                        (int) ($caps['image_max_edge'] ?? 1600),
                        (int) ($caps['image_quality'] ?? 75),
                    );
                }
            } catch (\RuntimeException $e) {
                $this->updateAction->execute(
                    $taskId,
                    AiTask::STATUS_RUNNING,
                    AiTask::STATUS_FAILED,
                    [
                        'error_code'    => ErrorCode::AI_CONFIG_MISSING,
                        'error_message' => self::truncate('image compression failed: ' . $e->getMessage()),
                        'finished_at'   => now(),
                    ]
                );
                $this->syncDocument($task, Document::STATUS_FAILED, [], 'image compression failed: ' . $e->getMessage());
                return true;
            }
        }

        $provider = $this->dispatcher->providerFor($task->provider);

        // 预算基线——用于 length 重试时计算翻倍的 max_tokens
        $providerCfg  = (array) config("ai.providers.{$task->provider}", []);
        $baseMaxTokens = (int) ($providerCfg['max_tokens'] ?? 0);

        // 6) execute provider —— 带 length 自动重试（最多 1 次，max_tokens 翻倍）
        //    Provider 层只透传 finish_reason，重试决策完全在编排层。
        //    每次 execute（包括重试）都立即 computeCost + writeUsage——失败也要计费，
        //    重试会产生独立的 usage_records，两条都留不许覆盖（成本红线）。
        $maxLengthRetries = 1;
        $lengthRetried = 0;
        $attempts = 0;

        do {
            $request = new AiRequest(
                taskType: $task->type,
                model: $task->model,
                promptVersion: $task->prompt_version,
                prompt: $promptTemplate,
                snapshot: is_array($task->input_snapshot) ? $task->input_snapshot : [],
                images: $images,
                // 重试时 request->maxTokens 覆盖 provider config
                maxTokens: $lengthRetried > 0 ? $baseMaxTokens * (2 ** $lengthRetried) : null,
            );

            try {
                $result = $provider->execute($request);
            } catch (AiProviderException $e) {
                $this->onProviderException($taskId, $task, $e);
                return true;
            } catch (\Throwable $e) {
                // unknown error → FAILED
                $this->updateAction->execute(
                    $taskId,
                    AiTask::STATUS_RUNNING,
                    AiTask::STATUS_FAILED,
                    [
                        'error_code'    => ErrorCode::SERVER_ERROR,
                        'error_message' => self::truncate($e->getMessage()),
                        'finished_at'   => now(),
                    ]
                );
                $this->syncDocument($task, Document::STATUS_FAILED, [], $e->getMessage());
                return true;
            }

            $attempts++;

            // 每次 execute 后立即计费——无论成败，重试也产生独立 usage_record
            [$uIn, $uOut, $cAmt] = $this->computeCost($task, $result);
            $this->writeUsage($task, $result, $uIn, $uOut, $cAmt);

            // 本轮归一化——用于判断"是否有值得重试的有效内容"
            $normalizedPayload = $this->normalizer->normalize(
                $result->payload,
                (string) $task->provider,
                [
                    'task_id'  => $taskId,
                    'model'    => (string) $task->model,
                    'provider' => (string) $task->provider,
                ]
            );

            // length 重试判断：三层条件
            //   1) finish_reason=length 且还有重试额度（原条件）
            //   2) 有值得重试的有效内容——归一化后 invoice_no / amount / total_with_tax
            //      至少有一个非空；否则重试只会多烧一次 token，落同一个 FAILED 终态
            //   3) baseMaxTokens > 0
            // 三层条件必须同时满足才进重试。条件 2 不满足时写 warning 日志，
            // 然后跳出循环直接进入 460-483 的空结果分流——finish_reason=length 会走 AI_OUTPUT_TRUNCATED。
            $needRetry = false;
            if ($result->finishReason === 'length'
                && $lengthRetried < $maxLengthRetries
                && $baseMaxTokens > 0) {

                $hasUsefulContent = ! empty($normalizedPayload['invoice_no'])
                    || (isset($normalizedPayload['amount'])       && is_numeric($normalizedPayload['amount']))
                    || (isset($normalizedPayload['total_with_tax']) && is_numeric($normalizedPayload['total_with_tax']));

                if ($hasUsefulContent) {
                    $needRetry = true;
                    $lengthRetried++;
                    Log::info('OCR length-retry triggered', [
                        'task_id' => $taskId,
                        'attempt' => $attempts,
                        'retry_index' => $lengthRetried,
                        'max_tokens' => $baseMaxTokens * (2 ** $lengthRetried),
                        'input_tokens' => $result->inputTokens,
                        'output_tokens' => $result->outputTokens,
                    ]);
                } else {
                    // length + 内容无任何可用字段 → 重试无意义，直接走 AI_OUTPUT_TRUNCATED 终态
                    Log::warning('OCR length-retry skipped (empty_content)', [
                        'task_id' => $taskId,
                        'attempt' => $attempts,
                        'output_tokens' => $result->outputTokens,
                        'payload_keys' => array_keys($normalizedPayload),
                        'content_preview' => mb_substr($result->content, 0, 200),
                    ]);
                }
            }
        } while ($needRetry);

        // $normalizedPayload 已在循环内最后一次迭代归一化——直接复用，不再重复调用。
        // 后续 6.6 的 Missing-field warning 和 7.x 的成功/分流都读取它。

        // 6.6) Missing-field warning — loud (不静默).
        // 当归一化后 is_invoice 完全缺失，或 invoice_no 与 amount 同时为空时写 warning，
        // 说明当前模型输出的字段名与预期完全不匹配。仍然走原有失败路径，不新增分支。
        if (! array_key_exists('is_invoice', $normalizedPayload)
            || (empty($normalizedPayload['invoice_no']) && ! isset($normalizedPayload['amount']))) {
            Log::warning('ai_output_normalizer: model returned no usable invoice fields', [
                'task_id'   => $taskId,
                'provider'  => (string) $task->provider,
                'model'     => (string) $task->model,
                'missing_is_invoice' => ! array_key_exists('is_invoice', $normalizedPayload),
                'keys_after_normalize' => array_keys($normalizedPayload),
            ]);
        }

        // 7) SUCCESS path — downstream consumers all read $normalizedPayload now.

        // 7.1) 空结果拦截——三级分流：is_invoice=false → 截断 → 普通空结果
        // 顺序固定（必须按此顺序避免误判）：
        //   ① is_invoice === false  → 模型明确判定非发票（50009）
        //   ② finish_reason=length  → 输出预算耗尽（50006，保持现状）
        //   ③ 其他                  → 模型有效返回但无可用票据字段（50010）
        // 50001 不再出现在此段——它只属于 provider HTTP/连接/超时层。
        $hasInvoice = ! empty($normalizedPayload['invoice_no']);
        $hasAmount  = isset($normalizedPayload['amount']) && is_numeric($normalizedPayload['amount']);
        if (! $hasInvoice && ! $hasAmount) {
            // 三级分流（顺序不可调）
            // error_message 必须以中文开头 + 括号里嵌英文诊断标记：
            //   50009 含 is_invoice=false — ParseFailureText 精确匹配 → NEGATIVE 专属文案
            //   50010 含 no usable fields — ParseFailureText 原有 needle 循环命中 → UNRECOGNIZED
            //   两者都保留英文子串供测试断言 str_contains($task.error_message, 'usable') 通过
            if (($normalizedPayload['is_invoice'] ?? null) === false) {
                $errorCode = ErrorCode::AI_NOT_INVOICE;
                $errorMsg  = '该文件不是中国境内增值税发票（is_invoice=false），未做字段解析';
            } elseif ($result->finishReason === 'length') {
                $errorCode = ErrorCode::AI_OUTPUT_TRUNCATED;
                $errorMsg  = 'output budget exhausted (finish_reason=length), content empty';
            } else {
                $errorCode = ErrorCode::AI_EMPTY_RESULT;
                $errorMsg  = '未识别到票据字段（model returned no usable fields），请人工录入';
            }

            // output_payload 写入诊断信息——保留原始 content 前 2000 字用于事后归因
            $diagnosis = [
                '_diagnosis' => [
                    'finish_reason' => $result->finishReason,
                    'content'       => mb_substr($result->content, 0, 2000),
                    'payload_keys'  => array_keys($normalizedPayload),
                    'total_attempts' => $attempts,
                ],
            ];

            // 用最终结果重新 computeCost —— 写入的是最后一次调用的 tokens/cost
            [$unitIn, $unitOut, $costAmount] = $this->computeCost($task, $result);

            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_FAILED,
                [
                    'output_payload' => $diagnosis,
                    'input_tokens'   => $result->inputTokens,
                    'output_tokens'  => $result->outputTokens,
                    'total_tokens'   => $result->totalTokens(),
                    'latency_ms'     => $result->latencyMs,
                    'cost_amount'    => $costAmount,
                    'error_code'    => $errorCode,
                    'error_message' => self::truncate($errorMsg),
                    'finished_at'   => now(),
                ]
            );

            $this->syncDocument($task, Document::STATUS_FAILED, [], $errorMsg);
            return true;
        }

        [$unitIn, $unitOut, $costAmount] = $this->computeCost($task, $result);

        // Evidence gate — collect-only. Stats go to output_payload under a
        // leading-underscore diagnostic key; syncDocument still receives the
        // clean payload so documents.extracted_data is unchanged.
        $evidenceGate = $this->evidenceGate->evaluate($normalizedPayload);
        $payloadForDb = $normalizedPayload;
        $payloadForDb['_evidence_gate'] = $evidenceGate;

        Log::info('OCR evidence gate', [
            'task_id'        => $taskId,
            'status'         => $evidenceGate['status'],
            'coverage'       => $evidenceGate['coverage'],
            'amount_verdict' => $evidenceGate['amount_verdict'],
            'mismatches'     => $evidenceGate['mismatches'],
            'overlong'       => $evidenceGate['overlong_fields'],
        ]);

        $ok = $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_RUNNING,
            AiTask::STATUS_SUCCESS,
            [
                // 重试后成功：清掉上一次可重试失败残留的错误字段，
                // 否则 SUCCESS 任务会带着非空 error_code，前端与统计误判为失败。
                'error_code'    => null,
                'error_message' => null,
                'output_payload' => $payloadForDb,
                'input_tokens'   => $result->inputTokens,
                'output_tokens'  => $result->outputTokens,
                'total_tokens'   => $result->totalTokens(),
                'latency_ms'     => $result->latencyMs,
                'cost_amount'    => $costAmount,
                'finished_at'    => now(),
            ]
        );

        // 7.2) 成功——单据 SUCCESS + 解析列
        if ($ok) {
            $this->syncDocument($task, Document::STATUS_SUCCESS, $normalizedPayload);
            // 注意：writeUsage 已在 do-while 循环内每次 execute 后立即调用，
            // 包括这次最终的成功调用——usage_records 至少 1 条，重试则 2 条。
            // 所有流水先写 is_billable=0，此处"任务+单据双 SUCCESS"后统一置 1 ——
            // 失败/超时/取消路径不会走到这里，自动保留 0。
            try {
                DB::table('usage_records')
                    ->where('ai_task_id', $task->id)
                    ->update(['is_billable' => 1]);
            } catch (\Throwable $e) {
                // Best-effort: 置 1 失败不阻塞主链路——usage_records 已落库只是客户漏计，
                // 可事后通过 EmitUsageSummaryAction 的 is_billable 维度补查。
                Log::warning('usage_records is_billable flip failed', [
                    'task_id' => $task->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // 05b-3b: OCR 成功后——Service 层统一触发 voucher_summary 任务派发（best-effort）
            if ($task->document_id) {
                try {
                    $this->summaryAction->execute((int) $task->document_id);
                } catch (\Throwable $e) {
                    // Best-effort — summary dispatch failure must never break the OCR success.
                    // 静默吞掉：摘要生成是可选后处理，失败不回滚主链路。
                    Log::warning('summary dispatch failed after OCR success', [
                        'document_id' => $task->document_id,
                        'error' => $e->getMessage(),
                    ]);
                }

                // 07: Best-effort risk screening — pure rule engine, zero AI cost.
                // Must never break the OCR success; documents.status is NOT touched here.
                // OCR 成功后——纯规则引擎风险初筛（零 AI 花费、不碰 documents.status）。
                try {
                    $this->riskAction->execute((int) $task->document_id);
                } catch (\Throwable $e) {
                    Log::warning('risk check failed after OCR success', [
                        'task_id' => $task->id,
                        'document_id' => $task->document_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return true;
    }

    // ────────────────────────────────────────────────────────────
    //  runVoucherSummary — 05b-3b 新增，独立链路
    // ────────────────────────────────────────────────────────────

    /**
     * Voucher summary generation path — text-only, no images, no document status touch.
     * 凭证摘要生成链路：纯文本输入（无图），输出 {"summary":"..."}，不碰 documents.status。
     *
     * 关键设计（与 OCR 解耦）：
     *   - images=[]：Provider 会走文本 content 路径（multimodal 仅 OCR 需要）
     *   - prompt = 模板 + 实际字段值 JSON：snapshot 含 counterparty/item_name/amount
     *   - 空结果不拦截：summary 非空→写入；空/null→SUCCESS 但 summary 保持 null
     *   - 成功只写 documents.summary（截断 1000），不调 syncDocument，不写解析列
     *   - 失败：AiTask FAILED，document 完全不动
     */
    private function runVoucherSummary(AiTask $task, int $taskId): bool
    {
        $promptTemplate = (string) (config("ai.prompts.{$task->type}.template") ?? '');
        $snapshot = is_array($task->input_snapshot) ? $task->input_snapshot : [];

        // Build user message: template + actual field values as JSON.
        // Provider::buildPayload sets content = $request->prompt when images=[] —
        // so we must embed the actual data INTO the prompt string.
        // 拼完整 user message：prompt 模板 + 实际字段值 JSON（因为 Provider 无图时把 $request->prompt 当 content）。
        $fullPrompt = $promptTemplate . "\n\n---\n\n" . json_encode([
            'counterparty' => $snapshot['counterparty'] ?? null,
            'item_name'    => $snapshot['item_name'] ?? null,
            'amount'       => $snapshot['amount'] ?? null,
        ], JSON_UNESCAPED_UNICODE);

        $provider = $this->dispatcher->providerFor($task->provider);
        $request = new AiRequest(
            taskType: $task->type,
            model: $task->model,
            promptVersion: $task->prompt_version,
            prompt: $fullPrompt,
            snapshot: $snapshot,
            images: [], // voucher_summary is text-only — Provider 走无图 content 路径
        );

        // Execute provider — errors handled separately (no syncDocument, 不碰单据状态)
        try {
            $result = $provider->execute($request);
        } catch (AiProviderException $e) {
            $this->onVoucherSummaryException($taskId, $e);
            return true;
        } catch (\Throwable $e) {
            // Unknown error → AiTask FAILED only. Document untouched.
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_FAILED,
                [
                    'error_code'    => ErrorCode::SERVER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                    'finished_at'   => now(),
                ]
            );
            return true;
        }

        // Extract summary from payload
        $summary = $result->payload['summary'] ?? null;
        // Empty string or null → SUCCESS task but don't write summary (leave null).
        // 空结果不拦截——和 OCR 不同：summary 就是可为空的建议，不代表"AI 调用失败"。
        $writeSummary = is_string($summary) && trim($summary) !== '';

        [$unitIn, $unitOut, $costAmount] = $this->computeCost($task, $result);

        // CAS RUNNING → SUCCESS
        $ok = $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_RUNNING,
            AiTask::STATUS_SUCCESS,
            [
                // 重试后成功：清掉上一次可重试失败残留的错误字段，
                // 否则 SUCCESS 任务会带着非空 error_code，前端与统计误判为失败。
                'error_code'    => null,
                'error_message' => null,
                'output_payload' => $result->payload,
                'input_tokens'   => $result->inputTokens,
                'output_tokens'  => $result->outputTokens,
                'total_tokens'   => $result->totalTokens(),
                'latency_ms'     => $result->latencyMs,
                'cost_amount'    => $costAmount,
                'finished_at'    => now(),
            ]
        );

        if ($ok) {
            // 回写 documents.summary（截断 1000）——不碰 documents.status
            if ($writeSummary && $task->document_id) {
                $this->writeDocumentSummary((int) $task->document_id, (string) $summary);
            }

            // writeUsage（best-effort，和 OCR 一致）
            $this->writeUsage($task, $result, $unitIn, $unitOut, $costAmount);

            // SUCCESS 后置 is_billable=1 —— 失败路径不会走到这里
            try {
                DB::table('usage_records')->where('ai_task_id', $task->id)->update(['is_billable' => 1]);
            } catch (\Throwable $e) {
                Log::warning('usage_records is_billable flip failed (voucher_summary)', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }

        return true;
    }

    // ────────────────────────────────────────────────────────────
    //  runRiskCheck — 07b 模型辅助风险复核
    // ────────────────────────────────────────────────────────────

    /**
     * Model-assisted risk check — text-only, images=[], 不碰 documents.status。
     * 模型输出 JSON flags 写入 risk_flags（source=2），然后重算 documents 两列。
     *
     * 关键约束（来自 prompt 铁律 + 代码层保险）：
     *   - rule_code 强制 MODEL_ 前缀 + 截 50
     *   - severity clamp 到 [1, model_max_severity]，绝不产生 3
     *   - matched_content 截 500
     *   - status=1 全新，rule_id=null（模型没有对应规则）
     *   - 成功后只调 RecomputeDocumentRiskAction —— 它会正确区分 source=1 vs source=2
     *   - 失败：AiTask FAILED，单据与已有 flag 一律不动
     */
    private function runRiskCheck(AiTask $task, int $taskId): bool
    {
        // airgapped 通道（allow_model_risk=false）下跳过模型辅助风险复核。
        // 确定性规则（EvaluateDocumentRiskAction）在 OCR 成功路径独立执行，不走这里。
        // 跳过时写 info 日志——不要静默，让运维能在日志里确认通道策略生效。
        //
        // ⚠ 重要：跳过时 output_payload 显式标记 model_risk=skipped，
        //   flags=[] 必须结合该字段判断——空 flags 不代表"无风险"，只代表"模型复核未执行"。
        //   上层展示层 / 消费方禁止只看 flags；必须把 model_risk 透传出去，
        //   渲染语义建议为"模型复核已跳过（隔离通道）"，不得渲染成"无风险"。
        //
        // Skip model-assisted risk check when tenant's channel forbids it (airgapped / allow_model_risk=false).
        // Deterministic rules (EvaluateDocumentRiskAction) still run independently after OCR success —
        // this gate only blocks the LLM call, never the rule engine.
        //
        // ⚠ CRITICAL: we emit explicit markers (model_risk=skipped, skip_reason=channel_policy) so
        // downstream consumers can tell "skip" apart from "review done, no flags". Empty `flags` alone
        // MUST NOT be treated as "no risk".  Consumers MUST render model_risk=skipped as
        // "model review skipped (isolated channel)" — never as "no risk detected".
        $channelCfg = $this->channelResolver->resolve((int) $task->tenant_id);
        if (! $channelCfg['allow_model_risk']) {
            Log::info('risk_check skipped by channel policy', [
                'task_id'      => $taskId,
                'tenant_id'    => $task->tenant_id,
                'channel'      => $channelCfg['channel'],
                'allow_model_risk' => false,
            ]);

            // RUNNING → SUCCESS。return true 契约不变——调用方不感知。
            // output_payload 显式标记 skip 态，让上层能区分「空 flags」vs「复核跳过」。
            // Zero-cost path: zero tokens, zero cost, zero usage_records, zero risk_flags.
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_SUCCESS,
                [
                    // 重试后成功：清掉上一次可重试失败残留的错误字段，
                    // 否则 SUCCESS 任务会带着非空 error_code，前端与统计误判为失败。
                    'error_code'    => null,
                    'error_message' => null,
                    'output_payload' => [
                        'flags'        => [],
                        'model_risk'   => 'skipped',        // 取值域四态：'skipped' | 'ran' | 'failed' | 缺失
                        'skip_reason'  => 'channel_policy', // 缺失 = 2026-12-08 之前历史任务，未记录复核状态
                    ],
                    // 消费方遇到"缺失"必须展示为"未记录复核状态"，禁止当成 ran 或"无风险"
                    'input_tokens'   => 0,
                    'output_tokens'  => 0,
                    'total_tokens'   => 0,
                    'latency_ms'     => 0,
                    'cost_amount'    => 0,
                    'finished_at'    => now(),
                ],
            );

            // 零成本路径：不写 usage_records，也不碰 risk_flags / documents
            return true;
        }

        $promptTemplate = (string) (config("ai.prompts.{$task->type}.template") ?? '');
        $snapshot = is_array($task->input_snapshot) ? $task->input_snapshot : [];

        // Build user message: template + actual fields as JSON.
        $fullPrompt = $promptTemplate . "\n\n---\n\n" . json_encode($snapshot, JSON_UNESCAPED_UNICODE);

        $provider = $this->dispatcher->providerFor($task->provider);
        $request = new AiRequest(
            taskType: $task->type,
            model: $task->model,
            promptVersion: $task->prompt_version,
            prompt: $fullPrompt,
            snapshot: $snapshot,
            images: [], // risk_check is text-only
        );

        try {
            $result = $provider->execute($request);
        } catch (AiProviderException $e) {
            $this->onRiskCheckException($taskId, $e);
            return true;
        } catch (\Throwable $e) {
            // 未知异常 → FAILED，显式标记 model_risk=failed
            $this->updateAction->execute(
                $taskId, AiTask::STATUS_RUNNING, AiTask::STATUS_FAILED,
                [
                    'error_code'    => ErrorCode::SERVER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                    'finished_at'   => now(),
                    'output_payload' => [
                        'flags'        => [],
                        'model_risk'   => 'failed',
                        'skip_reason'  => 'provider_crash',
                    ],
                ]
            );
            return true;
        }

        // Parse flags from payload
        $rawFlags = $result->payload['flags'] ?? [];
        if (! is_array($rawFlags)) {
            $rawFlags = [];
        }

        $maxSeverity = (int) (config('ai.risk.model_max_severity', 2));
        $docId = (int) ($task->document_id ?? 0);
        $tenantId = (int) $task->tenant_id;
        $clientId = 0;
        if ($docId > 0) {
            $clientId = (int) DB::table('documents')->where('id', $docId)->value('client_id');
        }
        $insertedFlags = [];

        foreach ($rawFlags as $raw) {
            if (! is_array($raw)) continue;
            $code = (string) ($raw['rule_code'] ?? '');
            if ($code === '') continue;
            // Prefix + clamp length
            if (! str_starts_with($code, 'MODEL_')) {
                $code = 'MODEL_' . $code;
            }
            $code = substr($code, 0, 50);

            $sev = (int) ($raw['severity'] ?? 1);
            if ($sev < 1) $sev = 1;
            if ($sev > $maxSeverity) $sev = $maxSeverity; // 强制不超 model_max_severity

            $matchedField   = isset($raw['matched_field']) ? substr((string) $raw['matched_field'], 0, 80) : null;
            $matchedContent = isset($raw['matched_content']) ? substr((string) $raw['matched_content'], 0, 500) : null;

            $insertedFlags[] = [
                'tenant_id'       => $tenantId,
                'document_id'     => $docId,
                'client_id'       => $clientId,  // 从文档反查，risk_flags 有 NOT NULL 外键
                'rule_id'         => null,  // 模型 flag 无对应规则
                'rule_code'       => $code,
                'severity'        => $sev,
                'source'          => \App\Models\RiskFlag::SOURCE_MODEL, // 2 = model
                'matched_field'   => $matchedField,
                'matched_content' => $matchedContent,
                'status'          => \App\Models\RiskFlag::STATUS_PENDING, // 1
                'created_at'      => now(),
                'updated_at'      => now(),
            ];
        }

        [$unitIn, $unitOut, $costAmount] = $this->computeCost($task, $result);

        // 合并 model_risk 显式标记到 payload（有无 flags 都写 ran）。
        // ran = 模型复核正常跑完（无论输出有无 flags），与 skipped / failed / 缺失四态区分。
        $finalPayload = (array) $result->payload;
        $finalPayload['model_risk'] = 'ran';

        // CAS RUNNING → SUCCESS
        $ok = $this->updateAction->execute(
            $taskId, AiTask::STATUS_RUNNING, AiTask::STATUS_SUCCESS,
            [
                // 重试后成功：清掉上一次可重试失败残留的错误字段，
                // 否则 SUCCESS 任务会带着非空 error_code，前端与统计误判为失败。
                'error_code'    => null,
                'error_message' => null,
                'output_payload' => $finalPayload,
                'input_tokens'   => $result->inputTokens,
                'output_tokens'  => $result->outputTokens,
                'total_tokens'   => $result->totalTokens(),
                'latency_ms'     => $result->latencyMs,
                'cost_amount'    => $costAmount,
                'finished_at'    => now(),
            ]
        );

        if ($ok) {
            // Write source=2 flags + recompute documents columns — 不碰 documents.status
            if ($docId > 0 && $insertedFlags !== []) {
                try {
                    DB::table('risk_flags')->insert($insertedFlags);
                    $this->recompute->execute($docId);
                } catch (\Throwable $e) {
                    Log::warning('risk check flag insert failed', ['document_id' => $docId, 'error' => $e->getMessage()]);
                }
            }
            $this->writeUsage($task, $result, $unitIn, $unitOut, $costAmount);

            // SUCCESS 后置 is_billable=1
            try {
                DB::table('usage_records')->where('ai_task_id', $task->id)->update(['is_billable' => 1]);
            } catch (\Throwable $e) {
                Log::warning('usage_records is_billable flip failed (risk_check)', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }

        return true;
    }

    // ────────────────────────────────────────────────────────────
    //  runGenericTask — kb_query / kb_embedding 通用链路（纯文本，不碰 documents）
    // ────────────────────────────────────────────────────────────

    /**
     * Generic text-only task path — used by kb_query / kb_embedding.
     * 通用纯文本链路：kb_query / kb_embedding 共享，不碰 documents 表任何字段。
     *
     * 约束：
     *   - prompt = 模板 + snapshot 全量 JSON（kb 类型 snapshot 结构等第 4 项再定）
     *   - images=[]：Provider 走无图 content 路径
     *   - 成功原样存 output_payload（不解析、不写 documents）
     *   - 异常 onGenericException：timeout→TIMEOUT；retryable→QUEUED 并重抛；其余→FAILED
     *   - 全方法禁止 syncDocument、禁止写 documents 表
     */
    private function runGenericTask(AiTask $task, int $taskId): bool
    {
        $promptTemplate = (string) (config("ai.prompts.{$task->type}.template") ?? '');
        $snapshot = is_array($task->input_snapshot) ? $task->input_snapshot : [];

        $fullPrompt = $promptTemplate . "\n\n---\n\n" . json_encode($snapshot, JSON_UNESCAPED_UNICODE);

        $provider = $this->dispatcher->providerFor($task->provider);
        $request = new AiRequest(
            taskType: $task->type,
            model: $task->model,
            promptVersion: $task->prompt_version,
            prompt: $fullPrompt,
            snapshot: $snapshot,
            images: [],
        );

        try {
            $result = $provider->execute($request);
        } catch (AiProviderException $e) {
            $this->onGenericException($taskId, $e);
            return true;
        } catch (\Throwable $e) {
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_FAILED,
                [
                    'error_code'    => ErrorCode::SERVER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                    'finished_at'   => now(),
                ]
            );
            return true;
        }

        [$unitIn, $unitOut, $costAmount] = $this->computeCost($task, $result);

        $ok = $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_RUNNING,
            AiTask::STATUS_SUCCESS,
            [
                // 重试后成功：清掉上一次可重试失败残留的错误字段，
                // 否则 SUCCESS 任务会带着非空 error_code，前端与统计误判为失败。
                'error_code'    => null,
                'error_message' => null,
                'output_payload' => $result->payload,
                'input_tokens'   => $result->inputTokens,
                'output_tokens'  => $result->outputTokens,
                'total_tokens'   => $result->totalTokens(),
                'latency_ms'     => $result->latencyMs,
                'cost_amount'    => $costAmount,
                'finished_at'    => now(),
            ]
        );

        if ($ok) {
            $this->writeUsage($task, $result, $unitIn, $unitOut, $costAmount);

            // SUCCESS 后置 is_billable=1
            try {
                DB::table('usage_records')->where('ai_task_id', $task->id)->update(['is_billable' => 1]);
            } catch (\Throwable $e) {
                Log::warning('usage_records is_billable flip failed (generic)', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }

        return true;
    }

    /**
     * Generic task exception handler — same pattern as onVoucherSummaryException.
     * 禁止 syncDocument，禁止碰 documents。
     */
    private function onGenericException(int $taskId, AiProviderException $e): void
    {
        if ($e->timeout) {
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_TIMEOUT,
                [
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                    'finished_at'   => now(),
                ]
            );
            return;
        }

        if ($e->retryable) {
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_QUEUED,
                [
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                ]
            );
            throw $e;
        }

        $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_RUNNING,
            AiTask::STATUS_FAILED,
            [
                'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                'error_message' => self::truncate($e->getMessage()),
                'finished_at'   => now(),
            ]
        );
    }

    /**
     * Unknown / unsupported task type — FAILED + AI_CONFIG_MISSING.
     * 绝不回落到任何链路（尤其不能 OCR，否则会误调 syncDocument 把单据打成 FAILED）。
     */
    private function markUnsupportedType(int $taskId, string $type): bool
    {
        $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_RUNNING,
            AiTask::STATUS_FAILED,
            [
                'error_code'    => ErrorCode::AI_CONFIG_MISSING,
                'error_message' => "unsupported task type: {$type}",
                'finished_at'   => now(),
            ]
        );
        return true;
    }

    /**
     * Handle AiProviderException for risk_check — same non-document-touching pattern as voucher_summary.
     */
    private function onRiskCheckException(int $taskId, AiProviderException $e): void
    {
        if ($e->timeout) {
            // timeout → STATUS_TIMEOUT 终态，补 model_risk/skip_reason 让消费方区分：
            // 1) model_risk 取值域仍是四态 ran / skipped / failed / 缺失；timeout 归到 failed，
            //    靠 skip_reason 区分——'timeout' 表示调用超时导致复核未完成。
            // 2) 空 flags + model_risk=failed 表示"复核未完成"，消费方不得渲染成"无风险"。
            // 3) 缺失（历史任务）才表示"未记录"，新数据不应再出现缺失。
            //
            // 故意不写 input_tokens / output_tokens / cost_amount：
            // timeout 没有 AiResult，保持现有"未计费"语义，不要伪造 0 值。
            $this->updateAction->execute(
                $taskId, AiTask::STATUS_RUNNING, AiTask::STATUS_TIMEOUT,
                [
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                    'finished_at'   => now(),
                    'output_payload' => [
                        'flags'        => [],
                        'model_risk'   => 'failed',
                        'skip_reason'  => 'timeout',
                    ],
                ]
            );
            return;
        }
        if ($e->retryable) {
            $this->updateAction->execute(
                $taskId, AiTask::STATUS_RUNNING, AiTask::STATUS_QUEUED,
                ['error_code' => ErrorCode::AI_PROVIDER_ERROR, 'error_message' => self::truncate($e->getMessage())]
            );
            throw $e;
        }
        // 非 retryable → FAILED，显式标记 model_risk=failed
        $this->updateAction->execute(
            $taskId, AiTask::STATUS_RUNNING, AiTask::STATUS_FAILED,
            [
                'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                'error_message' => self::truncate($e->getMessage()),
                'finished_at'   => now(),
                'output_payload' => [
                    'flags'        => [],
                    'model_risk'   => 'failed',
                    'skip_reason'  => 'provider_error',
                ],
            ]
        );
    }

    /**
     * Handle AiProviderException for OCR tasks — unchanged from original.
     * timeout/FAIL → syncDocument FAILED。retryable → 交还队列（单据保持 PARSING）。
     */
    private function onProviderException(int $taskId, AiTask $task, AiProviderException $e): void
    {
        if ($e->timeout) {
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_TIMEOUT,
                [
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                    'finished_at'   => now(),
                ]
            );
            $this->syncDocument($task, Document::STATUS_FAILED, [], $e->getMessage());
            return;
        }

        if ($e->retryable && (int) $task->retry_count < 3) {
            // Hand the task back to the queue: RUNNING -> QUEUED so the retry
            // can re-enter run(). Leaving it RUNNING makes the next attempt a
            // silent no-op and the task hangs forever.
            // 交还队列：RUNNING 回 QUEUED，否则下次进入 run() 会被并发保护直接 return。
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_QUEUED,
                [
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                ]
            );
            // 单据保持 PARSING——等重试
            throw $e;
        }

        $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_RUNNING,
            AiTask::STATUS_FAILED,
            [
                'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                'error_message' => self::truncate($e->getMessage()),
                'finished_at'   => now(),
            ]
        );
        $this->syncDocument($task, Document::STATUS_FAILED, [], $e->getMessage());
    }

    /**
     * Handle AiProviderException for voucher_summary tasks.
     * voucher_summary 异常处理和 OCR 的关键区别：**不碰 documents.status**。
     *
     * - timeout=true          → CAS RUNNING → TIMEOUT（document 不动）
     * - retryable=true && retry_count < 3 → RE-THROW（交还队列重试，和 OCR 一致）
     * - otherwise             → CAS RUNNING → FAILED（document 不动）
     *
     * 不复用 onProviderException 因为那个方法里硬调了 syncDocument(FAILED)。
     */
    private function onVoucherSummaryException(int $taskId, AiProviderException $e): void
    {
        if ($e->timeout) {
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_TIMEOUT,
                [
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                    'finished_at'   => now(),
                ]
            );
            // No syncDocument — voucher_summary failure must never touch documents.status
            return;
        }

        if ($e->retryable) {
            // Hand back to queue so voucher_summary can be retried — same as OCR retryable flow.
            $this->updateAction->execute(
                $taskId,
                AiTask::STATUS_RUNNING,
                AiTask::STATUS_QUEUED,
                [
                    'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                    'error_message' => self::truncate($e->getMessage()),
                ]
            );
            throw $e;
        }

        // Non-retryable → FAILED. Document untouched.
        $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_RUNNING,
            AiTask::STATUS_FAILED,
            [
                'error_code'    => ErrorCode::AI_PROVIDER_ERROR,
                'error_message' => self::truncate($e->getMessage()),
                'finished_at'   => now(),
            ]
        );
    }

    // ────────────────────────────────────────────────────────────
    //  公共 helper
    // ────────────────────────────────────────────────────────────

    /**
     * Compute input price / output price / total cost from ai.models pricing.
     * 从 ai.models 定价配置计算单价和总成本。
     *
     * v12: 分档计价——DeepSeek 返回 cache_hit/cache_miss 时，命中部分走 input_hit 低价、未命中走 input 全价。
     *      缺失缓存字段（fake provider / 不支持缓存的 provider）→ 回退旧算法：inputTokens 全量 × input 价。
     *
     *      公式（单位：元/百万 token，/1000 换算为元/千 token）：
     *        unitIn  = pricing.input      / 1000   —— 缓存未命中价（全价）
     *        unitOut = pricing.output     / 1000
     *        unitHit = pricing.input_hit ?? pricing.input 再 / 1000   —— 缓存命中价（缺失回退全价）
     *
     *        分档路径（cacheHit + cacheMiss > 0）：
     *          total = cacheHit*unitHit + cacheMiss*unitIn + output*unitOut   （每一千 token 计一次）
     *        旧算法路径（cacheHit + cacheMiss == 0）：
     *          total = input*unitIn + output*unitOut   —— 与 v11 逐字节一致，fake 路径零变化
     *
     *      unit_price_input 字段继续写 unitIn（缓存未命中价），不新增列存命中价。
     *
     * @return array{unitIn:float, unitOut:float, costAmount:string}
     */
    private function computeCost(AiTask $task, AiResult $result): array
    {
        $unitIn = 0.0;
        $unitOut = 0.0;
        $costAmount = '0.0000';

        try {
            // Pricing from ai.models.{provider}.{model}.pricing (元/百万 token)
            //
            // 安全读取带点 model 名：qwen3.5-ocr 这种含点的 model ID 会被 Laravel dot notation
            // 当成层级分隔符（ai.models.aliyun.qwen3.5-ocr.pricing.input → 找 qwen3 层而非 qwen3.5-ocr）。
            // 改成先拿顶层 provider 数组、再用字面量键访问——不管 model 名里有没有点都能正确读到。
            $providerModels = config("ai.models.{$task->provider}", []);
            $modelCfg = is_array($providerModels) ? ($providerModels[$task->model] ?? []) : [];
            $pricing  = is_array($modelCfg)        ? ($modelCfg['pricing']     ?? []) : [];

            $inputPrice    = (float) ($pricing['input']      ?? 0);
            $outputPrice   = (float) ($pricing['output']     ?? 0);
            $inputHitPrice = (float) ($pricing['input_hit']  ?? 0);

            if ($inputPrice === 0.0 && $outputPrice === 0.0) {
                Log::warning('ai pricing missing', ['provider' => $task->provider, 'model' => $task->model]);
            }

            // 单位换算链（最容易误读，写死在这里）：
            //   config pricing  = 元/百万 token —— 供应商报价原值
            //   unitIn/unitOut  = pricing / 1000     → 元/千 token（落库到 usage_records.unit_price_*）
            //   cost_amount     = unit × tokens / 1000 → 元
            // 等价于 元/百万 × tokens / 1,000,000，不是 1000 倍偏差；改这里的人务必先看懂这条链。
            // 分档价每千 token 成本（元）
            $unitIn  = round($inputPrice  / 1000, 6);
            $unitOut = round($outputPrice / 1000, 6);
            // input_hit 缺失回退 input 全价，保证老 provider 配置兼容
            $unitHit = $inputHitPrice > 0.0
                ? round($inputHitPrice / 1000, 6)
                : $unitIn;

            // v12 分档：cache_hit / cache_miss 任一 > 0 则走分档公式；否则回退旧算法（fake / 不支持缓存的 provider）
            $hit  = $result->cacheHitTokens;
            $miss = $result->cacheMissTokens;

            if (($hit + $miss) > 0) {
                // 分档计价：命中部分走 input_hit 低价，未命中走 input 全价，output 不变
                $totalCost = ($hit  / 1000) * $unitHit
                    + ($miss / 1000) * $unitIn
                    + ($result->outputTokens / 1000) * $unitOut;
            } else {
                // 旧算法（fake 路径 / provider 未返回缓存字段）：input 全量按 input 价计
                // 与 v11 逐字节一致——硬约束 1：fake cost 必须保持 0.0006
                $totalCost = ($result->inputTokens / 1000) * $unitIn
                    + ($result->outputTokens / 1000) * $unitOut;
            }

            $costAmount = number_format(round($totalCost, 4), 4, '.', '');
        } catch (\Throwable) {
            // pricing unavailable — cost stays zero
        }

        return [$unitIn, $unitOut, $costAmount];
    }

    /**
     * Write documents.summary — truncate to 1000 chars before write (strict SQL mode 22001 guard).
     * 写入 documents.summary：写入前截断到 1000 字符（防 STRICT_TRANS_TABLES 超长抛 22001）。
     *
     * 纯 update，不通过 fillable——和 SyncDocumentFromTaskAction 保持一致。
     * 不碰 documents.status——摘要生成是 best-effort 后处理，成功与否不影响主链路状态。
     */
    private function writeDocumentSummary(int $documentId, string $summary): void
    {
        $truncated = mb_substr($summary, 0, 1000);
        DB::table('documents')
            ->where('id', $documentId)
            ->update([
                'summary'    => $truncated,
                'updated_at' => now(),
            ]);
    }

    /**
     * 单据状态与解析列同步——任务终态时调。
     * PARSING(2) 也走这里（CAS 成功后）。
     * retryable 回 QUEUED 不调——单据保持 PARSING 等重试。
     *
     * 注意：voucher_summary 绝不调此方法——它不碰 documents.status。
     */
    private function syncDocument(AiTask $task, int $status, array $payload = [], string $msg = ''): void
    {
        if (! $task->document_id) {
            return;
        }

        // OCR success only: stamp provenance + integrity checks, mirroring the XML/OFD contract.
        // 仅 OCR 成功路径：注入溯源与勾稽，与 XML/OFD 契约一致，前端无需改动即可读取。
        if ($status === Document::STATUS_SUCCESS && $task->type === 'ocr_extract') {
            $payload['_source'] = 'ocr';
            $payload['_parser_version'] = (string) $task->prompt_version;

            $class = InvoiceNoFormat::classify((string) ($payload['invoice_no'] ?? ''));
            $payload['_invoice_no_is_canonical'] = $class === 'canonical';

            $checks = InvoicePayloadBuilder::integrityChecks($payload);
            if ($checks !== []) {
                $payload['_checks'] = $checks;
            }
        }

        $this->docSync->execute(
            (int) $task->document_id,
            $status,
            $payload,
            $msg,
            // SUCCESS 时传入 task id 作为 parse_task_id
            $status === Document::STATUS_SUCCESS ? (int) $task->id : null,
        );
    }

    /**
     * Write usage record after successful provider call.
     * request_id collision → retry with suffix -r{N}.
     */
    private function writeUsage(
        AiTask $task,
        AiResult $result,
        float $unitIn,
        float $unitOut,
        string $costAmount,
    ): bool {
        try {
            $this->usageAction->execute([
                'tenant_id'        => $task->tenant_id,
                'ai_task_id'       => $task->id,
                'tenant_member_id' => $task->requested_by,
                'provider'         => $task->provider,
                'model'            => $task->model,
                'task_type'        => $task->type,
                'input_tokens'     => $result->inputTokens,
                'output_tokens'    => $result->outputTokens,
                // v12: 缓存命中/未命中/推理 token 落库——fake / 不支持缓存的 provider 默认 0
                'input_cache_hit_tokens'  => $result->cacheHitTokens,
                'input_cache_miss_tokens' => $result->cacheMissTokens,
                'reasoning_tokens'        => $result->reasoningTokens,
                'occurred_at'      => now(),
                'billing_period'   => now()->format('Y-m'),
                'request_id'       => $result->requestId ?? "ai-task-{$task->id}",
                // 先写 0：客户计费资格未知（终态未定）；所有成本流水无论成功失败都保留在表里。
                // SUCCESS 收尾时单独置 1；失败/超时/取消路径保持 0 —— 失败调用不计入客户账。
                'is_billable'      => false,
                // 落库单位是元/千 token（= config 的元/百万 / 1000）。
                // 对账时和 config 原价差 1000 倍，属于预期，不要误判成计费错误。
                'unit_price_input'  => $unitIn,
                'unit_price_output' => $unitOut,
                'cost_amount'      => $costAmount,
            ]);
            return true;
        } catch (QueryException $e) {
            // 唯一键冲突 request_id → retry once with suffix
            if (($e->errorInfo[1] ?? null) === 23000) {
                try {
                    $this->usageAction->execute([
                        'tenant_id'        => $task->tenant_id,
                        'ai_task_id'       => $task->id,
                        'tenant_member_id' => $task->requested_by,
                        'provider'         => $task->provider,
                        'model'            => $task->model,
                        'task_type'        => $task->type,
                        'input_tokens'     => $result->inputTokens,
                        'output_tokens'    => $result->outputTokens,
                        // v12: 重试分支同样落库缓存/推理 token
                        'input_cache_hit_tokens'  => $result->cacheHitTokens,
                        'input_cache_miss_tokens' => $result->cacheMissTokens,
                        'reasoning_tokens'        => $result->reasoningTokens,
                        'occurred_at'      => now(),
                        'billing_period'   => now()->format('Y-m'),
                        'request_id'       => "ai-task-{$task->id}-r" . ((int) $task->retry_count),
                        'is_billable'      => false,
                        'unit_price_input'  => $unitIn,
                        'unit_price_output' => $unitOut,
                        'cost_amount'      => $costAmount,
                    ]);
                    return true;
                } catch (\Throwable) {
                    return false;
                }
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    // ────────────────────────────────────────────────────────────
    //  cancel
    // ────────────────────────────────────────────────────────────

    /**
     * Cancel a QUEUED task. RUNNING or terminal → 409 + AI_TASK_INVALID_STATE.
     */
    public function cancel(int $taskId, TenantMember $actor): AiTask
    {
        $task = AiTask::query()->find($taskId);
        if (! $task instanceof AiTask) {
            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => ErrorCode::AI_TASK_NOT_FOUND, 'message' => 'AI task not found'],
                    404,
                )
            );
        }

        if ($task->isTerminal() || (int) $task->status === AiTask::STATUS_RUNNING) {
            throw new HttpResponseException(
                new JsonResponse(
                    ['code' => ErrorCode::AI_TASK_INVALID_STATE, 'message' => 'Task cannot be canceled from current state'],
                    409,
                )
            );
        }

        // Only QUEUED can transition to CANCELED
        $this->reload($task);
        $ok = $this->updateAction->execute(
            $taskId,
            AiTask::STATUS_QUEUED,
            AiTask::STATUS_CANCELED,
            ['finished_at' => now()]
        );
        if (! $ok) {
            throw new HttpResponseException(new JsonResponse(
                ['code' => ErrorCode::AI_TASK_INVALID_STATE, 'message' => 'Task state changed, cancel aborted'],
                409
            ));
        }
        $this->reload($task);

        return $task;
    }

    // ────────────────────────────────────────────────────────────
    //  helpers
    // ────────────────────────────────────────────────────────────

    /**
     * Refresh model from DB after potential CAS changes elsewhere.
     */
    private function reload(AiTask &$task): void
    {
        $fresh = AiTask::query()->find($task->id);
        if ($fresh instanceof AiTask) {
            $task = $fresh;
        }
    }

    private static function truncate(string $s, int $max = 255): string
    {
        return strlen($s) > $max ? substr($s, 0, $max) : $s;
    }

    /**
     * 合并 provider 基线 capabilities 与 model 级 capabilities（model 优先覆盖）。
     * 读取方式必须与 AbstractAiProvider::effectiveCapabilities 完全一致，
     * 两者不允许出现分歧；若日后要改，必须同步改两处。
     *
     * 安全读取：先取 provider 顶层数组 config("ai.models.{$provider}")，
     * 再用字面量键 [$model]['capabilities'] 访问——禁止用 dot notation 直接拼
     * config("ai.models.{$provider}.{$model}.capabilities")，因为 qwen3.5-ocr 这种
     * 含点的 model ID 会被 Laravel dot notation 当成层级分隔符导致断裂。
     */
    private static function taskCapabilities(string $provider, string $model): array
    {
        $providerCaps = (array) config("ai.providers.{$provider}.capabilities", []);

        // 安全读 model 级 capabilities：先拿 provider 顶层数组，再用字面量键取 model 段
        $providerModels = config("ai.models.{$provider}", []);
        $modelCfg = is_array($providerModels) ? ($providerModels[$model] ?? []) : [];
        $modelCaps = is_array($modelCfg) ? ($modelCfg['capabilities'] ?? []) : [];

        return array_merge($providerCaps, (array) $modelCaps);
    }
}
