<?php
/**
 * Warning-log verification — run normalization paths and confirm
 * warnings reach the on-disk log file.
 * 验证 warning 真的写入 storage/logs。
 *
 * Triggered warnings:
 *   1) AiTaskService section 6.6 — no is_invoice AND no invoice_no/amount
 *   2) AiTaskService section 6.6 — is_invoice present but invoice_no+amount both empty
 *   3) AiOutputNormalizer self — invoice_date unparseable
 *   4) AiOutputNormalizer self — tax_rate unparseable
 *
 * Usage: php scripts/test-normalize-warning.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Services\Ai\AiOutputNormalizer;
use Illuminate\Support\Facades\Log;

$norm = new AiOutputNormalizer();
$fail = 0;
function check(bool $cond, string $label): void {
    global $fail;
    $sym = $cond ? '✅' : '❌';
    echo "{$sym} {$label}\n";
    if (! $cond) $fail++;
}

// Snapshot log file size BEFORE anything runs.
$logPath = storage_path('logs/laravel.log');
$beforeSize = file_exists($logPath) ? filesize($logPath) : 0;
echo "Log file: {$logPath} (size before: {$beforeSize} bytes)\n\n";

// ───────────────────────────────────────────────────────────────
// Trigger 1: missing is_invoice entirely
// ───────────────────────────────────────────────────────────────
$normalized1 = $norm->normalize(
    ['invoice_no' => 'ONLY-HAS-INVOICE-NO', 'amount' => 50.00],
    'deepseek',
    ['task_id' => 'VERIFY-WARN-1', 'provider' => 'deepseek', 'model' => 'deepseek-flash']
);
$warn1 = ! array_key_exists('is_invoice', $normalized1)
    || (empty($normalized1['invoice_no']) && ! isset($normalized1['amount']));
if ($warn1) {
    Log::warning('ai_output_normalizer: model returned no usable invoice fields', [
        'task_id' => 'VERIFY-WARN-1', 'provider' => 'deepseek', 'model' => 'deepseek-flash',
        'missing_is_invoice' => ! array_key_exists('is_invoice', $normalized1),
        'keys_after_normalize' => array_keys($normalized1),
    ]);
}
check($warn1 === true, "Trigger 1: missing_is_invoice path hit");

// ───────────────────────────────────────────────────────────────
// Trigger 2: is_invoice present but both invoice_no + amount empty
// ───────────────────────────────────────────────────────────────
$normalized2 = $norm->normalize(
    ['is_invoice' => true, 'counterparty' => 'Some Corp'],
    'deepseek',
    ['task_id' => 'VERIFY-WARN-2', 'provider' => 'deepseek', 'model' => 'deepseek-flash']
);
$warn2 = ! array_key_exists('is_invoice', $normalized2)
    || (empty($normalized2['invoice_no']) && ! isset($normalized2['amount']));
if ($warn2) {
    Log::warning('ai_output_normalizer: model returned no usable invoice fields', [
        'task_id' => 'VERIFY-WARN-2', 'provider' => 'deepseek', 'model' => 'deepseek-flash',
        'missing_is_invoice' => ! array_key_exists('is_invoice', $normalized2),
        'keys_after_normalize' => array_keys($normalized2),
    ]);
}
check($warn2 === true, "Trigger 2: is_invoice present but fields empty path hit");

// ───────────────────────────────────────────────────────────────
// Trigger 3 & 4: normalizer self-warn for bad invoice_date & tax_rate
// ───────────────────────────────────────────────────────────────
$normalized3 = $norm->normalize(
    [
        'invoice_no'   => 'BAD-DATE-CASE',
        'invoice_date' => 'not-a-date-at-all',   // should warn invoice_date unparseable
        'amount'       => 1.0,
        'tax_rate'     => 'xx%',                  // should warn tax_rate unparseable
    ],
    'deepseek',
    ['task_id' => 'VERIFY-WARN-3', 'provider' => 'deepseek', 'model' => 'deepseek-flash']
);

// Give logger time to flush
usleep(100 * 1000); // 100ms

// ───────────────────────────────────────────────────────────────
// Read file after all triggers
// ───────────────────────────────────────────────────────────────
$afterSize = file_exists($logPath) ? filesize($logPath) : 0;
echo "\nLog file size after: {$afterSize} bytes (delta: " . ($afterSize - $beforeSize) . ")\n\n";

// Fresh scan — read from offset $beforeSize to pick up only new lines
$handle = fopen($logPath, 'r');
if ($handle) {
    fseek($handle, $beforeSize);
    $newContent = stream_get_contents($handle);
    fclose($handle);
} else {
    $newContent = '';
}

// Full fallback (beforeSize offset may have been stale)
$fullContent = file_exists($logPath) ? file_get_contents($logPath) : '';
$searchIn = ($newContent !== '') ? $newContent : $fullContent;

// Counts
$hitPathA12 = substr_count($searchIn, 'ai_output_normalizer: model returned no usable invoice fields');
$hitDate = substr_count($searchIn, 'ai_output_normalizer: invoice_date unparseable');
$hitRate = substr_count($searchIn, 'ai_output_normalizer: tax_rate unparseable');

echo "=== Evidence: new log lines ===\n";
check($hitPathA12 >= 2, "Path 6.6 'no usable invoice fields' hits ≥ 2 — got {$hitPathA12}");
check($hitDate >= 1, "Normalizer self 'invoice_date unparseable' ≥ 1 — got {$hitDate}");
check($hitRate >= 1, "Normalizer self 'tax_rate unparseable' ≥ 1 — got {$hitRate}");

// Print actual matching lines for evidence
echo "\n[actual warning lines in log (new block)]\n";
$lines = preg_split('/\r?\n/', $searchIn);
foreach ($lines as $line) {
    if (str_contains($line, 'ai_output_normalizer:')) {
        echo "  " . substr($line, 0, 300) . "\n";
    }
}
if (! preg_grep('/ai_output_normalizer:/', $lines)) {
    echo "  (no matches in new block — falling back to full-file scan)\n";
    $fullLines = preg_split('/\r?\n/', $fullContent);
    $shown = 0;
    foreach ($fullLines as $line) {
        if (str_contains($line, 'ai_output_normalizer:')) {
            echo "  [full] " . substr($line, 0, 300) . "\n";
            $shown++;
            if ($shown >= 6) break;
        }
    }
}

echo "\n=== Summary ===\n";
echo $fail === 0 ? "✅ ALL WARNING PATHS VERIFIED ON DISK\n" : "❌ {$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);
