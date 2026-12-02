<?php
/**
 * Client full CRUD self-test (Unit 03 complete: detail / update / soft-delete / restore).
 * 客户详情 + 编辑 + 软删 + 恢复 —— 18 条断言，含 credit_code 编辑时排除自身、
 * 软删客户历史单据仍显示 client_name、owner_member_id 跨租户校验等关键风险点。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test\n");
    exit(1);
}

$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('risk_flags')->delete();  // FK RESTRICT → before documents
    DB::table('ai_tasks')->delete();
    DB::table('jobs')->delete();
    DB::table('usage_records')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
    Storage::disk('local')->deleteDirectory('tenants');
};
$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13911112222';
$PHONE_VIEWER = '13988887777';
$PHONE_REVIEWER = '13988886666';
$PHONE_OTHER = '13955556666';
$PWD = 'Pwd12345';

function mkFakePdf(string $name = 'inv.pdf', int $sizeKB = 100): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'pdf_');
    file_put_contents($tmp, "%PDF-1.4\n" . str_repeat("\x00", $sizeKB * 1024));
    return UploadedFile::createFromBase(
        new Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, 'application/pdf', null, true),
        true
    );
}
function mkFileUploadRequest(string $method, string $url, array $files, array $payload, ?string $token = null): Request {
    $server = ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json'];
    if ($token) $server['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $payload, [], ['files' => $files], $server);
}
function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

$passes = 0; $total = 0;
function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

echo "========== CLIENT UNIT 03 — FULL (DETAIL / UPDATE / SOFT-DELETE / RESTORE) ==========\n\n";

// ── Setup: Owner (T1), Viewer + Reviewer in T1, Other tenant ───────
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Owner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'T1 Co', 'device_id' => 'CL-02-PC', 'device_type' => 'pc',
]));
$OWNER_TOKEN = json_decode($ro->getContent(), true)['data']['token'];
$T1 = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
echo "   ✅ T1=$T1\n";

// 2 clients in T1
$cA = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Alpha', 'credit_code' => '911101082024010160', 'taxpayer_type' => 1, 'accounting_standard' => 1,
    'contact_name' => '张三', 'contact_phone' => '13900000001',
    'service_items' => ['bookkeeping'], 'monthly_fee' => 500.00,
    'service_start_date' => '2025-01-01', 'remark' => '重点客户',
], $OWNER_TOKEN));
$CLIENT_A = json_decode($cA->getContent(), true)['data']['id'];
echo "   ✅ CLIENT_A=$CLIENT_A\n";

$cB = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Beta', 'credit_code' => '911101082024010161', 'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_B = json_decode($cB->getContent(), true)['data']['id'];
echo "   ✅ CLIENT_B=$CLIENT_B (credit_code 独立)\n";

// Document under CLIENT_A (for soft-delete test — verify historical documents still show client_name)
echo "[setup] Upload 1 document under CLIENT_A...\n";
$up = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [mkFakePdf('alpha.pdf')], [
    'client_id' => $CLIENT_A, 'period' => '2026-11', 'source' => 'pc', 'doc_type' => 'invoice',
], $OWNER_TOKEN));
$DOC_A = json_decode($up->getContent(), true)['data']['items'][0]['document_id'];
echo "   ✅ DOC_A=$DOC_A\n";

// Cross-tenant owner (T2)
$ro2 = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'OtherOwner', 'phone' => $PHONE_OTHER, 'password' => $PWD,
    'company_name' => 'T2 Co', 'device_id' => 'CL-02-PC2', 'device_type' => 'pc',
]));
$OTHER_TOKEN = json_decode($ro2->getContent(), true)['data']['token'];
$T2 = (int) DB::table('tenants')->where('contact_phone', $PHONE_OTHER)->value('id');
echo "[setup] T2=$T2\n";

// Viewer in T1
$rv = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Viewer', 'phone' => $PHONE_VIEWER, 'password' => $PWD,
    'company_name' => 'V Co', 'device_id' => 'CL-02-PC3', 'device_type' => 'pc',
]));
$ri = dispatch(mkJsonRequest('POST', "$PREFIX/tenant/invitations", [
    'phone' => $PHONE_VIEWER, 'role' => 'viewer',
], $OWNER_TOKEN));
$invCode = json_decode($ri->getContent(), true)['data']['code'];
Cache::flush();
dispatch(mkJsonRequest('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $invCode, 'phone' => $PHONE_VIEWER, 'password' => $PWD,
]));
$VU = (int) DB::table('users')->where('phone', $PHONE_VIEWER)->value('id');
$vTk = 'vw-' . bin2hex(random_bytes(20));
DB::table('personal_access_tokens')->insert([
    'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $VU,
    'name' => 'viewer', 'token' => hash('sha256', $vTk), 'abilities' => '["*"]',
    'last_used_at' => now(), 'expires_at' => now()->addHours(8),
    'tenant_id' => $T1, 'device_id' => 'CL-02-PC3', 'device_type' => 'pc',
    'created_at' => now(), 'updated_at' => now(),
]);
$VIEWER_TOKEN = $vTk;

// Reviewer in T1 (direct insert — invitation flow adds complexity for just one test)
$rr = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Reviewer', 'phone' => $PHONE_REVIEWER, 'password' => $PWD,
    'company_name' => 'R Co', 'device_id' => 'CL-02-PC4', 'device_type' => 'pc',
]));
$RU = (int) DB::table('users')->where('phone', $PHONE_REVIEWER)->value('id');
$ownerMemberId = (int) DB::table('tenant_members')->where('tenant_id', $T1)->where('role', 'owner')->value('id');
DB::table('tenant_members')->insert([
    'tenant_id' => $T1, 'user_id' => $RU, 'role' => 'reviewer',
    'joined_at' => now(), 'status' => 1, 'is_default' => false,
    'created_at' => now(), 'updated_at' => now(),
]);
$rTk = 'rv-' . bin2hex(random_bytes(20));
DB::table('personal_access_tokens')->insert([
    'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $RU,
    'name' => 'reviewer', 'token' => hash('sha256', $rTk), 'abilities' => '["*"]',
    'last_used_at' => now(), 'expires_at' => now()->addHours(8),
    'tenant_id' => $T1, 'device_id' => 'CL-02-PC4', 'device_type' => 'pc',
    'created_at' => now(), 'updated_at' => now(),
]);
$REVIEWER_TOKEN = $rTk;
echo "   ✅ viewer + reviewer in T1\n\n";

// Capture original values of CLIENT_A for partial-update test
$origA = DB::table('clients')->where('id', $CLIENT_A)->first();
$ORIG_NAME = $origA->name; $ORIG_CC = $origA->credit_code;
$ORIG_START = $origA->service_start_date; $ORIG_STATUS = $origA->status;

// ====================================================================
// [1] GET detail without token → 401 + 10002
// ====================================================================
echo "[1] GET detail no token → 401 + 10002\n";
$r1 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/$CLIENT_A"));
$d1 = json_decode($r1->getContent(), true);
check("no token → 401+10002", $r1->getStatusCode(), $d1['code'], 401, 10002);

// ====================================================================
// [2] GET detail → 200 with key fields present
// ====================================================================
echo "\n[2] GET detail → 200 + contact_name / service_items / remark / document_count\n";
$r2 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/$CLIENT_A", [], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("GET detail → 200", $r2->getStatusCode(), $d2['code'], 200, 0);
$data2 = $d2['data'];
$keys = ['contact_name', 'service_items', 'remark', 'document_count', 'owner_name'];
foreach ($keys as $k) {
    $has = array_key_exists($k, $data2);
    echo ($has ? '   ✅' : '   ❌') . " has key: $k\n";
    $passes += ($has ? 1 : 0); $total++;
}

// ====================================================================
// [3] GET non-existent → 404 + 10004
// ====================================================================
echo "\n[3] GET 99999999 → 404 + 10004\n";
$r3 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/99999999", [], $OWNER_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("non-existent → 404 + 10004", $r3->getStatusCode(), $d3['code'], 404, 10004);

// ====================================================================
// [4] Cross-tenant GET → 404 + 10004
// ====================================================================
echo "\n[4] Cross-tenant GET T1 client with T2 token → 404 + 10004\n";
$r4 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/$CLIENT_A", [], $OTHER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("cross-tenant → 404 + 10004", $r4->getStatusCode(), $d4['code'], 404, 10004);

// ====================================================================
// [5] PUT update name → 200 + name changed
// ====================================================================
echo "\n[5] PUT name only → 200 + name changed in DB\n";
$r5 = dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", ['name' => 'Alpha Renamed'], $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
check("PUT name → 200", $r5->getStatusCode(), $d5['code'], 200, 0);
$newName = DB::table('clients')->where('id', $CLIENT_A)->value('name');
$nameOk = $newName === 'Alpha Renamed';
echo ($nameOk ? '   ✅' : '   ❌') . " DB name updated: $newName\n";
$passes += ($nameOk ? 1 : 0); $total++;

// ====================================================================
// [6] PUT name only → other fields unchanged (partial update semantics)
// ====================================================================
echo "\n[6] Partial update: credit_code / service_start_date / status unchanged\n";
$stillCC = DB::table('clients')->where('id', $CLIENT_A)->value('credit_code');
$stillStart = DB::table('clients')->where('id', $CLIENT_A)->value('service_start_date');
$stillStatus = DB::table('clients')->where('id', $CLIENT_A)->value('status');
$ccOk = $stillCC === $ORIG_CC;
$startOk = $stillStart === $ORIG_START;
$stOk = (int) $stillStatus === (int) $ORIG_STATUS;
echo ($ccOk ? '   ✅' : '   ❌') . " credit_code unchanged: $stillCC\n"; $passes += $ccOk ? 1 : 0; $total++;
echo ($startOk ? '   ✅' : '   ❌') . " service_start_date unchanged: $stillStart\n"; $passes += $startOk ? 1 : 0; $total++;
echo ($stOk ? '   ✅' : '   ❌') . " status unchanged: $stillStatus\n"; $passes += $stOk ? 1 : 0; $total++;

// ====================================================================
// [7] PUT credit_code → another client's code → 409 + 30001
// ====================================================================
echo "\n[7] PUT credit_code → CLIENT_B's code → 409 + 30001\n";
$r7 = dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", [
    'name' => 'Alpha Renamed Again',  // required field when credit_code only
    'credit_code' => $ORIG_CC === '911101082024010161' ? '911101082024010160' : '911101082024010161',  // the OTHER client's code
], $OWNER_TOKEN));
// Actually easier: set CLIENT_A's cc to CLIENT_B's cc
$dupCC = DB::table('clients')->where('id', $CLIENT_B)->value('credit_code');
$r7 = dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", [
    'credit_code' => $dupCC,
], $OWNER_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("credit_code duplicate → 409 + 30001", $r7->getStatusCode(), $d7['code'], 409, 30001);

// ====================================================================
// [8] PUT credit_code → SAME as self → 200 (excludeClientId excludes own row)
// ====================================================================
echo "\n[8] PUT credit_code → SAME as current (exclude self) → 200, no false positive\n";
$selfCC = DB::table('clients')->where('id', $CLIENT_A)->value('credit_code');
// First restore name back
dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", ['name' => 'Alpha'], $OWNER_TOKEN));
$r8 = dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", [
    'credit_code' => $selfCC,  // same as current — should be OK
], $OWNER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("credit_code = self → 200 (excludeClientId works)", $r8->getStatusCode(), $d8['code'], 200, 0);

// ====================================================================
// [9] PUT owner_member_id → cross-tenant member → 404 + 10004
// ====================================================================
echo "\n[9] PUT owner_member_id → non-T1 member → 404 + 10004\n";
// Use T2's owner member id
$t2MemberId = (int) DB::table('tenant_members')->where('tenant_id', $T2)->where('role', 'owner')->value('id');
$r9 = dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", [
    'owner_member_id' => $t2MemberId,
], $OWNER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("cross-tenant member → 404 + 10004", $r9->getStatusCode(), $d9['code'], 404, 10004);

// ====================================================================
// [10] PUT end < start → 422 + 10001
// ====================================================================
echo "\n[10] PUT service_end_date < service_start_date → 422 + 10001\n";
$r10 = dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", [
    'service_start_date' => '2025-06-01',
    'service_end_date' => '2024-01-01',  // before start
], $OWNER_TOKEN));
$d10 = json_decode($r10->getContent(), true);
check("end < start → 422 + 10001", $r10->getStatusCode(), $d10['code'], 422, 10001);

// ====================================================================
// [11] viewer PUT → 403 + 10003
// ====================================================================
echo "\n[11] viewer PUT → 403 + 10003\n";
$r11 = dispatch(mkJsonRequest('PUT', "$PREFIX/clients/$CLIENT_A", [
    'name' => 'Should Fail',
], $VIEWER_TOKEN));
$d11 = json_decode($r11->getContent(), true);
check("viewer no perm → 403 + 10003", $r11->getStatusCode(), $d11['code'], 403, 10003);

// ====================================================================
// [12] DELETE client → 200 + documents NOT cascade-deleted
// ====================================================================
echo "\n[12] DELETE CLIENT_A → 200, DB deleted_at NOT NULL, DOC_A NOT cascade-deleted\n";
$r12 = dispatch(mkJsonRequest('DELETE', "$PREFIX/clients/$CLIENT_A", [], $OWNER_TOKEN));
$d12 = json_decode($r12->getContent(), true);
check("DELETE → 200", $r12->getStatusCode(), $d12['code'], 200, 0);

$softOk = DB::table('clients')->where('id', $CLIENT_A)->whereNotNull('deleted_at')->exists();
echo ($softOk ? '   ✅' : '   ❌') . " clients.deleted_at IS NOT NULL\n"; $passes += $softOk ? 1 : 0; $total++;

$docStillThere = DB::table('documents')->where('id', $DOC_A)->whereNull('deleted_at')->exists();
echo ($docStillThere ? '   ✅' : '   ❌') . " documents row NOT deleted (no cascade)\n"; $passes += $docStillThere ? 1 : 0; $total++;

// ====================================================================
// [13] DELETE → GET detail → 404
// ====================================================================
echo "\n[13] DELETE then GET detail → 404 + 10004\n";
$r13 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/$CLIENT_A", [], $OWNER_TOKEN));
$d13 = json_decode($r13->getContent(), true);
check("soft-deleted → 404 + 10004", $r13->getStatusCode(), $d13['code'], 404, 10004);

// ====================================================================
// [14] DELETE → GET /documents?client_id=CLIENT_A → still returns docs, client_name not null
// ====================================================================
echo "\n[14] DELETE CLIENT_A → GET documents?client_id=CLIENT_A returns docs, client_name not null (withTrashed)\n";
$r14 = dispatch(mkJsonRequest('GET', "$PREFIX/documents?client_id=$CLIENT_A", [], $OWNER_TOKEN));
$d14 = json_decode($r14->getContent(), true);
check("GET docs → 200", $r14->getStatusCode(), $d14['code'], 200, 0);
$items = $d14['data']['items'] ?? [];
echo "   items count = " . count($items) . "\n";
if (! empty($items)) {
    $cnOk = ! empty($items[0]['client_name']);
    echo ($cnOk ? '   ✅' : '   ❌') . " items[0].client_name is NOT null (withTrashed worked): " . ($items[0]['client_name'] ?? 'NULL') . "\n";
    $passes += ($cnOk ? 1 : 0); $total++;
}

// ====================================================================
// [15] POST restore → 200 + deleted_at IS NULL
// ====================================================================
echo "\n[15] POST restore → 200 + deleted_at IS NULL\n";
$r15 = dispatch(mkJsonRequest('POST', "$PREFIX/clients/$CLIENT_A/restore", [], $OWNER_TOKEN));
$d15 = json_decode($r15->getContent(), true);
check("restore → 200", $r15->getStatusCode(), $d15['code'], 200, 0);
$restoredOk = DB::table('clients')->where('id', $CLIENT_A)->whereNull('deleted_at')->exists();
echo ($restoredOk ? '   ✅' : '   ❌') . " clients.deleted_at IS NULL after restore\n"; $passes += $restoredOk ? 1 : 0; $total++;

// ====================================================================
// [16] RESTORE then GET → 200 (detail works again)
// ====================================================================
echo "\n[16] RESTORE then GET detail → 200\n";
$r16 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/$CLIENT_A", [], $OWNER_TOKEN));
$d16 = json_decode($r16->getContent(), true);
check("restored GET detail → 200", $r16->getStatusCode(), $d16['code'], 200, 0);

// ====================================================================
// [17] reviewer DELETE → 403 + 10003
// ====================================================================
echo "\n[17] reviewer DELETE → 403 + 10003\n";
$r17 = dispatch(mkJsonRequest('DELETE', "$PREFIX/clients/$CLIENT_A", [], $REVIEWER_TOKEN));
$d17 = json_decode($r17->getContent(), true);
check("reviewer no perm → 403 + 10003", $r17->getStatusCode(), $d17['code'], 403, 10003);

// ====================================================================
// [18] Restore already-active client → 409 + 10001
// ====================================================================
echo "\n[18] Restore already-active client → 409 + 10001\n";
$r18 = dispatch(mkJsonRequest('POST', "$PREFIX/clients/$CLIENT_A/restore", [], $OWNER_TOKEN));
$d18 = json_decode($r18->getContent(), true);
check("restore non-deleted → 409 + 10001", $r18->getStatusCode(), $d18['code'], 409, 10001);

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown] Clean up...\n";
$reset();
echo "   ✅ cleaned\n";

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL CLIENT UNIT 03 FULL SELF-TESTS PASSED\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
