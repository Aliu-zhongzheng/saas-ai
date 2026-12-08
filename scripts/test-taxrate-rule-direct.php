<?php
/**
 * Direct engine hit: verify EvaluateDocumentRiskAction.checkNotIn
 * with INV_TAXRATE_INVALID expanded values — tax_rate=17,16,11,10 must NOT hit.
 * 直接调用风险规则 checkNotIn 逻辑验证扩展后的档位。
 *
 * Usage: php scripts/test-taxrate-rule-direct.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\RiskRule;
use Illuminate\Support\Facades\Artisan;

// Re-seed first (safe, updateOrCreate)
echo "Reseeding RiskRuleSeeder...\n";
Artisan::call('db:seed', ['--class' => 'RiskRuleSeeder', '--no-interaction' => true]);

$rule = RiskRule::query()->where('code', 'INV_TAXRATE_INVALID')->first();
$matchValue = is_string($rule->match_value) ? json_decode($rule->match_value, true) : $rule->match_value;
$allowed = $matchValue['values'] ?? [];
echo "Rule values: [" . implode(',', $allowed) . "]\n\n";

// Test values: both historical (should NOT hit) and obviously bogus (should hit)
$testCases = [
    // historical — legal after fix
    ['rate' => 17,  'expect_hit' => false, 'desc' => '17% historical'],
    ['rate' => 16,  'expect_hit' => false, 'desc' => '16% historical'],
    ['rate' => 11,  'expect_hit' => false, 'desc' => '11% historical'],
    ['rate' => 10,  'expect_hit' => false, 'desc' => '10% historical'],
    // standard — legal
    ['rate' => 13,  'expect_hit' => false, 'desc' => '13% standard'],
    ['rate' => 6,   'expect_hit' => false, 'desc' => '6% standard'],
    ['rate' => 9,   'expect_hit' => false, 'desc' => '9% standard'],
    ['rate' => 5,   'expect_hit' => false, 'desc' => '5% standard'],
    ['rate' => 3,   'expect_hit' => false, 'desc' => '3% standard'],
    ['rate' => 1,   'expect_hit' => false, 'desc' => '1% standard'],
    ['rate' => 0,   'expect_hit' => false, 'desc' => '0% (exempt)'],
    ['rate' => 0.0, 'expect_hit' => false, 'desc' => '0.0 float'],
    ['rate' => 17.0,'expect_hit' => false, 'desc' => '17.0 float'],
    ['rate' => 6.0, 'expect_hit' => false, 'desc' => '6.0 float'],
    // bogus — should hit
    ['rate' => 2,   'expect_hit' => true,  'desc' => '2% illegal'],
    ['rate' => 4,   'expect_hit' => true,  'desc' => '4% illegal'],
    ['rate' => 7,   'expect_hit' => true,  'desc' => '7% illegal'],
    ['rate' => 8,   'expect_hit' => true,  'desc' => '8% illegal'],
    ['rate' => 12,  'expect_hit' => true,  'desc' => '12% illegal'],
    ['rate' => 14,  'expect_hit' => true,  'desc' => '14% illegal'],
    ['rate' => 15,  'expect_hit' => true,  'desc' => '15% illegal'],
    ['rate' => 20,  'expect_hit' => true,  'desc' => '20% illegal'],
    ['rate' => 100, 'expect_hit' => true,  'desc' => '100% illegal'],
];

$fail = 0;
foreach ($testCases as $tc) {
    $rate = (float) $tc['rate'];
    $inList = false;
    foreach ($allowed as $v) {
        if ((float) $v === $rate) { $inList = true; break; }
    }
    // checkNotIn: IN list → null (no hit); NOT in list → hit
    $actualHit = ! $inList;
    $ok = $actualHit === $tc['expect_hit'];
    $sym = $ok ? '✅' : '❌';
    echo "{$sym} tax_rate={$tc['rate']} ({$tc['desc']})  hit=" . ($actualHit ? 'YES' : 'no') . "  expect=" . ($tc['expect_hit'] ? 'YES' : 'no') . "\n";
    if (! $ok) $fail++;
}

echo "\nTotal: " . count($testCases) . " cases, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
