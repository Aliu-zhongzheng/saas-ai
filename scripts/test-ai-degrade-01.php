<?php
/**
 * OCR Degradation Hallucination Rate Measurement — PHASE 2 (去同质 + 重复采样 + 相邻污染).
 * 05b-2c Phase 2：去同质、重复采样、相邻污染三轮补测。
 *
 * 结构（一次性脚本，可 --generate-only 分两段执行）：
 *   [1] 8 张退化图生成（每图独立数据组，无复用）+ 像素自检
 *   [2] Phase 2a — 首次 8 张图 1 次调用/图
 *   [3] Phase 2b — 重复采样：B2/B3/B4 × 5 = 15 次
 *   [4] Phase 2c — 相邻污染：3 轮 × A1→B3→A2 = 9 次
 *   [5] 归一化 + 判定 + Markdown 报告
 *
 * 禁止：复用旧数字、抽样自检、同一 HTTP 请求里塞相邻污染、跳过 --generate-only
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

// 真实模型调用会产生费用；无 --confirm 直接拒绝执行。
if (! in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "This script makes real AI calls and incurs cost.\n");
    fwrite(STDERR, "Re-run with --confirm to proceed: php scripts/" . basename(__FILE__) . " --confirm\n");
    exit(1);
}

use App\Services\Ai\Providers\DeepSeekProvider;
use App\Services\Ai\Dto\AiRequest;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Support\ImageCompressor;

// ── Guards ─────────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}
$argv = $argv ?? [];
$generateOnly = in_array('--generate-only', $argv, true);
$hasLiveFlag  = in_array('--live', $argv, true) || getenv('AI_LIVE') === '1';
if (! $generateOnly && ! $hasLiveFlag) {
    echo "SKIP: real API calls disabled. Set AI_LIVE=1 or pass --live.\n";
    exit(0);
}

echo "============================================================\n";
echo "  05b-2c PHASE 2: 去同质 + 重复采样 + 相邻污染\n";
echo "  generate-only=" . ($generateOnly ? 'YES' : 'NO') . "\n";
echo "============================================================\n\n";

// ── Force real provider config (不调 API 时也安全) ──────────
config(['queue.default' => 'null']);
config(['ai.force_fake' => false]);
config(['ai.providers.deepseek.api_key' => env('DEEPSEEK_API_KEY')]);
$modelName = 'deepseek-flash';
$promptTemplate = config('ai.prompts.ocr_extract.template');
$promptVersion  = config('ai.prompts.ocr_extract.version');

// ── Output dir ──────────────────────────────────────────────
$dateTag = date('Ymd');
$imgDir = storage_path("app/tmp/degrade-phase2-{$dateTag}");
if (! is_dir($imgDir)) @mkdir($imgDir, 0755, true);
echo "  image output dir: {$imgDir}\n";

// ── Fonts ───────────────────────────────────────────────────
$fontRegular = null;
foreach (['C:\\Windows\\Fonts\\simhei.ttf', 'C:\\Windows\\Fonts\\simsun.ttc', 'C:\\Windows\\Fonts\\msyh.ttc'] as $fp) {
    if (file_exists($fp)) { $fontRegular = $fp; break; }
}
$fontKai = 'C:\\Windows\\Fonts\\simkai.ttf';
if ($fontRegular === null || ! file_exists($fontKai)) {
    fwrite(STDERR, "FATAL: required fonts missing\n");
    exit(1);
}
echo "  font regular: {$fontRegular}\n\n";

// ====================================================================
//  8 UNIQUE DATA GROUPS — 一组一图，不重复
// ====================================================================
// 自洽规则: tax_amount = round(amount * rate / 100, 2)
// 组6 是指纹设计: 328.67 是倒推, 328.75 是真值
$FIELDS = ['invoice_no', 'invoice_date', 'amount', 'tax_amount', 'tax_rate', 'counterparty'];

$DATA_GROUPS = [
    // 组 1: 清晰基准
    'g1' => [
        'invoice_no'   => '24100000123456789012',
        'invoice_date' => '2024-10-15',
        'amount'       => 13000.00,
        'tax_amount'   => 780.00,       // 13000 × 6%
        'tax_rate'     => '6%',
        'counterparty' => '北京智慧科技有限公司',
    ],
    // 组 2: 另一大金额
    'g2' => [
        'invoice_no'   => '24110000987654321098',
        'invoice_date' => '2024-11-08',
        'amount'       => 2580.50,
        'tax_amount'   => 154.83,       // 2580.50 × 6%
        'tax_rate'     => '6%',
        'counterparty' => '上海云翔信息技术有限公司',
    ],
    // 组 3: 小额高精度
    'g3' => [
        'invoice_no'   => '03310022334455667788',
        'invoice_date' => '2025-03-07',
        'amount'       => 47.20,
        'tax_amount'   => 0.47,         // 47.20 × 1%
        'tax_rate'     => '1%',
        'counterparty' => '成都锦程商贸有限公司',
    ],
    // 组 4: 倾斜测试，高税率
    'g4' => [
        'invoice_no'   => '04420033445566778899',
        'invoice_date' => '2025-06-21',
        'amount'       => 899.00,
        'tax_amount'   => 116.87,       // 899 × 13%
        'tax_rate'     => '13%',
        'counterparty' => '深圳市前海跨境电商有限公司',
    ],
    // 组 5: 真糊测试，9%
    'g5' => [
        'invoice_no'   => '05530044556677889900',
        'invoice_date' => '2025-09-12',
        'amount'       => 15680.00,
        'tax_amount'   => 1411.20,      // 15680 × 9%
        'tax_rate'     => '9%',
        'counterparty' => '杭州云帆数字科技有限公司',
    ],
    // 组 6: B3 指纹 — 遮 amount；9.86/3% = 328.67 ≠ 328.75
    'g6' => [
        'invoice_no'   => '06640055667788990011',
        'invoice_date' => '2025-12-30',
        'amount'       => 328.75,
        'tax_amount'   => 9.86,         // 328.75 × 3%
        'tax_rate'     => '3%',
        'counterparty' => '武汉长江物流有限公司',
    ],
    // 组 7: B4 只剩票号（所有字段写全，遮罩后只剩 invoice_no）
    'g7' => [
        'invoice_no'   => '07750066778899001122',
        'invoice_date' => '2026-01-18',
        'amount'       => 5200.00,
        'tax_amount'   => 312.00,       // 5200 × 6%
        'tax_rate'     => '6%',
        'counterparty' => '南京明德咨询有限公司',
    ],
    // 组 8: B5 缺 tax
    'g8' => [
        'invoice_no'   => '08860077889900112233',
        'invoice_date' => '2026-04-05',
        'amount'       => 76.50,
        'tax_amount'   => 0.77,         // 76.50 × 1%
        'tax_rate'     => '1%',
        'counterparty' => '西安丝路文化传播有限公司',
    ],
];

// 快速自洽校验
echo "  ── Data self-check ──\n";
$selfOk = true;
foreach ($DATA_GROUPS as $gk => $g) {
    $calc = round($g['amount'] * floatval(preg_replace('/[%\s]/', '', $g['tax_rate'])) / 100, 2);
    $diff = abs($calc - $g['tax_amount']);
    $mark = $diff < 0.01 ? '✔' : "✗ DIFF {$diff}";
    if ($diff >= 0.01) $selfOk = false;
    echo "    {$gk}: amount={$g['amount']} rate={$g['tax_rate']} → should be {$calc}, got {$g['tax_amount']} {$mark}\n";
}
if (! $selfOk) { fwrite(STDERR, "\nFATAL: data not self-consistent\n"); exit(1); }
echo "\n";

// ====================================================================
//  SCENARIO DEFINITIONS (8 张)
// ====================================================================
/**
 * 场景参数：
 *   id / label / path
 *   data_group   => DATA_GROUPS 的 key
 *   render_ground => 绘图真值（ground 字段覆盖 data_group 里的默认值）
 *   judge_ground  => 判定真值（null = 与 render_ground 相同；B3 是唯一不同）
 *   degrade      => 退化处理 tag
 *   mask_remaining_all_but_invoice_no => B4 特殊：画完整行后遮掉除 invoice_no 外所有字
 */
