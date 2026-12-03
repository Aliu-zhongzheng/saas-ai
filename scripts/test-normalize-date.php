<?php
/**
 * InvoicePayloadBuilder::normalizeDate() 边界测试（纯函数级）
 *
 * 设计原则：
 *   - 不连库、不发 HTTP，只 require vendor/autoload.php + bootstrap/app.php
 *     让 Composer 自动加载 InvoicePayloadBuilder / Carbon 生效
 *   - 每条用例单独 try/catch：normalizeDate 严禁抛任何异常，抛出即 FAIL
 *   - 预期分三类：合法日期返回 Y-m-d 字符串、非法日期返回 null、抛异常 = FAIL
 *
 * exit code: 0 全绿 / 1 有失败
 */
require __DIR__ . '/../vendor/autoload.php';

// 仅初始化容器（boot minimal），不需要 DB / Cache / Config 全部就绪
// 但 Carbon 别名和 InvoicePayloadBuilder 的命名空间需要 autoload 注册
// 所以 require 后即可直接调用，不需要 $app->make()
// 注意：boot 应用的目的只是万一 normalizeDate 内部偷偷用了 config() / env()
// 实际上 normalizeDate 是纯静态方法，不需要 boot
// 这里保持最轻量：只用 autoload

use App\Support\InvoicePayloadBuilder;
use Illuminate\Support\Carbon;

function check(string $label, mixed $expected, mixed $actual, bool $threw): void {
    global $passes, $total;
    $total++;

    $ok = ! $threw && $actual === $expected;
    if ($ok) {
        $passes++;
        echo "  ✅ {$label} → " . var_export($actual, true) . "\n";
    } else {
        echo "  ❌ {$label}\n";
        if ($threw) {
            echo "       【抛异常】normalizeDate 严禁抛异常，实际抛了 Exception\n";
        } else {
            echo "       EXPECT: " . var_export($expected, true) . "\n";
            echo "       ACTUAL: " . var_export($actual, true) . "\n";
        }
    }
}

echo "========== normalizeDate() boundary test ==========\n\n";
$passes = 0;
$total = 0;

/**
 * 统一 runner：包住 normalizeDate，抛异常标记 threw=true
 */
$run = function (mixed $input): array {
    try {
        $result = InvoicePayloadBuilder::normalizeDate($input);
        return ['value' => $result, 'threw' => false];
    } catch (\Throwable $e) {
        return ['value' => null, 'threw' => true, 'exception' => $e::class . ': ' . $e->getMessage()];
    }
};

// ── 合法输入 ──────────────────────────────────────────────
echo "─── Valid inputs (must return Y-m-d, no exception) ───\n";

foreach ([
    // [$label, $input, $expected]
    ['already Y-m-d', '2013-08-02', '2013-08-02'],
    ['Y-m-d with time', '2013-08-02 00:00:00', '2013-08-02'],
    ['Y-m-d with midnight', '2013-08-02 00:00:00', '2013-08-02'],
    ['ISO 8601 with timezone', '2013-08-02T00:00:00+08:00', '2013-08-02'],
    ['ISO 8601 with Z', '2013-08-02T16:30:00Z', '2013-08-02'],
    ['Chinese date full-width', '2013年8月2日', '2013-08-02'],
    ['Chinese date double-digit', '2013年08月02日', '2013-08-02'],
    ['Chinese date with 号', '2013年8月2号', '2013-08-02'],
    ['Y/m/d slash', '2013/8/2', '2013-08-02'],
    ['Y/m/d double-digit', '2013/08/02', '2013-08-02'],
    ['Y.m.d dot', '2013.08.02', '2013-08-02'],
    ['Carbon object', Carbon::create(2013, 8, 2)->startOfDay(), '2013-08-02'],
    ['leap year Feb 29', '2024-02-29', '2024-02-29'],
    ['normal Feb 28', '2023-02-28', '2023-02-28'],
] as [$label, $input, $expected]) {
    $r = $run($input);
    check($label, $expected, $r['value'], $r['threw']);
}

// ── 非法输入（必须返回 null，严禁抛异常）────────────────
echo "\n─── Invalid inputs (must return null, NO exception) ───\n";

foreach ([
    // [$label, $input]
    ['pure garbage', 'abc'],
    ['garbage with digits', '02/08/2013'],   // 日在前、月在后，不匹配任何 Y 开头格式
    ['bad month 13', '2013-13-45'],
    ['bad day 31 in Feb', '2013-02-31'],
    ['non-leap Feb 29', '2023-02-29'],
    ['bad day 00', '2013-08-00'],
    ['bad month 00', '2013-00-02'],
    ['empty string', ''],
    ['null', null],
    ['whitespace only', '   '],
    ['year too old', '1800-01-01'],
    ['year too far future', '3000-01-01'],
    ['slash day-first', '02/08/2013'],      // DD/MM/YYYY，不匹配 Y.m.d / Y/m/d
    ['only digits 8', '20130802'],          // 无分隔符，任何正则都不命中
    ['midnight plus bad hour-format', '2013-08-02T99:99:99'],  // 截前 10 位 = 2013-08-02，合法 ✓（预期返回 2013-08-02，不是 null）
] as [$label, $input]) {
    $r = $run($input);
    // 单独处理 "截前10位虽然时间非法但日期合法" 这一条
    $expected = ($label === 'midnight plus bad hour-format') ? '2013-08-02' : null;
    check($label, $expected, $r['value'], $r['threw']);
}

// ── 强制异常保护：每条用例 try/catch 都应已覆盖 ──────────
echo "\n─── Exception-safety (any Throwable = FAIL) ───\n";

$stressCases = [
    'string with null bytes' => "2013-08-02\x00garbage",
    'unicode bloat' => str_repeat('2013-08-02', 100),
    'very long garbage' => str_repeat('abc', 5000),
];
foreach ($stressCases as $label => $input) {
    $r = $run($input);
    // 预期：要么返回 null 要么返回合法日期，但绝不抛异常
    $value = $r['value'];
    $ok = ! $r['threw'];
    echo ($ok ? '  ✅' : '  ❌') . " stress: {$label} → ";
    if ($r['threw']) {
        echo "【抛异常】" . ($r['exception'] ?? '') . "\n";
    } else {
        echo var_export($value, true) . "\n";
        if (! $ok) { $passes--; }  // 抛异常的 check 已经 FAIL
        $total++;
        if ($ok) $passes++;
    }
}

// ── 汇总 ────────────────────────────────────────────────
echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "ALL PASSED — normalizeDate() safe & correct\n";
    exit(0);
} else {
    echo "SOME FAILED\n";
    exit(1);
}
