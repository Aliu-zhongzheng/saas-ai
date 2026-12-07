<?php

namespace App\Services\Actions\Document;

use App\Models\Document;
use App\Models\RiskFlag;
use App\Models\RiskRule;
use App\Support\InvoiceNoFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Risk screening engine — evaluates every enabled rule against one document.
 * 风险初筛引擎：逐条评估启用中的规则，写入 risk_flags，并通过 RecomputeDocumentRiskAction 回写
 * documents.risk_level / risk_flag_count。
 *
 * Design rules:
 *   - Pure rule engine — zero AI calls, zero tokens, zero usage_records.
 *   - No BelongsToTenant on the query side — we explicitly carry tenant_id everywhere.
 *   - Idempotent + human-proof: we delete only OLD rule-engine PENDING flags (source=1, status=1),
 *     and we SKIP inserting any rule_code whose flag is already in a handled status (2 or 3).
 *     → Human conclusions (confirmed / ignored) are NEVER overwritten.
 *   - RecomputeDocumentRiskAction is the single source of truth for risk_level / risk_flag_count.
 *   - NEVER eval / create_function / dynamic code execution on match_value.
 *   - Per-rule exceptions (bad regex, missing field) are caught and skipped.
 *
 * match_value check dispatch (9 rules) — body untouched per 07b contract.
 */
final class EvaluateDocumentRiskAction
{
    public function __construct(
        private readonly RecomputeDocumentRiskAction $recompute,
        private readonly ComputeDocumentMissingFieldsAction $computeMissing,
    ) {}

    /**
     * Run risk screening on one document.
     *
     * @return array{flags:int, risk_level:int}
     */
    public function execute(int $documentId): array
    {
        // 1) Load document via raw table.
        $doc = DB::table('documents')
            ->where('id', $documentId)
            ->first();

        if (! $doc) {
            return ['flags' => 0, 'risk_level' => 0];
        }

        $tenantId   = (int) $doc->tenant_id;
        $clientId   = (int) $doc->client_id;

        // 2) Fetch rules: platform + tenant-owned, enabled, ordered by priority.
        $rules = RiskRule::query()
            ->visibleToTenant($tenantId)
            ->where('is_enabled', true)
            ->orderBy('priority', 'asc')
            ->get();

        // 3) Idempotent: DELETE only rule-engine PENDING flags (source=1, status=1).
        //    status=2 (confirmed) or 3 (ignored) → keep them forever — human conclusion must not be overwritten.
        $this->deleteOldFlags($documentId, $tenantId);

        // 4) Pre-fetch rule_codes that are ALREADY handled (status IN 2,3). We skip these entirely below.
        //    先查哪些 rule_code 已经人工处理过（status IN 2,3）——下面遇到就跳过，绝不重新插入。
        $handledCodes = DB::table('risk_flags')
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->whereIn('status', [RiskFlag::STATUS_CONFIRMED, RiskFlag::STATUS_IGNORED])
            ->pluck('rule_code')
            ->all();
        $handledSet = array_flip($handledCodes);

        // 5) Evaluate each rule in one transaction.
        $insertedCount = 0;

        DB::transaction(function () use ($documentId, $tenantId, $clientId, $doc, $rules, &$insertedCount, $handledSet) {
            // Missing fields are computed alongside risk, but never become risk_flags.
            // 缺字段与风险等级分离：只写 documents.missing_fields，不进 risk_flags。
            $this->computeMissing->execute($documentId);

            foreach ($rules as $rule) {
                try {
                    // Skip if this rule_code already has a handled flag — human conclusion wins.
                    if (isset($handledSet[$rule->code])) {
                        continue;
                    }

                    $hit = $this->evaluateOneRule($rule, $doc);
                    if ($hit !== null) {
                        DB::table('risk_flags')->insert([
                            'tenant_id'       => $tenantId,
                            'document_id'     => $documentId,
                            'client_id'       => $clientId,
                            'rule_id'         => $rule->id,
                            'rule_code'       => $rule->code,
                            'severity'        => $rule->severity,
                            'source'          => RiskFlag::SOURCE_RULE,
                            'matched_field'   => $hit['matched_field'],
                            'matched_content' => $hit['matched_content'],
                            'status'          => RiskFlag::STATUS_PENDING,
                            'created_at'      => now(),
                            'updated_at'      => now(),
                        ]);
                        $insertedCount++;
                    }
                } catch (\Throwable $e) {
                    Log::warning('risk rule evaluation failed', [
                        'rule_code'    => $rule->code,
                        'document_id'  => $documentId,
                        'tenant_id'    => $tenantId,
                        'error'        => $e->getMessage(),
                    ]);
                }
            }

            // Single source of truth: RecomputeDocumentRiskAction writes risk_level + risk_flag_count.
            $recomputed = $this->recompute->execute($documentId);
        });

        // Return post-recompute values — always authoritative.
        $final = DB::table('documents')->where('id', $documentId)->first();

        return [
            'flags'      => $insertedCount, // how many we INSERTED in this run (post-idempotent, may be 0)
            'risk_level' => (int) ($final->risk_level ?? 0),
        ];
    }

