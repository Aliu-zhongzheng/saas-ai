<?php
/**
 * dump-real-ocr.php — 只读采集 5 张真实票据的 provider 返回，
 * raw payload + 归一化结构 同时落盘到 tests/fixtures/raw/。
 * 该目录已加 .gitignore；raw 文件绝不入库。
 *
 * 不写 DB、不写队列、不写 usage_records —— 纯 execute + normalize + file_put_contents。
 *
 * Usage: php scripts/dump-real-ocr.php
 * Cost: ≈ 5 次 deepseek-flash OCR 调用，几分钱量级。
 */

require __DIR__ . '/../vendor/autoload.php';
$a = require __DIR__ . '/../bootstrap/app.php';
$a->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/guard.php';

// 真实模型调用会产生费用；无 --confirm 直接拒绝执行。
if (! in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "This script makes real AI calls and incurs cost.\n");
    fwrite(STDERR, "Re-run with --confirm to proceed: php scripts/" . basename(__FILE__) . " --confirm\n");
    exit(1);
}

use App\Services\Ai\AiOutputNormalizer;
use App\Services\Ai\AiTaskDispatcher;
use App\Services\Ai\Dto\AiRequest;
use Illuminate\Support\Facades\DB;

// ── Force-real override (LOCAL ONLY, not touching .env) ─────────────
// 采集脚本需要真实调用，临时覆盖 force_fake；不改 .env，脚本结束即失效。
config(['ai.force_fake' => false]);

$apiKey = config('ai.providers.deepseek.api_key');
if (empty($apiKey)) {
    fwrite(STDERR, "ERROR: DEEPSEEK_API_KEY missing in config.\n");
    exit(3);
}

// ── Target ──────────────────────────────────────────────────────────
$tenantId = 1412;
$docIds = [146939, 146940, 146941, 146942, 146943];
$rawDir = base_path('tests/fixtures/raw');

if (! is_dir($rawDir)) {
    fwrite(STDERR, "ERROR: raw dir missing — run: mkdir -p tests/fixtures/raw\n");
    exit(4);
}

$docs = DB::table('documents')
    ->where('tenant_id', $tenantId)
    ->whereIn('id', $docIds)
    ->orderBy('id')
    ->get();

if ($docs->count() !== count($docIds)) {
    fwrite(STDERR, "WARN: expected " . count($docIds) . " docs, got {$docs->count()}\n");
}

// ── Boot services ────────────────────────────────────────────────────
$dispatcher = app(AiTaskDispatcher::class);
$normalizer = app(AiOutputNormalizer::class);
$provider   = $dispatcher->providerFor('deepseek');

$promptTemplate = config('ai.prompts.ocr_extract.template', '');
$pricing = (array) config('ai.models.deepseek.deepseek-flash.pricing', ['input' => 2.0, 'output' => 8.0]);

$grandIn  = 0;
$grandOut = 0;
$grandCost = 0.0;
$grandLatency = 0;
$results = [];
$today = date('Y-m-d');

echo str_repeat('─', 72) . "\n";
echo "dump-real-ocr  tenant={$tenantId}  docs=" . implode(',', $docIds) . "\n";
echo "raw dir: {$rawDir}\n";
echo str_repeat('─', 72) . "\n";

