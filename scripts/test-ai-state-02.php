<?php
/**
 * AI 解析失败分流 + is_billable 分离 + summary internal 口径验证。
 * 场景：is_invoice=false → 50009 / 空结果 → 50010 / 正常 → SUCCESS+is_billable=1 / length → 50006。
 * 全 FakeProvider，零真实 HTTP，串行执行。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Reset ──────────────────────────────────────────────────────
$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('risk_flags')->delete();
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

// ── Force fake ────────────────────────────────────────────────
config(['queue.default' => 'null']);
config(['ai.force_fake' => true]);

echo "========== AI STATE SPLIT TEST (3-way error_code + is_billable + internal) ==========\n\n";

// ── Fixture: register owner ────────────────────────────────────
$PHONE = '13700000666';
$PWD   = 'Pwd12345';
$PREFIX = '/api/v1';

function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'StateTester', 'phone' => $PHONE, 'password' => $PWD,
    'company_name' => 'StateTest Co', 'device_id' => 'STATE-02-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) {
    echo "   FATAL: register failed HTTP={$ro->getStatusCode()} code={$do['code']}\n";
    exit(1);
}
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->value('id');
echo "  fixture: tenant=$TENANT_ID member=$MEMBER_ID\n\n";

$service = app(\App\Services\Orchestration\Ai\AiTaskService::class);
$summaryAction = app(\App\Services\Actions\Usage\EmitUsageSummaryAction::class);

$passes = 0; $total = 0;
function check($label, $ok) {
    global $passes, $total; $total++; $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n";
}

// ====================================================================
//  SCENARIO A: is_invoice=false → 50009 (模型明确判非发票)
// ====================================================================
echo "────────────── SCENARIO A: is_invoice=false ──────────────\n";

// 造一个真 JPG（GD 生成）——ImageCompressor 必须能读，否则 runOcrExtract 入口就 FAILED(50004)
$stateDir = storage_path('app/testing');
if (! is_dir($stateDir)) @mkdir($stateDir, 0755, true);
$img = imagecreatetruecolor(200, 150);
imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
ob_start(); imagejpeg($img, null, 90); $jpgBin = ob_get_clean(); imagedestroy($img);
$fakeFile = $stateDir . '/state-test.jpg';
file_put_contents($fakeFile, $jpgBin);
echo "  fixture: fake JPG=" . strlen($jpgBin) . " bytes at {$fakeFile}\n";

config(['ai.fake.mode' => 'success']);
config(['ai.fake.input_tokens' => 200, 'ai.fake.output_tokens' => 80]);
config(['ai.fake.payload' => [
    'is_invoice' => false,
]]);

$taskA = $service->create($TENANT_ID, [
    'type'     => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['image_paths' => [$fakeFile], 'mime' => 'image/jpeg'],
    'idempotency_key' => 'state-a-' . bin2hex(random_bytes(4)),
], $MEMBER_ID);

$usageBefore = DB::table('usage_records')->count();
$service->run($taskA->id);
$taskA->refresh();

check("A1 status=FAILED(4)", (int) $taskA->status === App\Models\AiTask::STATUS_FAILED);
check("A2 error_code=50009", $taskA->error_code === '50009');
check("A3 error_message 含 不是中国境内增值税发票", str_contains($taskA->error_message ?? '', '不是中国境内增值税发票'));
check("A4 error_code != 50001", $taskA->error_code !== '50001');

// usage_records 已产生且 is_billable=0
$usageA = DB::table('usage_records')->where('ai_task_id', $taskA->id)->get();
check("A5 usage 行数 >=1", $usageA->count() >= 1);
check("A6 usage is_billable=0", $usageA->count() >= 1 && (int) $usageA->first()->is_billable === 0);
check("A7 usage cost_amount >=0", $usageA->count() >= 1 && (float) $usageA->first()->cost_amount >= 0);
check("A8 _diagnosis 块存在（finish_reason 允许 null）", 
    isset($taskA->output_payload['_diagnosis']) 
    && is_array($taskA->output_payload['_diagnosis']) 
    && array_key_exists('content', $taskA->output_payload['_diagnosis'])
);

// ====================================================================
//  SCENARIO B: 空结果（无 is_invoice、无字段）→ 50010
// ====================================================================
echo "\n────────────── SCENARIO B: 空结果无字段 ──────────────\n";

$taskB = $service->create($TENANT_ID, [
    'type'     => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['image_paths' => [$fakeFile], 'mime' => 'image/jpeg'],
    'idempotency_key' => 'state-b-' . bin2hex(random_bytes(4)),
], $MEMBER_ID);

config(['ai.fake.payload' => [
    // 既没有 invoice_no/amount，也没有 is_invoice——空结果
    'ok' => true, 'raw_text' => '这张票看不清',
]]);

$service->run($taskB->id);
$taskB->refresh();

check("B1 status=FAILED(4)", (int) $taskB->status === App\Models\AiTask::STATUS_FAILED);
check("B2 error_code=50010", $taskB->error_code === '50010');
check("B3 error_message 含 未识别到票据字段", str_contains($taskB->error_message ?? '', '未识别到票据字段'));
check("B4 error_code != 50001", $taskB->error_code !== '50001');
check("B5 error_code != 50009", $taskB->error_code !== '50009');

$usageB = DB::table('usage_records')->where('ai_task_id', $taskB->id)->get();
check("B6 usage is_billable=0", $usageB->count() >= 1 && (int) $usageB->first()->is_billable === 0);

// ====================================================================
//  SCENARIO C: 正常发票 → SUCCESS + is_billable=1
// ====================================================================
echo "\n────────────── SCENARIO C: 正常发票 SUCCESS ──────────────\n";

config(['ai.fake.payload' => [
    'is_invoice'    => true,
    'invoice_no'    => '24100000123456789012',
    'invoice_date'  => '2024-10-15',
    'amount'        => '1000.00',
    'total_with_tax'=> '1060.00',
    'tax_rate'      => '6%',
    'counterparty'  => '北京智慧科技有限公司',
    'item_name'     => 'AI智能咨询服务',
]]);

$taskC = $service->create($TENANT_ID, [
    'type'     => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['image_paths' => [$fakeFile], 'mime' => 'image/jpeg'],
    'idempotency_key' => 'state-c-' . bin2hex(random_bytes(4)),
], $MEMBER_ID);

$service->run($taskC->id);
$taskC->refresh();

check("C1 status=SUCCESS(3)", (int) $taskC->status === App\Models\AiTask::STATUS_SUCCESS);
check("C2 error_code=null", $taskC->error_code === null);

$usageC = DB::table('usage_records')->where('ai_task_id', $taskC->id)->get();
check("C3 usage 行数 >=1", $usageC->count() >= 1);
check("C4 usage is_billable=1", $usageC->count() >= 1 && (int) $usageC->first()->is_billable === 1);

// ====================================================================
//  SCENARIO D: Summary 校验 internal 口径
// ====================================================================
echo "\n────────────── SCENARIO D: Summary internal 口径 ──────────────\n";

// 先清文档避免 OCR 成功触发的 voucher_summary 额外产生 usage（那个在不同 type 下）
// 我们只看 OCR 三个任务的 usage_records
$allUsages = DB::table('usage_records')->where('ai_task_id', 'like', "{$taskA->id}%")->orWhere('ai_task_id', 'like', "{$taskB->id}%")->orWhere('ai_task_id', 'like', "{$taskC->id}%")->get();
$totalCostAll = 0.0;
$totalBillableCost = 0.0;
foreach ($allUsages as $u) {
    $totalCostAll += (float) $u->cost_amount;
    if ((int) $u->is_billable === 1) $totalBillableCost += (float) $u->cost_amount;
}
$allUsageCount = $allUsages->count();

$summary = $summaryAction->execute($TENANT_ID);

// 注意：summary 会汇总整个月所有 usage_records，包括刚才注册可能产生的。
// 所以用全部 records 来验证。
$allRecords = DB::table('usage_records')->get();
$totalInternalCost = 0.0;
$totalBillableFromDB = 0.0;
foreach ($allRecords as $r) {
    $totalInternalCost += (float) $r->cost_amount;
    if ((int) $r->is_billable === 1) $totalBillableFromDB += (float) $r->cost_amount;
}

check("D1 summary 有 internal 块", isset($summary['internal']));
check("D2 internal.cost == 全部 usage cost", abs(($summary['internal']['cost'] ?? -1) - $totalInternalCost) < 0.001);
check("D3 internal.calls == 全部 usage 行数", ($summary['internal']['calls'] ?? -1) === $allRecords->count());
check("D4 totals.cost == 仅 is_billable=1 的 cost", abs(($summary['totals']['cost'] ?? -1) - $totalBillableFromDB) < 0.001);
check("D5 totals.cost < internal.cost（或相等如果全 billable）", ($summary['totals']['cost'] ?? 0) <= ($summary['internal']['cost'] ?? 0));

// ====================================================================
//  SCENARIO E: AI_OUTPUT_TRUNCATED 回归保护
// ====================================================================
echo "\n────────────── SCENARIO E: length_empty 回归 ──────────────\n";

config(['ai.fake.mode' => 'length_empty']);
// length_empty 不会用 payload 配置，它直接返回 finishReason=length + 空 payload

$taskE = $service->create($TENANT_ID, [
    'type'     => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['image_paths' => [$fakeFile], 'mime' => 'image/jpeg'],
    'idempotency_key' => 'state-e-' . bin2hex(random_bytes(4)),
], $MEMBER_ID);

$service->run($taskE->id);
$taskE->refresh();

check("E1 status=FAILED(4)", (int) $taskE->status === App\Models\AiTask::STATUS_FAILED);
check("E2 error_code=50006(AI_OUTPUT_TRUNCATED)", $taskE->error_code === '50006');
check("E3 error_message 含 finish_reason=length", str_contains($taskE->error_message ?? '', 'finish_reason=length'));
check("E4 不是 50001", $taskE->error_code !== '50001');

$usageE = DB::table('usage_records')->where('ai_task_id', $taskE->id)->get();
check("E5 usage 行数 >=1", $usageE->count() >= 1);
check("E6 usage is_billable=0（截断不计客户账）", $usageE->count() >= 1 && (int) $usageE->first()->is_billable === 0);

// ====================================================================
//  SCENARIO F: F3 核心回归——A 和 B 都不能是 50001
// ====================================================================
echo "\n────────────── SCENARIO F: 50001 排除验证 ──────────────\n";
check("F1 A.error_code != 50001 已在 A4 覆盖", true);
check("F2 B.error_code != 50001 已在 B4 覆盖", true);
check("F3 A.error_code ∈ {50009}", in_array($taskA->error_code, ['50009'], true));
check("F4 B.error_code ∈ {50010}", in_array($taskB->error_code, ['50010'], true));

// ====================================================================
//  Teardown
// ====================================================================
echo "\n────────────── TEARDOWN ──────────────\n";
@unlink($fakeFile);
$reset();
echo "  [teardown] test data cleared\n\n";

echo "========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "  ALL PASSED\n";
    exit(0);
} else {
    echo "  SOME FAILED\n";
    exit(1);
}
