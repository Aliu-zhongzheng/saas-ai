<?php

namespace App\Services\Actions\Usage;

use App\Services\Common\QuotaService;
use App\Services\Common\QuotaUsageQuery;
use App\Support\ErrorCode;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * EmitUsageSummaryAction — 用量统计面板 summary 数据聚合。
 *
 * 口径（必须与前端约定一致）：
 *   - calls            = 该周期内全部 usage_records 行数
 *   - input_tokens     = 全部行的 input_tokens 之和（含 is_billable=0）
 *   - output_tokens    = 全部行的 output_tokens 之和（含 is_billable=0）
 *   - total_tokens     = 全部行的 total_tokens 之和（含 is_billable=0）
 *   - billed_tokens    = is_billable=1 的 total_tokens 之和
 *   - cost             = is_billable=1 的 cost_amount 累加（decimal 累加，BC 精度）
 *   - non_billable_calls = is_billable=0 的行数
 *   - by_type          = 按 task_type 分组；pct = 该组 total_tokens / totals.total_tokens * 100，保留 1 位
 *   - by_member        = 按 tenant_member_id 分组，join users 取 member_name
 *   - quota.tokens_used 必须等于 totals.total_tokens（同一数据源，不二次查询）
 *
 * 硬性：
 *   - 时间边界用 whereBetween(occurred_at, [startOfDay, endOfDay])，避免 whereDate 索引失效
 *   - cost 一律 decimal 累加（DB::sum 返回字符串，用 bcadd），禁止 float 直加
 *   - cost 输出保留 4 位小数
 *   - pct 计算 total_tokens=0 时必须显式返回 0（不要除零）
 *   - 空数据时返回全 0 / []，绝不返回 null 或缺字段
 *   - 额度上限走 QuotaService（与 CheckKbTokenQuotaAction 同一数据源）
 *   - 时间口径统一以 occurred_at 为准；billing_period 仅用于展示与历史对账，本批不作为过滤条件。
 *   - 本 Action 只读：不写任何表
 */
final class EmitUsageSummaryAction
{
    public function __construct(
        private readonly QuotaService $quotaService,
        private readonly QuotaUsageQuery $usageQuery,
    ) {}

    /**
     * Execute summary aggregation.
     *
     * @param  int  $tenantId
     * @param  string|null  $period  YYYY-MM，null = 当月
     * @return array<string, mixed>
     * @throws HttpException  422 + 10001 — period 非法
     */
    public function execute(int $tenantId, ?string $period = null): array
    {
        // 1) period 规范化 —— 缺省当月；格式必须 YYYY-MM 且月份 01..12
        if ($period === null) {
            $period = now()->format('Y-m');
        }

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new HttpException(422, 'period must be YYYY-MM.', null, [], ErrorCode::PARAM_INVALID);
        }

        // 安全写法：explode + Carbon::createFromDate 避免 createFromFormat 静默吞错
        [$y, $m] = explode('-', $period);
        $start = Carbon::createFromDate((int) $y, (int) $m, 1)->startOfDay();
        $end   = Carbon::createFromDate((int) $y, (int) $m, 1)->endOfMonth()->endOfDay();

        // 2) 额度上限 —— 与 CheckKbTokenQuotaAction 完全同一数据源（QuotaService::limit）
        //    limit 返回 0 则面板显示 0 / 0%，不做任何补默认值
        $quotaLimit = $this->quotaService->limit($tenantId, QuotaService::RES_TOKENS);

