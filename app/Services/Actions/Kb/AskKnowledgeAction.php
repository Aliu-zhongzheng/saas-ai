<?php

namespace App\Services\Actions\Kb;

use App\Services\Actions\Common\WriteAuditLogAction;
use App\Services\Orchestration\Ai\AiTaskService;
use App\Support\ErrorCode;
use App\Support\TokenEstimator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * AskKnowledgeAction — KB 问答主链路（核心）。
 *
 * 步骤：
 *   1) question 长度校验
 *   2) 关键词检索（limit 强制 clamp 1..5，不信任调用方）
 *   3) 无命中 → 不建 ai_task / 不调模型 / 不写 usage（零成本红线）
 *   4) 有命中 → 额度检查 → 幂等 create → run() → 并发满 429 → SUCCESS 后 citations 反查 → audit
 *   5) 任务已在 RUNNING → 429 + AI_CONCURRENCY_FULL，提示稍后重试
 *
 * 硬约束：
 *   - 禁止 documents 表 / clients 表 / risk_flags 表写入（KB 问答与单据解耦）
 *   - citations 只认 chunk_id 数字，文本一律服务端反查
 *   - 无答案 或 无有效引用 → 降级 no_evidence，绝不裸 answer 返回
 *   - 同步执行 + 429 兜底，不做异步轮询
 *   - audit 失败只记 warning 不抛异常，不打断问答主链路
 */
final class AskKnowledgeAction
{
    public function __construct(
        private readonly SearchKnowledgeAction $search,
        private readonly CheckKbTokenQuotaAction $quotaCheck,
        private readonly AiTaskService $aiTaskService,
        private readonly WriteAuditLogAction $audit,
    ) {}

