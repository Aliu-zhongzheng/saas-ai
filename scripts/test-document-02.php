<?php
/**
 * Document detail + soft-delete closed-loop self-test (Unit 04b).
 * 单据详情 + 软删 12 条断言：无 token 401、详情 + 事件时间线、跨租户 404、
 * 顺序 created→duplicate_hit、viewer 看 200 / 删 403、owner 删 200 + deleted 事件、
 * 删后查不到 + 物理文件仍在 + 重传恢复。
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

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Destructive reset ────────────────────────────────────────────
$reset = function () {
    Cache::flush();
    DB::table('risk_flags')->delete(); // FK RESTRICT → before documents
    DB::table('document_uploads')->delete(); // MUST before documents (FK RESTRICT)
    DB::table('documents')->delete();
    DB::table('clients')->delete(); // MUST before tenants (FK RESTRICT)
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('jobs')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    $storagePath = Storage::disk('local')->path('tenants');
    if (is_dir($storagePath)) {
        Storage::disk('local')->deleteDirectory('tenants');
    }
};
$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13911112222';
$PHONE_VIEWER = '13988887777';
$PHONE_OTHER = '13955556666'; // owner of another tenant
$PWD = 'Pwd12345';

// ── Test file generators ────────────────────────────────────────
function mkFakePdf(string $name = 'invoice.pdf', int $sizeKB = 500): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'doc_pdf_');
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $padSize = max(0, $sizeKB * 1024 - strlen($pdf));
    file_put_contents($tmp, $pdf . str_repeat("\x00", $padSize));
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

echo "========== DOCUMENT UNIT 04b — DETAIL + SOFT-DELETE ==========\n\n";

// ── Setup ───────────────────────────────────────────────────────
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'DocOwner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Doc Co', 'device_id' => 'DOC-04B-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) { echo "   ❌ register failed\n"; exit(1); }
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
echo "   ✅ tenantId=$TENANT_ID\n";

// Create client for T1
$rc = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Alpha Client', 'credit_code' => '911101082024010130',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID = json_decode($rc->getContent(), true)['data']['id'];
echo "   ✅ clientId=$CLIENT_ID\n";

// Register other-tenant owner (T2) — cross-tenant test
echo "[setup] Register other-tenant owner ({$PHONE_OTHER})...\n";
$ro2 = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'OtherOwner', 'phone' => $PHONE_OTHER, 'password' => $PWD,
    'company_name' => 'Other Co', 'device_id' => 'DOC-04B-PC2', 'device_type' => 'pc',
]));
$do2 = json_decode($ro2->getContent(), true);
$OTHER_TOKEN = $do2['data']['token']; // owner's token in T2 context — exactly what we need
$T2_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OTHER)->value('id');
echo "   ✅ other tenantId=$T2_ID token captured\n";

// Invite viewer into T1
echo "[setup] Register viewer ({$PHONE_VIEWER})...\n";
$rv = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Viewer', 'phone' => $PHONE_VIEWER, 'password' => $PWD,
    'company_name' => 'Viewer Co', 'device_id' => 'DOC-04B-PC3', 'device_type' => 'pc',
]));
echo "   ✅ viewer registered\n";

$ri = dispatch(mkJsonRequest('POST', "$PREFIX/tenant/invitations", [
    'phone' => $PHONE_VIEWER, 'role' => 'viewer',
], $OWNER_TOKEN));
$INV_CODE = json_decode($ri->getContent(), true)['data']['code'];
Cache::flush();
dispatch(mkJsonRequest('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE, 'phone' => $PHONE_VIEWER, 'password' => $PWD,
]));
// Create Sanctum token for viewer in T1
$VIEWER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_VIEWER)->value('id');
$tokenPlainV = 'vw-' . bin2hex(random_bytes(20));
$tokenHashV = hash('sha256', $tokenPlainV);
DB::table('personal_access_tokens')->insert([
    'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $VIEWER_USER_ID,
    'name' => 'viewer-test', 'token' => $tokenHashV, 'abilities' => '["*"]',
    'last_used_at' => now(), 'expires_at' => now()->addHours(8),
    'tenant_id' => $TENANT_ID, 'device_id' => 'DOC-04B-PC3', 'device_type' => 'pc',
    'created_at' => now(), 'updated_at' => now(),
]);
$VIEWER_TOKEN = $tokenPlainV;
echo "   ✅ viewer token created\n";

// ── Upload one PDF via API to get document id ───────────────────
echo "\n[setup] Upload 1 PDF to get document id for detail tests...\n";
$pdfA = mkFakePdf('invoice-A.pdf', 500);
$payload = [
    'client_id' => $CLIENT_ID, 'period' => '2026-11',
    'source' => 'pc', 'doc_type' => 'invoice',
];
$rup = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfA], $payload, $OWNER_TOKEN));
$dup = json_decode($rup->getContent(), true);
$DOC_ID = $dup['data']['items'][0]['document_id'];
echo "   ✅ uploaded document_id=$DOC_ID\n";
$DOC_FILE_PATH = DB::table('documents')->where('id', $DOC_ID)->value('file_path');
echo "   ✅ file_path=$DOC_FILE_PATH (will verify exists after soft-delete)\n";

// ====================================================================
// [1] GET detail without token → 401 + 10002
// ====================================================================
echo "\n[1] GET /api/v1/documents/{id} WITHOUT token → 401 + 10002\n";
$r1 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID"));
$d1 = json_decode($r1->getContent(), true);
check("no token → 401+10002", $r1->getStatusCode(), $d1['code'], 401, 10002);

// ====================================================================
// [2] GET detail → 200 + document + events created event
// ====================================================================
echo "\n[2] GET detail → 200 + document + events (action=created, label='创建')\n";
$r2 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID", [], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("GET detail → 200", $r2->getStatusCode(), $d2['code'], 200, 0);
$data2 = $d2['data'] ?? [];
$hasKeys = isset($data2['document'], $data2['events']);
echo ($hasKeys ? '   ✅' : '   ❌') . " data has document + events keys\n";
$passes += ($hasKeys ? 1 : 0); $total++;

$docIdMatch = (int) ($data2['document']['id'] ?? -1) === (int) $DOC_ID;
echo ($docIdMatch ? '   ✅' : '   ❌') . " document.id = $DOC_ID\n";
$passes += ($docIdMatch ? 1 : 0); $total++;

$events = $data2['events'] ?? [];
$eventsOk = count($events) >= 1 && ($events[0]['action'] ?? null) === 'created';
echo ($eventsOk ? '   ✅' : '   ❌') . " events[0].action=created (count=" . count($events) . ")\n";
$passes += ($eventsOk ? 1 : 0); $total++;

$labelOk = ($events[0]['action_label'] ?? null) === '创建';
echo ($labelOk ? '   ✅' : '   ❌') . " events[0].action_label='创建'\n";
$passes += ($labelOk ? 1 : 0); $total++;

// ====================================================================
// [3] GET non-existent id → 404 + 10004
// ====================================================================
echo "\n[3] GET non-existent id → 404 + 10004\n";
$r3 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/99999999", [], $OWNER_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("non-existent id → 404 + 10004", $r3->getStatusCode(), $d3['code'], 404, 10004);

// ====================================================================
// [4] Cross-tenant GET same id → 404 + 10004 (not 403)
// ====================================================================
echo "\n[4] Cross-tenant GET T1 doc id with T2 token → 404 + 10004\n";
$r4 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID", [], $OTHER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("cross-tenant → 404 + 10004", $r4->getStatusCode(), $d4['code'], 404, 10004);

// ====================================================================
// [5] Upload same file again → GET detail shows events in order created → duplicate_hit
// ====================================================================
echo "\n[5] Re-upload same file → GET detail: events = created + duplicate_hit (order by id)\n";
$pdfDup = mkFakePdf('invoice-A.pdf', 500);
dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfDup], $payload, $OWNER_TOKEN));

$r5 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID", [], $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
$events5 = $d5['data']['events'] ?? [];
$orderOk = count($events5) === 2
    && $events5[0]['action'] === 'created'
    && $events5[1]['action'] === 'duplicate_hit';
echo ($orderOk ? '   ✅' : '   ❌') . " 2 events ordered created→duplicate_hit: "
    . json_encode(array_column($events5, 'action')) . "\n";
$passes += ($orderOk ? 1 : 0); $total++;

// ====================================================================
// [6] viewer GET detail → 200
// ====================================================================
echo "\n[6] viewer GET detail → 200\n";
$r6 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID", [], $VIEWER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("viewer GET → 200", $r6->getStatusCode(), $d6['code'], 200, 0);

// ====================================================================
// [7] viewer DELETE → 403 + 10003
// ====================================================================
echo "\n[7] viewer DELETE → 403 + 10003\n";
$r7 = dispatch(mkJsonRequest('DELETE', "$PREFIX/documents/$DOC_ID", [], $VIEWER_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("viewer DELETE → 403 + 10003", $r7->getStatusCode(), $d7['code'], 403, 10003);

// ====================================================================
// [8] owner DELETE → 200 + data.deleted=true
// ====================================================================
echo "\n[8] owner DELETE → 200 + data.deleted=true\n";
$r8 = dispatch(mkJsonRequest('DELETE', "$PREFIX/documents/$DOC_ID", [], $OWNER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("owner DELETE → 200", $r8->getStatusCode(), $d8['code'], 200, 0);
$delOk = ($d8['data']['deleted'] ?? null) === true && (int) ($d8['data']['id'] ?? -1) === (int) $DOC_ID;
echo ($delOk ? '   ✅' : '   ❌') . " data.deleted=true, data.id=$DOC_ID: " . json_encode($d8['data'] ?? null) . "\n";
$passes += ($delOk ? 1 : 0); $total++;

// ====================================================================
// [9] GET detail after soft-delete → 404
// ====================================================================
echo "\n[9] GET detail after soft-delete → 404\n";
$r9 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID", [], $OWNER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("GET after delete → 404 + 10004", $r9->getStatusCode(), $d9['code'], 404, 10004);

// ====================================================================
// [10] DB check: deleted_at not null + deleted event row written
// ====================================================================
echo "\n[10] DB verify: documents.deleted_at IS NOT NULL + deleted event row\n";
$softOk = DB::table('documents')->where('id', $DOC_ID)->whereNotNull('deleted_at')->exists();
echo ($softOk ? '   ✅' : '   ❌') . " documents.deleted_at IS NOT NULL\n";
$passes += ($softOk ? 1 : 0); $total++;

$delEventOk = DB::table('document_uploads')
    ->where('document_id', $DOC_ID)
    ->where('action', 'deleted')
    ->whereNotNull('created_at')
    ->exists();
echo ($delEventOk ? '   ✅' : '   ❌') . " document_uploads deleted event row created_at IS NOT NULL\n";
$passes += ($delEventOk ? 1 : 0); $total++;

// ====================================================================
// [11] Physical file still exists after soft-delete
// ====================================================================
echo "\n[11] Physical file still on disk after soft-delete\n";
$physOk = Storage::disk('local')->exists($DOC_FILE_PATH);
echo ($physOk ? '   ✅' : '   ❌') . " Storage exists($DOC_FILE_PATH) = true\n";
$passes += ($physOk ? 1 : 0); $total++;

// ====================================================================
// [12] Re-upload same file → status=restored
// ====================================================================
echo "\n[12] Re-upload same file → status=restored (04a restore path regression)\n";
$pdfRestore = mkFakePdf('invoice-A.pdf', 500);
$r12 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfRestore], $payload, $OWNER_TOKEN));
$d12 = json_decode($r12->getContent(), true);
$restoreOk = ($d12['data']['items'][0]['status'] ?? null) === 'restored'
    && (int) ($d12['data']['items'][0]['document_id'] ?? -1) === (int) $DOC_ID;
check("re-upload soft-deleted → 200", $r12->getStatusCode(), $d12['code'], 200, 0);
echo ($restoreOk ? '   ✅' : '   ❌') . " status=restored, document_id=$DOC_ID\n";
$passes += ($restoreOk ? 1 : 0); $total++;

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown] Clean up DB + storage...\n";
$reset();
echo "   ✅ cleaned\n";

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL DOCUMENT UNIT 04b SELF-TESTS PASSED — detail + soft-delete closed loop green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