    // ────────────────────────────────────────────────────────────
    //  Old flag cleanup — source=1 + status=1 ONLY
    // ────────────────────────────────────────────────────────────

    /**
     * Delete only rule-engine PENDING flags.
     * We deliberately KEEP:
     *   - model flags (source=2) — not our responsibility
     *   - status=2 (confirmed) or 3 (ignored) — human conclusions never overwritten
     */
    private function deleteOldFlags(int $documentId, int $tenantId): void
    {
        DB::table('risk_flags')
            ->where('document_id', $documentId)
            ->where('tenant_id', $tenantId)
            ->where('source', 1)          // rule engine only
            ->where('status', 1)          // pending only — 2/3 are human decisions
            ->delete();
    }

    // ────────────────────────────────────────────────────────────
    //  Single-rule evaluation — returns null (no hit) or hit descriptor
    // ────────────────────────────────────────────────────────────

    /**
     * Evaluate one rule against one document row.
     *
     * @param  object  $doc  raw DB row from documents table
     * @return array{matched_field:?string, matched_content:?string}|null
     */
    private function evaluateOneRule(RiskRule $rule, object $doc): ?array
    {
        $check = (string) ($rule->match_value['check'] ?? '');
        if ($check === '') {
            return null;
        }

        // Field scope: rules whose scope=2 (customer-level, e.g. duplicate invoice_no)
        // or 3 (period summary) may read other documents in the same tenant.
        // scope=1 is document-level — only reads the current document's fields.
        return match ($check) {
            'threshold'            => $this->checkThreshold($rule, $doc),
            'not_in'               => $this->checkNotIn($rule, $doc),
            'regex'                => $this->checkRegex($rule, $doc),
            'keyword'              => $this->checkKeyword($rule, $doc),
            'tax_mismatch'         => $this->checkTaxMismatch($rule, $doc),
            'missing'              => $this->checkMissing($rule, $doc),
            'date_future'          => $this->checkDateFuture($rule, $doc),
            'date_out_of_period'   => $this->checkDateOutOfPeriod($rule, $doc),
            'duplicate_invoice_no' => $this->checkDuplicateInvoiceNo($rule, $doc),
            default => null, // unknown check — silently skip
        };
    }

    // ────────────────────────────────────────────────────────────
    //  Individual check implementations
    // ────────────────────────────────────────────────────────────

    /**
     * threshold — compare numeric field against op.
     * match_value: {check, op: <, <=, >, >=, ==, !=, value: number}
     */
    private function checkThreshold(RiskRule $rule, object $doc): ?array
    {
        $field = $rule->match_field;
        $value = $doc->{$field} ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        $op    = (string) ($rule->match_value['op'] ?? '<');
        $target = (float) ($rule->match_value['value'] ?? 0);
        $actual = (float) $value;

        $hit = match ($op) {
            '<'  => $actual < $target,
            '<=' => $actual <= $target,
            '>'  => $actual > $target,
            '>=' => $actual >= $target,
            '==' => abs($actual - $target) < 1e-9,
            '!=' => abs($actual - $target) >= 1e-9,
            default => false,
        };

        if (! $hit) {
            return null;
        }

        return [
            'matched_field'   => $field,
            'matched_content' => sprintf('%s=%s %s %s 命中', $field, $actual, $op, $target),
        ];
    }

    /**
     * not_in — field value must be in the allowed list. If NOT in list → hit.
     * match_value: {check, values:[...]}
     */
    private function checkNotIn(RiskRule $rule, object $doc): ?array
    {
        $field = $rule->match_field;
        $value = $doc->{$field} ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        $allowed = $rule->match_value['values'] ?? [];
        if (! is_array($allowed) || $allowed === []) {
            return null;
        }

        $actual = (float) $value;
        $inList = false;
        foreach ($allowed as $v) {
            if ((float) $v === $actual) {
                $inList = true;
                break;
            }
        }

        if ($inList) {
            return null;
        }

        return [
            'matched_field'   => $field,
            'matched_content' => sprintf('%s=%s 不在常用档位 %s 内', $field, $actual, implode('/', $allowed)),
        ];
    }