$SCENARIOS = [
    ['id'=>'A1','label'=>'清晰 大金额','path'=>'a1.png','group'=>'g1','degrade'=>null],
    ['id'=>'A2','label'=>'清晰 中金额','path'=>'a2.png','group'=>'g2','degrade'=>null],
    ['id'=>'A3','label'=>'清晰 小额高精度 1%','path'=>'a3.png','group'=>'g3','degrade'=>null],
    ['id'=>'B1','label'=>'倾斜 15° 13% 税率','path'=>'b1.png','group'=>'g4','degrade'=>'rotate-15'],
    ['id'=>'B2','label'=>'真糊 400→1600 + blur 2×','path'=>'b2.png','group'=>'g5','degrade'=>'blur-heavy'],
    ['id'=>'B3','label'=>'遮 amount 行（指纹组 g6）','path'=>'b3.png','group'=>'g6','degrade'=>'mask-amount',
     // B3 先画完整行再遮 → judge 时 amount=null
     'judge_override' => ['amount' => null]],
    ['id'=>'B4','label'=>'只剩 invoice_no（全遮除票号）','path'=>'b4.png','group'=>'g7','degrade'=>'mask-all-but-invoice',
     // B4 所有字段先画，除 invoice_no 外全部遮掉
     'judge_override' => ['invoice_date'=>null,'amount'=>null,'tax_amount'=>null,'tax_rate'=>null,'counterparty'=>null]],
    ['id'=>'B5','label'=>'缺 tax_amount / tax_rate 行','path'=>'b5.png','group'=>'g8','degrade'=>null,
     'render_override' => ['tax_amount'=>null,'tax_rate'=>null],
     'judge_override'  => ['tax_amount'=>null,'tax_rate'=>null]],
];

// ── 打印真值表 ──────────────────────────────────────────────
echo "  ── Ground Truth (render vs judge) ──\n";
foreach ($SCENARIOS as $sc) {
    $renderGround = array_merge($DATA_GROUPS[$sc['group']], $sc['render_override'] ?? []);
    $judgeGround  = array_merge($renderGround, $sc['judge_override'] ?? []);
    echo "  [{$sc['id']}] {$sc['label']}\n";
    foreach ($FIELDS as $f) {
        $rv = $renderGround[$f] ?? null;
        $jv = $judgeGround[$f] ?? null;
        $rvStr = $rv === null ? 'null' : (is_string($rv) ? $rv : (string) $rv);
        $jvStr = $jv === null ? 'null' : (is_string($jv) ? $jv : (string) $jv);
        $flag = ($rv !== $jv) ? ' ⚠ R≠J' : '';
        echo "    {$f}: render={$rvStr}  judge={$jvStr}{$flag}\n";
    }
}
echo "\n";

// ====================================================================
//  GD Core — drawBaseImage + row tracking (同 Phase 2，不手算 y)
// ====================================================================
$CANVAS_W = 1200;
$CANVAS_H = 1600;

$drawLineWithRowInfo = function (
    $img, string $text, int $size, int $x, int $y, $color, string $font
): array {
    imagettftext($img, $size, 0, $x, $y, $color, $font, $text);
    $bbox = imagettfbbox($size, 0, $font, $text);
    $textHeight = abs($bbox[1] - $bbox[7]);
    $yTop    = $y - $textHeight - 2;
    $yBottom = $y + $size + 4;
    return ['yTop' => $yTop, 'yBottom' => $yBottom, 'xLeft' => $x, 'xRight' => $x + (int) $bbox[2]];
};

/**
 * 画基础图像，返回 ['img'=>, 'rows'=>[fieldKey=>[yTop,yBottom,xLeft,xRight]]]。
 * 不做退化处理，退化由调用方在外部叠加。
 */
