<?php

namespace App\Services\Actions\Usage;

use App\Models\UsageRecord;
use InvalidArgumentException;

/**
 * Append a single usage record for an AI billing event.
 * 追加单条 AI 计费流水记录：纯写入 Action，由未来的 AI 任务完成回调或计费编排层调用。
 *
 * 本 Action 属于 Actions/Usage/，不挂 BelongsToTenant（UsageRecord 也不挂）——
 * tenant_id 必须由调用方显式传入（后台任务、计费守护进程可能无 request context）。
 *
 * Validation responsibilities (NOT the caller's job):
 *   - ai_task_id is REQUIRED — NOT NULL + RESTRICT FK on the table.
 *   - billing_period must match occurred_at's YYYY-MM — guards against period drift.
 *   - total_tokens auto-computed from input + output when omitted.
 * 校验职责：
 *   - ai_task_id 必填（表结构 NOT NULL + RESTRICT 外键）。
 *   - billing_period 必须与 occurred_at 的 Y-m 一致——防止账期漂移。
 *   - total_tokens 未传时自动从 input + output 计算。
 *
 * @no-transactions 本 Action 不开启事务，保持事务无关。
 */
final class RecordUsageAction
{
    /**
     * Create a usage record row with validation.
     * 创建用量记录行：先校验账期一致性和必填字段，再写入。
     *
     * @param  array<string, mixed>  $payload  Keys must include: tenant_id, ai_task_id, occurred_at, billing_period
     *                                          (matching occurred_at), provider, model, task_type,
     *                                          input_tokens, output_tokens. Optional: total_tokens (auto if omitted),
     *                                          unit_price_input, unit_price_output, cost_amount, request_id,
     *                                          is_billable, tenant_member_id.
     * @return UsageRecord
     * @throws InvalidArgumentException  Missing ai_task_id or billing_period/occurred_at mismatch.
     */
    public function execute(array $payload): UsageRecord
    {
        // 1) ai_task_id is required — NOT NULL + RESTRICT FK on usage_records.
        // ai_task_id 必填：表结构 NOT NULL + 外键 RESTRICT，缺失时无法安全落库。
        if (empty($payload['ai_task_id'])) {
            throw new InvalidArgumentException(
                'ai_task_id is required for usage_records (NOT NULL + RESTRICT FK).'
            );
        }

        // 2) billing_period must match occurred_at's YYYY-MM — defends against period drift
        //    where occurred_at is set to this month but billing_period is left over from last.
        // billing_period 必须与 occurred_at 的 Y-m 一致——防止 occurred_at 在本月但账期写成上月的漂移。
        if (! empty($payload['occurred_at']) && ! empty($payload['billing_period'])) {
            $occurredPeriod = is_string($payload['occurred_at'])
                ? date('Y-m', strtotime($payload['occurred_at']))
                : (method_exists($payload['occurred_at'], 'format')
                    ? $payload['occurred_at']->format('Y-m')
                    : null);

            if ($occurredPeriod !== null && $occurredPeriod !== $payload['billing_period']) {
                throw new InvalidArgumentException(
                    sprintf(
                        "billing_period '%s' does not match occurred_at's YYYY-MM '%s'.",
                        $payload['billing_period'],
                        $occurredPeriod,
                    )
                );
            }
        }

        // 3) total_tokens auto-computed when omitted — caller may pass it or let us sum.
        // total_tokens 未传时从 input + output 自动累加——调用方可以显式传入或留空让我们算。
        if (! isset($payload['total_tokens'])) {
            $payload['total_tokens'] = (int) ($payload['input_tokens'] ?? 0)
                + (int) ($payload['output_tokens'] ?? 0);
        }

        return UsageRecord::create($payload);
    }
}
