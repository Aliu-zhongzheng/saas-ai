<?php

namespace App\Support;

/**
 * Shared pure helpers for invoice field payload construction.
 * 发票字段 payload 构造的共用纯函数 —— integrity checks + payload 组装。
 *
 * 抽取动机：ParseInvoiceXmlAction 和 ParseInvoiceOfdAction 都需要
 * "字段勾稽校验 + 统一 payload 格式"，两者逻辑必须严格一致。
 * 这两个方法都是纯函数（不碰 DB / 文件 / Laravel 容器），
 * 因此可以安全抽取成静态方法，零风险。
 *
 * 规则约束（两个解析器必须同时遵守）：
 *   - counterparty 恒等于 seller_name（销售方/开票方）—— 与 config/ai.php OCR 提示词口径一致，
 *     绝不能写成 buyer_name。这是上批刚修复的口径，严禁回退。
 *   - _source 由调用方传入（'xml' / 'ofd'）—— 不在这里硬编码。
 *   - integrityChecks 返回值结构必须被 SyncDocumentFromTask / 风险评估依赖，
 *     修改必须同步检查下游消费者。
 */
final class InvoicePayloadBuilder
{
    /**
     * Integrity checks — returns a diagnostics array (empty if all good).
     * Currently: amount + tax_amount ≈ total_with_tax within 0.01.
     * Only writes diagnostics — NEVER blocks parsing on failure.
     *
     * 勾稽校验：amount + tax_amount ≈ total_with_tax（容差 0.01）。
     * 只写诊断，不阻断解析——不同票种/差额征税会出现偏差。
     *
     * @param  array<string, mixed>  $fields  normalized field map
     * @return array<int, array<string, mixed>>
     */
    public static function integrityChecks(array $fields): array
    {
        $checks = [];

        $amount     = $fields['amount']         ?? null;
        $taxAmount  = $fields['tax_amount']     ?? null;
        $totalWith  = $fields['total_with_tax'] ?? null;

        if ($amount !== null && $taxAmount !== null && $totalWith !== null) {
            $sum = (float) $amount + (float) $taxAmount;
            $delta = abs($sum - (float) $totalWith);
            $pass = $delta <= 0.01;
            $checks[] = [
                'rule'    => 'amount_tax_total_match',
                'pass'    => $pass,
                'amount'  => (float) $amount,
                'tax'     => (float) $taxAmount,
                'sum'     => round($sum, 2),
                'total'   => (float) $totalWith,
                'delta'   => round($delta, 4),
                'message' => $pass
                    ? 'amount + tax_amount ≈ total_with_tax 勾稽通过'
                    : sprintf('amount + tax_amount - total_with_tax = %.4f（> 0.01 容差）', $delta),
            ];
        }

        return $checks;
    }

    /**
     * Build the unified payload array consumed by SyncDocumentFromTaskAction.
     * 构造被 SyncDocumentFromTaskAction 消费的统一 payload 数组。
     *
     * @param  array<string, mixed>  $fields    normalized field map from extractor
     * @param  string  $rawHead     first 2000 chars of the source file (for diagnostics)
     * @param  string  $source      'xml' | 'ofd' — identifies which parser produced this
     * @param  array<string, mixed>  $extra     additional diagnostics to merge in (e.g. _via, _amount_derived)
     * @return array<string, mixed>
     */
    public static function buildPayload(array $fields, string $rawHead, string $source, array $extra = []): array
    {
        $invoiceNoIsCanonical = InvoiceNoFormat::isCanonical((string) ($fields['invoice_no'] ?? ''));
        $sellerName = $fields['seller_name'] ?? null;

        $payload = [
            'invoice_no'       => $fields['invoice_no'] ?? null,
            'invoice_date'     => $fields['invoice_date'] ?? null,
            'amount'           => $fields['amount'] ?? null,
            'tax_amount'       => $fields['tax_amount'] ?? null,
            // P0: counterparty = 销售方/开票方（与 config/ai.php OCR 提示词口径一致）
            // 之前误用 buyer_name，导致同一张票走 PDF 和 XML 路径得到相反的对方单位。
            'counterparty'     => $sellerName,
            'tax_rate'         => $fields['tax_rate'] ?? null,
            'item_name'        => $fields['item_name'] ?? null,
            '_source'          => $source,
            '_parser_version'  => $source === 'xml' ? 'xml-v1' : 'ofd-v1',
            '_raw_head'        => $rawHead,
            '_invoice_no_is_canonical' => $invoiceNoIsCanonical,
            '_seller_name'     => $sellerName,
            '_buyer_name'      => $fields['buyer_name'] ?? null,
            '_total_with_tax'  => $fields['total_with_tax'] ?? null,
        ];

        // Integrity checks — write diagnostics if any.
        $checks = self::integrityChecks($fields);
        if ($checks !== []) {
            $payload['_checks'] = $checks;
        }

        // Merge extra diagnostics (e.g. _via, _amount_derived) — never overwrite core keys.
        foreach ($extra as $k => $v) {
            if (! array_key_exists($k, $payload)) {
                $payload[$k] = $v;
            }
        }

        return $payload;
    }

    /**
     * Build the failure-path extracted_data blob for storeRawHeadOnFailure.
     * 构造失败路径的 extracted_data blob（供 Action 写入 documents.extracted_data 列）。
     *
     * @param  string  $source   'xml' | 'ofd'
     * @param  string  $rawHead  first 2000 chars of source (or file_path for missing file)
     * @param  string  $error    user-facing error message
     * @param  array<string, mixed>  $extra  additional diagnostics
     * @return array<string, mixed>
     */
    public static function buildFailureBlob(string $source, string $rawHead, string $error, array $extra = []): array
    {
        return [
            '_source'        => $source,
            '_parser_version' => $source === 'xml' ? 'xml-v1' : 'ofd-v1',
            '_raw_head'      => $rawHead,
            '_error'         => $error,
        ] + $extra;
    }

    private function __construct() {}
}
