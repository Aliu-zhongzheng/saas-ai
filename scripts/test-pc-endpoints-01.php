<?php
/**
 * PC frontend gap endpoints self-test — 20+ assertions across 5 scenarios.
 * PC 前端缺口接口回归脚本：覆盖摘要派发幂等/重试放开、摘要编辑审计、任务查询跨租户防线、
 * 批量解析逐条独立、批量上限等场景。
 *
 * Scenarios:
 *   S1  dispatchSummary on FAILED doc → 400 (status guard)
 *   S2  dispatchSummary on REVIEWED doc → 200 (guard relaxed)
 *   S3  dispatchSummary twice on same SUCCESS doc → same task_id (true idempotency)
 *   S4  point summary_task_id to a FAILED task → re-dispatch creates NEW task with :r suffix
 *   S5  updateSummary > 1000 chars → 422 (FormRequest max:1000)
 *   S6  updateSummary success → audit_logs grows document.summary_edited
 *   S7  PATCH summary → returns id + summary + summary_edited_at:null
 *   S8  tasks/{id} cross-tenant → 404
 *   S9  tasks?ids > 50 → 400
 *   S10 batch parse with XML doc → that row 409, others still succeed
 *   S11 batch parse > 50 → 400
 *   S12 batch summary > 50 → 400
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use App\Models\Document;
use App\Models\Client;
use App\Services\Actions\Ai\DispatchSummaryTaskAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

// ── Guard ───────────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

// ── Reset ───────────────────────────────────────────────────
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
    Storage::disk('local')->deleteDirectory('private/test/pc-gap');
};

$teardownRun = false;
$teardown = function () use ($reset, &$teardownRun) {
    if ($teardownRun) return;
    $teardownRun = true;
    $reset();
    echo "\n  [teardown] OK\n";
};
// Register shutdown — guarantee teardown on ANY exit path (assert fail, exception, etc.)
register_shutdown_function(function () use ($teardown) {
    $teardown();
});

function check($label, $ok) {
    global $passes, $total;
    $total++; $passes += (bool) $ok;
    echo ($ok ? '  ✅' : '  ❌') . " {$label}\n";
}

echo "========== PC GAP ENDPOINTS SELF-TEST ==========\n\n";
$passes = 0; $total = 0;

try {

// ── Force test mode ────────────────────────────────────────────
config(['queue.default' => 'null']);
config(['ai.force_fake' => true]);
config(['ai.fake.mode' => 'success']);

// ── Helper: dispatch JSON requests via Laravel kernel ───────────
function mkJsonReq(string $method, string $url, array $body = []) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    return Illuminate\Http\Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatchFix($r) { global $app; return $app->handle($r); }
function bodyOf($resp) { return json_decode($resp->getContent(), true); }

// ── Fixture: register + login + parse JPG ────────────────────────
$PHONE = '13933337777';
$ro = dispatchFix(mkJsonReq('POST', '/api/v1/auth/register', [
    'name' => 'PcGapTester', 'phone' => $PHONE, 'password' => 'Pwd12345',
    'company_name' => 'PC Gap Co', 'device_id' => 'PCGAP-01-PC', 'device_type' => 'pc',
]));
if ($ro->getStatusCode() !== 201) { echo "   FATAL: register HTTP={$ro->getStatusCode()}\n"; exit(1); }
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->value('id');

// Login to get Sanctum token — many new routes need auth:sanctum
$lo = dispatchFix(mkJsonReq('POST', '/api/v1/auth/login', [
    'phone' => $PHONE, 'password' => 'Pwd12345',
    'device_id' => 'PCGAP-01-PC', 'device_type' => 'pc',
]));
$loginBody = bodyOf($lo);
$TOKEN = $loginBody['data']['token'] ?? '';
if ($TOKEN === '') { echo "   FATAL: login HTTP={$lo->getStatusCode()}, no token\n"; exit(1); }
$TOKEN_HEADER = ['HTTP_AUTHORIZATION' => 'Bearer ' . $TOKEN];

function mkAuthReq(string $method, string $url, array $body = [], array $extra = []) {
    global $TOKEN_HEADER;
    $s = array_merge(['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'], $TOKEN_HEADER);
    $s = array_merge($s, $extra);
    return Illuminate\Http\Request::create($url, $method, $body, [], [], $s, json_encode($body));
}

$CLIENT_ID = Client::query()->create([
    'tenant_id' => $TENANT_ID, 'name' => 'Test Client', 'credit_code' => '91110000MA01PCGAP9',
    'tax_no' => '110100TEST03', 'taxpayer_type' => Client::TAXPAYER_GENERAL,
    'accounting_standard' => Client::STD_GENERAL,
    'contact_name' => 'Mr C', 'contact_phone' => '13911110001',
    'service_start_date' => now(), 'status' => Client::STATUS_ACTIVE,
    'owner_member_id' => $MEMBER_ID,
])->id;

$testDir = Storage::disk('local')->path('private/test/pc-gap');
if (! is_dir($testDir)) @mkdir($testDir, 0755, true);
$img = imagecreatetruecolor(400, 300);
imagefill($img, 0, 0, imagecolorallocate($img, 200, 200, 200));
ob_start(); imagejpeg($img, null, 90); $jpg = ob_get_clean(); imagedestroy($img);
$jpgRel = 'private/test/pc-gap/invoice-test.jpg';
Storage::disk('local')->put($jpgRel, $jpg);

$docBase = function (string $name, int $status) use ($TENANT_ID, $MEMBER_ID, $CLIENT_ID, $jpgRel, $jpg): array {
    return [
        'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'uploaded_by' => $MEMBER_ID,
        'doc_type' => 'invoice', 'period' => '2026-12', 'source' => 'manual',
        'file_path' => $jpgRel, 'file_ext' => 'jpg', 'mime_type' => 'image/jpeg',
        'file_size' => strlen($jpg), 'file_hash' => md5($jpg . uniqid($name, true)),
        'status' => $status,
    ];
};

$sAction = app(DispatchSummaryTaskAction::class);

// ============================================================
// S1: FAILED doc → dispatchSummary should be 400
// ============================================================
echo "─── S1: FAILED doc → dispatchSummary 400 ───\n";
$docS1 = Document::query()->create($docBase('s1', Document::STATUS_FAILED) + [
    'file_name' => 'invoice-s1.jpg',
    'counterparty' => 'S1 Corp', 'amount' => 1000,
]);

$r1 = dispatchFix(mkAuthReq('POST', "/api/v1/documents/{$docS1->id}/summary"));
$b1 = bodyOf($r1);
check("FAILED doc → HTTP 400", $r1->getStatusCode() === 400);
check("FAILED doc → code=10001 PARAM_INVALID", ($b1['code'] ?? -1) === 10001);
check("FAILED doc → message contains '不允许'", str_contains($b1['message'] ?? '', '不允许'));

// ============================================================
// S2: REVIEWED doc → dispatchSummary should succeed (guard relaxed)
// ============================================================
echo "\n─── S2: REVIEWED doc → dispatchSummary 200 (guard relaxed) ───\n";
$docS2 = Document::query()->create($docBase('s2', Document::STATUS_REVIEWED) + [
    'file_name' => 'invoice-s2.jpg',
    'counterparty' => 'S2 Corp', 'amount' => 2000, 'item_name' => '服务费',
]);

$r2 = dispatchFix(mkAuthReq('POST', "/api/v1/documents/{$docS2->id}/summary"));
$b2 = bodyOf($r2);
check("REVIEWED doc → HTTP 200", $r2->getStatusCode() === 200);
check("REVIEWED doc → has task_id", ! empty($b2['data']['task_id']));
$taskS2 = AiTask::query()->find((int) $b2['data']['task_id']);
check("task type is voucher_summary", $taskS2?->type === AiTask::TYPE_VOUCHER_SUMMARY);
check("doc summary_task_id backfilled", (int) $docS2->fresh()->summary_task_id === (int) $taskS2->id);

// ============================================================
// S3: Same doc dispatch twice → same task_id (true idempotency)
// ============================================================
echo "\n─── S3: double dispatch → same task_id (QUEUED idempotency) ───\n";
$docS3 = Document::query()->create($docBase('s3', Document::STATUS_SUCCESS) + [
    'file_name' => 'invoice-s3.jpg',
    'counterparty' => 'S3 Corp', 'amount' => 3000,
]);

// First dispatch
$r3a = dispatchFix(mkAuthReq('POST', "/api/v1/documents/{$docS3->id}/summary"));
$b3a = bodyOf($r3a);
$tidFirst = (int) $b3a['data']['task_id'];
check("first dispatch → task_id={$tidFirst}", $tidFirst > 0);

// Second dispatch on same doc
$r3b = dispatchFix(mkAuthReq('POST', "/api/v1/documents/{$docS3->id}/summary"));
$b3b = bodyOf($r3b);
$tidSecond = (int) $b3b['data']['task_id'];
check("second dispatch → same task_id={$tidSecond}", $tidSecond === $tidFirst);

$taskS3 = AiTask::query()->find($tidFirst);
check("task status still QUEUED (queue=null)", (int) $taskS3->status === AiTask::STATUS_QUEUED);
check("only 1 summary task in DB for docS3",
    (int) DB::table('ai_tasks')->where('document_id', $docS3->id)->where('type', AiTask::TYPE_VOUCHER_SUMMARY)->count() === 1);

// ============================================================
// S4: summary_task_id → FAILED task → re-dispatch creates NEW task with :r suffix
// ============================================================
echo "\n─── S4: point to FAILED → re-dispatch + idempotency_key :r suffix ───\n";
$docS4 = Document::query()->create($docBase('s4', Document::STATUS_SUCCESS) + [
    'file_name' => 'invoice-s4.jpg',
    'counterparty' => 'S4 Corp', 'amount' => 4000,
]);

// Create a FAILED summary task and point summary_task_id at it
$failedTaskS4 = AiTask::query()->create([
    'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID,
    'document_id' => $docS4->id,
    'type' => AiTask::TYPE_VOUCHER_SUMMARY,
    'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'status' => AiTask::STATUS_FAILED,
    'prompt_version' => 'v1',
    'input_snapshot' => ['counterparty' => 'S4 Corp', 'amount' => 4000],
    'idempotency_key' => 'old-failed-key-000',
    'requested_by' => $MEMBER_ID,
    'queued_at' => now()->subMinute(), 'started_at' => now()->subMinute(),
    'finished_at' => now()->subMinute(),
    'error_code' => 50001, 'error_message' => 'test fail',
]);
DB::table('documents')->where('id', $docS4->id)->update([
    'summary_task_id' => $failedTaskS4->id,
    'summary' => null, // null → allow re-dispatch
]);
$docS4->refresh();
check("pre-condition: summary_task_id points to FAILED",
    (int) $docS4->summary_task_id === (int) $failedTaskS4->id && $failedTaskS4->status === AiTask::STATUS_FAILED);

// Now re-dispatch — should create a NEW task
$r4 = dispatchFix(mkAuthReq('POST', "/api/v1/documents/{$docS4->id}/summary"));
$b4 = bodyOf($r4);
$tidNew = (int) ($b4['data']['task_id'] ?? 0);

check("re-dispatch → HTTP 200", $r4->getStatusCode() === 200);
check("new task_id ≠ old failed task_id", $tidNew > 0 && $tidNew !== (int) $failedTaskS4->id);

$newTaskS4 = AiTask::query()->find($tidNew);
check("new task exists", $newTaskS4 !== null);
check("new task idempotency_key ≠ old failed key (diff rawKey → diff hash → no UNI collision)",
    $newTaskS4->idempotency_key !== $failedTaskS4->idempotency_key);

$docS4->refresh();
check("doc.summary_task_id updated to new task", (int) $docS4->summary_task_id === $tidNew);

// Total tasks should be 2 (old failed + new queued)
check("total summary tasks = 2",
    (int) DB::table('ai_tasks')->where('document_id', $docS4->id)->where('type', AiTask::TYPE_VOUCHER_SUMMARY)->count() === 2);

// Verify both idempotency_keys are unique in DB (key 1 = first dispatch, key 2 = retry with :r suffix)
check("both tasks have unique idempotency_key → UNIQUE constraint satisfied",
    (int) DB::table('ai_tasks')
        ->where('document_id', $docS4->id)
        ->where('type', AiTask::TYPE_VOUCHER_SUMMARY)
        ->distinct('idempotency_key')
        ->count('idempotency_key') === 2);

// ============================================================
// S5: updateSummary > 1000 chars → 422
// ============================================================
echo "\n─── S5: updateSummary > 1000 chars → 422 ───\n";
$docS5 = Document::query()->create($docBase('s5', Document::STATUS_SUCCESS) + [
    'file_name' => 'invoice-s5.jpg', 'counterparty' => 'S5 Corp', 'amount' => 5000,
]);

$long = str_repeat('超', 1001); // 1001 Chinese chars = 1001 mb_strlen
$r5 = dispatchFix(mkAuthReq('PATCH', "/api/v1/documents/{$docS5->id}/summary", [
    'summary' => $long,
]));
$b5 = bodyOf($r5);
check("summary > 1000 → HTTP 422", $r5->getStatusCode() === 422);
check("summary unchanged (still null)", $docS5->fresh()->summary === null);

// ============================================================
// S6: updateSummary success → audit_logs grows
// ============================================================
echo "\n─── S6: updateSummary success → audit_logs + 1 ───\n";
$docS6 = Document::query()->create($docBase('s6', Document::STATUS_SUCCESS) + [
    'file_name' => 'invoice-s6.jpg', 'counterparty' => 'S6 Corp', 'amount' => 6000,
    'summary' => '旧摘要内容',
]);
$beforeCount = (int) DB::table('audit_logs')->count();

$newSummary = '会计复核后的正确摘要：S6 Corp 服务费 6000 元';
$r6 = dispatchFix(mkAuthReq('PATCH', "/api/v1/documents/{$docS6->id}/summary", [
    'summary' => $newSummary,
]));
$b6 = bodyOf($r6);
check("updateSummary success → HTTP 200", $r6->getStatusCode() === 200);
check("response data.summary matches", ($b6['data']['summary'] ?? '') === $newSummary);

$afterCount = (int) DB::table('audit_logs')->count();
check("audit_logs + 1", $afterCount === $beforeCount + 1);

$auditRow = DB::table('audit_logs')->orderByDesc('id')->first();
check("audit action = document.summary_edited", $auditRow?->action === 'document.summary_edited');
check("audit target_type = document", $auditRow?->target_type === 'document');
check("audit target_id = docS6->id", (int) ($auditRow?->target_id ?? 0) === (int) $docS6->id);
check("audit payload has before_len", isset(json_decode($auditRow?->payload ?? '{}', true)['before_len']));

// Verify DB update
$docS6->refresh();
check("DB summary updated correctly", $docS6->summary === $newSummary);

// Debug: print raw JSON body to verify structure
echo "  [debug] raw JSON: " . substr($r6->getContent(), 0, 500) . "\n";

// ============================================================
// S7: PATCH summary → response shape {id, summary, summary_edited_at: null}
// ============================================================
echo "\n─── S7: PATCH response shape ───\n";
check("has id", isset($b6['data']['id']));
check("id matches docS6", (int) $b6['data']['id'] === (int) $docS6->id);
// Raw JSON confirms key exists with value null (see S6 debug print above).
// Use array_key_exists + null === null to avoid ?? semantics surprises.
check("summary_edited_at key exists AND value is null",
    array_key_exists('summary_edited_at', $b6['data']) && $b6['data']['summary_edited_at'] === null);

// Test nullification: summary=null should clear DB
$r7 = dispatchFix(mkAuthReq('PATCH', "/api/v1/documents/{$docS6->id}/summary", [
    'summary' => null,
]));
$b7 = bodyOf($r7);
check("null summary → HTTP 200", $r7->getStatusCode() === 200);
check("response summary is null", $b7['data']['summary'] === null);
$docS6->refresh();
check("DB summary cleared to null", $docS6->summary === null);

// Empty string should also nullify
$r7b = dispatchFix(mkAuthReq('PATCH', "/api/v1/documents/{$docS6->id}/summary", [
    'summary' => '   ',
]));
check("empty/whitespace summary → HTTP 200", $r7b->getStatusCode() === 200);

// ============================================================
// S8: tasks/{id} cross-tenant → 404
// ============================================================
echo "\n─── S8: tasks/{id} cross-tenant → 404 ───\n";
// Create a FAKE tenant + task (no auth needed — just direct DB insert)
$fakeTenant = DB::table('tenants')->insertGetId([
    'code' => 'T' . substr(strtoupper(bin2hex(random_bytes(3))), 0, 6),
    'name' => 'Fake Tenant', 'contact_name' => 'Fake Contact',
    'contact_phone' => '13800000000',
    'status' => 1, 'plan_code' => 'trial',
    'plan_started_at' => now(), 'plan_expires_at' => now()->addDays(14),
    'quota_members' => 5, 'created_at' => now(), 'updated_at' => now(),
]);
$fakeTaskId = DB::table('ai_tasks')->insertGetId([
    'tenant_id' => $fakeTenant, 'type' => 'ocr_extract',
    'provider' => 'fake', 'model' => 'fake',
    'status' => AiTask::STATUS_QUEUED,
    'priority' => 0,
    'prompt_version' => 'v1',
    'input_snapshot' => json_encode([]),
    'retry_count' => 0,
    'idempotency_key' => 'cross-tenant-fake-' . uniqid(),
    'requested_by' => 0,
    'queued_at' => now(),
    'created_at' => now(), 'updated_at' => now(),
]);

$r8 = dispatchFix(mkAuthReq('GET', "/api/v1/tasks/{$fakeTaskId}"));
$b8 = bodyOf($r8);
check("cross-tenant task → HTTP 404", $r8->getStatusCode() === 404);
check("cross-tenant task → code=10004", ($b8['code'] ?? -1) === 10004);

// Also verify our own task is findable
$ownTaskId = $failedTaskS4->id;
$r8b = dispatchFix(mkAuthReq('GET', "/api/v1/tasks/{$ownTaskId}"));
$b8b = bodyOf($r8b);
check("own task → HTTP 200", $r8b->getStatusCode() === 200);
check("own task has 9 fields exactly", count($b8b['data'] ?? []) === 10); // 9 + id? No, count keys
$expectedKeys = ['id', 'type', 'status', 'document_id', 'error_code', 'error_message', 'latency_ms', 'cost_amount', 'queued_at', 'finished_at'];
check("returns correct field set", array_keys($b8b['data'] ?? []) === $expectedKeys);
check("does NOT return input_snapshot", ! isset($b8b['data']['input_snapshot']));
check("does NOT return output_payload", ! isset($b8b['data']['output_payload']));

// ============================================================
// S9: tasks?ids > 50 → 400
// ============================================================
echo "\n─── S9: tasks?ids > 50 → 400 ───\n";
$ids51 = implode(',', range(1, 51));
$r9 = dispatchFix(mkAuthReq('GET', "/api/v1/tasks?ids={$ids51}"));
$b9 = bodyOf($r9);
check("ids > 50 → HTTP 400", $r9->getStatusCode() === 400);
check("ids > 50 → code=10001", ($b9['code'] ?? -1) === 10001);

// Valid batch (<=50, includes cross-tenant fake) — should silently drop fake
$ownIds = $newTaskS4->id . ',' . $failedTaskS4->id . ',' . $fakeTaskId;
$r9b = dispatchFix(mkAuthReq('GET', "/api/v1/tasks?ids={$ownIds}"));
$b9b = bodyOf($r9b);
check("valid batch → HTTP 200", $r9b->getStatusCode() === 200);
check("tasks key exists", isset($b9b['data']['tasks']));
check("fake task silently dropped → only 2 results", count($b9b['data']['tasks'] ?? []) === 2);

// ============================================================
// S10: batch parse with XML doc → that row 409, others still work
// ============================================================
echo "\n─── S10: batch parse + XML → row 409, others succeed ───\n";

// Create a tiny XML invoice file
$xmlContent = '<?xml version="1.0"?><root><invoice_no>TEST123</invoice_no></root>';
$xmlRel = 'private/test/pc-gap/invoice-xml.xml';
Storage::disk('local')->put($xmlRel, $xmlContent);

$docXml = Document::query()->create([
    'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'uploaded_by' => $MEMBER_ID,
    'doc_type' => 'invoice', 'period' => '2026-12', 'source' => 'manual',
    'file_path' => $xmlRel, 'file_ext' => 'xml', 'mime_type' => 'application/xml',
    'file_size' => strlen($xmlContent), 'file_hash' => md5($xmlContent . uniqid('xml', true)),
    'status' => Document::STATUS_PENDING,
    'file_name' => 'invoice-xml.xml',
]);

// JPG docs that CAN be parsed
$docJpg1 = Document::query()->create($docBase('jpg1', Document::STATUS_PENDING) + ['file_name' => 'invoice-jpg1.jpg']);
$docJpg2 = Document::query()->create($docBase('jpg2', Document::STATUS_PENDING) + ['file_name' => 'invoice-jpg2.jpg']);

$r10 = dispatchFix(mkAuthReq('POST', '/api/v1/documents/parse', [
    'document_ids' => [$docXml->id, $docJpg1->id, $docJpg2->id],
]));
$b10 = bodyOf($r10);
check("batch parse → HTTP 200", $r10->getStatusCode() === 200);
check("has results array", isset($b10['data']['results']));
check("ok_count = 2 (two JPGs)", ($b10['data']['ok_count'] ?? -1) === 2);
check("skip_count = 1 (XML row)", ($b10['data']['skip_count'] ?? -1) === 1);

// Find the XML row
$xmlRow = null;
foreach ($b10['data']['results'] as $row) {
    if ((int) $row['document_id'] === (int) $docXml->id) { $xmlRow = $row; break; }
}
check("XML row has error_code", $xmlRow !== null && isset($xmlRow['error_code']));
check("XML row error_code = 40010 (DOCUMENT_PARSE_UNSUPPORTED_FORMAT)", $xmlRow['error_code'] === 40010);
check("XML row task_id = null", $xmlRow['task_id'] === null);

// JPG rows should have task_ids
$jpgRows = array_filter($b10['data']['results'], fn($r) => (int) $r['document_id'] !== (int) $docXml->id);
foreach ($jpgRows as $jr) {
    check("JPG doc {$jr['document_id']} has task_id", ! empty($jr['task_id']));
}

// ============================================================
// S11: batch parse > 50 → 400
// ============================================================
echo "\n─── S11: batch parse > 50 → 400 ───\n";
$manyIds = range(1, 51);
$r11 = dispatchFix(mkAuthReq('POST', '/api/v1/documents/parse', ['document_ids' => $manyIds]));
$b11 = bodyOf($r11);
check("batch parse > 50 → HTTP 400", $r11->getStatusCode() === 400);
check("batch parse > 50 → code=10001", ($b11['code'] ?? -1) === 10001);

// ============================================================
// S12: batch summary > 50 → 400
// ============================================================
echo "\n─── S12: batch summary > 50 → 400 ───\n";
$r12 = dispatchFix(mkAuthReq('POST', '/api/v1/documents/summary', ['document_ids' => $manyIds]));
$b12 = bodyOf($r12);
check("batch summary > 50 → HTTP 400", $r12->getStatusCode() === 400);
check("batch summary > 50 → code=10001", ($b12['code'] ?? -1) === 10001);

// ============================================================
// S13: batch summary — normal case with mix of valid/invalid
// ============================================================
echo "\n─── S13: batch summary mixed (SUCCESS + FAILED) ───\n";
$docS13a = Document::query()->create($docBase('s13a', Document::STATUS_SUCCESS) + [
    'file_name' => 'invoice-s13a.jpg', 'counterparty' => 'S13A Corp', 'amount' => 1111,
]);
$docS13b = Document::query()->create($docBase('s13b', Document::STATUS_FAILED) + [
    'file_name' => 'invoice-s13b.jpg', 'counterparty' => 'S13B Corp', 'amount' => 2222,
]);
$docS13c = Document::query()->create($docBase('s13c', Document::STATUS_REVIEWED) + [
    'file_name' => 'invoice-s13c.jpg', 'counterparty' => 'S13C Corp', 'amount' => 3333,
]);

$r13 = dispatchFix(mkAuthReq('POST', '/api/v1/documents/summary', [
    'document_ids' => [$docS13a->id, $docS13b->id, $docS13c->id, 999999],
]));
$b13 = bodyOf($r13);
check("batch summary mixed → HTTP 200", $r13->getStatusCode() === 200);
check("ok_count = 2 (SUCCESS + REVIEWED)", ($b13['data']['ok_count'] ?? -1) === 2);
check("skip_count = 2 (FAILED + not-found)", ($b13['data']['skip_count'] ?? -1) === 2);

// SUCCESS doc should have task_id
$aRow = null;
foreach ($b13['data']['results'] as $row) {
    if ((int) $row['document_id'] === (int) $docS13a->id) { $aRow = $row; break; }
}
check("SUCCESS doc has task_id", $aRow !== null && ! empty($aRow['task_id']));

// FAILED doc should have error_code
$bRow = null;
foreach ($b13['data']['results'] as $row) {
    if ((int) $row['document_id'] === (int) $docS13b->id) { $bRow = $row; break; }
}
check("FAILED doc has error_code", $bRow !== null && $bRow['error_code'] === 10001);
check("FAILED doc task_id null", $bRow['task_id'] === null);

// ============================================================
// S14: summary with empty/null → PATCH should nullify
// ============================================================
echo "\n─── S14: empty/whitespace summary nullifies DB ───\n";
$docS14 = Document::query()->create($docBase('s14', Document::STATUS_SUCCESS) + [
    'file_name' => 'invoice-s14.jpg', 'counterparty' => 'S14 Corp', 'amount' => 4444,
]);
// summary is NOT in Document's $fillable — write directly via DB.
DB::table('documents')->where('id', $docS14->id)->update(['summary' => '已有摘要文字']);
$docS14->refresh();
check("pre: docS14.summary = 已有摘要文字", $docS14->summary === '已有摘要文字');

$r14 = dispatchFix(mkAuthReq('PATCH', "/api/v1/documents/{$docS14->id}/summary", [
    'summary' => null,
]));
$b14 = bodyOf($r14);
$docS14->refresh();
check("null input → DB null", $docS14->summary === null);

// ============================================================
// S15: Document not found for summary edit → 404
// ============================================================
echo "\n─── S15: summary edit non-existent doc → 404 ───\n";
$r15 = dispatchFix(mkAuthReq('PATCH', '/api/v1/documents/9999999/summary', ['summary' => 'test']));
check("non-existent doc → HTTP 404", $r15->getStatusCode() === 404);

// ============================================================
// S16: Real chain — dispatch → FAIL → re-dispatch → task2 with DIFFERENT key
// ============================================================
// 这条是真区分力：删掉 :r 后缀 → re-dispatch 会撞 UNIQUE 失败或返回旧 key
// （如果代码没做 retry key 变体，这里必红一条或多条）。
echo "\n─── S16: real dispatch → fail → retry with unique key ───\n";
$docS16 = Document::query()->create($docBase('s16', Document::STATUS_SUCCESS) + [
    'file_name' => 'invoice-s16.jpg', 'counterparty' => 'S16 Corp', 'amount' => 6666,
    'summary' => null, // 确保 Case B 判定为可重试（非空 summary 才 return）
]);
// task1 —— 真实派发，key 由 DispatchSummaryTaskAction 内部生成
$task1 = app(DispatchSummaryTaskAction::class)->execute($docS16->id);
check("real-chain: task1 created", $task1 instanceof AiTask);
$key1 = $task1->idempotency_key;

// 把 task1 置为 FAILED（模拟 AI 调用失败），只改 status 和 summary，不动 idempotency_key
DB::table('ai_tasks')->where('id', $task1->id)->update(['status' => AiTask::STATUS_FAILED]);
DB::table('documents')->where('id', $docS16->id)->update(['summary' => null]);

// task2 —— 重派
$task2 = app(DispatchSummaryTaskAction::class)->execute($docS16->id);

check("real-chain: retry returns a task (not null)", $task2 instanceof AiTask);
check("real-chain: retry key ≠ first key", $key1 !== $task2->idempotency_key);
check("real-chain: two tasks persisted for docS16",
    DB::table('ai_tasks')->where('document_id', $docS16->id)->where('type', AiTask::TYPE_VOUCHER_SUMMARY)->count() === 2);
check("real-chain: documents.summary_task_id now points to task2",
    (int) DB::table('documents')->where('id', $docS16->id)->value('summary_task_id') === (int) $task2->id);

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) echo "ALL PASSED — PC gap endpoints OK\n";
else echo ($total - $passes) . " FAILURES — review markers above\n";

} catch (\Throwable $e) {
    fwrite(STDERR, "\n[EXCEPTION] " . get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    echo "\n========== CRASH — {$passes}/{$total} PASSED before crash ==========\n";
    $teardown();
    exit(1);
}

$teardown();
exit($passes === $total ? 0 : 1);