        // 3) 基础聚合 —— 全部在一条查询里完成
        $base = DB::table('usage_records')
            ->where('tenant_id', $tenantId)
            ->whereBetween('occurred_at', [$start, $end])
            ->selectRaw('COUNT(*) as calls')
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens')
            ->selectRaw('COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->selectRaw('COALESCE(SUM(total_tokens), 0) as total_tokens')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_billable = 1 THEN total_tokens ELSE 0 END), 0) as billed_tokens')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_billable = 0 THEN 1 ELSE 0 END), 0) as non_billable_calls')
            ->selectRaw("COALESCE(SUM(CASE WHEN is_billable = 1 THEN cost_amount ELSE 0 END), 0) as cost_raw")
            // internal 口径：全部 cost（含 is_billable=0）——平台实际支付金额
            ->selectRaw("COALESCE(SUM(cost_amount), 0) as internal_cost_raw")
            ->first();

        $calls            = (int) ($base->calls ?? 0);
        $inputTokens      = (int) ($base->input_tokens ?? 0);
        $outputTokens     = (int) ($base->output_tokens ?? 0);
        $totalTokens      = (int) ($base->total_tokens ?? 0);
        $billedTokens     = (int) ($base->billed_tokens ?? 0);
        $nonBillableCalls = (int) ($base->non_billable_calls ?? 0);
        // DB::sum 返回 string（decimal），直接 bcadd 到 0 得到 BC 精度结果；
        // decimal(12,4) 最多 12 位有效数字，double 精度 15+ 位，此步转 float 无损；BC 累加用于避免 SUM 串的多次加法误差。
        $costStr = (string) ($base->cost_raw ?? '0');
        $cost    = (float) bcadd('0', $costStr, 4);

        // internal cost：全部行 cost 合计（含 is_billable=0）——平台实际支付
        $internalCostStr = (string) ($base->internal_cost_raw ?? '0');
        $internalCost    = (float) bcadd('0', $internalCostStr, 4);

        // 4) by_type —— 按 task_type 分组
        $typeRows = DB::table('usage_records')
            ->where('tenant_id', $tenantId)
            ->whereBetween('occurred_at', [$start, $end])
            ->selectRaw('task_type, COUNT(*) as calls, COALESCE(SUM(total_tokens), 0) as total_tokens, COALESCE(SUM(CASE WHEN is_billable = 1 THEN cost_amount ELSE 0 END), 0) as cost_raw')
            ->groupBy('task_type')
            ->get();

        $byType = [];
        foreach ($typeRows as $row) {
            $rowTokens = (int) $row->total_tokens;
            $pct = $totalTokens > 0
                ? round($rowTokens / $totalTokens * 100, 1)
                : 0.0;

            $byType[] = [
                'task_type'   => (string) $row->task_type,
                'calls'       => (int) $row->calls,
                'total_tokens'=> $rowTokens,
                'cost'        => (float) bcadd('0', (string) $row->cost_raw, 4),
                'pct'         => $pct,
            ];
        }

        // 5) by_member —— 按 tenant_member_id 分组，join users 拿 name
        $memberRows = DB::table('usage_records as ur')
            ->leftJoin('tenant_members as tm', 'tm.id', '=', 'ur.tenant_member_id')
            ->leftJoin('users as u', 'u.id', '=', 'tm.user_id')
            ->where('ur.tenant_id', $tenantId)
            ->whereBetween('ur.occurred_at', [$start, $end])
            ->selectRaw('ur.tenant_member_id as member_id, COALESCE(u.name, CONCAT(\'#\', ur.tenant_member_id)) as member_name')
            ->selectRaw('COUNT(*) as calls, COALESCE(SUM(ur.total_tokens), 0) as total_tokens, COALESCE(SUM(CASE WHEN ur.is_billable = 1 THEN ur.cost_amount ELSE 0 END), 0) as cost_raw')
            ->groupBy('ur.tenant_member_id', 'u.name')
            ->get();

        $byMember = [];
        foreach ($memberRows as $row) {
            $byMember[] = [
                'member_id'    => (int) $row->member_id,
                'member_name'  => (string) $row->member_name,
                'calls'        => (int) $row->calls,
                'total_tokens' => (int) $row->total_tokens,
                'cost'         => (float) bcadd('0', (string) $row->cost_raw, 4),
            ];
        }

        // 6) quota —— tokens_used 必须等于 totals.total_tokens（同一数据源）
        $tokensUsed  = $totalTokens;
        $tokensLeft  = max(0, $quotaLimit - $tokensUsed);
        $usedPct     = $quotaLimit > 0
            ? round($tokensUsed / $quotaLimit * 100, 2)
            : 0.0;

        // 7) billing —— 计费户数口径（与 quota.clients_used 不是同一指标）
        //    client_used = 在服客户（status=1 且未软删）
        //    client_limit = 套餐客户数上限（0 表示未设置/无上限）
        //    over_limit / over_count 仅在 client_limit > 0 时生效
        $clientUsed  = $this->usageQuery->billingClients($tenantId);
        $clientLimit = $this->quotaService->limit($tenantId, QuotaService::RES_CLIENTS);
        $overLimit   = $clientLimit > 0 && $clientUsed > $clientLimit;
        $overCount   = $overLimit ? $clientUsed - $clientLimit : 0;

        return [
            'period' => $period,
            'totals' => [
                'calls'              => $calls,
                'input_tokens'       => $inputTokens,
                'output_tokens'      => $outputTokens,
                'total_tokens'       => $totalTokens,
                'billed_tokens'      => $billedTokens,
                'cost'               => $cost,
                'non_billable_calls' => $nonBillableCalls,
            ],
            'by_type'   => $byType,
            'by_member' => $byMember,
            'quota'     => [
                'tokens_limit' => $quotaLimit,
                'tokens_used'  => $tokensUsed,
                'tokens_left'  => $tokensLeft,
                'used_pct'     => $usedPct,
            ],
            'billing' => [
                'client_used'  => $clientUsed,
                'client_limit' => $clientLimit,
                'over_limit'   => $overLimit,
                'over_count'   => $overCount,
            ],
            // internal：平台内部成本口径（含 is_billable=0 的失败调用）
            // 与 totals.cost（客户计费口径）区分——total.cost 只含 is_billable=1。
            'internal' => [
                'cost'  => $internalCost,
                'calls' => $calls,
            ],
        ];
    }
}