    /**
     * Execute one KB query.
     *
     * @param  int  $tenantId
     * @param  int  $memberId
     * @param  int  $userId
     * @param  string  $question
     * @param  int|null  $clientId
     * @param  int  $limit  最大返回引用数（强制 clamp 1..5，不信任请求）
     * @return array<string, mixed>  { answer, citations, hit, reason, task_id, tokens, disclaimer }
     * @throws HttpResponseException  FormRequest 422 错误兜底
     * @throws HttpException(429)     额度超限 / 并发满 / 任务 RUNNING
     */
    public function execute(int $tenantId, int $memberId, int $userId, string $question, ?int $clientId = null, int $limit = 5): array
    {
        // limit 强制 clamp 1..5 —— 不信任请求层的 FormRequest
        $limit = max(1, min(5, $limit));

        // 1) question 长度校验
        $question = trim($question);
        if (mb_strlen($question, 'UTF-8') < 4 || mb_strlen($question, 'UTF-8') > 500) {
            throw new HttpException(422, 'question must be between 4 and 500 chars.', null, [], ErrorCode::PARAM_INVALID);
        }

        // 2) 关键词检索
        $hits = $this->search->execute($tenantId, $question, $clientId, $limit);

        // 3) 无命中 —— 零成本：不建任务 / 不调模型 / 不写 usage
        if ($hits === []) {
            $this->writeAudit($tenantId, $memberId, [
                'hit'            => false,
                'reason'         => 'no_match',
                'question_len'   => mb_strlen($question, 'UTF-8'),
                'client_id'      => $clientId,
                'chunk_count'    => 0,
                'cited_count'    => 0,
                'input_tokens'   => 0,
                'output_tokens'  => 0,
                'total_tokens'   => 0,
                'model_task_id'  => null,
            ]);

            return $this->buildNoMatchResponse();
        }

        // 4) 有命中
        // a) token 估算
        $estimatedInput = TokenEstimator::estimate($question);
        foreach ($hits as $h) {
            $estimatedInput += TokenEstimator::estimate($h['content_full'] ?? '');
        }
        $estimatedOutput = 400; // 约 300 中文字

        // b) 额度检查（前置，避免额度耗尽时仍创建任务占位）
        $this->quotaCheck->execute($tenantId, $estimatedInput, $estimatedOutput);

        // c) 组 snapshot（必须用 content_full，不能用截断版 content）
        $chunkList = [];
        foreach ($hits as $h) {
            $chunkList[] = [
                'chunk_id' => (int) $h['chunk_id'],
                'title'    => $h['title'] ?? '',
                'content'  => $h['content_full'] ?? '',
            ];
        }

        $snapshot = [
            'question'  => $question,
            'client_id' => $clientId,
            'chunks'    => $chunkList,
        ];

        // d) 创建任务（create 内置 idempotency_key，分钟级去重）
        $idempotencyKey = 'kbq-' . hash('sha256', $tenantId . '|' . $question . '|' . ($clientId ?? 0) . '|' . now()->format('YmdHi'));

        $task = $this->aiTaskService->create($tenantId, [
            'type'             => \App\Models\AiTask::TYPE_KB_QUERY,
            'client_id'        => $clientId,
            'snapshot'         => $snapshot,
            'idempotency_key'  => $idempotencyKey,
        ], $memberId);

        // e) 同步执行
        $ret = $this->aiTaskService->run($task->id);

        // run() 返回 false = 并发闸门满，任务保持 QUEUED
        if ($ret === false) {
            $this->writeAudit($tenantId, $memberId, [
                'hit'           => false,
                'reason'        => 'concurrency_full',
                'question_len'  => mb_strlen($question, 'UTF-8'),
                'client_id'     => $clientId,
                'chunk_count'   => count($hits),
                'model_task_id' => (int) $task->id,
                'error_code'    => ErrorCode::AI_CONCURRENCY_FULL,
            ]);
            throw new HttpException(429, 'AI concurrency gate is full, please retry later.', null, [], ErrorCode::AI_CONCURRENCY_FULL);
        }

        // 刷新任务状态
        $task = $task->fresh();

        // run() 返回 true 但状态是 RUNNING（幂等命中了正在执行的任务）→ 不抛 500，改 429 + reason=running
        if ($task && (int) $task->status === \App\Models\AiTask::STATUS_RUNNING) {
            $this->writeAudit($tenantId, $memberId, [
                'hit'            => false,
                'reason'         => 'running',
                'question_len'   => mb_strlen($question, 'UTF-8'),
                'client_id'      => $clientId,
                'chunk_count'    => count($hits),
                'model_task_id'  => (int) $task->id,
                'task_status'    => (int) $task->status,
                'error_code'     => ErrorCode::AI_CONCURRENCY_FULL,
            ]);
            throw new HttpException(429, '该问题正在计算，请稍后重试。', null, [], ErrorCode::AI_CONCURRENCY_FULL);
        }

        // run() 返回 true 但状态非 SUCCESS → 任务失败
        if (! $task || (int) $task->status !== \App\Models\AiTask::STATUS_SUCCESS) {
            $this->writeAudit($tenantId, $memberId, [
                'hit'            => false,
                'reason'         => 'model_failed',
                'question_len'   => mb_strlen($question, 'UTF-8'),
                'client_id'      => $clientId,
                'chunk_count'    => count($hits),
                'model_task_id'  => $task ? (int) $task->id : null,
                'task_status'    => $task ? (int) $task->status : null,
                'error_code'     => $task ? (int) $task->error_code : null,
                'error_message'  => $task ? $task->error_message : 'task missing after run',
            ]);

            // 把 task 状态透出给前端（便于排查）
            $statusName = match ((int) $task->status) {
                \App\Models\AiTask::STATUS_FAILED  => 'FAILED',
                \App\Models\AiTask::STATUS_TIMEOUT => 'TIMEOUT',
                default                             => 'UNKNOWN',
            };
            $msg = sprintf(
                'AI task failed (status=%s, code=%d): %s',
                $statusName,
                (int) $task->error_code,
                (string) ($task->error_message ?? ''),
            );
            throw new HttpException(500, $msg, null, [], ErrorCode::AI_PROVIDER_ERROR);
        }

        // f) 清洗模型输出（关键段——防止伪造引用）
        $payload = is_array($task->output_payload) ? $task->output_payload : [];
        $allowed = array_column($hits, 'chunk_id'); // 只有本次检索结果里的 id 才合法

        $answer = is_string($payload['answer'] ?? null) ? trim($payload['answer']) : null;
        $rawCites = is_array($payload['citations'] ?? null) ? $payload['citations'] : [];

        // 只接受 int / 数字串 chunk_id，且必须在 allowed 里
        $validIds = [];
        foreach ($rawCites as $c) {
            $id = null;
            if (is_int($c)) {
                $id = $c;
            } elseif (is_string($c) && ctype_digit($c)) {
                $id = (int) $c;
            }
            if ($id !== null
                && in_array($id, $allowed, true)
                && ! in_array($id, $validIds, true)
            ) {
                $validIds[] = $id;
            }
        }

        $validIds = array_slice($validIds, 0, 5);

        // 无答案 或 无有效引用 → 一律降级为 no_evidence
        if ($answer === null || $answer === '' || $validIds === []) {
            $this->writeAudit($tenantId, $memberId, [
                'hit'            => false,
                'reason'         => 'no_evidence',
                'question_len'   => mb_strlen($question, 'UTF-8'),
                'client_id'      => $clientId,
                'chunk_count'    => count($hits),
                'cited_count'    => 0,
                'input_tokens'   => (int) $task->input_tokens,
                'output_tokens'  => (int) $task->output_tokens,
                'total_tokens'   => (int) $task->total_tokens,
                'model_task_id'  => (int) $task->id,
            ]);

            return array_merge($this->buildNoEvidenceResponse($task), [
                'task_id' => (int) $task->id,
            ]);
        }

        // citations 内容一律从 DB 反查，不信任模型返回的任何文本
        $citeMap = [];
        foreach ($hits as $h) {
            $citeMap[(int) $h['chunk_id']] = $h;
        }

        $citeRows = [];
        foreach ($validIds as $cid) {
            $hit = $citeMap[$cid] ?? null;
            if ($hit === null) continue;
            // content 截断到 300 字（供前端展示片段来源）
            $contentSnippet = mb_strlen($hit['content_full'], 'UTF-8') > 300
                ? mb_substr($hit['content_full'], 0, 300, 'UTF-8') . '...'
                : $hit['content_full'];

            $citeRows[] = [
                'chunk_id'         => (int) $cid,
                'kb_document_id'   => (int) $hit['kb_document_id'],
                'title'            => $hit['title'] ?? '',
                'content'          => $contentSnippet,
                'score'            => (int) ($hit['score'] ?? 0),
            ];
        }

        // g) audit（hit=true 路径）
        $this->writeAudit($tenantId, $memberId, [
            'hit'            => true,
            'question_len'   => mb_strlen($question, 'UTF-8'),
            'chunk_count'    => count($hits),
            'cited_count'    => count($citeRows),
            'input_tokens'   => (int) $task->input_tokens,
            'output_tokens'  => (int) $task->output_tokens,
            'total_tokens'   => (int) $task->total_tokens,
            'model_task_id'  => (int) $task->id,
        ]);

        // h) 返回
        return [
            'answer'     => $answer,
            'citations'  => $citeRows,
            'hit'        => true,
            'reason'     => null,
            'task_id'    => (int) $task->id,
            'tokens'     => [
                'input'  => (int) $task->input_tokens,
                'output' => (int) $task->output_tokens,
                'total'  => (int) $task->total_tokens,
            ],
            'disclaimer' => self::DISCLAIMER,
        ];
    }

