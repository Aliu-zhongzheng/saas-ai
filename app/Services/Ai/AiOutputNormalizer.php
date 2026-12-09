<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Log;

/**
 * AI output normalizer — a single-pass adapter that sits between the raw
 * JSON payload returned by any OpenAI-compatible provider and the business
 * key-dispatch logic in AiTaskService.
 * AI 输出归一化器：位于任意 OpenAI 兼容模型返回的原始 JSON 与
 * AiTaskService 业务判定之间的一次适配，职责单一、无外部依赖。
 *
 * Responsibilities (and hard non-goals):
 *   + key alias resolution per supplier (config-driven)
 *   + value format normalization for invoice_date / amount / tax_amount / tax_rate
 *   + emit a unified standard-structure array for downstream consumers
 *   - never guess values; normalization failures return null + a Log::warning
 *   - never touch database, never mutate AiResult, never throw
 *
 * Standard output structure (keys are fixed; consumers rely on them):
 *   is_invoice?     bool|null   (presence tri-state: true / false / missing)
 *   invoice_no?     string|null
 *   invoice_date?   string|null  (YYYY-MM-DD after normalization)
 *   amount?         float|null
 *   tax_amount?     float|null
 *   tax_rate?       float|null    (percentage number, e.g. 6.00)
 *   counterparty?   string|null
 *   item_name?      string|null
 *   confidence?     float|null
 *   flags?          array|null
 *   evidence?       array         (field => raw string map, passthrough only)
 */
final class AiOutputNormalizer
{
    // Invoice date formats tried in order. Custom strtotime() does NOT
    // reliably distinguish "20250615" from "2025-06-15" variants, so we
    // always attempt createFromFormat() with strict ordering.
    // 发票日期解析格式：按顺序尝试；createFromFormat 严格区分
    // YYYYMMDD 紧凑串与 YYYY-MM-DD 标准格式，不走 strtotime 自动猜测。
    private const DATE_FORMATS = [
        'Y-m-d',      // 2025-06-15
        'Y/m/d',      // 2025/06/15
        'Y.m.d',      // 2025.06.15
        'Ymd',        // 20250615
        'Y年n月j日',   // 2025年6月15日
        'Y年n月d日',   // 2025年06月15日
    ];

    /**
     * Normalize a raw provider payload into the standard structure.
     * 输入原始 JSON 数组 + 供应商标识，输出标准结构。
     *
     * @param  array<string, mixed>  $raw        Provider-decoded JSON payload
     * @param  string                $supplier   Provider name (e.g. 'deepseek')
     * @param  array<string, mixed>  $ctx        Optional context for warning logs
     *                                           (keys: task_id, model, ...)
     * @return array<string, mixed>
     */
    public function normalize(array $raw, string $supplier, array $ctx = []): array
    {
        $maps = config("ai_output_maps.{$supplier}") ?? config('ai_output_maps.default') ?? [];

        $out = [
            'evidence' => [],
        ];

        // Pass 1 — key alias resolution + raw value capture.
        // 标准键优先、其次别名；全部未命中则不写入该键（is_invoice 三态靠"缺失"表达）。
        foreach ($maps as $stdKey => $aliases) {
            $value = null;

            // 1a) standard key hit first
            if (array_key_exists($stdKey, $raw)) {
                $value = $raw[$stdKey];
            } else {
                // 1b) fall back to aliases — first hit wins
                foreach ((array) $aliases as $alias) {
                    if (array_key_exists($alias, $raw)) {
                        $value = $raw[$alias];
                        break;
                    }
                }
            }

            // 1c) evidence is a passthrough map; keep as array (never null)
            if ($stdKey === 'evidence') {
                if (is_array($value)) {
                    $out['evidence'] = $value;
                }
                continue;
            }

            // Skip nulls entirely — lets is_invoice stay "missing" on purpose,
            // and lets downstream !empty checks naturally handle absent fields.
            if ($value === null || $value === '') {
                continue;
            }

            $out[$stdKey] = $value;
        }

        // Pass 2 — format normalization (safe conversion, failures → null + warning).
        $this->normalizeDate($out, $ctx);
        $this->normalizeAmount($out, 'amount', $ctx);
        $this->normalizeAmount($out, 'tax_amount', $ctx);
        $this->normalizeAmount($out, 'total_with_tax', $ctx);
        $this->normalizeRate($out, $ctx);

        return $out;
    }

