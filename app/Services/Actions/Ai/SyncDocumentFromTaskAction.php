<?php

namespace App\Services\Actions\Ai;

use App\Models\Document;
use App\Support\ErrorCode;
use App\Support\InvoiceNoFormat;
use App\Support\ParseFailureText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 单据状态与解析列同步——由 AiTaskService / Job::failed / reap 调用。
 *
 * 条件更新：where id + whereIn status [1,2]（防覆盖已复核 5）。
 * targetStatus=3（SUCCESS）写解析列，targetStatus=4/2 只写状态和 error_message。
 *
 * 不通过 Document 模型 fillable——用条件 update 直接写，避免解析列被用户输入填充。
 *
 * 发票性闸门（改动 3 + 4）：
 *   SUCCESS 分支写库前插入 InvoiceNoFormat::classify() 闸门：
 *     'invalid'  → 改写为 FAILED + 保留 extracted_data/invoice_no 原值（偏离常规 FAILED 不写解析列的行为，
 *                  显式注释：此处必须保留，否则无法排查非发票 OCR 结果）
 *     'near_miss'→ 正常 SUCCESS + 插 risk_flag (source=2, rule_code=INVOICE_NO_SUSPECT)
 *     'canonical'/'normalised' → 正常 SUCCESS
 *   SUCCESS 追加软标记：counterparty 非空且不含中文 → risk_flag (source=2, rule_code=NON_CN_COUNTERPARTY)
 */
