<?php
/**
 * Part 1 — Read-only end-to-end OCR via real DeepSeek model.
 * 真实 DeepSeek OCR 端到端只读验证。
 *
 * 不写 documents、不写 ai_tasks、不写 usage_records —— 纯 execute + normalize 打印。
 * 脚本执行前必须保证 AI_FORCE_FAKE=false。
 *
 * Usage: php scripts/verify-real-ocr.php [single|batch]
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
use App\Services\Ai\Providers\FakeProvider;
use Illuminate\Support\Facades\Log;

$mode = $argv[1] ?? 'single';

// --- Safety gate ---
if (config('ai.force_fake')) {
    fwrite(STDERR, "ERROR: AI_FORCE_FAKE is still true — aborting before any real call.\n");
    exit(2);
}
$apiKey = config('ai.providers.deepseek.api_key');
if (empty($apiKey)) {
    fwrite(STDERR, "ERROR: DEEPSEEK_API_KEY missing in config.\n");
    exit(3);
}

$dispatcher = app(AiTaskDispatcher::class);
$normalizer = app(AiOutputNormalizer::class);
$provider = $dispatcher->providerFor('deepseek');

// Load target docs
$docIds = $mode === 'single' ? [146940] : [146939, 146940, 146941, 146942, 146943];
$docs = DB::table('documents')->whereIn('id', $docIds)->orderBy('id')->get();
if ($docs->isEmpty()) {
    fwrite(STDERR, "ERROR: no target docs.\n");
    exit(4);
}

// Get OCR prompt template
$promptTemplate = config('ai.prompts.ocr_extract.template', '');

// Summary table
$summary = [];
$grandTotalIn = 0;
$grandTotalOut = 0;
$grandTotalCost = 0.0;
$grandTotalLatency = 0;
$allUnknownKeys = [];

foreach ($docs as $doc) {
    echo "\n" . str_repeat('=', 80) . "\n";
    echo "DOC #{$doc->id}  file={$doc->file_name}  expected_amount={$doc->amount}\n";

    // Physical path
    $absPath = storage_path('app/private/' . ltrim($doc->file_path, '/'));
    if (! file_exists($absPath)) {
        echo "  SKIP: physical file missing at $absPath\n";
        continue;
    }

    // Compress to base64 (mirror AiTaskService image pipeline)
    try {
        $img = \App\Support\ImageCompressor::toJpegBase64($absPath, 1600, 75);
        $mime = 'image/jpeg';
    } catch (\Throwable $e) {
        echo "  SKIP: ImageCompressor failed: " . $e->getMessage() . "\n";
        continue;
    }

    $fullPrompt = $promptTemplate;
    $request = new AiRequest(
        taskType: 'ocr_extract',
        model: 'deepseek-flash',
        promptVersion: config('ai.prompts.ocr_extract.version', 'v1'),
        prompt: $fullPrompt,
        snapshot: [],
        images: [['data' => $img['data'], 'mime' => $mime]],
    );

    $t0 = microtime(true);
    try {
        $result = $provider->execute($request);
    } catch (\Throwable $e) {
        $elapsed = (int) round((microtime(true) - $t0) * 1000);
        echo "  FAILED after {$elapsed}ms: " . get_class($e) . " — " . mb_substr($e->getMessage(), 0, 200) . "\n";
        // If it's 401/403 we MUST stop the whole script per constraint #5
        if (str_contains($e->getMessage(), '401') || str_contains($e->getMessage(), '403') || str_contains($e->getMessage(), 'Unauthorized')) {
            fwrite(STDERR, "\nFATAL: API returned 401/403 — stopping. Check DEEPSEEK_API_KEY balance/validity.\n");
            exit(10);
        }
        continue;
    }

    $elapsed = (int) round((microtime(true) - $t0) * 1000);

    // Raw payload keys
    $rawPayload = $result->payload;
    if (! is_array($rawPayload)) {
        $rawPayload = [];
    }
    $rawKeys = array_keys($rawPayload);

    // Normalize
    try {
        $normalized = $normalizer->normalize(
            $rawPayload,
            'deepseek',
            ['task_id' => "verify-doc-{$doc->id}", 'model' => 'deepseek-flash', 'provider' => 'deepseek']
        );
    } catch (\Throwable $e) {
        echo "  NORMALIZE FAILED: " . $e->getMessage() . "\n";
        $normalized = $rawPayload;
    }

    // Compute cost — same algorithm as AiTaskService::computeCost.
    // pricing 单位：元/百万 token；正确公式：cost = (in * input + out * output) / 1e6
    // 若 provider 返回 cache_hit / cache_miss，改用分档价
    $pricing = (array) config('ai.models.deepseek.deepseek-flash.pricing', ['input' => 2.0, 'output' => 8.0, 'input_hit' => 0.04]);
    $inputTokens = $result->inputTokens;
    $outputTokens = $result->outputTokens;
    $inputPrice    = (float) ($pricing['input']       ?? 0);
    $outputPrice   = (float) ($pricing['output']      ?? 0);
    $inputHitPrice = (float) ($pricing['input_hit']   ?? 0);

    $hit  = $result->cacheHitTokens;
    $miss = $result->cacheMissTokens;

    if (($hit + $miss) > 0) {
        $hitPrice = $inputHitPrice > 0 ? $inputHitPrice : $inputPrice;
        $cost = ($hit * $hitPrice + $miss * $inputPrice + $outputTokens * $outputPrice) / 1_000_000;
    } else {
        $cost = ($inputTokens * $inputPrice + $outputTokens * $outputPrice) / 1_000_000;
    }

    $grandTotalIn += $inputTokens;
    $grandTotalOut += $outputTokens;
    $grandTotalCost += $cost;
    $grandTotalLatency += $elapsed;

    // --- Print ---
    echo "  success=YES  elapsed={$elapsed}ms  tokens in={$inputTokens} out={$outputTokens}  cost≈" . number_format($cost, 4) . " CNY  finish={$result->finishReason}\n";
    echo "\n  --- RAW PAYLOAD ---\n";
    echo json_encode($rawPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    echo "\n  --- NORMALIZED ---\n";
    echo json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

    // Track unknown keys (not in standard_keys nor in map aliases)
    $standardKeys = config('ai_output_maps.standard_keys', []);
    $map = (array) config('ai_output_maps.deepseek', (array) config('ai_output_maps.default', []));
    $allKnownAliases = [];
    foreach ($map as $std => $aliases) {
        foreach ((array) $aliases as $a) $allKnownAliases[] = $a;
        $allKnownAliases[] = $std; // standard key itself
    }
    $unknown = [];
    foreach ($rawKeys as $k) {
        if (! in_array($k, $standardKeys, true) && ! in_array($k, $allKnownAliases, true)) {
            $unknown[] = $k;
            $allUnknownKeys[$k] = true;
        }
    }

    // Normalized vs raw alias hit check
    $aliasedHit = [];
    foreach ($normalized as $stdKey => $val) {
        if (in_array($stdKey, $rawKeys, true)) continue; // standard key already present
        // Was it mapped from an alias?
        if (! isset($map[$stdKey])) continue;
        foreach ((array) $map[$stdKey] as $alias) {
            if (in_array($alias, $rawKeys, true)) {
                $aliasedHit[$stdKey] = "← $alias";
                break;
            }
        }
    }

    // Tax rate type check
    $rawTax = $rawPayload['tax_rate'] ?? '(absent)';
    $normTax = $normalized['tax_rate'] ?? '(absent)';
    echo "\n  raw_keys=" . implode(', ', $rawKeys) . "\n";
    echo "  unknown_keys=" . (empty($unknown) ? '(none)' : implode(', ', $unknown)) . "\n";
    echo "  aliased_hit=" . (empty($aliasedHit) ? '(none)' : json_encode($aliasedHit, JSON_UNESCAPED_UNICODE)) . "\n";
    echo "  raw_tax_rate=" . var_export($rawTax, true) . "  (type=" . gettype($rawTax) . ")  normalized_tax_rate=" . var_export($normTax, true) . "\n";
    echo "  raw_invoice_date=" . var_export($rawPayload['invoice_date'] ?? '(absent)', true) . "  normalized=" . var_export($normalized['invoice_date'] ?? '(absent)', true) . "\n";
    echo "  normalized_invoice_no=" . var_export($normalized['invoice_no'] ?? '(absent)', true) . "  normalized_amount=" . var_export($normalized['amount'] ?? '(absent)', true) . "\n";

    $emptyBoth = (empty($normalized['invoice_no']) || $normalized['invoice_no'] === null) &&
                 (! isset($normalized['amount']) || $normalized['amount'] === null || $normalized['amount'] === '' || $normalized['amount'] == 0);
    echo "  BOTH_EMPTY_NO_AND_AMOUNT=" . ($emptyBoth ? 'YES ⚠' : 'no') . "\n";

    $summary[] = [
        'id' => $doc->id,
        'file' => $doc->file_name,
        'raw_keys' => count($rawKeys),
        'unknown_keys' => implode(',', $unknown),
        'raw_tax_rate' => $rawTax,
        'norm_tax_rate' => $normTax,
        'norm_invoice_no' => $normalized['invoice_no'] ?? null,
        'norm_confidence' => $normalized['confidence'] ?? null,
        'elapsed_ms' => $elapsed,
        'tokens_in' => $inputTokens,
        'tokens_out' => $outputTokens,
        'cost_cny' => round($cost, 4),
    ];
}

// Grand summary
echo "\n" . str_repeat('=', 80) . "\n";
echo "GRAND SUMMARY (mode={$mode})\n";
echo str_repeat('-', 80) . "\n";
foreach ($summary as $s) {
    printf("#%d  %-30s  tax_norm=%-8s  inv=%-12s  conf=%s  cost=%.4f  tok_in=%d\n",
        $s['id'], mb_substr($s['file'], 0, 30, 'UTF-8'),
        var_export($s['norm_tax_rate'], true),
        var_export($s['norm_invoice_no'], true),
        var_export($s['norm_confidence'], true),
        $s['cost_cny'], $s['tokens_in']);
}
echo str_repeat('-', 80) . "\n";
echo "unknown keys seen across all docs: " . (empty($allUnknownKeys) ? '(none)' : implode(', ', array_keys($allUnknownKeys))) . "\n";
echo "grand total tokens: in={$grandTotalIn}  out={$grandTotalOut}\n";
echo "grand total cost ≈ " . number_format($grandTotalCost, 4) . " CNY (upper bound: input=$". config('ai.models.deepseek.deepseek-flash.pricing.input') . " + output=$" . config('ai.models.deepseek.deepseek-flash.pricing.output') . " per M tokens)\n";
echo "grand total latency: {$grandTotalLatency}ms\n";
echo "mode={$mode} — note: single call uses ~{$grandTotalIn} input tokens (≈ prompt + image base64); batch will multiply.\n";
