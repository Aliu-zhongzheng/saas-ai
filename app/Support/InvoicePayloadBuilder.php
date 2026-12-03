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
     * Normalize invoice_date to a plain Y-m-d string — no time, no timezone conversion.
     * 将 AI / 提取器返回的各种日期格式统一为 Y-m-d 字符串：不带时间、不做 UTC 换算。
     *
     * 设计原则（必须全部遵守，严禁绕过）：
     *   1) 绝不向调用方抛任何异常——OCR 输出五花八门（2013.08.02、abc、2013-13-45、02/08/2013），
     *      抛异常会让整条单据解析同步失败；全部失败一律返回 null，由 SyncDocumentFromTaskAction 兜底置 null。
     *   2) 严禁 Carbon::parse + format（宽松时区解析会引入偏移），
     *      只允许 Carbon::createFromFormat 严格匹配，且每个候选格式必须单独 try/catch。
     *   3) 所有正则命中的结果，输出前必须做日历合法性校验（checkdate）——
     *      像 "2013-13-45" 虽然格式匹配但不是合法日历，必须返回 null。
     *
     * 输入格式覆盖：
     *   - 已是 YYYY-MM-DD → 原样返回（但需过日历校验）
     *   - YYYY-MM-DD HH:MM:SS / ISO 8601（含 T/Z/时区）→ 截取前 10 位 + 校验
     *   - 中文 "YYYY年M月D日" / "YYYY年MM月DD日" → 正则抽取 + 校验
     *   - Y/m/d、Y.m.d（OCR 常见输出，兜底循环）
     *   - Carbon / DateTime 对象 → 用 format('Y-m-d') 后再走一次校验
     *   - 无法识别或校验失败 → 返回 null
     *
     * @param  mixed  $raw
     * @return string|null
     */
    public static function normalizeDate(mixed $raw): ?string
    {
        // ── 早退出：null / 空串 ──
        if ($raw === null || $raw === '') {
            return null;
        }

        // ── DateTime 对象：直接 format 再走日历校验（防止 Carbon 内部缓存了非法日期）──
        if ($raw instanceof \DateTimeInterface) {
            return self::isValidYmd($raw->format('Y-m-d')) ? $raw->format('Y-m-d') : null;
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        // ── 正则路径（先粗匹配再校验日历）──
        // 已是 YYYY-MM-DD（精确匹配）
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) && self::isValidYmd($str)) {
            return $str;
        }

        // YYYY-MM-DD HH:MM:SS 或带小数秒 → 截前 10 位
        if (preg_match('/^(\d{4}-\d{2}-\d{2})\b/', $str, $m) && self::isValidYmd($m[1])) {
            return $m[1];
        }

        // ISO 8601 含 T：2024-10-15T12:30:00 / 2024-10-15T12:30:00Z / 2024-10-15T12:30:00+08:00
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T/', $str, $m) && self::isValidYmd($m[1])) {
            return $m[1];
        }

        // 中文日期：2024年10月15日 / 2024年10月15号 / 2024年1月1日（允许单数字）
        if (preg_match('/(\d{4})年\s*(\d{1,2})月\s*(\d{1,2})[日号]/u', $str, $m)) {
            $candidate = sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
            if (self::isValidYmd($candidate)) {
                return $candidate;
            }
        }

        // ── Carbon::createFromFormat 兜底：逐个尝试，异常即跳过 ──
        // 注意：Carbon 默认严格模式，格式匹配但值非法（如 2013-13-45）时会抛
        // InvalidFormatException；每个候选格式独立 try/catch，绝不炸穿。
        $formats = ['Y/m/d', 'Y.m.d', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s'];
        foreach ($formats as $fmt) {
            try {
                $dt = \Illuminate\Support\Carbon::createFromFormat($fmt, $str);
            } catch (\Throwable) {
                // InvalidFormatException / TypeError 等任何异常都跳过这个格式
                continue;
            }
            if ($dt instanceof \DateTimeInterface) {
                $candidate = $dt->format('Y-m-d');
                if (self::isValidYmd($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Calendar validity check for a Y-m-d candidate.
     * Y-m-d 候选串的日历合法性校验——checkdate + 年份边界（1990 ~ 次年）。
     *
     * 注意：必须配合正则调用——如果传入的不是 Y-m-d 格式，直接返回 false。
     *
     * @param  string  $ymd
     * @return bool
     */
    private static function isValidYmd(string $ymd): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
            return false;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        // 年份边界：OCR 不可能输出 1800 或 3000 年的发票，
        // 下限 1990（国内增值税普票 1994 年起），上限次年（防止 OCR 多打一位）。
        $yearUpper = (int) date('Y') + 1;
        if ($y < 1990 || $y > $yearUpper) {
            return false;
        }

        // checkdate 处理闰年 / 月末边界（2 月 29 日只在闰年返回 true，30/31 日自动适配当月）
        return checkdate($mo, $d, $y);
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
            'invoice_date'     => self::normalizeDate($fields['invoice_date'] ?? null),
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
