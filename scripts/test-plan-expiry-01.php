<?php
/**
 * Plan-expiry read-only mode self-test (T1–T8).
 * 套餐到期只读模式自测：长期账号可写、过期当天可写、过期后写 403+20010、
 * 读/导出/身份相关白名单路由 200、租户 status 不被改写。
 *
 * Does NOT touch the demo tenant (code 1412) — uses a freshly registered owner.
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

$PREFIX = '/api/v1';
$PHONE = '13977778888';
$PWD = 'Pwd12345';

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

echo "========== PLAN EXPIRY — READ-ONLY MODE SELF-TEST ==========\n\n";

// ── Setup ───────────────────────────────────────────────────────
echo "[setup] Register owner ({$PHONE}) — fresh tenant, no touch on demo 1412...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'ExpiryOwner', 'phone' => $PHONE, 'password' => $PWD,
    'company_name' => 'Expiry Co', 'device_id' => 'PLAN-PC-01', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) { echo "   ❌ register failed: " . $ro->getContent() . "\n"; exit(1); }
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
echo "   ✅ tenantId=$TENANT_ID (not 1412)\n";
if ($TENANT_ID === 1412) { echo "   ❌ unexpectedly touched demo tenant 1412\n"; exit(1); }

// Create a client (needed before POST /documents).
echo "[setup] Create client for document uploads...\n";
$rc = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Expiry Alpha', 'credit_code' => '911101082024010130',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID = json_decode($rc->getContent(), true)['data']['id'];
echo "   ✅ clientId=$CLIENT_ID\n";

// Verify initial state: plan_expires_at should be null (trial is 14 days from creation
// via seeder, but for a fresh register the default may vary — we'll override explicitly).
$initExpires = DB::table('tenants')->where('id', $TENANT_ID)->value('plan_expires_at');
echo "   ℹ️ initial plan_expires_at=" . ($initExpires ?? 'null') . "\n";

// ====================================================================
// T1: plan_expires_at = far future (simulating permanent account) → POST /documents → SUCCESS
// ====================================================================
echo "\n=T1= plan_expires_at = 2099-12-31 (永久账号模拟) → POST /documents → SUCCESS\n";
$farFuture = '2099-12-31 23:59:59';
DB::table('tenants')->where('id', $TENANT_ID)->update(['plan_expires_at' => $farFuture]);
$pdfT1 = mkFakePdf('invoice-T1.pdf', 500);
$rT1 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfT1], [
    'client_id' => $CLIENT_ID, 'period' => '2026-12',
    'source' => 'pc', 'doc_type' => 'invoice',
], $OWNER_TOKEN));
$dT1 = json_decode($rT1->getContent(), true);
check("T1 permanent account → POST succeeds", $rT1->getStatusCode(), $dT1['code'], 200, 0);
$DOC_ID_T1 = $dT1['data']['items'][0]['document_id'] ?? null;
echo "   ℹ️ uploaded document_id=" . ($DOC_ID_T1 ?? 'null') . "\n";

// ====================================================================
// Set expires = yesterday for T2 / T4 / T5 / T7 / T8
// ====================================================================
echo "\n[setup] Set plan_expires_at = yesterday (explicitly)...\n";
$yesterday = now()->subDay()->endOfDay()->format('Y-m-d H:i:s');
DB::table('tenants')->where('id', $TENANT_ID)->update(['plan_expires_at' => $yesterday]);
$verify = DB::table('tenants')->where('id', $TENANT_ID)->value('plan_expires_at');
echo "   ✅ plan_expires_at set to $verify\n";

// ====================================================================
// T2: expires = yesterday → POST /documents → 403 + 20010
// ====================================================================
echo "\n=T2= expires = yesterday → POST /documents → 403 + TENANT_EXPIRED(20010)\n";
$pdfT2 = mkFakePdf('invoice-T2.pdf', 500);
$rT2 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfT2], [
    'client_id' => $CLIENT_ID, 'period' => '2026-12',
    'source' => 'pc', 'doc_type' => 'invoice',
], $OWNER_TOKEN));
$dT2 = json_decode($rT2->getContent(), true);
check("T2 expired → POST documents → 403", $rT2->getStatusCode(), $dT2['code'], 403, 20010);

// ====================================================================
// T4: expires = yesterday → GET /documents + GET /clients → 200
// ====================================================================
echo "\n=T4= expires = yesterday → GET /documents + GET /clients → 200\n";
$rT4a = dispatch(mkJsonRequest('GET', "$PREFIX/documents", [], $OWNER_TOKEN));
$dT4a = json_decode($rT4a->getContent(), true);
check("T4a expired → GET documents → 200", $rT4a->getStatusCode(), $dT4a['code'], 200, 0);

$rT4b = dispatch(mkJsonRequest('GET', "$PREFIX/clients", [], $OWNER_TOKEN));
$dT4b = json_decode($rT4b->getContent(), true);
check("T4b expired → GET clients → 200", $rT4b->getStatusCode(), $dT4b['code'], 200, 0);

// ====================================================================
// T5: expires = yesterday → POST /documents/export → 200 (whitelist)
// ====================================================================
echo "\n=T5= expires = yesterday → POST /documents/export → 200 (whitelist)\n";
$rT5 = dispatch(mkJsonRequest('POST', "$PREFIX/documents/export", ['mode' => 'filter'], $OWNER_TOKEN));
// export returns BinaryFileResponse (200 + file), no JSON envelope
check("T5 expired → POST export → 200", $rT5->getStatusCode(), null, 200, null);

// ====================================================================
// T7: expires = yesterday → GET /auth/me → 200 + member.tenant.plan_expires_at 非空
// ====================================================================
echo "\n=T7= expires = yesterday → GET /auth/me → 200 + plan_expires_at 非空\n";
$rT7 = dispatch(mkJsonRequest('GET', "$PREFIX/auth/me", [], $OWNER_TOKEN));
$dT7 = json_decode($rT7->getContent(), true);
check("T7 expired → GET me → 200", $rT7->getStatusCode(), $dT7['code'], 200, 0);
$expiresField = $dT7['data']['member']['tenant']['plan_expires_at'] ?? null;
$hasExpires = ! empty($expiresField);
echo ($hasExpires ? '   ✅' : '   ❌') . " data.member.tenant.plan_expires_at 非空: " . ($expiresField ?? '<missing>') . "\n";
$passes += ($hasExpires ? 1 : 0); $total++;

// ====================================================================
// T8: expired tenant status still = 1 (not rewritten by middleware)
// ====================================================================
echo "\n=T8= DB verify: expired tenant.status still = 1 (未被改写)\n";
$statusT8 = (int) DB::table('tenants')->where('id', $TENANT_ID)->value('status');
check("T8 tenant.status = 1 (not disabled/frozen)", $statusT8, null, 1, null);

// ====================================================================
// Set expires = today for T3
// ====================================================================
echo "\n[setup] Set plan_expires_at = today (含当天仍可用)...\n";
$today = now()->endOfDay()->format('Y-m-d H:i:s');
DB::table('tenants')->where('id', $TENANT_ID)->update(['plan_expires_at' => $today]);
$verify2 = DB::table('tenants')->where('id', $TENANT_ID)->value('plan_expires_at');
echo "   ✅ plan_expires_at set to $verify2\n";

// ====================================================================
// T3: expires = today → POST /documents → SUCCESS (expiry day still usable)
// ====================================================================
echo "\n=T3= expires = today → POST /documents → SUCCESS (含当天)\n";
$pdfT3 = mkFakePdf('invoice-T3.pdf', 500);
$rT3 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [$pdfT3], [
    'client_id' => $CLIENT_ID, 'period' => '2026-12',
    'source' => 'pc', 'doc_type' => 'invoice',
], $OWNER_TOKEN));
$dT3 = json_decode($rT3->getContent(), true);
check("T3 expiry day → POST documents → 200", $rT3->getStatusCode(), $dT3['code'], 200, 0);

// ====================================================================
// T6: expires = yesterday → POST /auth/logout → 200 (whitelist, LAST because it revokes token)
// ====================================================================
echo "\n[setup] Flip expires back to yesterday for T6...\n";
$yesterday2 = now()->subDay()->endOfDay()->format('Y-m-d H:i:s');
DB::table('tenants')->where('id', $TENANT_ID)->update(['plan_expires_at' => $yesterday2]);

echo "\n=T6= expires = yesterday → POST /auth/logout → 200 (whitelist)\n";
$rT6 = dispatch(mkJsonRequest('POST', "$PREFIX/auth/logout", [], $OWNER_TOKEN));
$dT6 = json_decode($rT6->getContent(), true);
check("T6 expired → POST logout → 200", $rT6->getStatusCode(), $dT6['code'], 200, 0);

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown] Clean up this test tenant (NOT demo 1412)...\n";
$reset = function () use ($TENANT_ID, $PHONE) {
    Cache::flush();
    DB::table('document_uploads')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('documents')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('clients')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('tenant_invitations')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('ai_tasks')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('usage_records')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('tenants')->where('id', $TENANT_ID)->delete();
    DB::table('audit_logs')->where('tenant_id', $TENANT_ID)->delete();
    DB::table('personal_access_tokens')->where('tokenable_id', function ($q) use ($PHONE) {
        $q->select('id')->from('users')->where('phone', $PHONE);
    })->delete();
    DB::table('users')->where('phone', $PHONE)->delete();
    $storagePath = Storage::disk('local')->path("tenants/$TENANT_ID");
    if (is_dir($storagePath)) {
        Storage::disk('local')->deleteDirectory("tenants/$TENANT_ID");
    }
};
$reset();
// Guard: this script never touched demo tenant 1412 — we only deleted our own tenantId.
// If 1412 exists, it must still exist; if it never existed in this test DB, that's fine too.
$demoRow = DB::table('tenants')->where('id', 1412)->first();
if ($demoRow) {
    echo "   ✅ demo tenant 1412 still exists (untouched)\n";
} else {
    echo "   ⚠️ demo tenant 1412 not present in this test DB (never seeded here — not our concern)\n";
    // Do NOT count as pass/fail — just informational.
}

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL PLAN-EXPIRY SELF-TESTS PASSED — read-only mode green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
