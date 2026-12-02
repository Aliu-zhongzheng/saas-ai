<?php

namespace App\Http\Controllers\Api\V1\Usage;

use App\Http\Controllers\Controller;
use App\Services\Actions\Usage\EmitUsageSummaryAction;
use App\Services\Actions\Usage\EmitUsageTrendAction;
use App\Services\Actions\Usage\EmitUsageTasksAction;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Batch 10 — 用量统计面板（只读后端 API）。
 *
 * 全部接口：perm:usage.view（owner/admin/accountant 有，reviewer/viewer 无）。
 * 纯只读：不写任何表、不写 usage_records、不写 audit_logs。
 *
 * GET /usage/summary — 月度汇总（可选 period=YYYY-MM）
 * GET /usage/trend    — 按天趋势（days ∈ 7/30/90）
 * GET /usage/tasks    — 用量明细分页
 */
final class UsageController extends Controller
{
    public function __construct(
        private readonly EmitUsageSummaryAction $summary,
        private readonly EmitUsageTrendAction  $trend,
        private readonly EmitUsageTasksAction  $tasks,
    ) {}

    /**
     * GET /usage/summary — 月度用量汇总。
     *
     * period=YYYY-MM 可选，缺省当月。
     */
    public function summary(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $period   = $request->input('period');
        $period   = $period !== null && $period !== '' ? (string) $period : null;

        return ApiResponse::success(
            $this->summary->execute($tenantId, $period),
            'ok',
            200,
        );
    }

    /**
     * GET /usage/trend — 用量趋势（按天聚合，补齐空缺日期）。
     *
     * days ∈ {7, 30, 90}，默认 30。
     */
    public function trend(Request $request): JsonResponse
    {
        $tenantId = (int) $request->attributes->get('tenant_id');
        $days     = (int) ($request->input('days', 30));

        return ApiResponse::success(
            $this->trend->execute($tenantId, $days),
            'ok',
            200,
        );
    }

    /**
     * GET /usage/tasks — 用量明细分页。
     *
     * per_page ≤ 100，task_type 必须是 AiTask::TYPES 成员。
     */
    public function tasks(Request $request): JsonResponse
    {
        $tenantId  = (int) $request->attributes->get('tenant_id');
        $page      = max(1, (int) ($request->input('page', 1)));
        $perPage   = (int) ($request->input('per_page', 20));
        $taskType  = $request->input('task_type') !== null ? (string) $request->input('task_type') : null;
        $statusRaw = $request->input('status');
        $status    = $statusRaw !== null ? (int) $statusRaw : null;

        return ApiResponse::success(
            $this->tasks->execute($tenantId, $page, $perPage, $taskType, $status),
            'ok',
            200,
        );
    }
}
