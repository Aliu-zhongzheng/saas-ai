<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * AI task lifecycle record.
 * AI 调用任务表：OCR 解析、凭证摘要、风险筛查、知识库问答的任务生命周期载体。
 *
 * Does NOT use BelongsToTenant — this table is heavily read/written from queue
 * jobs that have no HTTP context. All queries MUST explicitly carry tenant_id.
 * 不挂 BelongsToTenant——队列表无 HTTP 上下文，全局 scope 会"有时生效有时不生效"，
 * 所有查询一律显式带 tenant_id。
 */
class AiTask extends Model
{
    // ---------- Status constants ----------
    /** 排队中。 */
    public const STATUS_QUEUED = 1;
    /** 执行中。 */
    public const STATUS_RUNNING = 2;
    /** 成功。 */
    public const STATUS_SUCCESS = 3;
    /** 失败。 */
    public const STATUS_FAILED = 4;
    /** 超时。 */
    public const STATUS_TIMEOUT = 5;
    /** 已取消。 */
    public const STATUS_CANCELED = 6;

    /** @var array<int, int> 终态集合——不可再迁移。 */
    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
        self::STATUS_TIMEOUT,
        self::STATUS_CANCELED,
    ];

    /** @var array<int, int> 终态集合——3/4/5/6。 */
    public const TERMINAL_STATUSES = [
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
        self::STATUS_TIMEOUT,
        self::STATUS_CANCELED,
    ];

    // ---------- Task type constants ----------
    public const TYPE_OCR_EXTRACT = 'ocr_extract';
    public const TYPE_VOUCHER_SUMMARY = 'voucher_summary';
    public const TYPE_RISK_CHECK = 'risk_check';
    public const TYPE_KB_QUERY = 'kb_query';
    public const TYPE_KB_EMBEDDING = 'kb_embedding';

    /** @var array<int, string> */
    public const TYPES = [
        self::TYPE_OCR_EXTRACT,
        self::TYPE_VOUCHER_SUMMARY,
        self::TYPE_RISK_CHECK,
        self::TYPE_KB_QUERY,
        self::TYPE_KB_EMBEDDING,
    ];

    // ---------- Provider constants ----------
    public const PROVIDER_DEEPSEEK = 'deepseek';
    public const PROVIDER_ALIYUN_OCR = 'aliyun_ocr';
    public const PROVIDER_FAKE = 'fake';

    /**
     * Mass assignable columns — covers every business column except auto-increment id.
     * 可批量赋值列清单。
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'client_id',
        'document_id',
        'type',
        'provider',
        'model',
        'status',
        'priority',
        'prompt_version',
        'input_snapshot',
        'output_payload',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'cost_amount',
        'latency_ms',
        'retry_count',
        'error_code',
        'error_message',
        'idempotency_key',
        'requested_by',
        'queued_at',
        'started_at',
        'finished_at',
    ];

    /**
     * Attribute type casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'input_snapshot' => 'array',
            'output_payload' => 'array',
            'status'         => 'integer',
            'priority'       => 'integer',
            'retry_count'    => 'integer',
            'input_tokens'   => 'integer',
            'output_tokens'  => 'integer',
            'total_tokens'   => 'integer',
            'latency_ms'     => 'integer',
            'cost_amount'    => 'decimal:4',
            'queued_at'      => 'datetime',
            'started_at'     => 'datetime',
            'finished_at'    => 'datetime',
        ];
    }

    /**
     * Is this task in a terminal state (no further state transitions allowed)?
     * 是否终态——终态任务不允许再迁移状态。
     */
    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    /**
     * BelongsTo Tenant (RESTRICT FK).
     */
    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * BelongsTo Client (SET NULL FK).
     */
    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /**
     * BelongsTo Document (SET NULL FK).
     */
    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id');
    }
}
