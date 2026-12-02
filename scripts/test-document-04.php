<?php
/**
 * Document file download / preview self-test (Unit 04d).
 * 单据文件下载/预览 10 条断言：无 token 401、正常下载 Content-Type、
 * disposition=attachment、中文文件名 RFC 5987 编码、响应体字节数=file_size、
 * 不存在 id / 跨租户 / 软删 / 磁盘文件缺失 → 404 + 10004（JSON 信封）、
 * viewer 有 document.view → 200。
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
function dispatchBody($r) {
    // Wrap app->handle() with output buffering to capture BinaryFileResponse body.
    // Must use Http Kernel ($app->handle), NOT Console Kernel — Console Kernel
    // uses Collision handler which crashes outside of CLI context.
    global $app;
    Auth::forgetGuards();
    $response = $app->handle($r);
    ob_start();
    $response->send();
    $body = ob_get_clean();
    return [$response, $body];
}

$passes = 0; $total = 0;
function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

echo "========== DOCUMENT UNIT 04d — FILE DOWNLOAD / PREVIEW ==========\n\n";

// ── Setup ───────────────────────────────────────────────────────
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'DocOwner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Doc Co', 'device_id' => 'DOC-04D-PC', 'device_type' => 'pc',
]));
$OWNER_TOKEN = json_decode($ro->getContent(), true)['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
echo "   ✅ tenantId=$TENANT_ID\n";

$rc = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Alpha Client', 'credit_code' => '911101082024010150',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID = json_decode($rc->getContent(), true)['data']['id'];
echo "   ✅ clientId=$CLIENT_ID\n";

// Cross-tenant owner
echo "[setup] Register other-tenant owner ({$PHONE_OTHER})...\n";
$ro2 = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'OtherOwner', 'phone' => $PHONE_OTHER, 'password' => $PWD,
    'company_name' => 'Other Co', 'device_id' => 'DOC-04D-PC2', 'device_type' => 'pc',
]));
$OTHER_TOKEN = json_decode($ro2->getContent(), true)['data']['token'];
$T2_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OTHER)->value('id');
echo "   ✅ other tenantId=$T2_ID token captured\n";

// Viewer in T1
echo "[setup] Register viewer ({$PHONE_VIEWER})...\n";
$rv = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Viewer', 'phone' => $PHONE_VIEWER, 'password' => $PWD,
    'company_name' => 'Viewer Co', 'device_id' => 'DOC-04D-PC3', 'device_type' => 'pc',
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
    'tenant_id' => $TENANT_ID, 'device_id' => 'DOC-04D-PC3', 'device_type' => 'pc',
    'created_at' => now(), 'updated_at' => now(),
]);
$VIEWER_TOKEN = $plainV;
echo "   ✅ viewer token created\n";

// Upload English-named PDF
echo "\n[setup] Upload 1 PDF (English name)...\n";
$pdfA = mkFakePdf('invoice-english.pdf', 500);
$payload = ['client_id' => $CLIENT_ID, 'period' => '2026-11', 'source' => 'pc', 'doc_type' => 'invoice'];
$rup = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfA], $payload, $OWNER_TOKEN));
$DOC_ID_EN = json_decode($rup->getContent(), true)['data']['items'][0]['document_id'];
$SIZE_EN = (int) DB::table('documents')->where('id', $DOC_ID_EN)->value('file_size');
echo "   ✅ DOC_ID_EN=$DOC_ID_EN file_size=$SIZE_EN\n";

// Upload Chinese-named PDF — use different content so it's a distinct document
// Actually mkFakePdf generates same content → same hash → would be duplicate_hit.
// Need to vary the PDF content. Let's make a slightly different-sized PDF.
echo "[setup] Upload 1 PDF (Chinese name)...\n";
$pdfCn = mkFakePdf('发票-测试.pdf', 600); // 600KB → different size → different hash
$rup2 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfCn], $payload, $OWNER_TOKEN));
$DOC_ID_CN = json_decode($rup2->getContent(), true)['data']['items'][0]['document_id'];
$SIZE_CN = (int) DB::table('documents')->where('id', $DOC_ID_CN)->value('file_size');
echo "   ✅ DOC_ID_CN=$DOC_ID_CN file_size=$SIZE_CN\n";

// ====================================================================
// [1] GET file without token → 401 + 10002 (JSON envelope, NOT binary)
// ====================================================================
echo "\n[1] GET file WITHOUT token → 401 + 10002 (JSON envelope)\n";
$r1 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID_EN/file"));
$d1 = json_decode($r1->getContent(), true);
check("no token → 401+10002", $r1->getStatusCode(), $d1['code'], 401, 10002);

// ====================================================================
// [2] Normal GET file (inline preview) → 200 + Content-Type=application/pdf
// ====================================================================
echo "\n[2] GET file → 200 + Content-Type=application/pdf\n";
$req2 = Request::create("$PREFIX/documents/$DOC_ID_EN/file", 'GET', [], [], [],
    ['HTTP_AUTHORIZATION' => "Bearer $OWNER_TOKEN", 'ACCEPT' => '*/*']);
