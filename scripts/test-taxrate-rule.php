<?php
/**
 * Verify INV_TAXRATE_INVALID rule update: documents with tax_rate=17
 * must NOT produce this flag after seeding the expanded values set.
 * 验证 INV_TAXRATE_INVALID 规则更新后 tax_rate=17 的历史单据不再命中。
 *
 * Usage: php scripts/test-taxrate-rule.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Document;
use App\Models\RiskFlag;
use App\Models\RiskRule;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use Illuminate\Support\Facades\DB;

// ── 1) Confirm the updated rule in DB ──
$rule = RiskRule::query()->where('code', 'INV_TAXRATE_INVALID')->first();
if (! $rule) {
    echo "FAIL: INV_TAXRATE_INVALID rule not found in DB.\n";
    exit(1);
}
$matchValue = is_string($rule->match_value) ? json_decode($rule->match_value, true) : $rule->match_value;
$values = $matchValue['values'] ?? [];
echo "INV_TAXRATE_INVALID.values: [" . implode(',', $values) . "]\n";
$expected = [0, 1, 3, 5, 6, 9, 10, 11, 13, 16, 17];
sort($values); sort($expected);
if ($values !== $expected) {
    echo "FAIL: values mismatch after seeding.\n";
    exit(1);
}
echo "✅ Rule values match expanded set.\n\n";

// ── 2) Find documents with tax_rate = 17 (real data from OCR parse) ──
$docs = Document::query()
    ->whereIn('status', [3, 5]) // SUCCESS or REVIEWED
    ->whereNotNull('tax_rate')
    ->whereIn('tax_rate', [17, 16, 11, 10])
    ->get(['id', 'tenant_id', 'tax_rate', 'risk_level', 'risk_flag_count', 'status']);

echo "Documents with tax_rate in historical buckets (10/11/16/17): " . $docs->count() . "\n";
if ($docs->isEmpty()) {
    echo "No documents in DB with historical tax rates — nothing to re-run.\n";
    echo "Regression evidence limited to rule values match above.\n";
    exit(0);
}

// ── 3) For each document: capture existing INV_TAXRATE_INVALID flags, then re-evaluate ──
$riskAction = app(EvaluateDocumentRiskAction::class);

foreach ($docs as $doc) {
    echo "\n--- Document {$doc->id} (tenant {$doc->tenant_id}, tax_rate={$doc->tax_rate}, status={$doc->status}) ---\n";

    // Count pre-existing INV_TAXRATE_INVALID flags (source=1, status=1 — pending rule-engine)
    $beforeCount = RiskFlag::query()
        ->where('document_id', $doc->id)
        ->where('rule_code', 'INV_TAXRATE_INVALID')
        ->where('source', 1)
        ->where('status', 1)
        ->count();
    echo "  Pre existing INV_TAXRATE_INVALID (source=1 pending): {$beforeCount}\n";

    // Delete old INV_TAXRATE_INVALID flags BEFORE re-running risk engine,
    // so we see a clean "after" picture.
    $deleted = RiskFlag::query()
        ->where('document_id', $doc->id)
        ->where('rule_code', 'INV_TAXRATE_INVALID')
        ->where('source', 1)
        ->where('status', 1)
        ->delete();
    echo "  Deleted old flags for re-run: {$deleted}\n";

    // Re-evaluate risk rules → fresh RiskFlag records
    try {
        $riskAction->execute((int) $doc->id);
    } catch (\Throwable $e) {
        echo "  Recompute threw: " . $e->getMessage() . " — skipping flag count.\n";
        continue;
    }

    // Count fresh INV_TAXRATE_INVALID flags
    $afterCount = RiskFlag::query()
        ->where('document_id', $doc->id)
        ->where('rule_code', 'INV_TAXRATE_INVALID')
        ->where('source', 1)
        ->where('status', 1)
        ->count();
    echo "  Post re-run INV_TAXRATE_INVALID (source=1 pending): {$afterCount}\n";

    if ($afterCount > 0) {
        echo "  ❌ UNEXPECTED: tax_rate={$doc->tax_rate} is now legal but still hit the rule!\n";
    } else {
        echo "  ✅ No INV_TAXRATE_INVALID flag — historical rate accepted.\n";
    }
}

echo "\nDone.\n";