    // ────────────────────────────────────────────────────────────
    //  内部工具
    // ────────────────────────────────────────────────────────────

    /**
     * 所有返回路径必须带此 disclaimer —— 财税责任边界。
     */
    private const DISCLAIMER = '本回答由 AI 基于知识库片段生成，仅供会计人工复核参考，不构成财税建议。';

    /**
     * 无命中（no_match）—— 零成本路径：不建任务、不调模型、不写 usage。
     */
    private function buildNoMatchResponse(): array
    {
        return [
            'answer'     => null,
            'citations'  => [],
            'hit'        => false,
            'reason'     => 'no_match',
            'task_id'    => null,
            'tokens'     => ['input' => 0, 'output' => 0, 'total' => 0],
            'disclaimer' => self::DISCLAIMER,
        ];
    }

    /**
     * 无依据（no_evidence）—— AI 调了但 answer 为空或 citations 无效。
     * task_id 必须返回（前端需要知道这次尝试花了多少钱）。
     */
    private function buildNoEvidenceResponse(\App\Models\AiTask $task): array
    {
        return [
            'answer'     => null,
            'citations'  => [],
            'hit'        => false,
            'reason'     => 'no_evidence',
            'task_id'    => (int) $task->id,
            'tokens'     => [
                'input'  => (int) $task->input_tokens,
                'output' => (int) $task->output_tokens,
                'total'  => (int) $task->total_tokens,
            ],
            'disclaimer' => self::DISCLAIMER,
        ];
    }

    /**
     * 写 audit_log —— 每次 query 必写（hit=true/false 都写）。
     *
     * 审计失败只记 Log::warning 不向上抛异常 —— best-effort，绝不打断问答主链路。
     * 同时在 payload 里加 audit_write_failed 计数，供事后定位审计风暴。
     *
     * @param  array<string, mixed>  $payload  结构化 payload，后续人工审计用
     */
    private function writeAudit(int $tenantId, int $memberId, array $payload): void
    {
        try {
            $this->audit->execute([
                'tenant_id'   => $tenantId,
                'member_id'   => $memberId,
                'action'      => 'kb_query',
                'payload'     => $payload,
                'request_id'  => request()->header('X-Request-Id') ?: null,
            ]);
        } catch (\Throwable $e) {
            // Audit failure must never break the KB query — best-effort only.
            $payload['audit_write_failed'] = 1;
            Log::warning('kb_audit_write_failed', [
                'tenant_id' => $tenantId,
                'member_id' => $memberId,
                'reason'    => $e::class . ':' . $e->getMessage(),
                'payload'   => $payload,
            ]);
        }
    }
}