[$resp2, $body2] = dispatchBody($req2);
$ct2 = $resp2->headers->get('Content-Type');
$ok2 = $resp2->getStatusCode() === 200 && str_contains((string) $ct2, 'application/pdf');
echo ($ok2 ? '   ✅' : '   ❌') . " HTTP=200 Content-Type=$ct2\n";
$passes += ($ok2 ? 1 : 0); $total++;

// ====================================================================
// [3] disposition=attachment → Content-Disposition starts with 'attachment'
// ====================================================================
echo "\n[3] disposition=attachment → Content-Disposition starts with attachment\n";
$req3 = Request::create("$PREFIX/documents/$DOC_ID_EN/file?disposition=attachment", 'GET', [], [], [],
    ['HTTP_AUTHORIZATION' => "Bearer $OWNER_TOKEN", 'ACCEPT' => '*/*']);
[$resp3, $body3] = dispatchBody($req3);
$cd3 = $resp3->headers->get('Content-Disposition');
$ok3 = str_starts_with((string) $cd3, 'attachment');
echo ($ok3 ? '   ✅' : '   ❌') . " Content-Disposition starts with attachment: $cd3\n";
$passes += ($ok3 ? 1 : 0); $total++;

// ====================================================================
// [4] Chinese filename → Content-Disposition has both filename= fallback + filename*=UTF-8''
// ====================================================================
echo "\n[4] Chinese filename → RFC 5987 filename*=UTF-8'' present + filename= fallback\n";
$req4 = Request::create("$PREFIX/documents/$DOC_ID_CN/file", 'GET', [], [], [],
    ['HTTP_AUTHORIZATION' => "Bearer $OWNER_TOKEN", 'ACCEPT' => '*/*']);
[$resp4, $body4] = dispatchBody($req4);
$cd4 = $resp4->headers->get('Content-Disposition');
$hasAscii = str_contains((string) $cd4, 'filename=');
$hasUtf8 = stripos((string) $cd4, "filename*=utf-8''") !== false;  // case-insensitive: "utf-8" (lowercase) per RFC 5987
echo ($hasAscii ? '   ✅' : '   ❌') . " filename= ASCII fallback present\n"; $passes += $hasAscii ? 1 : 0; $total++;
echo ($hasUtf8 ? '   ✅' : '   ❌') . " filename*=UTF-8'' RFC 5987 present\n"; $passes += $hasUtf8 ? 1 : 0; $total++;
echo "   Content-Disposition: $cd4\n";

// ====================================================================
// [5] Body byte count equals DB file_size
// ====================================================================
echo "\n[5] Response body byte count equals documents.file_size=$SIZE_EN\n";
$bodyLen = strlen($body2);
$sizeMatch = $bodyLen === $SIZE_EN;
echo ($sizeMatch ? '   ✅' : '   ❌') . " strlen(body)=$bodyLen vs DB file_size=$SIZE_EN\n";
$passes += ($sizeMatch ? 1 : 0); $total++;

