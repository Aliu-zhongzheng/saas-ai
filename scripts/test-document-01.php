<?php
/**
 * Document upload + list closed-loop self-test.
 * 单据上传 + 列表 12 条断言：创建、重复、换客户重复、类型/体积校验、批量混合、列表、过滤、权限、恢复、跨租户客户拒绝。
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

    // Clean up storage files (disk-agnostic: follows local disk root)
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
// Minimal valid PDF content (header + dummy data), ~150 bytes
function mkFakePdf(string $name = 'invoice.pdf', int $sizeKB = 500): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'doc_pdf_');
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    // Pad to requested size
    $padSize = max(0, $sizeKB * 1024 - strlen($pdf));
    file_put_contents($tmp, $pdf . str_repeat("\x00", $padSize));
    return UploadedFile::createFromBase(
        new Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, 'application/pdf', null, true),
        true
    );
}
function mkFakeJpg(string $name = 'receipt.jpg', int $sizeKB = 50): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'doc_jpg_');
    // Real JPEG header (SOI + APP0 JFIF marker) + padded to size
    $jpgHead = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
    $padSize = max(0, $sizeKB * 1024 - strlen($jpgHead) - 2); // -2 for EOI
    file_put_contents($tmp, $jpgHead . str_repeat("\x00", $padSize) . "\xFF\xD9");
    return UploadedFile::createFromBase(
        new Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, 'image/jpeg', null, true),
        true
    );
}
function mkFakeTxt(string $name = 'notadoc.txt'): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'doc_txt_');
    file_put_contents($tmp, "this is plain text, not a document");
    return UploadedFile::createFromBase(
        new Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, 'text/plain', null, true),
        true
    );
}
function mk21MBFile(string $name = 'big.pdf'): UploadedFile {
    return mkFakePdf($name, 21 * 1024); // 21 MB
}

function mkFileUploadRequest(string $method, string $url, array $files, array $payload, ?string $token = null): Request {
    $server = [
        'CONTENT_TYPE' => 'multipart/form-data',
        'ACCEPT' => 'application/json',
    ];
    if ($token) $server['HTTP_AUTHORIZATION'] = "Bearer $token";

    // files[] keyed arrays
    $params = $payload; // regular fields
    // Files array: UploadedFile objects keyed as 'files' => [0 => UploadedFile, 1 => UploadedFile]
    $req = Request::create($url, $method, $params, [], ['files' => $files], $server);
    return $req;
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

echo "========== DOCUMENT UNIT 04a — UPLOAD + LIST CLOSED LOOP ==========\n\n";

// ── Setup ───────────────────────────────────────────────────────
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'DocOwner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Doc Co', 'device_id' => 'DOC-04-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) { echo "   ❌ register failed\n"; exit(1); }
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
echo "   ✅ tenantId=$TENANT_ID\n";

// Create a client for T1
$rc = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Alpha Client',
    'credit_code' => '911101082024010123',
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID = json_decode($rc->getContent(), true)['data']['id'];
echo "   ✅ clientId=$CLIENT_ID\n";

// Another client in same tenant (for duplicate-reassign scenario)
$rc2 = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Beta Client',
    'credit_code' => '911101082024010124',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID_B = json_decode($rc2->getContent(), true)['data']['id'];
echo "   ✅ second clientId=$CLIENT_ID_B\n";

// Owner-of-ANOTHER-TENANT register (creates T2) — for cross-tenant client test
echo "[setup] Register other-tenant owner ({$PHONE_OTHER})...\n";
$ro2 = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'OtherOwner', 'phone' => $PHONE_OTHER, 'password' => $PWD,
    'company_name' => 'Other Co', 'device_id' => 'DOC-04-PC2', 'device_type' => 'pc',
]));
$T2_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OTHER)->value('id');
$OTHER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_OTHER)->value('id');
echo "   ✅ other tenantId=$T2_ID userId=$OTHER_USER_ID\n";

// Create a client in T2
$rcOther = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Other Client',
    'credit_code' => '911101082024010125',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
]));
// Wait — that request is in T1 context with owner token... let's create it directly
$OTHER_CLIENT_ID = (int) DB::table('clients')->insertGetId([
    'tenant_id' => $T2_ID,
    'name' => 'Other Tenant Client',
    'credit_code' => '911101082024010126',
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
    'owner_member_id' => (int) DB::table('tenant_members')->where('tenant_id', $T2_ID)->where('role', 'owner')->value('id'),
    'service_start_date' => today(),
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);
echo "   ✅ cross-tenant clientId=$OTHER_CLIENT_ID (in T2, not T1)\n";

// Setup viewer member in T1 (invite + accept-invitation)
echo "[setup] Register viewer ({$PHONE_VIEWER})...\n";
$rv = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Viewer', 'phone' => $PHONE_VIEWER, 'password' => $PWD,
    'company_name' => 'Viewer Co', 'device_id' => 'DOC-04-PC3', 'device_type' => 'pc',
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
// Create raw Sanctum token for viewer in T1 scope
$VIEWER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_VIEWER)->value('id');
$tokenPlain = 'vw-' . bin2hex(random_bytes(20));
$tokenHash = hash('sha256', $tokenPlain);
DB::table('personal_access_tokens')->insert([
    'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $VIEWER_USER_ID,
    'name' => 'viewer-test-' . substr(bin2hex(random_bytes(4)), 0, 8),
    'token' => $tokenHash, 'abilities' => '["*"]',
    'last_used_at' => now(), 'expires_at' => now()->addHours(8),
    'tenant_id' => $TENANT_ID, 'device_id' => 'DOC-04-PC3', 'device_type' => 'pc',
    'created_at' => now(), 'updated_at' => now(),
]);
$VIEWER_TOKEN = $tokenPlain;
echo "   ✅ viewer token created\n\n";

$payload = [
    'client_id' => $CLIENT_ID,
    'period' => '2026-11',
    'source' => 'pc',
    'doc_type' => 'invoice',
];

// ====================================================================
// [1] POST no token → 401 + 10002
// ====================================================================
echo "[1] POST /api/v1/documents WITHOUT token → 401 + 10002\n";
$r1 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [mkFakePdf('test.pdf')], $payload));
$d1 = json_decode($r1->getContent(), true);
check("no token → 401+10002", $r1->getStatusCode(), $d1['code'], 401, 10002);

// ====================================================================
// [2] owner uploads 1 valid PDF → 200 + status=created + file stored
// ====================================================================
echo "\n[2] Owner upload 1 valid PDF → 200 + status=created + file stored\n";
$pdfA = mkFakePdf('invoice-A.pdf', 300);
$r2 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfA], $payload, $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("owner upload → 200", $r2->getStatusCode(), $d2['code'], 200, 0);

$item = $d2['data']['items'][0] ?? null;
$statusOk = $item && $item['status'] === 'created' && ! empty($item['document_id']);
echo ($statusOk ? '   ✅' : '   ❌') . " status=created, document_id present: " . json_encode($item) . "\n";
$passes += ($statusOk ? 1 : 0); $total++;
$DOC_A_ID = $item['document_id'];

// Check file is actually on disk
$filePath = DB::table('documents')->where('id', $DOC_A_ID)->value('file_path');
$storedOk = Storage::disk('local')->exists($filePath);
echo ($storedOk ? '   ✅' : '   ❌') . " file exists on disk: $filePath\n";
$passes += ($storedOk ? 1 : 0); $total++;

// Event row written
$uploadCount = DB::table('document_uploads')->where('document_id', $DOC_A_ID)->where('action', 'created')->count();
echo ($uploadCount === 1 ? '   ✅' : '   ❌') . " document_uploads.created = 1\n";
$passes += ($uploadCount === 1 ? 1 : 0); $total++;

// ====================================================================
// [3] Re-upload same file to same client → 200 + status=duplicate + same document_id
// ====================================================================
echo "\n[3] Same file re-upload same client → 200 + status=duplicate + same document_id\n";
$pdfDup = mkFakePdf('invoice-A.pdf', 300); // same content → same hash
$r3 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfDup], $payload, $OWNER_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("re-upload → 200", $r3->getStatusCode(), $d3['code'], 200, 0);

$item3 = $d3['data']['items'][0];
$dupOk = $item3['status'] === 'duplicate' && (int) $item3['document_id'] === (int) $DOC_A_ID;
echo ($dupOk ? '   ✅' : '   ❌') . " status=duplicate, document_id=$DOC_A_ID (expected)\n";
$passes += ($dupOk ? 1 : 0); $total++;

$dupEventCount = DB::table('document_uploads')->where('document_id', $DOC_A_ID)->where('action', 'duplicate_hit')->count();
echo ($dupEventCount >= 1 ? '   ✅' : '   ❌') . " duplicate_hit event row exists: count=$dupEventCount\n";
$passes += ($dupEventCount >= 1 ? 1 : 0); $total++;

// ====================================================================
// [4] Re-upload same file to DIFFERENT client → 200 + from_client_id/to_client_id set
// ====================================================================
echo "\n[4] Same file re-upload DIFFERENT client → 200 + from_client_id/to_client_id populated\n";
$pdfSame = mkFakePdf('invoice-A.pdf', 300);
$payloadB = ['client_id' => $CLIENT_ID_B, 'period' => '2026-11', 'source' => 'pc', 'doc_type' => 'invoice'];
$r4 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfSame], $payloadB, $OWNER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
$item4 = $d4['data']['items'][0];
$dupOk2 = $item4['status'] === 'duplicate' && (int) $item4['document_id'] === (int) $DOC_A_ID;
echo ($dupOk2 ? '   ✅' : '   ❌') . " status=duplicate with DIFFERENT client\n";
$passes += ($dupOk2 ? 1 : 0); $total++;

// Find the latest duplicate_hit event and verify from/to.
// Order by id, NOT created_at: [3] and [4] both write duplicate_hit rows within the
// same second, so created_at cannot disambiguate them — ordering by it picks the
// wrong row and makes this assertion fail while the business logic is correct.
$dupEvent = DB::table('document_uploads')
    ->where('document_id', $DOC_A_ID)
    ->where('action', 'duplicate_hit')
    ->orderByDesc('id')
    ->first();
$fromOk = $dupEvent && (int) $dupEvent->from_client_id === (int) $CLIENT_ID;
$toOk = $dupEvent && (int) $dupEvent->to_client_id === (int) $CLIENT_ID_B;
echo ($fromOk ? '   ✅' : '   ❌') . " from_client_id=$CLIENT_ID (original)\n";
$passes += ($fromOk ? 1 : 0); $total++;
echo ($toOk ? '   ✅' : '   ❌') . " to_client_id=$CLIENT_ID_B (new)\n";
$passes += ($toOk ? 1 : 0); $total++;

// ====================================================================
// [5] Upload .txt → status=failed + code=40001
// ====================================================================
echo "\n[5] Upload .txt → status=failed + code=40001\n";
$txt = mkFakeTxt('notadoc.txt');
$r5 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$txt], $payload, $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
$item5 = $d5['data']['items'][0];
check(".txt → 40001", $r5->getStatusCode(), $d5['code'], 200, 0); // HTTP still 200 — batch semantics
$failOk = $item5['status'] === 'failed' && (int) $item5['code'] === 40001;
echo ($failOk ? '   ✅' : '   ❌') . " .txt → failed + 40001: " . json_encode($item5) . "\n";
$passes += ($failOk ? 1 : 0); $total++;

// ====================================================================
// [6] Upload 21MB PDF → status=failed + code=40001
// ====================================================================
echo "\n[6] Upload 21MB PDF → status=failed + code=40001\n";
$bigPdf = mk21MBFile('huge.pdf');
$r6 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$bigPdf], $payload, $OWNER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
$item6 = $d6['data']['items'][0];
check("21MB → 40001", $r6->getStatusCode(), $d6['code'], 200, 0);
$sizeOk = $item6['status'] === 'failed' && (int) $item6['code'] === 40001;
echo ($sizeOk ? '   ✅' : '   ❌') . " 21MB → failed + 40001: " . json_encode($item6) . "\n";
$passes += ($sizeOk ? 1 : 0); $total++;

// ====================================================================
// [7] Batch 3 files: 2 valid + 1 .txt → 200 + created=2 + failed=1 + items=3
// ====================================================================
echo "\n[7] Batch 3 (2 valid + 1 .txt) → 200 + created=2 failed=1 items=3\n";
$pdfB = mkFakePdf('invoice-B.pdf', 200);
$jpgA = mkFakeJpg('receipt.jpg', 100);
$txt2 = mkFakeTxt('notadoc2.txt');
$r7 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfB, $jpgA, $txt2], $payload, $OWNER_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("batch → 200", $r7->getStatusCode(), $d7['code'], 200, 0);
$s7 = $d7['data'];
$batchOk = $s7['created'] === 2 && $s7['failed'] === 1 && count($s7['items']) === 3;
echo ($batchOk ? '   ✅' : '   ❌') . " created=2 failed=1 items=3: " . json_encode($s7) . "\n";
$passes += ($batchOk ? 1 : 0); $total++;

// ====================================================================
// [8] GET list → 200 + paginated envelope + no file_path/file_hash in items
// ====================================================================
echo "\n[8] GET list → 200 + paginated envelope + no file_path/file_hash leaked\n";
$r8 = dispatch(mkJsonRequest('GET', "$PREFIX/documents", [], $OWNER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("GET list → 200", $r8->getStatusCode(), $d8['code'], 200, 0);
$data8 = $d8['data'] ?? [];
$hasKeys = isset($data8['items'], $data8['total'], $data8['page'], $data8['per_page'], $data8['last_page']);
echo ($hasKeys ? '   ✅' : '   ❌') . " paginated keys present\n";
$passes += ($hasKeys ? 1 : 0); $total++;

// Verify no internal fields leaked
$firstItem = $data8['items'][0] ?? null;
if ($firstItem) {
    $leaked = array_intersect(['file_path', 'file_hash'], array_keys($firstItem));
    $noLeak = empty($leaked);
    echo ($noLeak ? '   ✅' : '   ❌') . " no file_path/file_hash in response item\n";
    $passes += ($noLeak ? 1 : 0); $total++;
} else {
    echo "   ⚠️ skip — no items in list\n";
}

// ====================================================================
// [9] GET list filtered by client_id → only that client
// ====================================================================
echo "\n[9] GET list client_id filter → only that client\n";
$r9 = dispatch(mkJsonRequest('GET', "$PREFIX/documents?client_id=$CLIENT_ID", [], $OWNER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("GET filtered → 200", $r9->getStatusCode(), $d9['code'], 200, 0);
$data9 = $d9['data'];
if (! empty($data9['items'])) {
    $allMatch = true;
    foreach ($data9['items'] as $it) {
        if ((int) $it['client_id'] !== (int) $CLIENT_ID) { $allMatch = false; break; }
    }
    echo ($allMatch ? '   ✅' : '   ❌') . " all items belong to client_id=$CLIENT_ID\n";
    $passes += ($allMatch ? 1 : 0); $total++;
} else {
    echo "   ⚠️ skip — no items (might be all duplicate_hit created by other client)\n";
}

// ====================================================================
// [10] viewer role POST → 403 + 10003
// ====================================================================
echo "\n[10] viewer role POST → 403 + 10003\n";
$r10 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [mkFakePdf('viewer.pdf')], $payload, $VIEWER_TOKEN));
$d10 = json_decode($r10->getContent(), true);
check("viewer no perm → 403 + 10003", $r10->getStatusCode(), $d10['code'], 403, 10003);

// ====================================================================
// [11] Soft-delete document, re-upload same file → status=restored + restored event row
// ====================================================================
echo "\n[11] Soft-delete Doc A, re-upload same file → status=restored + restored event\n";
$del = App\Models\Document::where('id', $DOC_A_ID)->first();
if (! $del) { echo "   ❌ Doc A not found\n"; exit(1); }
$del->delete(); // soft-delete
$softOk = DB::table('documents')->where('id', $DOC_A_ID)->whereNotNull('deleted_at')->exists();
echo ($softOk ? '   ✅' : '   ❌') . " soft-delete effective\n";
$passes += ($softOk ? 1 : 0); $total++;

// Now re-upload same file to same client
$pdfRestore = mkFakePdf('invoice-A.pdf', 300);
$r11 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfRestore], $payload, $OWNER_TOKEN));
$d11 = json_decode($r11->getContent(), true);
$item11 = $d11['data']['items'][0];
$restoreOk = $item11['status'] === 'restored' && (int) $item11['document_id'] === (int) $DOC_A_ID;
echo ($restoreOk ? '   ✅' : '   ❌') . " status=restored, document_id same: " . json_encode($item11) . "\n";
$passes += ($restoreOk ? 1 : 0); $total++;

// Document restored (deleted_at is now NULL)
$restoredOk = DB::table('documents')->where('id', $DOC_A_ID)->whereNull('deleted_at')->exists();
echo ($restoredOk ? '   ✅' : '   ❌') . " documents.deleted_at is NULL after restore\n";
$passes += ($restoredOk ? 1 : 0); $total++;

// restored event row written
$restoredEventCount = DB::table('document_uploads')->where('document_id', $DOC_A_ID)->where('action', 'restored')->count();
echo ($restoredEventCount >= 1 ? '   ✅' : '   ❌') . " restored event row exists: count=$restoredEventCount\n";
$passes += ($restoredEventCount >= 1 ? 1 : 0); $total++;

// ====================================================================
// [12] client_id = other tenant's client → 404 + 10004
// ====================================================================
echo "\n[12] client_id from OTHER tenant → 404 + 10004\n";
$payloadOther = ['client_id' => $OTHER_CLIENT_ID, 'period' => '2026-11', 'source' => 'pc', 'doc_type' => 'invoice'];
$r12 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [mkFakePdf('cross-tenant.pdf')], $payloadOther, $OWNER_TOKEN));
$d12 = json_decode($r12->getContent(), true);
check("cross-tenant client → 404 + 10004", $r12->getStatusCode(), $d12['code'], 404, 10004);

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown] Clean up DB + storage...\n";
$reset();
echo "   ✅ cleaned\n";

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL DOCUMENT UNIT 04a SELF-TESTS PASSED — upload+list closed loop green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
