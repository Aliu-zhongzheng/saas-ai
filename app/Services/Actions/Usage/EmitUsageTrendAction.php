<?php

namespace App\Services\Actions\Usage;

use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * EmitUsageTrendAction — 用量趋势面板（按天聚合，补齐空缺日期）。
 *
 * 核心要求：
 *   - 必须补齐空缺日期：days=30 就返回 30 个点，无数据的天给 0
 *     （前端图表要连续横轴，缺天会导致折线断开）
 *   - 顺序严格升序
 *   - 白名单 days ∈ {7, 30, 90}，不在白名单 → 422 + 10001
 *   - 日期边界用 whereBetween(occurred_at, [startOfDay, endOfDay])
 *     —— 不用 whereDate（避免索引失效）
 *   - 统计口径同 summary：
 *       total_tokens 全算（含 is_billable=0）
 *       cost 只算 is_billable=1
 *   - cost 用 bcadd decimal 累加，输出保留 4 位
 *   - 时间口径统一以 occurred_at 为准；billing_period 仅用于展示与历史对账，本批不作为过滤条件。
 *   - 只读：不写任何表
 */
final class EmitUsageTrendAction
{
    /** @var array<int, int> 允许的 days 白名单 */
    private const ALLOWED_DAYS = [7, 30, 90];

    /**
     * Execute trend aggregation.
     *
     * @param  int  $tenantId
     * @param  int  $days  必须是 7 / 30 / 90 之一
     * @return array<string, mixed>
     * @throws HttpException  422 + 10001 — days 不在白名单
     */
    public function execute(int $tenantId, int $days = 30): array
    {
        if (! in_array($days, self::ALLOWED_DAYS, true)) {
            throw new HttpException(422, 'days must be one of [7, 30, 90].', null, [], ErrorCode::PARAM_INVALID);
        }

        // 1) 时间边界 —— 今天 endOfDay 往前推 days-1 天（含今天）
        $endDate   = now()->copy()->endOfDay();
        $startDate = now()->copy()->subDays($days - 1)->startOfDay();

        // 2) 取 DB 聚合（按 DATE(occurred_at) 分组）
        $rows = DB::table('usage_records')
            ->where('tenant_id', $tenantId)
            ->whereBetween('occurred_at', [$startDate, $endDate])
            ->selectRaw('DATE(occurred_at) as day')
            ->selectRaw('COUNT(*) as calls')
            ->selectRaw('COALESCE(SUM(total_tokens), 0) as total_tokens')
            ->selectRaw("COALESCE(SUM(CASE WHEN is_billable = 1 THEN cost_amount ELSE 0 END), 0) as cost_raw")
            ->groupBy('day')
            ->orderBy('day', 'asc')
            ->get();

        // 3) 把 DB 结果塞进 date-indexed map
        $map = [];
        foreach ($rows as $row) {
            $dateStr = (string) $row->day; // '2026-11-30'
            $map[$dateStr] = [
                'calls'        => (int) $row->calls,
                'total_tokens' => (int) $row->total_tokens,
                'cost'         => (float) bcadd('0', (string) $row->cost_raw, 4),
            ];
        }

        // 4) 逐天补齐（关键：从 startDate 到 endDate 每天都生成一个点）
        $points = [];
        $cursor = $startDate->copy()->startOfDay();
        while ($cursor->lessThanOrEqualTo($endDate)) {
            $dateStr = $cursor->format('Y-m-d');
            $pts = $map[$dateStr] ?? null;

            $points[] = [
                'date'         => $dateStr,
                'calls'        => $pts['calls']        ?? 0,
                'total_tokens' => $pts['total_tokens'] ?? 0,
                'cost'         => $pts['cost']         ?? 0.0,
            ];

            $cursor->addDay();
        }

        return [
            'days'        => $days,
            'granularity' => 'day',
            'points'      => $points,
        ];
    }
}