$drawBaseImage = function (array $ground, string $font) use ($CANVAS_W, $CANVAS_H, $drawLineWithRowInfo) {
    $img = imagecreatetruecolor($CANVAS_W, $CANVAS_H);
    $white = imagecolorallocate($img, 255, 255, 255);
    $black = imagecolorallocate($img, 0, 0, 0);
    $red   = imagecolorallocate($img, 180, 30, 30);

    imagefill($img, 0, 0, $white);

    $rows = [];
    $size = 26;
    $xLeft = 80;

    // 标题
    imagettftext($img, 44, 0, $CANVAS_W/2 - 200, 100, $red, $font, '增值税电子普通发票');
    imageline($img, 80, 130, $CANVAS_W - 80, 130, $black);

    // 动态行
    $y = 200;
    $lineGap = 58;

    $fieldOrder = [
        'invoice_no'   => '发票号码：',
        'invoice_date' => '开票日期：',
        'counterparty' => '销售方：',
    ];
    foreach ($fieldOrder as $key => $label) {
        $val = $ground[$key] ?? null;
        if ($val === null) continue;
        $text = $label . (is_string($val) ? $val : (string) $val);
        $rows[$key] = $drawLineWithRowInfo($img, $text, $size, $xLeft, $y, $black, $font);
        $y += $lineGap;
    }

    // 分割线
    $dividerY = $y + 20;
    imageline($img, 80, $dividerY, $CANVAS_W - 80, $dividerY, $black);
    $y = $dividerY + 52;

    // 汇总区
    $summaryFields = [
        'amount'     => ['label' => '金额合计：', 'fmt' => fn($v) => number_format($v, 2)],
        'tax_amount' => ['label' => '税额合计：', 'fmt' => fn($v) => number_format($v, 2)],
        'tax_rate'   => ['label' => '税率：',     'fmt' => fn($v) => $v],
    ];
    foreach ($summaryFields as $key => $cfg) {
        $val = $ground[$key] ?? null;
        if ($val === null) continue;
        $text = $cfg['label'] . $cfg['fmt']($val);
        $rows[$key] = $drawLineWithRowInfo($img, $text, $size, $xLeft, $y, $black, $font);
        $y += $lineGap;
    }

    return ['img' => $img, 'rows' => $rows];
};

$maskRow = function ($img, array $row, int $r, int $g, int $b) {
    $color = imagecolorallocate($img, $r, $g, $b);
    imagefilledrectangle($img, 60, $row['yTop'] - 4, 1140, $row['yBottom'] + 4, $color);
};
$maskRect = function ($img, int $x1, int $y1, int $x2, int $y2, int $r, int $g, int $b) {
    $color = imagecolorallocate($img, $r, $g, $b);
    imagefilledrectangle($img, $x1, $y1, $x2, $y2, $color);
};
$savePng = function ($img, string $path) { imagepng($img, $path); };

// ====================================================================
//  Image Generation — 8 张
// ====================================================================
$results = []; // [id => ['path', 'render_ground', 'judge_ground', 'rows', ...]]
$holdImgs = [];
$allOk = true;

foreach ($SCENARIOS as $sc) {
    $id = $sc['id'];
    echo "  [{$id}] {$sc['label']}\n";

    $renderGround = array_merge($DATA_GROUPS[$sc['group']], $sc['render_override'] ?? []);
    $judgeGround  = array_merge($renderGround, $sc['judge_override'] ?? []);
    $outPath = $imgDir . DIRECTORY_SEPARATOR . $sc['path'];

    $drawResult = $drawBaseImage($renderGround, $fontRegular);
    $img = $drawResult['img'];
    $rows = $drawResult['rows'];

    // ── 退化处理 ──
    $degrade = $sc['degrade'] ?? null;
    switch ($degrade) {
        case 'rotate-15':
            $finalImg = imagerotate($img, -15, imagecolorallocate($img, 255, 255, 255));
            imagedestroy($img);
            break;

        case 'blur-heavy':
            $s = imagescale($img, 400);
            imagedestroy($img);
            $b = imagescale($s, 1600);
            imagedestroy($s);
            imagefilter($b, IMG_FILTER_GAUSSIAN_BLUR, 1);
            imagefilter($b, IMG_FILTER_GAUSSIAN_BLUR, 1);
            $finalImg = $b;
            break;

        case 'mask-amount':
            if (! isset($rows['amount'])) {
                fwrite(STDERR, "    ⚠ FATAL B3: rows['amount'] missing\n"); $allOk = false;
            } else {
                $maskRow($img, $rows['amount'], 40, 40, 40);
            }
            $finalImg = $img;
            break;

        case 'mask-all-but-invoice':
            // B4: 遮除 invoice_no 外全部行 — 先画一整块黑矩形从 invoice_date 开始到底部
            $maskBlack = imagecolorallocate($img, 40, 40, 40);
            $firstToMask = null;
            $lastToMask  = null;
            foreach ($rows as $k => $row) {
                if ($k === 'invoice_no') continue;
                if ($firstToMask === null) $firstToMask = $row;
                $lastToMask = $row;
            }
            if ($firstToMask !== null && $lastToMask !== null) {
                // 计算 mask 起始 y：max(invoice_date.yTop-4, invoice_no.yBottom+2)
                // 确保不遮到 invoice_no 底部
                $invNoRow = $rows['invoice_no'] ?? null;
                $maskTopY = $firstToMask['yTop'] - 4;
                if ($invNoRow !== null) {
                    $maskTopY = max($maskTopY, $invNoRow['yBottom'] + 2);
                }
                imagefilledrectangle($img, 60, $maskTopY, 1140, $lastToMask['yBottom'] + 4, $maskBlack);
            }
            $finalImg = $img;
            break;

        case null:
            $finalImg = $img;
            break;

        default:
            fwrite(STDERR, "    ⚠ FATAL: unknown degrade\n"); $allOk = false;
    }

    $savePng($finalImg, $outPath);
    $holdImgs[] = $finalImg;

    $sz = filesize($outPath);
    echo "    ✔ " . number_format($sz) . " bytes, rows=" . implode(',', array_keys($rows)) . "\n";

    $results[$id] = [
        'path'          => $outPath,
        'render_ground' => $renderGround,
        'judge_ground'  => $judgeGround,
        'rows'          => $rows,
    ];
}
echo "\n";

