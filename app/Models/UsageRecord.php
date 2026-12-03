<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only AI usage fact record for billing reconciliation.
 * 模型用量流水记录：计费事实表，只追加不修改；租户账单与额度扣减的唯一数据源。
 *
 * Table design constraints (from migration):
 *   - No updated_at column — UPDATED_AT const set to null.
 *   - No SoftDeletes — corrections must be new rows, never edits.
 *   - ai_task_id has RESTRICT FK to ai_tasks — delete cascades blocked intentionally.
 *   - tenant_member_id has NO FK — member removal must not orphan historical usage rows.
 * 表结构约束（来自 migration 注释）：
 *   - 无 updated_at 列 — 设置 UPDATED_AT = null。
 *   - 无 SoftDeletes — 纠错必须追加新行，绝不修改已有行。
 *   - ai_task_id 有 RESTRICT 外键 — 防止删任务级联丢用量。
 *   - tenant_member_id 无外键 — 成员移除不能级联丢历史用量。
 *
 * Does NOT use BelongsToTenant: usage records may be written from background
 * jobs or billing daemons that have no request context — tenant_id is always
 * provided explicitly by the caller (RecordUsageAction).
 * 不挂 BelongsToTenant：后台计费任务无 request context，tenant_id 必须由调用方显式传入。
 */
class UsageRecord extends Model
{
    // Append-only fact table — no updates ever.
    // 只追加事实表：禁止更新，const UPDATED_AT = null 让 Eloquent 不写这列。
    public const UPDATED_AT = null;

    /**
     * The attributes that are mass assignable (every column except auto-increment id).
     * 可批量赋值列清单：除自增 id 外的全部列。
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'ai_task_id',
        'tenant_member_id',
        'provider',
        'model',
        'task_type',
        'input_tokens',
        'output_tokens',
        'input_cache_hit_tokens',   // 新增：Prompt 缓存命中 token
        'input_cache_miss_tokens',  // 新增：Prompt 缓存未命中 token
        'reasoning_tokens',         // 新增：推理阶段 token
        'total_tokens',
        'unit_price_input',
        'unit_price_output',
        'cost_amount',
        'request_id',
        'is_billable',
        'billing_period',
        'occurred_at',
    ];

    /**
     * Attribute type casts.
     * 字段类型转换：datetime / integer / decimal / boolean。
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'created_at'  => 'datetime',
            'input_tokens'  => 'integer',
            'output_tokens' => 'integer',
            'input_cache_hit_tokens'  => 'integer',
            'input_cache_miss_tokens' => 'integer',
            'reasoning_tokens'        => 'integer',
            'total_tokens'  => 'integer',
            'unit_price_input'  => 'decimal:6',
            'unit_price_output' => 'decimal:6',
            'cost_amount'       => 'decimal:4',
            'is_billable'       => 'boolean',
        ];
    }

    /**
     * The owning tenant (RESTRICT FK).
     * 所属租户：tenant_id 外键 RESTRICT，删租户前必须先清理用量。
     */
    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * The originating AI task (RESTRICT FK — historical evidence, never cascade-deleted).
     * 关联 AI 任务：ai_task_id 外键 RESTRICT，历史计费证据不级联删除。
     */
    public function aiTask()
    {
        return $this->belongsTo(AiTask::class, 'ai_task_id');
    }
}
