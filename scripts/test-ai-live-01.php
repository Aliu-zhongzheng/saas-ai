<?php
/**
 * AI Live Test 01 — Real DeepSeek Vision single-image end-to-end.
 * 真实 DeepSeek Vision 单张端到端测试——手动执行，不进 13 脚本回归。
 *
 * prerequisites: DEEPSEEK_API_KEY must be set in .env
 * 执行: php scripts/test-ai-live-01.php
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

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;

// ── Safety guards ───────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// 真实调用会扣费，必须显式开启。默认跳过，避免被 test-*.php 的 glob 误跑。
if (getenv('AI_LIVE') !== '1' && ! in_array('--live', $argv ?? [], true)) {
    echo "SKIP: real API calls disabled. Set AI_LIVE=1 or pass --live.\n";
    exit(0);
}

// ── Destructive reset ────────────────────────────────────────
$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
};
$reset();

$teardown = function () use ($reset) {
    $reset();
    echo "\n  [teardown] test data cleared\n";
};

echo "========== AI LIVE TEST 01: DeepSeek Vision Single Image ==========\n\n";

// ── Generate test invoice image (GD) ────────────────────────
$testDir = \Illuminate\Support\Facades\Storage::disk('local')->path('test');
if (! is_dir($testDir)) {
    @mkdir($testDir, 0755, true);
}
$imagePath = $testDir . DIRECTORY_SEPARATOR . 'test-invoice-' . time() . '.jpg';

echo "  generating test image: {$imagePath}\n";

$w = 1200; $h = 1600;
$img = imagecreatetruecolor($w, $h);
$white = imagecolorallocate($img, 255, 255, 255);
$black = imagecolorallocate($img, 0, 0, 0);
$red   = imagecolorallocate($img, 200, 0, 0);
$blue  = imagecolorallocate($img, 0, 50, 150);

imagefill($img, 0, 0, $white);

// Try to find a Chinese-capable font
$fontPath = null;
foreach (['C:\\Windows\\Fonts\\msyh.ttc', 'C:\\Windows\\Fonts\\msyh.ttf', 'C:\\Windows\\Fonts\\simhei.ttf', 'C:\\Windows\\Fonts\\simfang.ttf'] as $fp) {
    if (function_exists('imagettftext') && file_exists($fp)) {
        $fontPath = $fp;
        break;
    }
}

if ($fontPath && function_exists('imagettftext')) {
    // Draw with Chinese font
    $draw = function (string $text, int $size, int $x, int $y, $color, float $angle = 0) use ($img, $fontPath) {
        imagettftext($img, $size, $angle, $x, $y, $color, $fontPath, $text);
    };

    // Title
    $draw('增值税电子普通发票', 48, $w/2 - 180, 120, $red);

    // Divider line
    imageline($img, 80, 160, $w-80, 160, $black);

    // Content
    $draw('发票号码：24100000123456789012', 28, 80, 240, $black);
    $draw('开票日期：2024-10-15', 28, 80, 300, $black);
    $draw('销售方：北京智慧科技有限公司', 28, 80, 360, $black);
    $draw('购买方：上海商务服务有限公司', 28, 80, 420, $black);

    imageline($img, 80, 460, $w-80, 460, $black);

    $draw('商品名称', 26, 80, 520, $blue);
    $draw('数量', 26, 600, 520, $blue);
    $draw('金额', 26, 800, 520, $blue);
    $draw('税率', 26, 1000, 520, $blue);

    imageline($img, 80, 540, $w-80, 540, $black);

    $draw('AI 智能咨询服务', 26, 80, 600, $black);
    $draw('1', 26, 600, 600, $black);
    $draw('5000.00', 26, 800, 600, $black);
    $draw('6%', 26, 1000, 600, $black);

    $draw('软件开发服务费', 26, 80, 660, $black);
    $draw('1', 26, 600, 660, $black);
    $draw('8000.00', 26, 800, 660, $black);
    $draw('6%', 26, 1000, 660, $black);

    imageline($img, 80, 720, $w-80, 720, $black);

    $draw('合计金额：￥13,000.00', 28, 80, 790, $black);
    $draw('税额合计：￥780.00', 28, 80, 850, $black);
    $draw('价税合计：￥13,780.00', 32, 80, 920, $red);

} else {
    // Fallback: draw English with imagestring
    $draw = function (string $text, int $x, int $y, $color, int $font = 5) use ($img) {
        imagestring($img, $font, $x, $y, $text, $color);
    };

    $draw('VAT ELECTRONIC INVOICE', 250, 100, $red, 5);
    imageline($img, 80, 150, $w-80, 150, $black);
    $draw('Invoice No: 24100000123456789012', 100, 200, $black, 3);
    $draw('Date: 2024-10-15', 100, 240, $black, 3);
    $draw('Seller: Beijing Smart Tech Co Ltd', 100, 280, $black, 3);
    $draw('Total Amount: 13000.00', 100, 360, $black, 3);
    $draw('Tax: 780.00 (6%)', 100, 400, $black, 3);
}

// Add some whitespace below
ob_start();
imagejpeg($img, null, 90);
$jpeg = ob_get_clean();
imagedestroy($img);
file_put_contents($imagePath, $jpeg);

if (! file_exists($imagePath) || filesize($imagePath) < 1000) {
    echo "   FATAL: image generation failed\n";
    $teardown();
    exit(1);
}
echo "  image size: " . number_format(filesize($imagePath)) . " bytes\n\n";

// ── Force REAL provider ───────────────────────────────────────
config(['queue.default' => 'null']);
config(['ai.force_fake' => false]);
config(['ai.providers.deepseek.api_key' => env('DEEPSEEK_API_KEY')]);

// ── Fixture: register tenant/member ────────────────────────────
$PHONE = '13900009999';
$PWD = 'Pwd12345';
$PREFIX = '/api/v1';

function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'LiveTester', 'phone' => $PHONE, 'password' => $PWD,
    'company_name' => 'LiveTest Co', 'device_id' => 'LIVE-01-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) {
    echo "   FATAL: register failed HTTP={$ro->getStatusCode()} code={$do['code']}\n";
    $teardown();
    exit(1);
}
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->value('id');
echo "  fixture: tenant=$TENANT_ID member=$MEMBER_ID\n\n";

$service = app(\App\Services\Orchestration\Ai\AiTaskService::class);

// ── Create OCR_EXTRACT task with image ────────────────────────
$task = $service->create($TENANT_ID, [
    'type'     => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['image_paths' => [$imagePath]],
    'idempotency_key' => 'live-test-ocr-' . time(),
], $MEMBER_ID);

echo "  task created: id={$task->id} status=QUEUED(1)\n";
echo "  prompt_version={$task->prompt_version}\n";
echo "  model={$task->model}\n\n";

// ── Run the task (real HTTP) ───────────────────────────────────
echo "────────────── EXECUTING REAL DEEPSEEK VISION CALL ──────────────\n";
$usageBefore = DB::table('usage_records')->count();

$caught = null;
try {
    $result = $service->run($task->id);
} catch (\Throwable $e) {
    $caught = $e;
    echo "\n⚠️  EXCEPTION CAUGHT: " . $e->getMessage() . "\n";
    echo "   trace (top 3):\n";
    $trace = $e->getTrace();
    for ($i = 0; $i < min(3, count($trace)); $i++) {
        echo "     #{$i}: " . ($trace[$i]['class'] ?? '') . ($trace[$i]['type'] ?? '') . ($trace[$i]['function'] ?? '') . "() in " . ($trace[$i]['file'] ?? '?') . ":" . ($trace[$i]['line'] ?? '?') . "\n";
    }
}

if ($caught) {
    $task->refresh();
    echo "\n  final status: {$task->status}";
    $teardown();
    exit(1);
}

$task->refresh();
$usageAfter = DB::table('usage_records')->count();

echo "\n────────────── RESULT ──────────────\n";

// ── 6 assertions ──────────────────────────────────────────────
$passes = 0; $total = 0;
function check($label, $ok) {
    global $passes, $total; $total++; $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n";
}

check("status === SUCCESS(3)", (int) $task->status === 3);
check("output_payload is array and non-empty", is_array($task->output_payload) && count($task->output_payload) > 0);
check("prompt_version === " . config("ai.prompts.ocr_extract.version"), $task->prompt_version === config("ai.prompts.ocr_extract.version"));
check("usage_records new row ({$usageBefore} → {$usageAfter})", $usageAfter === $usageBefore + 1);

$usageRow = DB::table('usage_records')->where('ai_task_id', $task->id)->first();
$totalTokens = $usageRow ? (int) $usageRow->total_tokens : 0;
$costAmount = $usageRow ? (string) $usageRow->cost_amount : '0';

check("total_tokens > 0", $totalTokens > 0);
check("cost_amount > 0", (float) $costAmount > 0);

// ── Print actual values ────────────────────────────────────────
echo "\n────────────── ACTUAL VALUES ──────────────\n";
echo "  cost_amount  = {$costAmount} 元\n";
echo "  total_tokens = {$totalTokens}\n";
echo "  input_tokens  = {$task->input_tokens}\n";
echo "  output_tokens = {$task->output_tokens}\n";
echo "  latency_ms    = {$task->latency_ms}\n";
echo "  request_id    = " . ($task->request_id ?? 'null') . "\n";
echo "\n  MODEL RAW JSON OUTPUT:\n";
echo json_encode($task->output_payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";

echo "\n========== LIVE TEST: {$passes} / {$total} PASSED ==========\n";
if ($passes === $total) {
    echo "ALL {$total} LIVE ASSERTIONS PASSED -- REAL VISION END-TO-END OK\n";
}

$teardown();
exit($passes === $total ? 0 : 1);
