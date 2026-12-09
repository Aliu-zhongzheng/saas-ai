<?php
/**
 * sanitize-fixtures.php — 从 tests/fixtures/raw/ 读取采集到的真实返回，
 * 脱敏后生成 tests/fixtures/ai_ocr/ 下的回归 fixture。
 *
 * 脱敏规则：
 *   1. invoice_no      → TEST-<序号>
 *   2. counterparty    → 测试公司 A/B/C/D/E
 *   3. 金额字段 ×0.1   — 保持 amount / tax_amount / total_with_tax 勾稽关系
 *   4. null 原样保留
 *   5. tax_rate 字符串原样保留（"6%" / "1%"），这是要锁的格式特征
 *   6. confidence / is_invoice / invoice_date / item_name 原样保留
 *
 * 每个 fixture 是一个 JSON 文件，包含：
 *   - source:        来源 raw 文件名
 *   - collected_at:  采集日期
 *   - truncated:     是否负样本
 *   - supplier:      "deepseek"（normalizer 调用时用）
 *   - raw:           脱敏后的 provider payload
 *   - expected:      normalizer 对脱敏后 raw 的期望输出
 */

require __DIR__ . '/../vendor/autoload.php';
$a = require __DIR__ . '/../bootstrap/app.php';
$a->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Ai\AiOutputNormalizer;

$rawDir     = base_path('tests/fixtures/raw');
$fixtureDir = base_path('tests/fixtures/ai_ocr');

if (! is_dir($rawDir)) {
    fwrite(STDERR, "ERROR: {$rawDir} missing\n");
    exit(1);
}
if (! is_dir($fixtureDir)) {
    mkdir($fixtureDir, 0755, true);
}

// Counterparty aliases (5 slots, 5 docs)
$partyAliases = ['测试公司A', '测试公司B', '测试公司C', '测试公司D', '测试公司E'];

$normalizer = app(AiOutputNormalizer::class);
$files = glob($rawDir . '/doc-*.json');

$fixtureIndex = [];
$seq = 0;

foreach ($files as $rawFile) {
    $rawDoc = json_decode(file_get_contents($rawFile), true);
    if (! is_array($rawDoc) || ! isset($rawDoc['meta'], $rawDoc['raw'])) {
        echo "SKIP " . basename($rawFile) . " (bad structure)\n";
        continue;
    }

    $seq++;
    $meta    = $rawDoc['meta'];
    $payload = $rawDoc['raw'];

    // ── Sanitize payload ──────────────────────────────────────────
    $clean = $payload;

    // 1) invoice_no → TEST-<seq> (preserve null / absent)
    if (array_key_exists('invoice_no', $clean)) {
        $clean['invoice_no'] = $clean['invoice_no'] !== null && $clean['invoice_no'] !== ''
            ? sprintf('TEST-%03d', $seq)
            : $clean['invoice_no'];
    }

    // 2) counterparty → generic alias (preserve null / absent)
    if (array_key_exists('counterparty', $clean)) {
        $clean['counterparty'] = $clean['counterparty'] !== null && $clean['counterparty'] !== ''
            ? ($partyAliases[($seq - 1) % count($partyAliases)] ?? '测试公司')
            : $clean['counterparty'];
    }

    // 3) Monetary fields × 0.1 — keep nulls as null.
    //    Preserve numeric structure: int/float/integer-string all end up as float.
    foreach (['amount', 'tax_amount', 'total_with_tax'] as $moneyKey) {
        if (! array_key_exists($moneyKey, $clean)) continue;
        $v = $clean[$moneyKey];
        if ($v === null) {
            $clean[$moneyKey] = null;
            continue;
        }
        if (is_numeric($v)) {
            $clean[$moneyKey] = round((float) $v * 0.1, 2);
        }
        // non-numeric strings (e.g. "¥100") — leave to normalizer; but spec says
        // "数值结构不改" so we only touch numeric scalars.
    }

    // ── Run normalizer on sanitized payload ──────────────────────
    $expected = $normalizer->normalize($clean, 'deepseek', ['source' => basename($rawFile)]);

    // ── Build fixture ─────────────────────────────────────────────
    $isTruncated = ! empty($meta['truncated']);
    $truncSuffix = $isTruncated ? '-truncated' : '';
    $fixtureName = sprintf('fixture-%03d%s.json', $seq, $truncSuffix);

    $fixture = [
        // Source info (non-sensitive — only doc id / collection date)
        'source'       => basename($rawFile),
        'collected_at' => $meta['collection_at'] ?? null,
        'truncated'    => $isTruncated,
        'supplier'     => 'deepseek',
        'doc_id_hint'  => (int) ($meta['doc_id'] ?? 0), // helps manual correlation, not used by tests

        // Sanitized provider payload — this is what the test feeds to normalizer
        'raw' => $clean,

        // Expected normalizer output — this is what the test asserts against
        'expected' => $expected,
    ];

    file_put_contents(
        $fixtureDir . DIRECTORY_SEPARATOR . $fixtureName,
        json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );

    echo "OK  {$fixtureName}  truncated=" . ($isTruncated ? 'YES' : 'no')
       . "  raw_keys=" . implode(',', array_keys($clean))
       . "  norm_keys=" . implode(',', array_keys($expected)) . "\n";

    $fixtureIndex[] = $fixtureName;
}

file_put_contents(
    $fixtureDir . DIRECTORY_SEPARATOR . '_index.json',
    json_encode([
        'generated_at' => date('Y-m-d H:i:s'),
        'count'        => count($fixtureIndex),
        'files'        => $fixtureIndex,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
);

echo "\nDone. {$seq} fixtures written to {$fixtureDir}\n";