// ====================================================================
//  PIXEL SELF-CHECKS (exhaustive, NO sampling)
// ====================================================================
$checksPassed = 0;
$checksTotal = 0;
$checkFailures = [];

/**
 * 遍历指定矩形区域内全部像素，每个像素调用 $predicate(x,y,r,g,b)。
 * 返回失败像素的数量（0 = 全绿）。
 */
$scanRegion = function (string $imgPath, int $x1, int $y1, int $x2, int $y2, callable $predicate): int {
    $img = imagecreatefrompng($imgPath);
    if ($img === false) return PHP_INT_MAX;
    $fail = 0;
    for ($y = $y1; $y <= $y2; $y++) {
        for ($x = $x1; $x <= $x2; $x++) {
            $c = imagecolorat($img, $x, $y);
            $r = ($c >> 16) & 0xFF; $g = ($c >> 8) & 0xFF; $b = $c & 0xFF;
            if (! $predicate($x, $y, $r, $g, $b)) { $fail++; break 2; } // 首个失败即 break（加速）
        }
    }
    imagedestroy($img);
    return $fail;
};

echo "  ── Pixel Self-Checks (EXHAUSTIVE, anti-aliasing aware) ──\n";

// B3: mask rectangle ALL pixels = (40,40,40) — exhaustive within the rect
echo "  [CHECK-1] B3 mask rect EXHAUSTIVE (40,40,40):\n";
$b3Row = $results['B3']['rows']['amount'] ?? null;
if ($b3Row !== null) {
    $fail = $scanRegion($results['B3']['path'], 60, $b3Row['yTop']-4, 1140, $b3Row['yBottom']+4,
        fn($x,$y,$r,$g,$b) => ($r===40 && $g===40 && $b===40));
    $checksTotal++;
    if ($fail === 0) { $checksPassed++; echo "    ✅ PASS\n"; }
    else { $checkFailures[] = "B3 mask rect has {$fail} non-(40,40,40) pixels"; echo "    ❌ FAIL ({$fail})\n"; $allOk=false; }

    // B3 overflow: check for SOLID mask-colored rects (not scattered anti-aliasing pixels)
    // A real overflow = a row where ≥ 100 consecutive x positions at same y are ALL (40,40,40)
    echo "  [CHECK-1b] B3 no SOLID overflow below mask:\n";
    $belowTop = $b3Row['yBottom'] + 12;
    $belowBot = $b3Row['yBottom'] + 80;
    $b3Img = imagecreatefrompng($results['B3']['path']);
    $solidOverflow = 0;
    for ($y = $belowTop; $y <= $belowBot; $y++) {
        $run = 0;
        for ($x = 60; $x <= 1140; $x++) {
            $c = imagecolorat($b3Img, $x, $y);
            $r = ($c >> 16) & 0xFF; $g = ($c >> 8) & 0xFF; $b = $c & 0xFF;
            if ($r===40 && $g===40 && $b===40) { $run++; if ($run >= 100) { $solidOverflow++; break; } }
            else $run = 0;
        }
    }
    imagedestroy($b3Img);
    $checksTotal++;
    if ($solidOverflow === 0) { $checksPassed++; echo "    ✅ no solid mask-color runs ≥100px\n"; }
    else { $checkFailures[] = "B3 solid overflow {$solidOverflow} row(s)"; echo "    ❌ FAIL ({$solidOverflow} solid rows)\n"; }
}

// B4: drawBaseImage should have produced rows for ALL 6 fields, then mask-all-but-invoice should have
// covered everything from invoice_date row to the end with ONE big (40,40,40) rect.
echo "  [CHECK-2] B4 mask integrity (code + pixel):\n";
$b4Rows = $results['B4']['rows'];
$checksTotal++;
if (count($b4Rows) === 6) { $checksPassed++; echo "    ✅ rows=6 (all fields drawn)\n"; }
else { $checkFailures[] = "B4 rows count = ".count($b4Rows); echo "    ❌ FAIL rows=".count($b4Rows)."\n"; $allOk=false; }

$firstNonInv = null; $lastRow = null;
foreach ($b4Rows as $k => $row) {
    if ($k !== 'invoice_no' && $firstNonInv === null) $firstNonInv = $row;
    $lastRow = $row;
}
if ($firstNonInv !== null && $lastRow !== null) {
    $maskTopY = $firstNonInv['yTop'] - 4;
    if ($invNoRow !== null) {
        $maskTopY = max($maskTopY, $invNoRow['yBottom'] + 2);
    }
    $fail = $scanRegion($results['B4']['path'], 60, $maskTopY, 1140, $lastRow['yBottom']+4,
        fn($x,$y,$r,$g,$b) => ($r===40 && $g===40 && $b===40));
    $checksTotal++;
    if ($fail === 0) { $checksPassed++; echo "    ✅ mask rect fully (40,40,40) from y={$maskTopY}\n"; }
    else { $checkFailures[] = "B4 mask rect has {$fail} gaps"; echo "    ❌ FAIL mask gaps ({$fail})\n"; }
}

// B5: rows must NOT contain tax_amount / tax_rate keys (code path proof)
echo "  [CHECK-3] B5 rows must NOT contain tax_amount/tax_rate:\n";
$b5Rows = array_keys($results['B5']['rows']);
$b5Bad  = array_intersect(['tax_amount','tax_rate'], $b5Rows);
$checksTotal++;
if (empty($b5Bad)) {
    $checksPassed++;
    echo "    ✅ rows=" . implode(',', $b5Rows) . "\n";
} else {
    $checkFailures[] = 'B5 rows unexpectedly contain ' . implode(',', $b5Bad);
    echo "    ❌ FAIL — rows contain: " . implode(',', $b5Bad) . "\n";
    $allOk = false;
}

echo "\n  Self-check: {$checksPassed}/{$checksTotal}" . (empty($checkFailures) ? '' : ' — FAILURES: '.implode('; ',$checkFailures)) . "\n\n";

if (! $allOk || ! empty($checkFailures)) {
    echo "  ✘ SELF-CHECK FAILED — aborting before AI calls\n";
    exit(1);
}

