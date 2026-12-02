<?php
/**
 * Unit test for InvoiceNoFormat::classify() — 6 sample cases.
 * 六组样本覆盖全部四档分类边界。
 *
 * Usage: php scripts/test-invoice-gate-01.php
 */
require __DIR__ . '/../vendor/autoload.php';

use App\Support\InvoiceNoFormat;

$pass = 0;
$fail = 0;

function check(string $label, string $actual, string $expected): void {
    global $pass, $fail;
    $ok = $actual === $expected;
    if ($ok) {
        $pass++;
        echo "  ✅ {$label}: got={$actual}\n";
    } else {
        $fail++;
        echo "  ❌ {$label}: got={$actual}, expected={$expected}\n";
    }
}

echo "\n=== InvoiceNoFormat::classify() Unit Tests ===\n\n";

// ── canonical ──
check('canonical 20-digit',
    InvoiceNoFormat::classify('26320000000012345678'), 'canonical');

check('canonical 8-digit',
    InvoiceNoFormat::classify('12345678'), 'canonical');

// ── normalised ──
// 全角数字 20 位
check('normalised fullwidth 20-digit',
    InvoiceNoFormat::classify('２６３２００００００００１２３４５６７８'), 'normalised');

// 带空格的 20 位
check('normalised space-padded 20-digit',
    InvoiceNoFormat::classify('26320000000012345678 '), 'normalised');

// ── near_miss ──
// 19 位数字（疑似 20 位丢位）
check('near_miss 19-digit',
    InvoiceNoFormat::classify('2632000000001234567'), 'near_miss');

// 10 位
check('near_miss 10-digit',
    InvoiceNoFormat::classify('1234567890'), 'near_miss');

// 带字母的 19 位（去字母后仍 19 位）
check('near_miss 19-digit with letter',
    InvoiceNoFormat::classify('2632A00000001234567'), 'near_miss');

// ── invalid ──
// 5 位订单号
check('invalid 5-digit',
    InvoiceNoFormat::classify('69923'), 'invalid');

// 4 位订单号
check('invalid 4-digit',
    InvoiceNoFormat::classify('0480'), 'invalid');

// 纯字母
check('invalid letters only',
    InvoiceNoFormat::classify('ABCDE'), 'invalid');

// 字母 + 数字混合（不以数字为主）
check('invalid mixed letters-digits',
    InvoiceNoFormat::classify('ABC123'), 'invalid');

// 空字符串
check('invalid empty',
    InvoiceNoFormat::classify(''), 'invalid');

// 17 位（不在 near_miss 的 18-19 区间）
check('invalid 17-digit',
    InvoiceNoFormat::classify('12345678901234567'), 'invalid');

// 12 位（不在 near_miss 的 9-11 区间）
check('invalid 12-digit',
    InvoiceNoFormat::classify('123456789012'), 'invalid');

// ── extra edge cases ──
// 含大量字母，去非数字后只有 5 位
check('invalid mostly letters with few digits',
    InvoiceNoFormat::classify('TACOBELL378752'), 'invalid'); // 去字母后 '378752' 只有 6 位

echo "\n=== Result: PASS={$pass}, FAIL={$fail} ===\n\n";

exit($fail === 0 ? 0 : 1);