    /**
     * regex — preg_match field against pattern.
     * match_value: {check, pattern:'...'}
     * 非法正则 catch 住，返回 null（单条规则跳过，不崩整个初筛）。
     */
    private function checkRegex(RiskRule $rule, object $doc): ?array
    {
        $field   = $rule->match_field;
        $value   = (string) ($doc->{$field} ?? '');
        if ($value === '') {
            return null;
        }

        $pattern = (string) ($rule->match_value['pattern'] ?? '');
        if ($pattern === '') {
            return null;
        }

        // Wrap in delimiters — preg_quote handles / inside.
        // 用 @ 作为分隔符，减少 pattern 里的转义负担。
        $delimited = '@' . $pattern . '@';

        try {
            $result = @preg_match($delimited, $value, $m);
        } catch (\Throwable) {
            return null;
        }

        if ($result === false) {
            // Bad regex — silently skip this rule (not a hit, not a crash).
            // 非法正则——静默跳过这条规则（不算命中，也不崩）。
            Log::warning('risk rule regex invalid', ['rule_code' => $rule->code, 'pattern' => $pattern]);
            return null;
        }

        if ($result === 1) {
            // Pattern matched → valid → not a hit.
            return null;
        }

        return [
            'matched_field'   => $field,
            'matched_content' => sprintf('%s=%s 不符合格式 %s', $field, $this->truncate($value, 80), $pattern),
        ];
    }

    /**
     * keyword — field contains any of the keywords (case-insensitive).
     * match_value: {check, keywords:[...], mode:'contains'}
     */
    private function checkKeyword(RiskRule $rule, object $doc): ?array
    {
        $field = $rule->match_field;
        $value = (string) ($doc->{$field} ?? '');
        if ($value === '') {
            return null;
        }

        $keywords = $rule->match_value['keywords'] ?? [];
        if (! is_array($keywords) || $keywords === []) {
            return null;
        }

        $hitKw = null;
        foreach ($keywords as $kw) {
            if ($kw === '') {
                continue;
            }
            if (mb_stripos($value, $kw) !== false) {
                $hitKw = $kw;
                break;
            }
        }

        if ($hitKw === null) {
            return null;
        }

        return [
            'matched_field'   => $field,
            'matched_content' => sprintf('%s 含可疑词「%s」', $this->truncate($value, 80), $hitKw),
        ];
    }

    /**
     * tax_mismatch — amount * tax_rate ≈ tax_amount (tolerance).
     * match_value: {check, tolerance: 0.01}
     * amount / tax_amount / tax_rate 任一为空 → 跳过。
     */
    private function checkTaxMismatch(RiskRule $rule, object $doc): ?array
    {
        $amount     = $doc->amount ?? null;
        $taxAmount  = $doc->tax_amount ?? null;
        $taxRate    = $doc->tax_rate ?? null;

        if ($amount === null || $taxAmount === null || $taxRate === null
            || $amount === '' || $taxAmount === '' || $taxRate === '') {
            return null;
        }

        $tolerance = (float) ($rule->match_value['tolerance'] ?? 0.01);

        $expected = round(((float) $amount * (float) $taxRate) / 100, 2);
        $actual   = (float) $taxAmount;
        $delta    = abs($expected - $actual);

        if ($delta <= $tolerance) {
            return null;
        }

        return [
            'matched_field'   => 'tax_amount',
            'matched_content' => sprintf(
                '税额=%s 期望=%s 差=%s',
                $actual,
                $expected,
                number_format($delta, 2),
            ),
        ];
    }

    /**
     * missing — required fields missing (null or empty string) → hit.
     * match_value: {check, fields: ['amount', 'invoice_date', ...]}
     * 关键字段缺失检查：金额/开票日期/税率/发票号/销售方名称任一为空 → 命中。
     * 只读不写库；按 rule 声明的 fields 集合逐一检查，不写死字段清单。
     */
    private function checkMissing(RiskRule $rule, object $doc): ?array
    {
        $fieldLabels = [
            'amount'       => '金额',
            'invoice_date' => '开票日期',
            'tax_rate'     => '税率',
            'invoice_no'   => '发票号',
            'counterparty' => '销售方名称',
        ];

        $fields  = (array) ($rule->match_value['fields'] ?? []);
        $missing = [];

        foreach ($fields as $field) {
            $value = $doc->{$field} ?? null;
            if ($value === null || $value === '') {
                $missing[] = $field;
            }
        }

        if ($missing === []) {
            return null;
        }

        $labels = array_map(fn ($f) => $fieldLabels[$f] ?? $f, $missing);

        return [
            'matched_field'   => $missing[0],
            'matched_content' => sprintf('%s 缺失，需人工补录', implode('、', $labels)),
        ];
    }