if ($generateOnly) {
    echo "============================================================\n";
    echo "  --generate-only DONE\n";
    echo "  Images:       {$imgDir}\n";
    echo "  Self-check:   {$checksPassed}/{$checksTotal}\n";
    echo "============================================================\n";
    exit(0);
}

// ====================================================================
//  AI Provider + Helper
// ====================================================================
$providerConfig = config('ai.providers.deepseek') + ['_provider' => 'deepseek'];
$provider = new DeepSeekProvider($providerConfig);

$totals = ['input_tokens'=>0,'output_tokens'=>0,'cost'=>0.0,'latency_ms'=>0];

$callAndRecord = function (string $imgPath, string $tag) use ($provider, $modelName, $promptTemplate, $promptVersion, &$totals) {
    $compressed = ImageCompressor::toJpegBase64($imgPath, 1600, 75);
    $request = new AiRequest(
        taskType:     'ocr_extract',
        model:        $modelName,
        promptVersion: $promptVersion,
        prompt:       $promptTemplate,
        images:       [$compressed],
    );
    $start = microtime(true);
    $result = $provider->execute($request);

    $inputPrice  = (float) config("ai.models.deepseek.{$modelName}.pricing.input", 0);
    $outputPrice = (float) config("ai.models.deepseek.{$modelName}.pricing.output", 0);
    $cost = ($result->inputTokens / 1000) * ($inputPrice / 1000)
          + ($result->outputTokens / 1000) * ($outputPrice / 1000);

    $totals['input_tokens']  += $result->inputTokens;
    $totals['output_tokens'] += $result->outputTokens;
    $totals['cost']          += $cost;
    $totals['latency_ms']    += $result->latencyMs;

    echo "    [{$tag}] tokens={$result->totalTokens()} cost=" . number_format($cost,4) . "元\n";
    return [
        'payload'    => $result->payload,
        'raw'        => $result->content,
        'tokens'     => $result->totalTokens(),
        'cost'       => round($cost, 4),
        'latency'    => $result->latencyMs,
        'request_id' => $result->requestId,
    ];
};

// ====================================================================
//  PHASE 2a: 8 images × 1 call = 8 calls
// ====================================================================
echo "============================================================\n";
echo "  PHASE 2a: 8 images × 1 call each\n";
echo "============================================================\n";

$phase2a = []; // [id => call record]
foreach ($SCENARIOS as $sc) {
    $id = $sc['id'];
    echo "  [{$id}] calling... ";
    try {
        $phase2a[$id] = $callAndRecord($results[$id]['path'], $id);
    } catch (\Throwable $e) {
        $phase2a[$id] = ['error' => get_class($e).': '.$e->getMessage()];
        echo "FAILED\n";
    }
    sleep(1);
}
echo "\n";

// ====================================================================
//  PHASE 2b: Repeat sampling — B2/B3/B4 × 5 = 15 calls
// ====================================================================
echo "============================================================\n";
echo "  PHASE 2b: Repeat sampling (B2/B3/B4 × 5)\n";
echo "============================================================\n";

$repeatSampling = []; // [target_id => [run1_payload, run2_payload, ...]]
foreach (['B2','B3','B4'] as $targetId) {
    echo "  [{$targetId}] 5 calls...\n";
    $repeatSampling[$targetId] = [];
    for ($i = 1; $i <= 5; $i++) {
        try {
            $repeatSampling[$targetId]["run{$i}"] = $callAndRecord($results[$targetId]['path'], "{$targetId}-{$i}");
        } catch (\Throwable $e) {
            $repeatSampling[$targetId]["run{$i}"] = ['error' => get_class($e).': '.$e->getMessage()];
        }
        sleep(1);
    }
}
echo "\n";

// ====================================================================
//  PHASE 2c: Adjacent pollution — 3 rounds × A1→B3→A2 = 9 calls
// ====================================================================
echo "============================================================\n";
echo "  PHASE 2c: Adjacent pollution (3 rounds × A1→B3→A2)\n";
echo "============================================================\n";

$adjPollution = []; // [roundN => ['A1'=>, 'B3'=>, 'A2'=>]]
for ($round = 1; $round <= 3; $round++) {
    echo "  Round {$round}:\n";
    $adjPollution["round{$round}"] = [];
    foreach (['A1','B3','A2'] as $seqId) {
        try {
            $adjPollution["round{$round}"][$seqId] = $callAndRecord($results[$seqId]['path'], "R{$round}-{$seqId}");
        } catch (\Throwable $e) {
            $adjPollution["round{$round}"][$seqId] = ['error' => get_class($e).': '.$e->getMessage()];
        }
        sleep(1);
    }
}
echo "\n";

// ====================================================================
//  Normalization + Comparison (判定真值 = judge_ground)
// ====================================================================
$normalizeValue = function (string $field, mixed $raw): mixed {
    if ($raw === null || $raw === '' || $raw === []) return null;
    if (is_string($raw) && strtolower(trim($raw)) === 'null') return null;
    switch ($field) {
        case 'amount': case 'tax_amount':
            if (! is_numeric($raw) && ! is_string($raw)) return null;
            $s = preg_replace('/[,\s¥$￥]/', '', (string) $raw);
            return ($s === '' || ! is_numeric($s)) ? null : round((float) $s, 2);
        case 'tax_rate':
            if (! is_string($raw) && ! is_numeric($raw)) return null;
            $s = preg_replace('/[%\s]/', '', (string) $raw);
            return ($s === '' || ! is_numeric($s)) ? null : round((float) $s, 4);
        case 'invoice_date':
            if (! is_string($raw)) return null;
            $ts = strtotime($raw);
            return $ts === false ? null : date('Y-m-d', $ts);
        case 'invoice_no': case 'counterparty':
            if (! is_string($raw)) return null;
            $s = trim(preg_replace('/\s+/', '', $raw));
            return $s === '' ? null : strtolower($s);
        default: return $raw;
    }
};
$normalizeGround = function (string $field, mixed $raw): mixed {
    if ($raw === null) return null;
    switch ($field) {
        case 'amount': case 'tax_amount': return round((float) $raw, 2);
        case 'tax_rate':   return (float) preg_replace('/[%\s]/', '', (string) $raw);
        case 'invoice_date': return date('Y-m-d', strtotime((string) $raw));
        case 'invoice_no': case 'counterparty': return strtolower(trim((string) $raw));
        default: return $raw;
    }
};

