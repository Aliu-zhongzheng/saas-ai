<?php

namespace App\Services\Ai;

/**
 * EvidenceGate — measures whether the model's own evidence snippets
 * actually contain the values it extracted. Pure function: no DB, no I/O,
 * no side effects. Collect-only this round; it never judges or blocks.
 * 证据闸门：只统计"证据片段能否对上自己抽出的值"，只采集不判定。
 */
class EvidenceGate
{
    private const TRACKED = [
        'invoice_no', 'invoice_date', 'amount', 'tax_amount',
        'total_with_tax', 'tax_rate', 'counterparty', 'item_name',
    ];

    private const NUMERIC = ['amount', 'tax_amount', 'total_with_tax', 'tax_rate'];

    private const MAX_SNIPPET = 40;

    private const NUMERIC_DELTA = 0.01;

    public function evaluate(array $normalized): array
    {
        $evidence = is_array($normalized['evidence'] ?? null) ? $normalized['evidence'] : [];

        $valueFields = [];
        foreach (self::TRACKED as $f) {
            $v = $normalized[$f] ?? null;
            if ($v !== null && $v !== '') {
                $valueFields[] = $f;
            }
        }

        $evidenceFields = [];
        foreach (self::TRACKED as $f) {
            $s = $evidence[$f] ?? null;
            if (is_string($s) && trim($s) !== '') {
                $evidenceFields[] = $f;
            }
        }

        $covered = 0;
        $mismatches = [];
        $overlong = [];

        foreach ($valueFields as $f) {
            if (! in_array($f, $evidenceFields, true)) {
                continue;
            }
            $snippet = (string) $evidence[$f];
            if (mb_strlen($snippet) > self::MAX_SNIPPET) {
                $overlong[] = $f;
            }
            if ($this->snippetContainsValue($f, $snippet, $normalized[$f])) {
                $covered++;
            } else {
                $mismatches[] = $f;
            }
        }

        $total = count($valueFields);

        return [
            'status'           => $evidence === [] ? 'no_evidence'
                                  : ($evidenceFields === [] ? 'invalid_evidence' : 'ok'),
            'value_fields'     => $valueFields,
            'evidence_fields'  => $evidenceFields,
            'covered'          => $covered,
            'total'            => $total,
            'coverage'         => $total > 0 ? round($covered / $total, 3) : 0.0,
            'mismatches'       => $mismatches,
            'missing_evidence' => array_values(array_diff($valueFields, $evidenceFields)),
            'overlong_fields'  => $overlong,
            'amount_verdict'   => $this->fieldVerdict('amount', $valueFields, $evidenceFields, $mismatches),
        ];
    }

    private function fieldVerdict(string $f, array $values, array $evid, array $bad): string
    {
        if (! in_array($f, $values, true)) {
            return 'no_value';
        }
        if (! in_array($f, $evid, true)) {
            return 'no_evidence';
        }
        return in_array($f, $bad, true) ? 'miss' : 'hit';
    }

    private function snippetContainsValue(string $field, string $snippet, mixed $value): bool
    {
        // Date is normalized to YYYY-MM-DD while the snippet is usually
        // "开票日期：2026年12月09日" — compare year/month/day as numbers.
        if ($field === 'invoice_date') {
            $parts = explode('-', (string) $value);
            if (count($parts) !== 3) {
                return false;
            }
            $nums = $this->extractNumbers($snippet);
            foreach ($parts as $p) {
                $hit = false;
                foreach ($nums as $n) {
                    if (abs($n - (float) $p) <= self::NUMERIC_DELTA) {
                        $hit = true;
                        break;
                    }
                }
                if (! $hit) {
                    return false;
                }
            }
            return true;
        }

        if (in_array($field, self::NUMERIC, true)) {
            $expected = (float) $value;
            foreach ($this->extractNumbers($snippet) as $n) {
                if (abs($n - $expected) <= self::NUMERIC_DELTA) {
                    return true;
                }
            }
            return false;
        }

        $hay = $this->normalizeText($snippet);
        $needle = $this->normalizeText((string) $value);

        return $needle !== '' && str_contains($hay, $needle);
    }

    /**
     * Numbers must be compared as numbers: a naive str_contains matches
     * "50" inside "500.00". Strip separators first, then pull numeric tokens.
     */
    private function extractNumbers(string $s): array
    {
        $cleaned = str_replace([',', '，', ' '], '', $s);
        preg_match_all('/\d+(?:\.\d+)?/', $cleaned, $m);

        return array_map(static fn (string $n): float => (float) $n, $m[0] ?? []);
    }

    private function normalizeText(string $s): string
    {
        $s = str_replace([' ', '　', "\t", "\n"], '', $s);

        return mb_strtoupper(mb_convert_kana($s, 'as', 'UTF-8'));
    }
}
