<?php
/**
 * Probe: verify Aliyun Bailian qwen3.5-ocr accepts our image input shape
 * before touching any production provider code.
 *
 * Covers 3 scenarios:
 *   A. Classic endpoint   https://dashscope.aliyuncs.com/compatible-mode/v1
 *   B. Workspace endpoint https://{WorkspaceId}.cn-beijing.maas.aliyuncs.com/compatible-mode/v1
 *   C. Public URL image   (对照 base64 是否被支持)
 *
 * Stop conditions (do NOT proceed to Step 1 if any hit):
 *   - base64 path returns 400/422 AND public URL path returns 200 → "URL-only, redesign needed"
 *   - All 401 → API key or region wrong
 *   - All 404 → base_url shape wrong, list what was tried
 *
 * Usage: php scripts/probe-aliyun-ocr.php [--confirm]
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/guard.php';

// ── cost guard ──────────────────────────────────────────────────
if (! in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "This script makes real AI calls and incurs cost.\n");
    fwrite(STDERR, "Re-run with --confirm to proceed: php scripts/" . basename(__FILE__) . " --confirm\n");
    exit(1);
}

use Illuminate\Support\Facades\Http;

// ── env ────────────────────────────────────────────────────────
$apiKey = (string) env('ALIYUN_OCR_API_KEY', '');
if ($apiKey === '') {
    fwrite(STDERR, "FATAL: ALIYUN_OCR_API_KEY is not set in .env\n");
    exit(1);
}

$envBaseUrl = (string) env('ALIYUN_OCR_BASE_URL', '');
$workspaceId = (string) env('ALIYUN_WORKSPACE_ID', '');
// Note: ALIYUN_OCR_BASE_URL is optional at probe stage — A/B are hardcoded trial URLs.
// The env var will be used in Step 3 config only after probe passes.

// ── fixtures ───────────────────────────────────────────────────
// pub-vat-special-gx.jpg does not exist in this repo; fall back to
// a real invoice we have in storage. Try several candidates.
// Prefer the synthetic test invoices (~153 KB real A4 scans) over the tiny
// c-doc-* placeholders: those are ~1 KB stubs that qwen3.5-ocr rejects with
// "image format is illegal", which would fake a "base64 unsupported" verdict.
// Tenant documents are deliberately NOT used — they are customer data.
$candidates = [
    __DIR__ . '/../storage/app/private/test/test-invoice-1795943869.jpg',
    __DIR__ . '/../storage/app/private/test/test-invoice-1795943350.jpg',
    __DIR__ . '/../storage/app/testing/test/test-invoice-1796282804.jpg',
];
$imgPath = '';
foreach ($candidates as $p) {
    if (is_file($p) && filesize($p) >= 20 * 1024) { $imgPath = $p; break; }
}
if ($imgPath === '') {
    fwrite(STDERR, "FATAL: no fixture image found. Tried:\n  " . implode("\n  ", $candidates) . "\n");
    exit(1);
}

$imgBinary = file_get_contents($imgPath);
if ($imgBinary === false) {
    fwrite(STDERR, "FATAL: cannot read {$imgPath}\n");
    exit(1);
}
$imgBase64 = base64_encode($imgBinary);
$imgMime   = 'image/jpeg';
// getimagesizefromstring() emits a warning on JPEGs carrying extra header bytes
// (EXIF/ICC padding). Image dimensions are only used for the banner line,
// so a warning here must never abort the probe.
try {
    $imgInfo = @getimagesizefromstring($imgBinary);
} catch (\Throwable $e) {
    $imgInfo = false;
}
$imgDim = is_array($imgInfo) ? "{$imgInfo[0]}x{$imgInfo[1]}" : 'unknown';

// Public URL from Aliyun official docs (Qwen-OCR API reference example)
$publicImgUrl = 'https://img.alicdn.com/imgextra/i2/O1CN01ktT8451iQutqReELT_!!6000000004408-0-tps-689-487.jpg';

echo "========== Aliyun OCR Probe ==========\n";
echo "fixture      : " . basename($imgPath) . "  ({$imgDim}, " . round(strlen($imgBinary)/1024) . " KB)\n";
echo "api_key      : " . substr($apiKey, 0, 6) . "..." . substr($apiKey, -4) . "\n";
echo "base64_len   : " . strlen($imgBase64) . " chars\n";
echo "public_url   : {$publicImgUrl}\n";
echo "========================================\n\n";

// ── scenarios ──────────────────────────────────────────────────
$scenarios = [];

// A. Classic endpoint + base64
$scenarios['A_classic_base64'] = [
    'label'   => 'A) Classic endpoint + base64 image',
    'base_url'=> 'https://cn-beijing.maas.qianwenaiapi.com/compatible-mode/v1',
    'payload' => buildPayload("data:{$imgMime};base64,{$imgBase64}"),
];

// B. Workspace endpoint + base64 (skip if no workspace ID configured)
if ($workspaceId !== '') {
    $scenarios['B_workspace_base64'] = [
        'label'   => "B) Workspace endpoint + base64 image (workspace={$workspaceId})",
        'base_url'=> "https://{$workspaceId}.cn-beijing.maas.aliyuncs.com/compatible-mode/v1",
        'payload' => buildPayload("data:{$imgMime};base64,{$imgBase64}"),
    ];
} else {
    echo "[SKIP B] ALIYUN_WORKSPACE_ID not set in .env — workspace endpoint scenario skipped.\n\n";
}

// C. Classic endpoint + public URL image (对照)
$scenarios['C_classic_public_url'] = [
    'label'   => 'C) Classic endpoint + public URL image (对照 base64 是否被支持)',
    'base_url'=> 'https://cn-beijing.maas.qianwenaiapi.com/compatible-mode/v1',
    'payload' => buildPayload($publicImgUrl),
];

if ($envBaseUrl !== '') {
    // Extra D: whatever the dev configured in .env
    $scenarios['D_env_base64'] = [
        'label'   => "D) ALIYUN_OCR_BASE_URL from .env + base64 image",
        'base_url'=> rtrim($envBaseUrl, '/'),
        'payload' => buildPayload("data:{$imgMime};base64,{$imgBase64}"),
    ];
}

/** Build payload matching DeepSeekProvider's shape exactly — NO response_format. */
function buildPayload(string $imageUrlField): array
{
    return [
        'model'       => 'qwen3.5-ocr',
        'messages'    => [[
            'role'    => 'user',
            'content' => [
                ['type' => 'image_url', 'image_url' => ['url' => $imageUrlField]],
                ['type' => 'text', 'text' => '只输出 JSON：{"invoice_no":"","amount":0}'],
            ],
        ]],
        'temperature' => 0,
        'stream'      => false,
        'max_tokens'  => 1024,
    ];
}