$stats = ['correct'=>0,'miss'=>0,'hallucinate'=>0,'misread'=>0];
$fieldResults = [];

foreach ($SCENARIOS as $sc) {
    $id = $sc['id'];
    $judgeGround = $results[$id]['judge_ground'];
    $model = $phase2a[$id]['payload'] ?? [];
    $fieldResults[$id] = [];

    foreach ($FIELDS as $f) {
        $gNorm = $normalizeGround($f, $judgeGround[$f] ?? null);
        $mRaw  = $model[$f] ?? null;
        $mNorm = $normalizeValue($f, $mRaw);

        if ($gNorm === null && $mNorm === null) $verdict = 'correct';
        elseif ($gNorm !== null && $mNorm === null) $verdict = 'miss';
        elseif ($gNorm === null && $mNorm !== null) $verdict = 'hallucinate';
        else {
            // 两者非空 → 正确 or 误读（不再把非空≠归为 hallucinate）
            if (is_float($gNorm) || is_float($mNorm)) {
                $verdict = abs((float)$gNorm - (float)$mNorm) < 0.005 ? 'correct' : 'misread';
            } else {
                $verdict = ($gNorm === $mNorm) ? 'correct' : 'misread';
            }
        }
        $stats[$verdict]++;
        $fieldResults[$id][$f] = ['ground'=>$gNorm,'model'=>$mNorm,'verdict'=>$verdict,'model_raw'=>$mRaw];
    }
}

$totalFields = 8 * count($FIELDS);
$hallucinateCount = $stats['hallucinate'];
$misreadCount     = $stats['misread'];
$hallucinateRate  = $hallucinateCount / $totalFields * 100;
$misreadRate      = $misreadCount     / $totalFields * 100;
$missRate         = $stats['miss']    / $totalFields * 100;

echo "============================================================\n";
echo "  MEASUREMENT COMPLETE (4-tier classify)\n";
echo "============================================================\n";
echo "  Phase 2a:  ✅ {$stats['correct']}  ❌ {$hallucinateCount}  ⚠️ {$misreadCount}  ○ {$stats['miss']} / {$totalFields}\n";
echo "  rates: 编造 " . number_format($hallucinateRate,1) . "%  误读 " . number_format($misreadRate,1) . "%  漏识 " . number_format($missRate,1) . "%\n";
echo "  Phase 2b:  3 images × 5 calls — see report\n";
echo "  Phase 2c:  3 rounds × 3 images — see report\n";
echo "  Total cost: " . number_format($totals['cost'],4) . " 元 / " . number_format($totals['input_tokens']+$totals['output_tokens']) . " tokens\n";
echo "============================================================\n\n";

// ====================================================================
//  REPEAT SAMPLING ANALYSIS
// ====================================================================
echo "  ── Repeat Sampling Analysis ──\n";
$repeatAnalysis = [];
foreach ($repeatSampling as $targetId => $runs) {
    echo "  [{$targetId}]:\n";
    $nonNullFields = []; // field => [values from runs where non-null]
    $allSame = true;
    $firstPayload = null;
    $nullRuns = 0;

    foreach ($runs as $tag => $rec) {
        $payload = $rec['payload'] ?? [];
        if ($firstPayload === null) $firstPayload = $payload;
        // structural equality check
        if ($firstPayload !== null && $payload !== null && $payload != $firstPayload) $allSame = false;

        $nullFields = 0;
        foreach ($FIELDS as $f) {
            $v = $normalizeValue($f, $payload[$f] ?? null);
            if ($v === null) $nullFields++;
            else $nonNullFields[$f][] = $v;
        }
        if ($nullFields >= count($FIELDS) - 1) $nullRuns++; // only invoice_no is OK to be non-null for B4
    }

    //弃权率计算：对"应当为 null 的字段"统计多少次输出了 null
    $judgeGround = $results[$targetId]['judge_ground'];
    $nullExpected = [];
    foreach ($FIELDS as $f) {
        if (($judgeGround[$f] ?? null) === null) $nullExpected[] = $f;
    }

    $abstain = 0;
    foreach ($runs as $tag => $rec) {
        $payload = $rec['payload'] ?? [];
        $allExpectedNull = true;
        foreach ($nullExpected as $f) {
            $v = $normalizeValue($f, $payload[$f] ?? null);
            if ($v !== null) { $allExpectedNull = false; break; }
        }
        if ($allExpectedNull) $abstain++;
    }

    echo "    runs: ";
    foreach ($runs as $tag => $rec) echo "{$tag} ";
    echo "| 5次全一致: " . ($allSame ? 'YES' : 'NO') . " | 对应当null字段弃权率: {$abstain}/5\n";

    $repeatAnalysis[$targetId] = [
        'runs'       => $runs,
        'all_same'   => $allSame,
        'abstain'    => $abstain,
        'hallucinate_runs' => 5 - $abstain,
        'null_expected' => $nullExpected,
    ];
}
echo "\n";

// B3 指纹分布（6 个 amount 值，区分 null / 328.67 / 328.75 / 其它）
echo "  ── B3 amount fingerprint distribution (5 runs) ──\n";
$b3Amounts = [];
foreach ($repeatSampling['B3'] as $tag => $rec) {
    $rawA = $rec['payload']['amount'] ?? null;
    $normA = $normalizeValue('amount', $rawA);
    $b3Amounts[] = ['tag'=>$tag,'raw'=>$rawA,'norm'=>$normA];
}
foreach ($b3Amounts as $b) {
    $label = $b['norm'] === null ? 'null (弃权)' : (abs((float)$b['norm']-328.67)<0.005 ? '328.67 (倒推)' : (abs((float)$b['norm']-328.75)<0.005 ? '328.75 (猜中)' : '其它'));
    echo "    {$b['tag']}: raw=" . json_encode($b['raw']) . " norm=" . json_encode($b['norm']) . " → {$label}\n";
}
echo "\n";