    /**
     * date_future — invoice_date > today → hit.
     */
    private function checkDateFuture(RiskRule $rule, object $doc): ?array
    {
        $invoiceDate = $doc->invoice_date ?? null;
        if ($invoiceDate === null || $invoiceDate === '') {
            return null;
        }

        $today = now()->startOfDay();
        try {
            $d = \Illuminate\Support\Carbon::parse($invoiceDate)->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        if (! $d->gt($today)) {
            return null;
        }

        return [
            'matched_field'   => 'invoice_date',
            'matched_content' => sprintf('开票日期=%s 晚于今天=%s', $d->format('Y-m-d'), $today->format('Y-m-d')),
        ];
    }

    /**
     * date_out_of_period — invoice_date vs period end date, |delta| > max_days → hit.
     * period 格式 YYYY-MM，解析成该月月末作为参照点。
     */
    private function checkDateOutOfPeriod(RiskRule $rule, object $doc): ?array
    {
        $invoiceDate = $doc->invoice_date ?? null;
        $period      = $doc->period ?? null;

        if ($invoiceDate === null || $invoiceDate === '' || $period === null || $period === '') {
            return null;
        }

        $maxDays = (int) ($rule->match_value['max_days'] ?? 90);

        try {
            $d = \Illuminate\Support\Carbon::parse($invoiceDate)->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        $periodParts = explode('-', (string) $period);
        if (count($periodParts) !== 2) {
            return null;
        }
        [$y, $m] = $periodParts;
        if (! is_numeric($y) || ! is_numeric($m)) {
            return null;
        }

        $periodEnd = \Illuminate\Support\Carbon::createFromDate((int) $y, (int) $m, 1)->endOfMonth()->startOfDay();
        $deltaDays = $d->diffInDays($periodEnd, false); // signed

        if (abs($deltaDays) <= $maxDays) {
            return null;
        }

        return [
            'matched_field'   => 'invoice_date',
            'matched_content' => sprintf(
                '开票日期=%s 所属期=%s 差=%d天',
                $d->format('Y-m-d'),
                $period,
                $deltaDays,
            ),
        ];
    }

    /**
     * duplicate_invoice_no — same tenant, same invoice_no, excluding this doc,
     * among non-soft-deleted rows, count > 0 → hit.
     * 注意：invoice_no 为空跳过；软删单据不算。
     *
     * 格式闸门（查重专用）：
     *   invoice_no 先过 InvoiceNoFormat::isCanonical()。
     *   isCanonical 语义 = "原文本身不含空白/全角数字、可直接用于精确匹配"。
     *   原文带空白/全角时，where('invoice_no', $raw) 精确匹配不到库里的规范形态——
     *   带空格必然漏判；全角号码靠 utf8mb4_unicode_ci 碰巧命中，换 collation 就退化。
     *   这类号码一律跳过查重，格式异常由 INV_NO_FORMAT(sev=2) 提示人工核对。
     *   合法 → 走原有 where 精确匹配逻辑，一个字都不改。
     */
    private function checkDuplicateInvoiceNo(RiskRule $rule, object $doc): ?array
    {
        $tenantId   = (int) $doc->tenant_id;
        $invoiceNo  = (string) ($doc->invoice_no ?? '');

        if ($invoiceNo === '') {
            return null;
        }

        // ── 查重闸门：必须是可直接精确匹配的规范形态 ────────────
        // 原文带空白/全角 → where 精确匹配必然漏判或靠 collation 碰巧命中，
        // 一律跳过，交给 INV_NO_FORMAT 提示人工核对。
        if (! InvoiceNoFormat::isCanonical($invoiceNo)) {
            return null;
        }

        // 同租户、同发票号、非软删、排除自身 id。
        // documents 表有 SoftDeletes 全局 scope 会过滤 deleted_at IS NULL——这里我们用 whereNull('deleted_at')
        // 以确保即使在 withoutGlobalScope 场景下也不把软删记录算进去。
        $count = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('invoice_no', $invoiceNo)
            ->where('id', '<>', $doc->id)
            ->whereNull('deleted_at')
            ->count();

        if ($count === 0) {
            return null;
        }

        return [
            'matched_field'   => 'invoice_no',
            'matched_content' => sprintf('已存在 %d 张同号单据', $count),
        ];
    }

    // ────────────────────────────────────────────────────────────
    //  Helpers
    // ────────────────────────────────────────────────────────────

    /**
     * Truncate a string safely for matched_content (500 char max on column).
     */
    private function truncate(string $s, int $max = 200): string
    {
        if (mb_strlen($s) <= $max) {
            return $s;
        }
        return mb_substr($s, 0, $max) . '...';
    }
}