final class SyncDocumentFromTaskAction
{
    /**
     * @param  array<string, mixed>  $payload  模型返回的 JSON payload（已 decode）
     * @return bool  是否真的更新了（update 影响行数 > 0）
     */
    public function execute(int $documentId, int $targetStatus, array $payload = [], string $errorMessage = '', ?int $parseTaskId = null): bool
    {
        // 先查 document 基础信息（tenant_id / client_id）—— risk_flags 写入需要，
        // DB::table() 绕过 Eloquent 所以不受 BelongsToTenant scope 影响。
        $docRow = DB::table('documents')->where('id', $documentId)->first();
        $tenantId = $docRow ? (int) ($docRow->tenant_id ?? 0) : 0;
        $clientId = $docRow ? (int) ($docRow->client_id ?? 0) : 0;

        // ── 发票性闸门：仅对 SUCCESS 路径生效 ──
        // 设计原则：闸门必须在任何 DB 更新之前执行，避免事后回滚的复杂性。
        // 闸门不看 payload['confidence']——境外小票 OCR 也能给出 0.90+ confidence。
        $forcedFailed = false;   // 是否被闸门强制改写为 FAILED
        $forcedFailedMsg = '';   // 闸门生成的 error_message
        $additionalFlags = [];   // 闸门 + 软标记产生的 risk_flag 待写入列表

        if ($targetStatus === Document::STATUS_SUCCESS) {
            $rawInvoiceNo = (string) ($payload['invoice_no'] ?? '');
            $cls = InvoiceNoFormat::classify($rawInvoiceNo);

            if ($cls === 'invalid') {
                // ── 闸门阻断：非发票信号 ──
                // 显式偏离：常规 FAILED 分支不写解析列，但此处必须保留 extracted_data 与 invoice_no 原值，
                // 否则用户在前端看到 FAILED 状态后无法排查"AI 到底识别出了什么"——这是唯一的排查入口。
                //
                // 重要：invalid 是硬拦截，意味着"这根本不是发票"——清空 $additionalFlags，
                // 即使 counterparty 也不含中文，也不追加 NON_CN_COUNTERPARTY 软标记，避免噪声。
                $forcedFailed = true;
                $additionalFlags = [];
                $displayNo = $rawInvoiceNo !== '' ? $rawInvoiceNo : '(空)';
                // 文案集中在 ParseFailureText，避免闸门与前端提示各写一份（RISK-011）
                $forcedFailedMsg = ParseFailureText::missingInvoiceNo($displayNo);
            } elseif ($cls === 'near_miss') {
                // ── 软标记：票号位数异常 ──
                $additionalFlags[] = [
                    'rule_code'       => 'INVOICE_NO_SUSPECT',
                    'severity'        => 2,
                    'matched_field'   => 'invoice_no',
                    'matched_content' => mb_substr($rawInvoiceNo, 0, 200),
                ];
            }

            // ── 追加软标记：对方单位名不含中文 ──
            // 只提示不阻断，不影响 status；境外发票或非发票票据（如英文抬头的境外小票）都会命中此标记。
            // 注意：invalid 硬拦截时（$forcedFailed=true）跳过此追加——已经判定不是发票，不需要额外软标记噪声。
            if (! $forcedFailed) {
                $counterparty = (string) ($payload['counterparty'] ?? '');
                if ($counterparty !== '' && preg_match('/\p{Han}/u', $counterparty) === 0) {
                    $additionalFlags[] = [
                        'rule_code'       => 'NON_CN_COUNTERPARTY',
                        'severity'        => 1,
                        'matched_field'   => 'counterparty',
                        'matched_content' => mb_substr($counterparty, 0, 200),
                    ];
                }
            }
        }

        // ── 构建 DB update 数组 ──
        $actualStatus = $forcedFailed ? Document::STATUS_FAILED : $targetStatus;
        $allowedFrom = [Document::STATUS_PENDING, Document::STATUS_PARSING];

        if ($actualStatus === Document::STATUS_SUCCESS) {
            // SUCCESS — 清洗解析列后写入
            $updates = [
                'status'       => Document::STATUS_SUCCESS,
                'error_message' => null, // 成功时清空
                'updated_at'   => now(),
            ];
            // parse_task_id 由调用方传入
            if ($parseTaskId !== null) {
                $updates['parse_task_id'] = $parseTaskId;
            }

            // invoice_date: 全量覆盖——先置 null，合法 Y-m-d 才写值，避免重解析旧值残留。
            $invoiceDate = $payload['invoice_date'] ?? null;
            $updates['invoice_date'] = null;
            if (is_string($invoiceDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $invoiceDate)) {
                $updates['invoice_date'] = $invoiceDate;

                // Period plausibility gate: flag dates far outside the accounting period.
                // 期间合理性闸门：偏离账期过远的开票日期打软标记，不阻断、不改 risk_level。
                $period = (string) ($docRow?->period ?? '');
                if (preg_match('/^\d{4}-\d{2}$/', $period)) {
                    $anchor = Carbon::createFromFormat('Y-m-d', $period . '-01');
                    $low    = $anchor->copy()->subMonthsNoOverflow(6)->startOfMonth();
                    $high   = $anchor->copy()->addMonthsNoOverflow(6)->endOfMonth();
                    $parsed = Carbon::createFromFormat('Y-m-d', $invoiceDate);

                    if ($parsed->lt($low) || $parsed->gt($high)) {
                        $additionalFlags[] = [
                            'rule_code'       => 'INVOICE_DATE_SUSPECT',
                            'severity'        => 2,
                            'matched_field'   => 'invoice_date',
                            'matched_content' => $invoiceDate,
                        ];
                    }
                }
            }

            // amount / tax_amount: 全量覆盖——is_numeric 写值，否则 null，避免重解析旧值残留。
            foreach (['amount', 'tax_amount'] as $col) {
                $val = $payload[$col] ?? null;
                $updates[$col] = is_numeric($val) ? $val : null;
            }

            // invoice_no / counterparty: 全量覆盖——payload 有就写值，没有则 null，避免重解析旧值残留。
            $updates['invoice_no']   = array_key_exists('invoice_no', $payload) ? $payload['invoice_no'] : null;
            $updates['counterparty'] = array_key_exists('counterparty', $payload) ? $payload['counterparty'] : null;

            // item_name: 全量覆盖——先置 null，非 null 才截断，避免重解析旧值残留。
            // item_name 来自 OCR 自由文本，写入前截断；严格模式下溢出会抛 22001 让整条更新失败。
            $itemName = $payload['item_name'] ?? null;
            $updates['item_name'] = $itemName !== null ? mb_substr((string) $itemName, 0, 255) : null;

            // tax_rate: decimal 列——从 "6%" 清洗到 6；非数值/无 % 号则尝试 is_numeric
            $rate = $payload['tax_rate'] ?? null;
            if (is_string($rate) && preg_match('/^([\d.]+)\s*%?$/', trim($rate), $m)) {
                $updates['tax_rate'] = (float) $m[1];
            } elseif (is_numeric($rate)) {
                $updates['tax_rate'] = (float) $rate;
            } else {
                $updates['tax_rate'] = null;
            }

            // extracted_data: 完整 payload 原样存
            $updates['extracted_data'] = $payload;

            // ocr_confidence: 取 payload['confidence']，非数值则 null
            $confidence = $payload['confidence'] ?? null;
            $updates['ocr_confidence'] = is_numeric($confidence) ? (float) $confidence : null;

            // parse_task_id 由调用方设置（execute 参数里没传 task_id，单独处理）
        } elseif ($forcedFailed) {
            // ── 闸门强制 FAILED：保留 extracted_data + invoice_no 原值 ──
            // 显式偏离常规 FAILED 分支——此处必须保留解析列（extracted_data + invoice_no），
            // 否则前端无法排查"AI 到底识别出了什么"。这是唯一的排查入口。
            $updates = [
                'status'       => Document::STATUS_FAILED,
                'error_message' => mb_substr($forcedFailedMsg, 0, 500),
                'updated_at'   => now(),
                'extracted_data' => $payload,
                'ocr_confidence' => is_numeric($payload['confidence'] ?? null) ? (float) $payload['confidence'] : null,
            ];
            // invoice_no 原值保留（如果有）
            if (array_key_exists('invoice_no', $payload)) {
                $updates['invoice_no'] = $payload['invoice_no'];
            }
            // parse_task_id 由调用方传入
            if ($parseTaskId !== null) {
                $updates['parse_task_id'] = $parseTaskId;
            }
        } else {
            // PARSING(2) / FAILED(4) / 其他 —— 只写状态 + error_message
            $updates = [
                'status'     => $actualStatus,
                'updated_at' => now(),
            ];
            if ($actualStatus === Document::STATUS_PARSING) {
                // 进解析态时清空上一轮的 error_message 和解析列（如果失败重新来）
                $updates['error_message'] = null;
            } else {
                // FAILED — 只写 error_message，不写解析列。
                // 对外文案必须脱敏：原始异常（cURL/HTTP/端点/类名）只留在 ai_tasks.error_message（RISK-008）。
                $updates['error_message'] = mb_substr(ParseFailureText::from($errorMessage), 0, 500);
            }
        }

        // ── 条件更新：必须是 PENDING / PARSING 才能被改写 ──
        $affected = DB::table('documents')
            ->where('id', $documentId)
            ->whereIn('status', $allowedFrom)
            ->update($updates);

        // ── 写入附加 risk_flags（near_miss + non_cn_counterparty）──
        // source=2 保护：EvaluateDocumentRiskAction 只删 source=1 status=1 的旧规则 flag，
        // source=2 不会被规则引擎清理，避免闸门 flag 被后续风险初筛覆盖。
        // risk_level 不受影响（RecomputeDocumentRiskAction 只看 source=1 的 severity）。
        if ($affected > 0 && $additionalFlags !== [] && $tenantId > 0) {
            foreach ($additionalFlags as $f) {
                DB::table('risk_flags')->insert([
                    'tenant_id'       => $tenantId,
                    'document_id'     => $documentId,
                    'client_id'       => $clientId,
                    'rule_id'         => null,   // 自定义 rule_code，无对应 risk_rule 记录
                    'rule_code'       => $f['rule_code'],
                    'severity'        => $f['severity'],
                    'source'          => 2,      // source=2 避免被规则引擎清理
                    'matched_field'   => $f['matched_field'],
                    'matched_content' => $f['matched_content'],
                    'status'          => 1,      // 待处理
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
            }
            // 同步增加 risk_flag_count（所有 source 的 flag 都应计入）
            DB::table('documents')
                ->where('id', $documentId)
                ->increment('risk_flag_count', count($additionalFlags));
        }

        return $affected > 0;
    }
}
