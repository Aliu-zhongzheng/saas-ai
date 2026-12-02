<?php

namespace App\Support;

/**
 * Invoice number format validator — single source of truth.
 * 发票号格式判定的唯一入口，本类判定必须与平台风险规则 INV_NO_FORMAT 的正则 pattern 保持一致。
 *
 * 当前 INV_NO_FORMAT pattern: ^(\d{8}|\d{20})$
 *   - 8 位或 20 位纯数字 = 合法
 *   - 任何其他格式        = 不可靠，查重应跳过（由 INV_NO_FORMAT sev=2 覆盖）
 *
 * Two-level semantics — 两个判定的区别：
 *   isValidNear($no)   —— "看起来像合法票号"：normalise 之后匹配 PATTERN。
 *                         用于风险提示层（格式近合法），对空白/全角数字容忍。
 *   isCanonical($no)   —— "可直接用于精确匹配"：原文本身不含空白、不含全角数字、且匹配 PATTERN。
 *                         用于查重层（where invoice_no = ?），避免因 collation 碰巧命中或空格导致漏判。
 */
final class InvoiceNoFormat
{
    /**
     * Pattern mirror — MUST stay in sync with risk_rules.match_value['pattern']
     * for rule code INV_NO_FORMAT (platform-level, tenant_id IS NULL).
     */
    private const PATTERN = '/^(\d{8}|\d{20})$/';

    /**
     * Validate a raw invoice_no string after minimal normalisation.
     * 判定：去首尾空白、去所有内嵌空白（半角/全角）、全角数字转半角之后，
     *       必须完全匹配 PATTERN。
     *
     * @param  string  $no  raw invoice_no (may contain spaces, full-width digits, letters...)
     */
    public static function isValidNear(string $no): bool
    {
        $normalised = self::normalise($no);

        return preg_match(self::PATTERN, $normalised) === 1;
    }

    /**
     * Validate that the raw string is already in canonical form —
     * no whitespace, no full-width digits, and matches PATTERN directly.
     * 判定：normalise($no) === $no 且 preg_match 原文命中 PATTERN。
     *       语义："可直接丢给 where('invoice_no', $raw) 做精确匹配"。
     *
     * 为什么单独设这个判定：
     *   utf8mb4_unicode_ci 把全角/半角数字视为相等，但把空格视为不相等——
     *   所以带空格的同号必然漏判，全角同号只是碰巧命中（换 collation 就退化）。
     *   查重闸门需要比 isValidNear 更严格的条件：原文本身就是规范形态，
     *   否则一律跳过查重，交给 INV_NO_FORMAT(sev=2) 提示人工核对。
     */
    public static function isCanonical(string $no): bool
    {
        // Already canonical? (no whitespace, no full-width digits)
        if (self::normalise($no) !== $no) {
            return false;
        }

        return preg_match(self::PATTERN, $no) === 1;
    }

    /**
     * Strip whitespace and convert full-width digits → half-width.
     * 去空白 + 全角数字转半角。
     */
    public static function normalise(string $raw): string
    {
        // Trim outer whitespace (both half-width and full-width).
        $s = trim($raw);
        $s = preg_replace('/[\s\x{3000}]+/u', '', $s); // strip all whitespace including full-width space U+3000

        // Full-width digits ０-９ → 0-9.
        $s = strtr($s, [
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4',
            '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
        ]);

        return $s;
    }

    /**
     * Four-tier classification for invoice_no strings — powers the "invoice gate"
     * in SyncDocumentFromTaskAction. 发票号四档分类——"发票性闸门"的唯一判定入口。
     *
     * Tiers (checked in order):
     *   'canonical'  — 原文本身不含空白/全角数字，且直接匹配 PATTERN (8 or 20 digits).
     *                  原文规范，可直接用于查重 where('invoice_no', $raw)。
     *   'normalised' — normalise() 之后匹配 PATTERN，但原文有空白或全角数字。
     *                  归一化后合法，但原文不能直接丢给查重（可能因 collation/空格漏判）。
     *   'near_miss'  — 形似但位数异常：去非数字后长度 18-19 (疑似 20 位丢位) 或 9-11 位。
     *                  保留入库但需插风险标记，提示人工核对票号。
     *   'invalid'    — 其余全部：纯字母、≤17 位且不在 near_miss 区间、4-6 位订单号、
     *                  混合字母数字且不以数字为主、空字符串等。
     *                  非发票信号——应阻断入库，改为 FAILED 并提示用户确认票据类型。
     *
     * 设计原则：只做格式判断，不做置信度或来源判断；闸门不看 confidence，
     * 因为境外小票 OCR 也能给出 0.90+ 的 confidence。
     *
     * @param  string  $no  原始 invoice_no（可能含空白、全角数字、字母等）
     * @return string  'canonical' | 'normalised' | 'near_miss' | 'invalid'
     */
    public static function classify(string $no): string
    {
        // 1) canonical: 原文本身已规范 + 直接命中 PATTERN
        if (self::isCanonical($no)) {
            return 'canonical';
        }

        // 2) normalised: normalise 后命中 PATTERN（原文有空白或全角数字）
        $normalised = self::normalise($no);
        if ($normalised !== $no && preg_match(self::PATTERN, $normalised) === 1) {
            return 'normalised';
        }

        // 3) near_miss: 去所有非数字后长度在 18-19 (疑似 20 位丢位) 或 9-11 位
        //    注意：此处用的是原始字符串去非数字，不是 normalise 后的
        $digitsOnly = preg_replace('/\D+/', '', $no);
        $len = strlen($digitsOnly);
        if (($len >= 18 && $len <= 19) || ($len >= 9 && $len <= 11)) {
            return 'near_miss';
        }

        // 4) invalid: 其余所有情况
        return 'invalid';
    }
}