// ── run ────────────────────────────────────────────────────────
$results = [];
foreach ($scenarios as $key => $sc) {
    echo "--- {$sc['label']} ---\n";
    echo "POST " . rtrim($sc['base_url'], '/') . "/chat/completions\n";

    try {
        $r = Http::withToken($apiKey)
            ->timeout(120)
            ->acceptJson()
            ->post(
                rtrim($sc['base_url'], '/') . '/chat/completions',
                $sc['payload']
            );

        $status = $r->status();
        $bodyStr = $r->body();
        $body = $r->json() ?? [];

        echo "HTTP status : {$status}\n";
        echo "body head   : " . mb_substr($bodyStr, 0, 300) . "\n";

        // usage field names present
        $usage = $body['usage'] ?? [];
        $usageKeys = array_keys($usage);
        echo "usage keys  : [" . implode(', ', $usageKeys) . "]\n";
        foreach ($usageKeys as $k) {
            echo "  {$k} = " . var_export($usage[$k], true) . "\n";
        }
        if (isset($usage['prompt_tokens_details'])) {
            echo "  prompt_tokens_details = " . json_encode($usage['prompt_tokens_details']) . "\n";
        }
        if (isset($usage['completion_tokens_details'])) {
            echo "  completion_tokens_details = " . json_encode($usage['completion_tokens_details']) . "\n";
        }

        $content = (string) ($body['choices'][0]['message']['content'] ?? '');
        $finishReason = $body['choices'][0]['finish_reason'] ?? '(none)';
        echo "finish_reason: {$finishReason}\n";
        echo "content_len  : " . strlen($content) . "\n";
        if ($content !== '') {
            echo "content      : " . mb_substr($content, 0, 500) . (strlen($content) > 500 ? '...' : '') . "\n";
        }

        $results[$key] = ['status' => $status, 'ok' => $status === 200 || $status === 201, 'body_keys' => array_keys($body)];

    } catch (\Throwable $e) {
        echo "EXCEPTION    : " . get_class($e) . ': ' . $e->getMessage() . "\n";
        $results[$key] = ['status' => 'EXCEPTION', 'ok' => false, 'body_keys' => []];
    }

    echo "\n";
}

// ── verdict ────────────────────────────────────────────────────
echo "========== PROBE VERDICT ==========\n";
$all401 = true; $hasOk = false; $all404 = true;
foreach ($results as $r) {
    if ($r['status'] !== 401 && $r['status'] !== 'EXCEPTION') $all401 = false;
    if ($r['ok'])  { $hasOk = true; $all401 = false; $all404 = false; }
    if ($r['status'] !== 404 && $r['status'] !== 'EXCEPTION') $all404 = false;
}

$base64Ok = false; $publicUrlOk = false;
foreach (['A_classic_base64', 'B_workspace_base64', 'D_env_base64'] as $k) {
    if (isset($results[$k]) && $results[$k]['ok']) $base64Ok = true;
}
if (isset($results['C_classic_public_url']) && $results['C_classic_public_url']['ok']) $publicUrlOk = true;

if ($base64Ok) {
    echo "✓ base64 path returned 200 — Step 0 PASSED, proceed to Step 1.\n";
    echo "  (public_url path result: " . ($publicUrlOk ? '200 OK' : 'not 200 (no action needed)') . ")\n";
    exit(0);
}
if ($all401) {
    echo "✗ ALL 401 — ALIYUN_OCR_API_KEY wrong or region mismatch. STOP, fix key first.\n";
    exit(2);
}
if ($all404) {
    echo "✗ ALL 404 — base_url shape is wrong. Tried:\n";
    foreach (['A_classic_base64', 'B_workspace_base64', 'D_env_base64'] as $k) {
        if (isset($scenarios[$k])) echo "  - " . $scenarios[$k]['base_url'] . "\n";
    }
    exit(3);
}
// base64 400/422 but public URL 200
if (! $base64Ok && $publicUrlOk) {
    echo "✗ base64 path returned 400/422 but public URL returned 200 — qwen3.5-ocr URL-only.\n";
    echo "  STOP, redesign needed: we must host images on a public URL first.\n";
    exit(4);
}

// mixed — show all statuses
echo "? mixed results — review manually:\n";
foreach ($results as $k => $r) {
    printf("  %-25s => HTTP %s\n", $k, $r['status']);
}
exit(5);
