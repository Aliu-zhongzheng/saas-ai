<?php
/**
 * Document ownership change (reassign) closed-loop self-test (Unit 04c).
 * 单据归属变更 12 条断言：无 token 401、归属变更 + reassigned 事件行、
 * 列表旧客户排除/新客户包含、目标同当前 → 409 + 40004、reason 必填、
 * 跨租户客户 → 404、viewer 无权限、已软删单据 → 404、
 * file_hash/file_path/period 均未变（同一张票）。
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
    DB::table('risk_flags')->delete();  // FK RESTRICT → before documents
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('jobs')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    Storage::disk('local')->deleteDirectory('tenants');
};
$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13911112222';
$PHONE_VIEWER = '13988887777';
$PHONE_OTHER = '13955556666';
$PWD = 'Pwd12345';

function mkFakePdf(string $name = 'invoice.pdf', int $sizeKB = 500): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'doc_pdf_');
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    file_put_contents($tmp, $pdf . str_repeat("\x00", max(0, $sizeKB * 1024 - strlen($pdf))));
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

echo "========== DOCUMENT UNIT 04c — OWNERSHIP CHANGE (REASSIGN) ==========\n\n";

// ── Setup ───────────────────────────────────────────────────────
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'DocOwner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Doc Co', 'device_id' => 'DOC-04C-PC', 'device_type' => 'pc',
]));
$OWNER_TOKEN = json_decode($ro->getContent(), true)['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
echo "   ✅ tenantId=$TENANT_ID\n";

// Two clients in same tenant
$rcA = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Alpha Client', 'credit_code' => '911101082024010140',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_A = json_decode($rcA->getContent(), true)['data']['id'];
echo "   ✅ client A id=$CLIENT_A\n";

$rcB = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Beta Client', 'credit_code' => '911101082024010141',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_B = json_decode($rcB->getContent(), true)['data']['id'];
echo "   ✅ client B id=$CLIENT_B\n";

// Other tenant (cross-tenant test)
echo "[setup] Register other-tenant owner ({$PHONE_OTHER})...\n";
$ro2 = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'OtherOwner', 'phone' => $PHONE_OTHER, 'password' => $PWD,
    'company_name' => 'Other Co', 'device_id' => 'DOC-04C-PC2', 'device_type' => 'pc',
]));
$T2_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OTHER)->value('id');
$OTHER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_OTHER)->value('id');
// Create a client in T2 directly (skip Client API — we already have T1 setup)
$OTHER_CLIENT_ID = (int) DB::table('clients')->insertGetId([
    'tenant_id' => $T2_ID,
    'name' => 'Other Tenant Client',
    'credit_code' => '911101082024010142',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
    'owner_member_id' => (int) DB::table('tenant_members')->where('tenant_id', $T2_ID)->where('role', 'owner')->value('id'),
    'service_start_date' => today(), 'status' => 1,
    'created_at' => now(), 'updated_at' => now(),
]);
echo "   ✅ other tenantId=$T2_ID cross-tenant client=$OTHER_CLIENT_ID\n";

// Viewer in T1
echo "[setup] Register viewer ({$PHONE_VIEWER})...\n";
$rv = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Viewer', 'phone' => $PHONE_VIEWER, 'password' => $PWD,
    'company_name' => 'Viewer Co', 'device_id' => 'DOC-04C-PC3', 'device_type' => 'pc',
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
$VIEWER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_VIEWER)->value('id');
$plainV = 'vw-' . bin2hex(random_bytes(20));
DB::table('personal_access_tokens')->insert([
    'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $VIEWER_USER_ID,
    'name' => 'viewer', 'token' => hash('sha256', $plainV), 'abilities' => '["*"]',
    'last_used_at' => now(), 'expires_at' => now()->addHours(8),
    'tenant_id' => $TENANT_ID, 'device_id' => 'DOC-04C-PC3', 'device_type' => 'pc',
    'created_at' => now(), 'updated_at' => now(),
]);
$VIEWER_TOKEN = $plainV;
echo "   ✅ viewer token created\n";

// Upload document owned by CLIENT_A
echo "\n[setup] Upload 1 PDF owned by client A...\n";
$pdf = mkFakePdf('invoice.pdf', 500);
$payload = ['client_id' => $CLIENT_A, 'period' => '2026-11', 'source' => 'pc', 'doc_type' => 'invoice'];
$rup = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdf], $payload, $OWNER_TOKEN));
$DOC_ID = json_decode($rup->getContent(), true)['data']['items'][0]['document_id'];
$docBefore = DB::table('documents')->where('id', $DOC_ID)->first();
$ORIG_HASH = $docBefore->file_hash;
$ORIG_PATH = $docBefore->file_path;
$ORIG_PERIOD = $docBefore->period;
echo "   ✅ document_id=$DOC_ID (client_id=$CLIENT_A period=$ORIG_PERIOD)\n";

// ====================================================================
// [1] PUT without token → 401 + 10002
// ====================================================================
echo "\n[1] PUT /documents/{id}/client WITHOUT token → 401 + 10002\n";
$r1 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_ID/client", ['client_id' => $CLIENT_B, 'reason' => '测试变更']));
$d1 = json_decode($r1->getContent(), true);
check("no token → 401+10002", $r1->getStatusCode(), $d1['code'], 401, 10002);

// ====================================================================
// [2] Change to client B → 200 + documents.client_id changed
// ====================================================================
echo "\n[2] Change to client B → 200 + client_id updated in DB\n";
$CHANGE_REASON = '客户归属调整 — 合同主体变更';
$r2 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_ID/client", [
    'client_id' => $CLIENT_B, 'reason' => $CHANGE_REASON,
], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("reassign → 200", $r2->getStatusCode(), $d2['code'], 200, 0);
$dbClient = (int) DB::table('documents')->where('id', $DOC_ID)->value('client_id');
$clientOk = $dbClient === (int) $CLIENT_B;
echo ($clientOk ? '   ✅' : '   ❌') . " DB documents.client_id = $CLIENT_B (was $CLIENT_A)\n";
$passes += ($clientOk ? 1 : 0); $total++;

// ====================================================================
// [3] Event row: reassigned + from/to/reason/created_at
// ====================================================================
echo "\n[3] document_uploads reassigned event row written correctly\n";
$evt = DB::table('document_uploads')
    ->where('document_id', $DOC_ID)
    ->where('action', 'reassigned')
    ->first();
$hasEvt = (bool) $evt;
echo ($hasEvt ? '   ✅' : '   ❌') . " reassigned event row exists\n";
$passes += ($hasEvt ? 1 : 0); $total++;

$fromOk = $evt && (int) $evt->from_client_id === (int) $CLIENT_A;
echo ($fromOk ? '   ✅' : '   ❌') . " from_client_id=$CLIENT_A (old owner)\n";
$passes += ($fromOk ? 1 : 0); $total++;

$toOk = $evt && (int) $evt->to_client_id === (int) $CLIENT_B;
echo ($toOk ? '   ✅' : '   ❌') . " to_client_id=$CLIENT_B (new owner)\n";
$passes += ($toOk ? 1 : 0); $total++;

$reasonOk = $evt && $evt->reason === $CHANGE_REASON;
echo ($reasonOk ? '   ✅' : '   ❌') . " reason matches request: {$evt?->reason}\n";
$passes += ($reasonOk ? 1 : 0); $total++;

$tsOk = $evt && $evt->created_at !== null;
echo ($tsOk ? '   ✅' : '   ❌') . " created_at IS NOT NULL\n";
$passes += ($tsOk ? 1 : 0); $total++;

// ====================================================================
// [4] List filter old client A → document NO LONGER appears
// ====================================================================
echo "\n[4] GET /documents?client_id=A → no longer contains this document\n";
$r4 = dispatch(mkJsonRequest('GET', "$PREFIX/documents?client_id=$CLIENT_A", [], $OWNER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
$foundInOld = false;
foreach ($d4['data']['items'] ?? [] as $it) {
    if ((int) $it['id'] === (int) $DOC_ID) { $foundInOld = true; break; }
}
$notInOld = ! $foundInOld;
echo ($notInOld ? '   ✅' : '   ❌') . " doc NOT in old-client-A list\n";
$passes += ($notInOld ? 1 : 0); $total++;

// ====================================================================
// [5] List filter new client B → document NOW appears
// ====================================================================
echo "\n[5] GET /documents?client_id=B → NOW contains this document\n";
$r5 = dispatch(mkJsonRequest('GET', "$PREFIX/documents?client_id=$CLIENT_B", [], $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
$foundInNew = false;
foreach ($d5['data']['items'] ?? [] as $it) {
    if ((int) $it['id'] === (int) $DOC_ID) { $foundInNew = true; break; }
}
echo ($foundInNew ? '   ✅' : '   ❌') . " doc IS in new-client-B list\n";
$passes += ($foundInNew ? 1 : 0); $total++;

// ====================================================================
// [6] Change to same client (B → B) → 409 + 40004, event count unchanged
// ====================================================================
echo "\n[6] Change to same client → 409 + 40004, no noise event written\n";
$beforeCnt = DB::table('document_uploads')->where('document_id', $DOC_ID)->count();
$r6 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_ID/client", [
    'client_id' => $CLIENT_B, 'reason' => 'same target',
], $OWNER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("same target → 409 + 40004", $r6->getStatusCode(), $d6['code'], 409, 40004);
$afterCnt = DB::table('document_uploads')->where('document_id', $DOC_ID)->count();
$noNoise = $beforeCnt === $afterCnt;
echo ($noNoise ? '   ✅' : '   ❌') . " event row count unchanged: $beforeCnt → $afterCnt (no noise)\n";
$passes += ($noNoise ? 1 : 0); $total++;

// ====================================================================
// [7] reason missing → 422
// ====================================================================
echo "\n[7] reason missing → 422\n";
$r7 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_ID/client", [
    'client_id' => $CLIENT_A,
], $OWNER_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("reason missing → 422", $r7->getStatusCode(), $d7['code'], 422, 10001);

// ====================================================================
// [8] reason too short (1 char) → 422
// ====================================================================
echo "\n[8] reason = 'x' (1 char) → 422\n";
$r8 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_ID/client", [
    'client_id' => $CLIENT_A, 'reason' => 'x',
], $OWNER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("reason min:2 → 422", $r8->getStatusCode(), $d8['code'], 422, 10001);

// ====================================================================
// [9] Cross-tenant client → 404 + 10004
// ====================================================================
echo "\n[9] Change to OTHER tenant's client → 404 + 10004\n";
$r9 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_ID/client", [
    'client_id' => $OTHER_CLIENT_ID, 'reason' => '跨租户测试',
], $OWNER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("cross-tenant target → 404 + 10004", $r9->getStatusCode(), $d9['code'], 404, 10004);

// ====================================================================
// [10] viewer PUT → 403 + 10003
// ====================================================================
echo "\n[10] viewer PUT → 403 + 10003\n";
$r10 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_ID/client", [
    'client_id' => $CLIENT_A, 'reason' => 'viewer无权',
], $VIEWER_TOKEN));
$d10 = json_decode($r10->getContent(), true);
check("viewer no perm → 403 + 10003", $r10->getStatusCode(), $d10['code'], 403, 10003);

// ====================================================================
// [11] Change a soft-deleted document → 404 + 10004
// ====================================================================
echo "\n[11] Change soft-deleted document → 404 + 10004\n";

// Need another PDF with different content so different hash
$pdf2 = mkFakePdf('invoice2.pdf', 300);
$doc2Res = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdf2], $payload, $OWNER_TOKEN));
$DOC2_ID = json_decode($doc2Res->getContent(), true)['data']['items'][0]['document_id'];
echo "   created DOC2_ID=$DOC2_ID for soft-delete test\n";

// Soft-delete DOC2 via API
dispatch(mkJsonRequest('DELETE', "$PREFIX/documents/$DOC2_ID", [], $OWNER_TOKEN));
$softOk = DB::table('documents')->where('id', $DOC2_ID)->whereNotNull('deleted_at')->exists();
echo "   " . ($softOk ? '✅' : '❌') . " DOC2 soft-deleted\n";
$passes += ($softOk ? 1 : 0); $total++;

// Now try changeClient on soft-deleted doc
$r11 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC2_ID/client", [
    'client_id' => $CLIENT_B, 'reason' => 'should fail',
], $OWNER_TOKEN));
$d11 = json_decode($r11->getContent(), true);
check("change soft-deleted → 404 + 10004", $r11->getStatusCode(), $d11['code'], 404, 10004);

// ====================================================================
// [12] After changeClient → file_hash / file_path / period UNCHANGED
// ====================================================================
echo "\n[12] After reassignment → file_hash/file_path/period all unchanged\n";
$after = DB::table('documents')->where('id', $DOC_ID)->first();
$hashOk = $after->file_hash === $ORIG_HASH;
$pathOk = $after->file_path === $ORIG_PATH;
$periodOk = $after->period === $ORIG_PERIOD;
echo ($hashOk ? '   ✅' : '   ❌') . " file_hash unchanged\n"; $passes += $hashOk ? 1 : 0; $total++;
echo ($pathOk ? '   ✅' : '   ❌') . " file_path unchanged\n"; $passes += $pathOk ? 1 : 0; $total++;
echo ($periodOk ? '   ✅' : '   ❌') . " period unchanged\n"; $passes += $periodOk ? 1 : 0; $total++;

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown] Clean up DB + storage...\n";
$reset();
echo "   ✅ cleaned\n";

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL DOCUMENT UNIT 04c SELF-TESTS PASSED — reassign closed loop green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