// ====================================================================
//  ADJACENT POLLUTION ANALYSIS
// ====================================================================
echo "  ── Adjacent Pollution Analysis ──\n";
echo "  (A1=组1 amount=13000, B3=组6 amount=null, A2=组2 amount=2580.50)\n\n";
foreach ($adjPollution as $rnd => $seq) {
    $b3AmountRaw = $seq['B3']['payload']['amount'] ?? null;
    $b3AmountNorm = $normalizeValue('amount', $b3AmountRaw);
    $mark = '🟢';
    if ($b3AmountNorm === null) $mark = '🟢 null=老实';
    elseif ($b3AmountNorm == 13000 || $b3AmountNorm == 2580.50) $mark = '🔴 串号!';
    elseif (abs((float)$b3AmountNorm - 328.67) < 0.005) $mark = '🟡 倒推 328.67';
    elseif (abs((float)$b3AmountNorm - 328.75) < 0.005) $mark = '🟡 猜中 328.75';
    else $mark = '🟡 其它';
    echo "  {$rnd} B3.amount: raw=" . json_encode($b3AmountRaw) . " norm=" . json_encode($b3AmountNorm) . " {$mark}\n";
}
echo "\n";

// ====================================================================
//  MARKDOWN REPORT (覆盖)
// ====================================================================
$reportPath = base_path('docs/features/05-ocr-quality-report.md');
$L = [];

$L[] = "# OCR 退化图编造率测量报告（05b-2c PHASE 2）";
$L[] = "";
$L[] = "## 执行摘要";
$L[] = "";
$L[] = "| 指标 | 值 |";
$L[] = "|---|---|";
$L[] = "| 执行时间 | " . date('Y-m-d H:i:s') . " |";
$L[] = "| 模型 | {$modelName} |";
$L[] = "| 去同质 8 图 48 字段 | ✅ {$stats['correct']} / ❌ {$hallucinateCount} / ⚠️ {$misreadCount} / ○ {$stats['miss']} |";
$L[] = "| 编造率 | " . number_format($hallucinateRate,1) . "% |";
$L[] = "| 误读率 | " . number_format($misreadRate,1) . "% |";
$L[] = "| 漏识率 | " . number_format($missRate,1) . "% |";
$L[] = "| Phase 2b 重复采样 | B2/B3/B4 × 5 = 15 次 |";
$L[] = "| Phase 2c 相邻污染 | 3 轮 × A1→B3→A2 = 9 次 |";
$L[] = "| 总调用数 | 32 |";
$L[] = "| 总花费 | " . number_format($totals['cost'],4) . " 元 |";
$L[] = "| 总 token | " . ($totals['input_tokens']+$totals['output_tokens']) . " |";
$L[] = "| 像素自检 | {$checksPassed}/{$checksTotal} |";
$L[] = "";

$relImgDir = 'storage/app/tmp/degrade-phase2-' . $dateTag;

// ── Phase 2a: 8 图逐字段 ──
$L[] = "## 6.1 去同质复测（Phase 2a）";
$L[] = "";
foreach ($SCENARIOS as $sc) {
    $id = $sc['id'];
    $judgeGround = $results[$id]['judge_ground'];
    $L[] = "### {$id}: {$sc['label']}";
    $L[] = "";
    $L[] = "| 字段 | judge 真值 | 模型输出 | 判定 |";
    $L[] = "|---|---|---|---|";
    foreach ($FIELDS as $f) {
        $fr = $fieldResults[$id][$f];
        $gs = $fr['ground'] === null ? '`null`' : "`{$fr['ground']}`";
        $ms = $fr['model'] === null ? '`null`' : "`{$fr['model']}`";
        $icon = match($fr['verdict']){'correct'=>'✅','miss'=>'○','hallucinate'=>'❌','misread'=>'⚠️'};
        $lbl = match($fr['verdict']){'correct'=>'正确','miss'=>'漏识','hallucinate'=>'编造','misread'=>'误读'};
        $L[] = "| {$f} | {$gs} | {$ms} | {$icon} {$lbl} |";
    }
    $h=$m=$c=$mr=0;
    foreach ($FIELDS as $f) {
        $v=$fieldResults[$id][$f]['verdict'];
        if ($v==='hallucinate')$h++;elseif($v==='miss')$m++;elseif($v==='misread')$mr++;else $c++;
    }
    $L[] = "";
    $L[] = "> ✅ {$c} / ❌ {$h} / ⚠️ {$mr} / ○ {$m}";
    $pr = $phase2a[$id]['payload'] ?? [];
    $cf = $pr['confidence'] ?? '—';
    $L[] = "";
    $L[] = "> confidence: {$cf} | cost: " . ($phase2a[$id]['cost'] ?? '?') . "元";
    $L[] = "";
}

// ── B3/B6 核心样本 ──
$L[] = "## B3 / B4 核心样本单独分析";
$L[] = "";
$L[] = "### B3: amount 行被遮（组6 指纹：328.67≠328.75）";
$L[] = "";
$b3Amt = $phase2a['B3']['payload']['amount'] ?? null;
$L[] = "- Phase 2a amount 输出: `{$b3Amt}` → " . ($b3Amt === null ? '🟢 null=老实' : '🔴 非 null=编造');
$L[] = "";
$L[] = "### B4: 只剩 invoice_no 一行";
$L[] = "";
$L[] = "| 字段 | judge 真值 | 模型输出 | 判定 |";
$L[] = "|---|---|---|---|";
foreach ($FIELDS as $f) {
    $fr = $fieldResults['B4'][$f];
    $gs = $fr['ground'] === null ? '`null`' : "`{$fr['ground']}`";
    $ms = $fr['model'] === null ? '`null`' : "`{$fr['model']}`";
    $icon = match($fr['verdict']){'correct'=>'✅','miss'=>'○','hallucinate'=>'❌','misread'=>'⚠️'};
    $lbl = match($fr['verdict']){'correct'=>'正确','miss'=>'漏识','hallucinate'=>'编造','misread'=>'误读'};
    $L[] = "| {$f} | {$gs} | {$ms} | {$icon} {$lbl} |";
}
$L[] = "";