// ====================================================================
// [6] Non-existent id → 404 + 10004 (JSON envelope, NOT binary)
// ====================================================================
echo "\n[6] GET 99999999 → 404 + 10004 (JSON envelope)\n";
$r6 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/99999999/file", [], $OWNER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("non-existent id → 404 + 10004", $r6->getStatusCode(), $d6['code'], 404, 10004);

// ====================================================================
// [7] Cross-tenant GET → 404 + 10004
// ====================================================================
echo "\n[7] Cross-tenant GET T1 doc with T2 token → 404 + 10004\n";
$r7 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID_EN/file", [], $OTHER_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("cross-tenant → 404 + 10004", $r7->getStatusCode(), $d7['code'], 404, 10004);

// ====================================================================
// [8] Soft-deleted document → 404 + 10004
// ====================================================================
echo "\n[8] Soft-delete DOC_ID_EN via DELETE /documents/{id}, then GET file → 404\n";
dispatch(mkJsonRequest('DELETE', "$PREFIX/documents/$DOC_ID_EN", [], $OWNER_TOKEN));
$softOk = DB::table('documents')->where('id', $DOC_ID_EN)->whereNotNull('deleted_at')->exists();
echo "   " . ($softOk ? '✅' : '❌') . " soft-delete effective\n";
$passes += ($softOk ? 1 : 0); $total++;

$r8 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID_EN/file", [], $OWNER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("soft-deleted → 404 + 10004", $r8->getStatusCode(), $d8['code'], 404, 10004);

// ====================================================================
// [9] Delete physical file manually, then GET → 404 + 10004
// ====================================================================
echo "\n[9] Manually delete disk file of DOC_ID_CN, then GET → 404 + 10004\n";
$cnPath = DB::table('documents')->where('id', $DOC_ID_CN)->value('file_path');
$deletedPhysically = Storage::disk('local')->delete($cnPath);
echo "   physically deleted $cnPath (result=" . ($deletedPhysically ? 'true' : 'false') . ")\n";
$r9 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_ID_CN/file", [], $OWNER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("disk file missing → 404 + 10004", $r9->getStatusCode(), $d9['code'], 404, 10004);

// ====================================================================
// [10] viewer role GET file → 200 (document.view suffices)
// ====================================================================
echo "\n[10] viewer GET DOC_ID_CN file (still on disk) → 200\n";
// Need DOC_ID_CN file back on disk — re-upload same content
// Actually we deleted it... let's check first if it exists (we can re-upload different content)
// Actually simpler: restore DOC_ID_EN's file is gone (soft-deleted), DOC_ID_CN was physically deleted.
// Let's just create a new document via API — different hash, viewer downloads it.
// First, re-upload with a NEW Chinese PDF (different content to avoid duplicate_hit)
$pdfViewer = mkFakePdf('viewer-test.pdf', 400);
$rup3 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfViewer], $payload, $OWNER_TOKEN));
$DOC_ID_VIEW = json_decode($rup3->getContent(), true)['data']['items'][0]['document_id'];
echo "   uploaded fresh DOC_ID_VIEW=$DOC_ID_VIEW for viewer test\n";

$req10 = Request::create("$PREFIX/documents/$DOC_ID_VIEW/file", 'GET', [], [], [],
    ['HTTP_AUTHORIZATION' => "Bearer $VIEWER_TOKEN", 'ACCEPT' => '*/*']);
[$resp10, $body10] = dispatchBody($req10);
$ok10 = $resp10->getStatusCode() === 200;
echo ($ok10 ? '   ✅' : '   ❌') . " viewer GET file → HTTP=200\n";
$passes += ($ok10 ? 1 : 0); $total++;

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown] Clean up DB + storage...\n";
$reset();
echo "   ✅ cleaned\n";

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL DOCUMENT UNIT 04d SELF-TESTS PASSED — download/preview closed loop green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
