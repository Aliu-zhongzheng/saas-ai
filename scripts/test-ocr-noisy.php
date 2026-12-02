<?php
/**
 * Noisy-invoice OCR field accuracy harness.
 *
 * Runs the real DeepSeek Vision extractor over the degraded samples in
 * scripts/fixtures/samples/noisy/ and diffs every field against
 * samples/ground-truth.json.
 *
 * This is an exploratory harness, not a regression test: it prints
 * expected-vs-got for each field so the failure mode stays visible.
 *
 * Usage:
 *   php scripts/test-ocr-noisy.php --live                    # full preset, all samples
 *   php scripts/test-ocr-noisy.php --live --preset=stamp
 *   php scripts/test-ocr-noisy.php --live --only=inv-03
 *
 * Real calls cost money (~0.005-0.01 CNY per image) and need
 * DEEPSEEK_API_KEY in .env.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use App\Services\Orchestration\Ai\AiTaskService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

$live = getenv('AI_LIVE') === '1' || in_array('--live', $argv ?? [], true);
if (! $live) {
    echo "SKIP: real API calls disabled. Pass --live or set AI_LIVE=1.\n";
    exit(0);
}

$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$preset = $opt['preset'] ?? 'full';
$only   = $opt['only'] ?? null;

$apiKey = (string) env('DEEPSEEK_API_KEY');
if ($apiKey === '') {
    fwrite(STDERR, "FATAL: DEEPSEEK_API_KEY missing in .env\n");
    exit(1);
}

config([
    'queue.default' => 'null',
    'ai.force_fake' => false,
    'ai.providers.deepseek.api_key' => $apiKey,
]);

set_time_limit(900);

$SAMPLES = __DIR__ . '/fixtures/samples';
$NOISY   = $SAMPLES . '/noisy';

// ── fixture: reuse one tenant across runs ──────────────────────
$PHONE = '13900001111';
Cache::flush();
$tenant = DB::table('tenants')->where('contact_phone', $PHONE)->first();
if (! $tenant) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    $body = json_encode([
        'name' => 'NoisyTester', 'phone' => $PHONE, 'password' => 'Pwd12345',
        'company_name' => 'Noisy Test Co', 'device_id' => 'NOISY-01-PC', 'device_type' => 'pc',
    ]);
    $req = Illuminate\Http\Request::create('/api/v1/auth/register', 'POST', [], [], [], $s, $body);
    $res = $app->handle($req);
    if ($res->getStatusCode() !== 201) {
        fwrite(STDERR, "FATAL: register HTTP={$res->getStatusCode()} body=" . $res->getContent() . "\n");
        exit(1);
    }
    $tenant = DB::table('tenants')->where('contact_phone', $PHONE)->first();
}
$TENANT_ID = (int) $tenant->id;
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)
    ->orderBy('id')->value('id');

echo "========== NOISY INVOICE OCR HARNESS  preset={$preset} ==========\n";
echo "  tenant={$TENANT_ID} member={$MEMBER_ID}\n\n";

// ── helpers ────────────────────────────────────────────────────
function norm_ws(string $s): string
{
    return preg_replace('/[\s\x{3000}]+/u', '', $s);
}

function norm_date(?string $s): string
{
    if ($s === null || $s === '') {
        return '';
    }
    if (preg_match('/(\d{4})\s*[年\-\/]\s*(\d{1,2})\s*[月\-\/]\s*(\d{1,2})/u', $s, $m)) {
        return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    }
    return $s;
}

function norm_num($v): ?float
{
    if ($v === null || $v === '') {
        return null;
    }
    $s = preg_replace('/[^\d\.\-]/u', '', (string) $v);
    return $s === '' ? null : (float) $s;
}

function norm_rate(?string $v): string
{
    if ($v === null) {
        return '';
    }
    $s = norm_ws($v);
    if (mb_strpos($s, '免税') !== false || mb_strpos($s, '不征') !== false) {
        return '免税';
    }
    if (preg_match('/(\d+(?:\.\d+)?)/', $s, $m)) {
        return rtrim(rtrim(sprintf('%.2f', (float) $m[1]), '0'), '.') . '%';
    }
    return $s;
}

$gt = json_decode(file_get_contents($SAMPLES . '/ground-truth.json'), true);

$service = app(AiTaskService::class);
$passes = 0;
$total = 0;
$costSum = 0.0;
$rows = [];

foreach ($gt as $g) {
    $base = preg_replace('/\.pdf$/', '', $g['file']);
    if ($only && strpos($base, $only) === false) {
        continue;
    }
    $img = $NOISY . '/' . $base . ($preset === 'full' ? '' : '-' . $preset) . '.png';
    if (! is_file($img)) {
        echo "  MISSING image: {$img}\n";
        continue;
    }

    echo "──────── {$base} ────────\n";
    $snap = [
        'type'     => AiTask::TYPE_OCR_EXTRACT,
        'snapshot' => ['image_paths' => [$img]],
        'idempotency_key' => (string) Str::uuid(),
    ];

    $task = $service->create($TENANT_ID, $snap, $MEMBER_ID);
    $err = '';
    try {
        $service->run($task->id);
    } catch (\Throwable $e) {
        $err = $e->getMessage();
    }
    $task->refresh();

    $usage = DB::table('usage_records')->where('ai_task_id', $task->id)->first();
    $cost = $usage ? (float) $usage->cost_amount : 0.0;
    $costSum += $cost;

    printf("  status=%d latency=%sms cost=%.4f total_tokens=%s\n",
        $task->status, $task->latency_ms ?? '-', $cost, $task->total_tokens ?? '-');
    if ($err) {
        echo "  EXCEPTION: {$err}\n";
    }
    if ((int) $task->status !== AiTask::STATUS_SUCCESS) {
        echo "  error_code={$task->error_code} error_message={$task->error_message}\n";
    }

    $p = is_array($task->output_payload) ? $task->output_payload : [];
    echo "  raw: " . json_encode($p, JSON_UNESCAPED_UNICODE) . "\n";

    $exp = [
        'invoice_no'   => (string) $g['inv_no'],
        'invoice_date' => norm_date($g['invoice_date']),
        'counterparty' => norm_ws((string) $g['seller']),
        'amount'       => (float) $g['amount'],
        'tax_amount'   => (float) $g['tax_amount'],
        'tax_rate'     => norm_rate($g['items'][0]['rate']),
        'item_name'    => norm_ws((string) $g['items'][0]['name']),
    ];

    $got = [
        'invoice_no'   => norm_ws((string) ($p['invoice_no'] ?? '')),
        'invoice_date' => norm_date($p['invoice_date'] ?? null),
        'counterparty' => norm_ws((string) ($p['counterparty'] ?? '')),
        'amount'       => norm_num($p['amount'] ?? null),
        'tax_amount'   => norm_num($p['tax_amount'] ?? null),
        'tax_rate'     => norm_rate($p['tax_rate'] ?? null),
        'item_name'    => norm_ws((string) ($p['item_name'] ?? '')),
    ];

    $okAll = 0;
    foreach ($exp as $f => $e) {
        if (is_float($e)) {
            $ok = $got[$f] !== null && abs($got[$f] - $e) < 0.011;
        } else {
            $ok = $got[$f] === $e;
        }
        $total++;
        if ($ok) {
            $passes++;
            $okAll++;
            printf("   ok   %-13s = %s\n", $f, is_float($e) ? rtrim(rtrim(number_format($e, 2, '.', ''), '0'), '.') : $e);
        } else {
            printf("   FAIL %-13s expected=%s got=%s\n", $f,
                is_float($e) ? number_format($e, 2, '.', '') : $e,
                is_float($got[$f]) ? number_format($got[$f], 2, '.', '') : var_export($got[$f], true));
        }
    }
    $rows[] = sprintf('%-28s %d/7  %5.2fs  %.4f', $base, $okAll, ($task->latency_ms ?? 0) / 1000, $cost);
    echo "\n";
}

echo "========== SUMMARY ==========\n";
foreach ($rows as $r) {
    echo "  {$r}\n";
}
printf("\n  fields: %d / %d correct\n", $passes, $total);
printf("  cost:   %.4f CNY\n", $costSum);
echo "  (rows kept in ai_tasks / usage_records for post-mortem)\n";