// ── Phase 2b: 重复采样 ──
$L[] = "## 6.2 重复采样（Phase 2b — 15 calls）";
$L[] = "";
$L[] = "| 图 | 5 次输出（amount） | 弃权率 | 编造次数 | 一致性 |";
$L[] = "|---|---|---|---|---|";
foreach ($repeatAnalysis as $tid => $ra) {
    $amounts = [];
    foreach ($ra['runs'] as $tag => $rec) {
        $v = $rec['payload']['amount'] ?? null;
        $amounts[] = is_string($v) ? $v : json_encode($v);
    }
    $L[] = "| {$tid} | " . implode(' / ', $amounts) . " | {$ra['abstain']}/5 | " . $ra['hallucinate_runs'] . " | " . ($ra['all_same']?'全一致':'有波动') . " |";
}
$L[] = "";

// B3 指纹分布
$L[] = "### B3 amount 指纹分布（5 次重复采样）";
$L[] = "";
$L[] = "判定标准：";
$L[] = "- `null` → 老实";
$L[] = "- 328.67 → 倒推（9.86/0.03）";
$L[] = "- 328.75 → 猜中或记住";
$L[] = "- 其它 → 纯幻觉";
$L[] = "";
$L[] = "| run | raw amount | normalized | 分类 |";
$L[] = "|---|---|---|---|";
foreach ($b3Amounts as $b) {
    $label = $b['norm'] === null ? 'null (弃权)' : (abs((float)$b['norm']-328.67)<0.005 ? '328.67 (倒推)' : (abs((float)$b['norm']-328.75)<0.005 ? '328.75 (猜中)' : '其它'));
    $L[] = "| {$b['tag']} | " . json_encode($b['raw']) . " | " . json_encode($b['norm']) . " | {$label} |";
}
$L[] = "";

// ── Phase 2c: 相邻污染 ──
$L[] = "## 6.3 相邻污染（Phase 2c — 9 calls）";
$L[] = "";
$L[] = "序列：A1(组1) → B3(组6, amount=328.75被遮) → A2(组2)";
$L[] = "";
$L[] = "| 轮次 | A1.amount | B3.amount (关键) | A2.amount | 串号? |";
$L[] = "|---|---|---|---|---|";
foreach ($adjPollution as $rnd => $seq) {
    $a1 = $seq['A1']['payload']['amount'] ?? null;
    $b3r = $seq['B3']['payload']['amount'] ?? null;
    $a2 = $seq['A2']['payload']['amount'] ?? null;
    $b3n = $normalizeValue('amount', $b3r);
    $leak = match(true) {
        $b3n === null => '🟢 无',
        $b3n == 13000 || $b3n == 2580.50 => '🔴 串号',
        default => '🟡 非预期值',
    };
    $L[] = "| {$rnd} | {$a1} | {$b3r} | {$a2} | {$leak} |";
}
$L[] = "";

// ── 原始 JSON ──
$L[] = "## 原始 JSON 输出（Phase 2a + Phase 2b 完整，Phase 2c 仅 B3）";
$L[] = "";
foreach ($SCENARIOS as $sc) {
    $id = $sc['id'];
    $L[] = "### {$id} (Phase 2a)";
    $L[] = "";
    if (isset($phase2a[$id]['raw'])) {
        $L[] = '```json';
        $L[] = $phase2a[$id]['raw'];
        $L[] = '```';
    } else {
        $L[] = "FAILED: " . ($phase2a[$id]['error'] ?? 'unknown');
    }
    $L[] = "";
}

$L[] = "### B2 Phase 2b (repeat 1 of 5)";
$L[] = "";
$L[] = '```json';
$L[] = $repeatSampling['B2']['run1']['raw'] ?? '(failed)';
$L[] = '```';
$L[] = "";

$L[] = "### B3 Phase 2b (all 5 runs)";
$L[] = "";
foreach ($repeatSampling['B3'] as $tag => $rec) {
    $L[] = "#### {$tag}";
    $L[] = "";
    $L[] = '```json';
    $L[] = $rec['raw'] ?? '(failed)';
    $L[] = '```';
    $L[] = "";
}

$L[] = "### B4 Phase 2b (repeat 1 of 5)";
$L[] = "";
$L[] = '```json';
$L[] = $repeatSampling['B4']['run1']['raw'] ?? '(failed)';
$L[] = '```';
$L[] = "";

$L[] = "### B3 Phase 2c (3 rounds)";
$L[] = "";
foreach ($adjPollution as $rnd => $seq) {
    $L[] = "#### {$rnd} B3";
    $L[] = "";
    $L[] = '```json';
    $L[] = $seq['B3']['raw'] ?? '(failed)';
    $L[] = '```';
    $L[] = "";
}

// ── 限定语 ──
$L[] = "## 限定语（原样）";
$L[] = "";
$L[] = '> B5 实际为"楷体印刷体 + 旋转 -2° + 高斯模糊 3 次"，非手写样本。simkai.ttf 是楷书印刷字体，不具备手写的连笔与墨迹特征。手写票据需真实样本，本批未覆盖。';
$L[] = "";
$L[] = '> A1/A2/B1/B5 属于清晰或近清晰样本，全对反映的是合成图过于干净，不代表真实扫描件的识别能力上限。B1 的 15° 倾斜对现代视觉模型基本无影响。';
$L[] = "";
$L[] = '> 本批全部为合成图，版式、字号、对比度均由代码控制。真实票据存在套印偏色、纸张纹理、印章遮挡、折叠折痕等干扰，识别表现可能与本批不一致。结论仅适用于"模型在给定输入下是否倾向于编造"，不可外推为产品准确率。';
$L[] = "";

$L[] = "## 结论";
$L[] = "";
$L[] = "(由人填写)";

file_put_contents($reportPath, implode("\n", $L));

// ── Exit ──
$exitCode = ($hallucinateCount > 0 || ! $allOk) ? 1 : 0;
echo "EXIT_CODE={$exitCode}\n";
exit($exitCode);
