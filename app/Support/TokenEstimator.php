<?php

namespace App\Support;

/**
 * TokenEstimator — 粗略 token 计数 for 统计展示 / 成本提示。
 *
 * 粗估规则（与真实 tokenizer 可能存在 ±30% 误差）：
 *   - CJK（中日韩）字符：每字 1 token（preg_match_all('/\p{Han}/u') 计数）
 *   - 其余字符（英文 / 数字 / 符号 / 空格）：每 4 字符计 1 token，向上取整
 *
 * Usage: TokenEstimator::estimate($chunkText)
 */
final class TokenEstimator
{
    /**
     * Estimate token count for a given text.
     * 粗估，误差 ±30%，仅用于统计展示与成本提示。
     *
     * @param  string  $s  Raw text (UTF-8).
     * @return int  Estimated token count (≥0).
     */
    public static function estimate(string $s): int
    {
        if ($s === '') {
            return 0;
        }

        // 1) Count CJK characters (Han script).
        // 统计中日韩统一表意文字（\p{Han}）——每字计 1 token。
        $cjkCount = preg_match_all('/\p{Han}/u', $s, $matches);

        // 2) Non-CJK remainder — English, digits, symbols, whitespace.
        // 其余字符按每 4 字计 1 token，向上取整。
        $totalLen = mb_strlen($s, 'UTF-8');
        $nonCjkLen = max(0, $totalLen - $cjkCount);
        $nonCjkTokens = (int) ceil($nonCjkLen / 4);

        return $cjkCount + $nonCjkTokens;
    }

    private function __construct() {}
}