    /**
     * Parse invoice_date into YYYY-MM-DD.
     * 支持 2025年6月15日 / 2025/06/15 / 2025.06.15 / 20250615。
     * 解析失败 → unset invoice_date + warning，不保留原始值。
     *
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $ctx
     */
    private function normalizeDate(array &$out, array $ctx): void
    {
        if (! array_key_exists('invoice_date', $out)) {
            return;
        }

        $raw = $out['invoice_date'];
        if (is_object($raw) || is_array($raw)) {
            unset($out['invoice_date']);
            $this->warn($ctx, 'invoice_date skipped: value is not scalar', ['type' => gettype($raw)]);
            return;
        }

        $str = trim((string) $raw);
        if ($str === '') {
            unset($out['invoice_date']);
            return;
        }

        // Try the raw string with each known format first.
        foreach (self::DATE_FORMATS as $fmt) {
            $dt = \DateTime::createFromFormat('!' . $fmt, $str);
            if ($dt !== false && $dt->format($fmt) === $str) {
                $out['invoice_date'] = $dt->format('Y-m-d');
                return;
            }
        }

        // If raw failed, try normalizing separators:
        //   Chinese "年"/"月" → '-', trailing "日" + spaces stripped.
        // 中文年月替换为 '-'，尾部"日"与空白去掉后再试一次。
        $normalized = str_replace(['年', '月'], '-', $str);
        $normalized = rtrim($normalized, '日 \t\n\r\0\x0B　');

        foreach (['Y-m-d', 'Y/m/d', 'Y.m.d'] as $fmt) {
            $dt = \DateTime::createFromFormat('!' . $fmt, $normalized);
            if ($dt !== false && $dt->format($fmt) === $normalized) {
                $out['invoice_date'] = $dt->format('Y-m-d');
                return;
            }
        }

        // Last resort: compact digits only (Ymd) from normalized string.
        // 紧凑 8 位数字：从归一化串中抽取连续 8 位数字再解析。
        if (preg_match('/(\d{8})/', $normalized, $m)) {
            $dt = \DateTime::createFromFormat('!Ymd', $m[1]);
            if ($dt !== false) {
                $out['invoice_date'] = $dt->format('Y-m-d');
                return;
            }
        }

        unset($out['invoice_date']);
        $this->warn($ctx, 'invoice_date unparseable', ['raw' => (string) $raw]);
    }

    /**
     * Normalize a monetary field (amount / tax_amount) into a float.
     * 去除 ¥、￥、千分位逗号、空格后转 float；失败则 unset + warning。
     *
     * @param  array<string, mixed>  $out
     * @param  string                 $key
     * @param  array<string, mixed>  $ctx
     */
    private function normalizeAmount(array &$out, string $key, array $ctx): void
    {
        if (! array_key_exists($key, $out)) {
            return;
        }

        $raw = $out[$key];

        // Already numeric-ish — accept directly (int / float / numeric string like "100").
        if (is_int($raw) || is_float($raw)) {
            $out[$key] = (float) $raw;
            return;
        }

        if (! is_string($raw)) {
            unset($out[$key]);
            $this->warn($ctx, "{$key} skipped: non-scalar", ['type' => gettype($raw)]);
            return;
        }

        $cleansed = str_replace(['¥', '￥', ',', ' ', '　', '，'], '', $raw);
        $cleansed = trim($cleansed);

        if ($cleansed === '' || ! is_numeric($cleansed)) {
            unset($out[$key]);
            $this->warn($ctx, "{$key} unparseable", ['raw' => $raw]);
            return;
        }

        $out[$key] = (float) $cleansed;
    }

    /**
     * Normalize tax_rate into a percentage number (e.g. "6%" → 6.00, "0.06" → 6.00).
     * 归一化三规则（幂等、不放大已有百分比）：
     *   1) 含 % → 字面值转 float，绝不乘 100。
     *   2) 无 % 且 0 < v < 1 → 视为小数，×100。
     *   3) 无 % 且 v ≥ 1 → 字面值，保持原样；v = 0 也保持 0。
     *
     * v = 1 / v = 1.0 永远视为"1%"征收率，绝不放大到 100。
     *
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $ctx
     */
    private function normalizeRate(array &$out, array $ctx): void
    {
        if (! array_key_exists('tax_rate', $out)) {
            return;
        }

        $raw = $out['tax_rate'];

        // Numeric branch: no string form → treat as a bare value.
        // v < 1 视为小数形式（0 < v < 1）才放大；v = 1 / v > 1 / v = 0 一律字面值。
        if (is_int($raw) || is_float($raw)) {
            $rate = (float) $raw;
            // Strict open interval 0 < rate < 1 only; v=1 and v=0 both keep as-is.
            if ($rate > 0.0 && $rate < 1.0) {
                $rate = round($rate * 100.0, 2);
            }
            $out['tax_rate'] = $rate;
            return;
        }

        if (! is_string($raw)) {
            unset($out['tax_rate']);
            $this->warn($ctx, 'tax_rate skipped: non-scalar', ['type' => gettype($raw)]);
            return;
        }

        // Detect "%" BEFORE stripping — its presence OR absence drives the rule.
        // 先判断是否含百分号再清洗，规则 #1 决定了这条分支绝不放大。
        $hasPercent = str_contains($raw, '%');

        $cleansed = str_replace(['%', ' ', '　'], '', $raw);
        $cleansed = trim($cleansed);

        if ($cleansed === '' || ! is_numeric($cleansed)) {
            unset($out['tax_rate']);
            $this->warn($ctx, 'tax_rate unparseable', ['raw' => $raw]);
            return;
        }

        $rate = (float) $cleansed;

        if ($hasPercent) {
            // Rule #1 — literal value, never scale up.
            $out['tax_rate'] = round($rate, 2);
            return;
        }

        // No % — strict open interval 0 < rate < 1 only (rule #2).
        // rate >= 1 (including exact 1) and rate = 0 → literal (rule #3).
        if ($rate > 0.0 && $rate < 1.0) {
            $rate = round($rate * 100.0, 2);
        }
        $out['tax_rate'] = round($rate, 2);
    }

    /**
     * Emit a structured warning to the ai_output_normalizer channel.
     * 归一化失败一律走 warning——不抛异常、不吞日志，便于事后归因。
     *
     * @param  array<string, mixed>  $ctx
     * @param  string                 $msg
     * @param  array<string, mixed>  $extra
     */
    private function warn(array $ctx, string $msg, array $extra = []): void
    {
        Log::warning("ai_output_normalizer: {$msg}", array_merge($ctx, $extra));
    }
}
