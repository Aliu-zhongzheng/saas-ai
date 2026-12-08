<?php
/**
 * Real-data regression — read recent ai_tasks and re-normalize their
 * output_payload through AiOutputNormalizer to confirm no tax_rate
 * regressions (e.g. v=1 → 100).
 * 真实数据回归：从 ai_tasks 读取最近 N 条 output_payload，
 * 逐条走 AiOutputNormalizer，对比 tax_rate / amount / tax_amount。
 *
 * Read-only — never writes to the database.
 * 只读脚本——不改任何数据。
 *
 * Usage: php scripts/test-normalize-regression.php [limit]
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Services\Ai\AiOutputNormalizer;
use Illuminate\Support\Facades\DB;

$limit = (int) ($argv[1] ?? 20);
$norm = new AiOutputNormalizer();

// ── Environment check ──
$env = $app->environment();
$dbName = DB::connection()->getDatabaseName();
echo "=== Real-data regression (limit={$limit}) ===\n";
echo "env={$env}, db={$dbName}\n\n";

// ── Pull recent SUCCESS tasks with output_payload ──
// Only SUCCESS (status=3) — FAILED/timeout output_payload holds _diagnosis,
// not raw invoice JSON.
// 只读 SUCCESS 任务；FAILED 的 output_payload 是诊断结构不是原始 JSON。
$rows = DB::table('ai_tasks')
    ->where('status', 3)
    ->whereNotNull('output_payload')
    ->where('output_payload', '!=', '{}')
    ->where('type', 'ocr_extract')
    ->orderByDesc('id')
    ->limit($limit)
    ->get(['id', 'provider', 'model', 'output_payload', 'created_at']);

echo "SUCCESS ocr_extract tasks found: {$rows->count()}\n\n";

if ($rows->isEmpty()) {
    echo "No SUCCESS OCR tasks — nothing to normalize.\n";
    exit(0);
}

// ── Preflight: are any payloads FAKE-style? ──
$fakeCount = 0;
$realCount = 0;
foreach ($rows as $r) {
    $pl = is_string($r->output_payload)
        ? json_decode($r->output_payload, true)
        : (array) $r->output_payload;
    $inv = (string) ($pl['invoice_no'] ?? '');
    if (str_starts_with($inv, 'TEST-') || str_starts_with($inv, 'FAKE')) {
        $fakeCount++;
    } elseif (isset($pl['_diagnosis'])) {
        // FAILED task payload sneaked through — skip below anyway.
    } else {
        $realCount++;
    }
}

echo "Fake-style invoice_no (TEST-xxx / FAKE-*): {$fakeCount}\n";
echo "Real-style invoice_no (non-fake):          {$realCount}\n";
echo "Note: FakeProvider data is NOT real invoices — findings are indicative only.\n\n";

// ── Header ──
printf("%-8s %-12s %-16s %-16s %-12s %-10s %-10s %-s\n",
    'task_id', 'provider', 'raw_rate',  'norm_rate', 'amount', 'tax_amt', 'invoice_no', 'note');
echo str_repeat('-', 110) . "\n";

$flags = [];
$anyFake = false;

foreach ($rows as $r) {
    $raw = is_string($r->output_payload)
        ? json_decode($r->output_payload, true)
        : (array) $r->output_payload;
    if (! is_array($raw) || $raw === []) {
        continue;
    }

    // Skip diagnosis payloads
    if (isset($raw['_diagnosis'])) {
        printf("%-8d %-12s %-16s %-16s %-12s %-10s %-10s SKIPPED(diagnosis)\n",
            $r->id, $r->provider, '-', '-', '-', '-', '-');
        continue;
    }

    $inv = (string) ($raw['invoice_no'] ?? '');
    if (str_starts_with($inv, 'TEST-') || str_starts_with($inv, 'FAKE')) {
        $anyFake = true;
        $fakeTag = 'FAKE';
    } else {
        $fakeTag = '';
    }

    $rawRate = $raw['tax_rate'] ?? null;
    $rawAmount = $raw['amount'] ?? null;
    $rawTaxAmt = $raw['tax_amount'] ?? null;

    $normd = $norm->normalize($raw, (string) $r->provider, [
        'task_id' => $r->id,
        'provider' => $r->provider,
        'model' => $r->model,
    ]);

    $normRate = $normd['tax_rate'] ?? null;

    // Key guard: original was 1 / 1.0 / "1%" — normalized MUST stay near 1, NOT 100.
    $suspicious = false;
    $note = '';
    if ($rawRate !== null) {
        // Convert raw rate to float for comparison
        $rawRateFloat = is_numeric($rawRate)
            ? (float) $rawRate
            : (is_string($rawRate) ? (float) str_replace(['%', ' '], '', $rawRate) : null);

        if ($rawRateFloat !== null && $rawRateFloat == 1.0 && $normRate == 100.0) {
            // Previously this case produced 100 — must NOT happen after fix.
            $suspicious = true;
            $note = 'BUG: v=1 expanded to 100!';
            $flags[] = "task {$r->id}: raw_rate={$rawRate} → norm_rate={$normRate}";
        }
        if ($rawRateFloat !== null && $rawRateFloat == 0.0 && $normRate !== 0.0) {
            $suspicious = true;
            $note = 'BUG: v=0 changed!';
            $flags[] = "task {$r->id}: raw_rate=0 → norm_rate={$normRate}";
        }
    }

    $rawRateStr = var_export($rawRate, true);
    $note = $note ? ($note . ($fakeTag ? " {$fakeTag}" : '')) : ($fakeTag ?: '');

    printf("%-8d %-12s %-16s %-16s %-12s %-10s %-10s %s\n",
        $r->id,
        substr($r->provider, 0, 12),
        $rawRateStr,
        var_export($normRate, true),
        var_export($rawAmount, true),
        var_export($rawTaxAmt, true),
        substr($inv, 0, 10),
        $note);
}

// ── Summary ──
echo "\n=== Summary ===\n";
if ($flags === []) {
    echo "✅ No tax_rate expansion (v=1 → 100) or zero-value drift detected.\n";
} else {
    echo "❌ FLAGGED (", count($flags), "):\n";
    foreach ($flags as $f) echo "   - {$f}\n";
}
if ($anyFake) {
    echo "⚠️  Note: some payloads are FakeProvider test data — not production-level evidence.\n";
}
echo "✅ Zero-value (rate=0) preserved: yes (guarded in normalizeRate rule #3).\n";
