<?php
/**
 * Verification script for AiOutputNormalizer — 4 acceptance scenarios.
 * AiOutputNormalizer 验收脚本——覆盖 4 条验收准则。
 *
 * Usage: php scripts/test-normalize-01.php
 *
 * Exit code 0 = all assertions pass; 1 = any assertion fails, output evidence dumped.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Services\Ai\AiOutputNormalizer;

$norm = new AiOutputNormalizer();
$pass = true;
$results = [];

function assert_eq(mixed $expected, mixed $actual, string $label): void {
    global $pass, $results;
    $ok = $expected === $actual;
    $results[] = ['label' => $label, 'expected' => $expected, 'actual' => $actual, 'pass' => $ok];
    if (! $ok) $pass = false;
}

function assert_contains(string $needle, string $haystack, string $label): void {
    global $pass, $results;
    $ok = str_contains($haystack, $needle);
    $results[] = ['label' => $label, 'needle' => $needle, 'haystack' => $haystack, 'pass' => $ok];
    if (! $ok) $pass = false;
}

// ───────────────────────────────────────────────────────────────
// Case 1: Regression — standard DeepSeek-style payload should
// pass through unchanged (field names & values identical to pre-change).
// ───────────────────────────────────────────────────────────────
$case1 = [
    'is_invoice'   => true,
    'invoice_no'   => '24111500012345678901',
    'invoice_date' => '2026-11-01',
    'amount'       => 100.00,
    'tax_amount'   => 6.00,
    'tax_rate'     => '6%',
    'counterparty' => '北京某某科技有限公司',
    'item_name'    => '计算机配件 USB-C 扩展坞',
    'confidence'   => 0.90,
];
$out1 = $norm->normalize($case1, 'deepseek', ['task_id' => 1, 'model' => 'deepseek-flash']);

echo "=== Case 1: Regression (standard keys) ===\n";
print_r($out1);

assert_eq(true,             $out1['is_invoice'] ?? null, 'C1 is_invoice');
assert_eq('24111500012345678901', $out1['invoice_no'] ?? null, 'C1 invoice_no');
assert_eq('2026-11-01',     $out1['invoice_date'] ?? null, 'C1 invoice_date');
assert_eq(100.00,           $out1['amount'] ?? null, 'C1 amount');
assert_eq(6.00,             $out1['tax_amount'] ?? null, 'C1 tax_amount');
assert_eq(6.0,              $out1['tax_rate'] ?? null, 'C1 tax_rate (6% -> 6.0)');
assert_eq('北京某某科技有限公司', $out1['counterparty'] ?? null, 'C1 counterparty');
assert_eq('计算机配件 USB-C 扩展坞', $out1['item_name'] ?? null, 'C1 item_name');
assert_eq(0.90,             $out1['confidence'] ?? null, 'C1 confidence');
assert_eq([],               $out1['evidence'] ?? null, 'C1 evidence passthrough');

// ───────────────────────────────────────────────────────────────
// Case 2: Alias mapping — invoiceNumber / total / 开票日期
// (Chinese-style aliases from a hypothetical model) must resolve
// to invoice_no / amount / invoice_date.
// ───────────────────────────────────────────────────────────────
$case2 = [
    'is_invoice'    => true,
    'invoiceNumber' => 'INV-ABC-001',
    'total'         => 2500.50,
    '开票日期'       => '2025年6月15日',
    'rate'          => '13%',
    'seller_name'   => '上海某某贸易有限公司',
];
$out2 = $norm->normalize($case2, 'unknown_supplier_x', ['task_id' => 2]);

echo "\n=== Case 2: Alias mapping ===\n";
print_r($out2);

assert_eq('INV-ABC-001', $out2['invoice_no'] ?? null, 'C2 invoice_no via invoiceNumber');
assert_eq(2500.50,       $out2['amount'] ?? null, 'C2 amount via total');
assert_eq('2025-06-15',  $out2['invoice_date'] ?? null, 'C2 invoice_date via 开票日期');
assert_eq(13.0,          $out2['tax_rate'] ?? null, 'C2 tax_rate via rate');
assert_eq('上海某某贸易有限公司', $out2['counterparty'] ?? null, 'C2 counterparty via seller_name');
// After normalization this payload MUST have non-empty invoice_no + amount → no 50010
assert_eq(true, !empty($out2['invoice_no']) && isset($out2['amount']), 'C2 has usable fields (NOT 50010)');

// ───────────────────────────────────────────────────────────────
// Case 3: Format normalization — multiple date/amount/rate variants.
// ───────────────────────────────────────────────────────────────
$case3 = [
    'is_invoice'   => true,
    'invoice_no'   => 'FMT-001',
    'invoice_date' => '2025年6月15日',
    'amount'       => '¥10,000.00',
    'tax_amount'   => '￥600',
    'tax_rate'     => '6%',
];
$out3 = $norm->normalize($case3, 'deepseek', ['task_id' => 3]);

echo "\n=== Case 3: Format normalization ===\n";
print_r($out3);

assert_eq('2025-06-15', $out3['invoice_date'] ?? null, 'C3 date: 2025年6月15日');
assert_eq(10000.00,      $out3['amount'] ?? null, 'C3 amount: ¥10,000.00');
assert_eq(600.0,         $out3['tax_amount'] ?? null, 'C3 tax_amount: ￥600');
assert_eq(6.0,           $out3['tax_rate'] ?? null, 'C3 rate: 6%');

// More date format variants
$case3b = [
    'invoice_no'   => 'FMT-002',
    'invoice_date' => '2025/06/15',
    'amount'       => 1.00,
];
$out3b = $norm->normalize($case3b, 'deepseek', ['task_id' => '3b']);
assert_eq('2025-06-15', $out3b['invoice_date'] ?? null, 'C3b date: 2025/06/15');

$case3c = [
    'invoice_no'   => 'FMT-003',
    'invoice_date' => '2025.06.15',
    'amount'       => 1.00,
];
$out3c = $norm->normalize($case3c, 'deepseek', ['task_id' => '3c']);
assert_eq('2025-06-15', $out3c['invoice_date'] ?? null, 'C3c date: 2025.06.15');

$case3d = [
    'invoice_no'   => 'FMT-004',
    'invoice_date' => '20250615',
    'amount'       => 1.00,
];
$out3d = $norm->normalize($case3d, 'deepseek', ['task_id' => '3d']);
assert_eq('2025-06-15', $out3d['invoice_date'] ?? null, 'C3d date: 20250615');

// Decimal rate form (0.06 → 6.0)
$case3e = [
    'invoice_no'   => 'FMT-005',
    'amount'       => 1.00,
    'tax_rate'     => 0.06,
];
$out3e = $norm->normalize($case3e, 'deepseek', ['task_id' => '3e']);
assert_eq(6.0, $out3e['tax_rate'] ?? null, 'C3e rate: 0.06 → 6.0');

$case3f = [
    'invoice_no'   => 'FMT-006',
    'amount'       => 1.00,
    'tax_rate'     => '0.06',
];
$out3f = $norm->normalize($case3f, 'deepseek', ['task_id' => '3f']);
assert_eq(6.0, $out3f['tax_rate'] ?? null, 'C3f rate: "0.06" → 6.0');

$case3g = [
    'invoice_no'   => 'FMT-007',
    'amount'       => 1.00,
    'tax_rate'     => '6.00%',
];
$out3g = $norm->normalize($case3g, 'deepseek', ['task_id' => '3g']);
assert_eq(6.0, $out3g['tax_rate'] ?? null, 'C3g rate: "6.00%" → 6.0');

// ── Boundary cases for the <=1.0 → <1.0 fix ──
// v = 1 (numeric int) → 1.0 (1% levy, must NOT become 100)
$case3h = ['invoice_no' => 'FMT-008', 'amount' => 1, 'tax_rate' => 1];
$out3h = $norm->normalize($case3h, 'deepseek', ['task_id' => '3h']);
assert_eq(1.0, $out3h['tax_rate'] ?? null, 'C3h rate: int(1) → 1.0 (NOT 100)');

// v = 1.0 (numeric float) → 1.0
$case3i = ['invoice_no' => 'FMT-009', 'amount' => 1, 'tax_rate' => 1.0];
$out3i = $norm->normalize($case3i, 'deepseek', ['task_id' => '3i']);
assert_eq(1.0, $out3i['tax_rate'] ?? null, 'C3i rate: float(1.0) → 1.0');

// v = "1%" → 1.0 (literal from hasPercent rule, NOT 100)
$case3j = ['invoice_no' => 'FMT-010', 'amount' => 1, 'tax_rate' => '1%'];
$out3j = $norm->normalize($case3j, 'deepseek', ['task_id' => '3j']);
assert_eq(1.0, $out3j['tax_rate'] ?? null, 'C3j rate: "1%" → 1.0 (NOT 100)');

// v = "100%" → 100.0 (literal, no scale-up)
$case3k = ['invoice_no' => 'FMT-011', 'amount' => 1, 'tax_rate' => '100%'];
$out3k = $norm->normalize($case3k, 'deepseek', ['task_id' => '3k']);
assert_eq(100.0, $out3k['tax_rate'] ?? null, 'C3k rate: "100%" → 100.0');

// v = 0 (numeric int) → 0.0 (NOT 0 → 0)
$case3l = ['invoice_no' => 'FMT-012', 'amount' => 1, 'tax_rate' => 0];
$out3l = $norm->normalize($case3l, 'deepseek', ['task_id' => '3l']);
assert_eq(0.0, $out3l['tax_rate'] ?? null, 'C3l rate: int(0) → 0.0');

// v = 13 (numeric int, explicit percentage) → 13.0
$case3m = ['invoice_no' => 'FMT-013', 'amount' => 1, 'tax_rate' => 13];
$out3m = $norm->normalize($case3m, 'deepseek', ['task_id' => '3m']);
assert_eq(13.0, $out3m['tax_rate'] ?? null, 'C3m rate: int(13) → 13.0 literal');

// ───────────────────────────────────────────────────────────────
// Case 4: Missing-field — no is_invoice key, no usable aliases.
// The normalizer MUST NOT throw; downstream code still goes
// through the existing 50009/50010 path (tested by the warning
// emitted, not by this script which only covers the normalizer).
// ───────────────────────────────────────────────────────────────
$case4 = [
    'invoice_no' => 'ONLY-NO-IS-INVOICE',
    'amount'     => 50.00,
];
$out4 = $norm->normalize($case4, 'deepseek', ['task_id' => 4]);

echo "\n=== Case 4: Missing is_invoice ===\n";
print_r($out4);

assert_eq(false, array_key_exists('is_invoice', $out4), 'C4 is_invoice intentionally missing');
assert_eq('ONLY-NO-IS-INVOICE', $out4['invoice_no'] ?? null, 'C4 invoice_no still captured');

// Also test fully empty (unusable) payload — should not throw
$case4b = ['garbage' => 'data'];
$out4b = $norm->normalize($case4b, 'deepseek', ['task_id' => '4b']);
echo "\n=== Case 4b: Garbage payload ===\n";
print_r($out4b);
assert_eq([], $out4b['evidence'] ?? null, 'C4b evidence default = []');
// amount and invoice_no should be absent (both null → triggers "both empty" path)
assert_eq(false, isset($out4b['amount']), 'C4b amount absent');

// ───────────────────────────────────────────────────────────────
// Summary table
// ───────────────────────────────────────────────────────────────
echo "\n=== RESULTS ===\n";
$fail = 0;
foreach ($results as $r) {
    $sym = $r['pass'] ? '✅' : '❌';
    echo "{$sym} {$r['label']}\n";
    if (! $r['pass']) {
        $fail++;
        echo "   expected: " . json_encode($r['expected'] ?? null, JSON_UNESCAPED_UNICODE) . "\n";
        echo "   actual:   " . json_encode($r['actual'] ?? $r['haystack'] ?? null, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

echo "\nTotal: " . count($results) . " assertions, $fail failed.\n";
exit($fail === 0 ? 0 : 1);
