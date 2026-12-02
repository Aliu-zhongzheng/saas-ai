<?php

namespace App\Services\Actions\Usage;

use App\Models\AiTask;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * EmitUsageTasksAction — 用量明细分页查询。
 *
 * 数据源：直接查 usage_records，join ai_tasks 取 status
 *   （usage_records 自身没有 status 字段，任务状态在 ai_tasks.status）。
 *
 * 硬性校验（不信任前端）：
 *   - per_page < 1 → 422 + 10001
 *   - per_page > 100 → 422 + 10001
 *   - task_type 非 null 但不在 AiTask::TYPES 里 → 422 + 10001（不静默忽略）
 *
 * 返回契约：
 *   - items: [{ id, task_type, status, input_tokens, output_tokens, total_tokens,
 *               cost, is_billable, occurred_at }]
 *   - page, per_page, total, last_page
 *   - occurred_at → ISO 8601 字符串
 *   - 只读：不写任何表
 */
final class EmitUsageTasksAction
{
    /**
     * Execute paginated usage records query.
     *
     * @param  int  $tenantId
     * @param  int  $page
     * @param  int  $perPage  ≤ 100
     * @param  string|null  $taskType  可选过滤，必须是 AiTask::TYPES 成员
     * @param  int|null  $status  可选过滤，来自 AiTask::STATUSES
     * @return array<string, mixed>
     * @throws HttpException  422 + 10001 — 参数非法
     */
    public function execute(int $tenantId, int $page = 1, int $perPage = 20, ?string $taskType = null, ?int $status = null): array
    {
        // 白名单校验 —— 不信任前端
        if ($perPage < 1 || $perPage > 100) {
            throw new HttpException(422, 'per_page must be between 1 and 100.', null, [], ErrorCode::PARAM_INVALID);
        }
        if ($page < 1) {
            $page = 1;
        }

        if ($taskType !== null && ! in_array($taskType, AiTask::TYPES, true)) {
            throw new HttpException(422, 'task_type is not a valid AI task type.', null, [], ErrorCode::PARAM_INVALID);
        }

        $query = DB::table('usage_records as ur')
            ->leftJoin('ai_tasks as at', 'at.id', '=', 'ur.ai_task_id')
            ->where('ur.tenant_id', $tenantId)
            ->orderByDesc('ur.occurred_at')
            ->orderByDesc('ur.id');

        if ($taskType !== null) {
            $query->where('ur.task_type', $taskType);
        }
        if ($status !== null) {
            $query->where('at.status', $status);
        }

        $total = $query->count();
        $lastPage = $total > 0 ? (int) ceil($total / $perPage) : 1;

        $itemsRaw = $query
            ->selectRaw('ur.id, ur.task_type, at.status')
            ->selectRaw('ur.input_tokens, ur.output_tokens, ur.total_tokens')
            ->selectRaw('ur.cost_amount as cost_raw, ur.is_billable, ur.occurred_at')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        $items = [];
        foreach ($itemsRaw as $row) {
            $occurredAt = $row->occurred_at;
            $occurredAtIso = $occurredAt
                ? (is_object($occurredAt) ? $occurredAt->toIso8601String() : (new \DateTimeImmutable($occurredAt))->format('c'))
                : null;

            $items[] = [
                'id'            => (int) $row->id,
                'task_type'     => (string) $row->task_type,
                'status'        => $row->status !== null ? (int) $row->status : null,
                'input_tokens'  => (int) $row->input_tokens,
                'output_tokens' => (int) $row->output_tokens,
                'total_tokens'  => (int) $row->total_tokens,
                'cost'          => (float) bcadd('0', (string) $row->cost_raw, 4),
                'is_billable'   => (bool) $row->is_billable,
                'occurred_at'   => $occurredAtIso,
            ];
        }

        return [
            'items'     => $items,
            'page'      => $page,
            'per_page'  => $perPage,
            'total'     => $total,
            'last_page' => $lastPage,
        ];
    }
}