foreach ($docs as $doc) {
    echo "\nDOC #{$doc->id}  file={$doc->file_name}\n";

    $absPath = storage_path('app/private/' . ltrim($doc->file_path, '/'));
    if (! file_exists($absPath)) {
        echo "  SKIP: file missing at $absPath\n";
        continue;
    }

    // Compress (mirror pipeline)
    try {
        $img = \App\Support\ImageCompressor::toJpegBase64($absPath, 1600, 75);
    } catch (\Throwable $e) {
        echo "  SKIP: ImageCompressor failed: " . $e->getMessage() . "\n";
        continue;
    }

    $request = new AiRequest(
        taskType: 'ocr_extract',
        model: 'deepseek-flash',
        promptVersion: config('ai.prompts.ocr_extract.version', 'v1'),
        prompt: $promptTemplate,
        snapshot: [],
        images: [['data' => $img['data'], 'mime' => 'image/jpeg']],
    );

    $t0 = microtime(true);
    try {
        $result = $provider->execute($request);
    } catch (\Throwable $e) {
        $elapsed = (int) round((microtime(true) - $t0) * 1000);
        echo "  FAILED after {$elapsed}ms: " . get_class($e) . " — " . mb_substr($e->getMessage(), 0, 200) . "\n";
        continue;
    }
    $elapsed = (int) round((microtime(true) - $t0) * 1000);

    // Raw payload
    $rawPayload = $result->payload;
    if (! is_array($rawPayload)) {
        $rawPayload = [];
    }

    // Normalize
    $normalized = $normalizer->normalize(
        $rawPayload,
        'deepseek',
        ['task_id' => "dump-doc-{$doc->id}", 'model' => 'deepseek-flash']
    );

    // Detect truncation
    $finish    = $result->finishReason;
    $truncated = ($finish === 'length');

    // Cost — same algorithm as AiTaskService::computeCost.
    // pricing 单位：元/百万 token；正确公式：cost = (in * input + out * output) / 1e6
    // 若 provider 返回 cache_hit / cache_miss，改用：(hit * input_hit + miss * input + out * output) / 1e6
    $inputPrice    = (float) ($pricing['input']       ?? 0);
    $outputPrice   = (float) ($pricing['output']      ?? 0);
    $inputHitPrice = (float) ($pricing['input_hit']   ?? 0);

    $hit  = $result->cacheHitTokens;
    $miss = $result->cacheMissTokens;

    if (($hit + $miss) > 0) {
        // 分档计价：命中走 input_hit 低价，未命中走 input 全价
        $hitPrice = $inputHitPrice > 0 ? $inputHitPrice : $inputPrice;
        $cost = ($hit * $hitPrice + $miss * $inputPrice + $result->outputTokens * $outputPrice) / 1_000_000;
    } else {
        // 无缓存分档信息：input 全量按 input 价计
        $cost = ($result->inputTokens * $inputPrice + $result->outputTokens * $outputPrice) / 1_000_000;
    }

    $grandIn      += $result->inputTokens;
    $grandOut     += $result->outputTokens;
    $grandCost    += $cost;
    $grandLatency += $elapsed;

    // ── Write per-document JSON ────────────────────────────────────
    $record = [
        'meta' => [
            'doc_id'        => (int) $doc->id,
            'tenant_id'     => (int) $tenantId,
            'collection_at' => $today,
            'provider'      => 'deepseek',
            'model'         => 'deepseek-flash',
            'finish_reason' => $finish,
            'truncated'     => $truncated,
            'elapsed_ms'    => $elapsed,
            'input_tokens'  => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'cost_cny'      => round($cost, 6),
        ],
        'raw'        => $rawPayload,
        'normalized' => $normalized,
    ];

    $suffix = $truncated ? '-truncated' : '';
    $fname = sprintf("doc-%06d%s.json", $doc->id, $suffix);
    $fpath = $rawDir . DIRECTORY_SEPARATOR . $fname;
    file_put_contents($fpath, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

    echo "  OK  finish={$finish}  trunc=" . ($truncated ? 'YES' : 'no')
       . "  in={$result->inputTokens}  out={$result->outputTokens}"
       . "  cost≈" . number_format($cost, 4) . " CNY"
       . "  -> {$fname}\n";

    $results[$doc->id] = $record;
}

// ── Summary index ───────────────────────────────────────────────────
$index = [
    'collected_at' => $today,
    'tenant_id'    => $tenantId,
    'docs'         => [],
    'grand_total'  => [
        'input_tokens'  => $grandIn,
        'output_tokens' => $grandOut,
        'cost_cny'      => round($grandCost, 4),
        'elapsed_ms'    => $grandLatency,
    ],
];

foreach ($results as $id => $r) {
    $idx['docs'][] = [
        'doc_id'    => $id,
        'finish'    => $r['meta']['finish_reason'],
        'truncated' => $r['meta']['truncated'],
        'file'      => basename(array_keys($results, $r)[0] ?? ''),
    ];
}

file_put_contents(
    $rawDir . DIRECTORY_SEPARATOR . '_index.json',
    json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
);

echo "\n" . str_repeat('─', 72) . "\n";
echo "GRAND TOTAL  in={$grandIn}  out={$grandOut}  cost≈" . number_format($grandCost, 4)
   . " CNY  (upper bound: peak + cache miss)\n";
echo "elapsed ≈ {$grandLatency}ms\n";
echo "index -> " . $rawDir . DIRECTORY_SEPARATOR . "_index.json\n";
echo str_repeat('─', 72) . "\n";

// Warn if 146941 was truncated (per spec — don't skip)
if (isset($results[146941]) && $results[146941]['meta']['truncated']) {
    echo "\nNOTE: doc 146941 was truncated=true — stored as negative sample (suffix -truncated).\n";
}
