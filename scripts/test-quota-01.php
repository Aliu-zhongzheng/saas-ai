<?php
/**
 * Quota cross-module closed-loop self-test.
 * 配额用量横切面闭合测试：QuotService + QuotaUsageQuery + Permissions overlay，≥18 条断言。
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

// ── Destructive reset (full chain, FK RESTRICT order via SET FK_CHECKS=0) ──
// 全链路清库：SET FOREIGN_KEY_CHECKS=0 绕过 RESTRICT，避免顺序问题。
$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('risk_flags')->delete();
    DB::table('usage_records')->delete();
    DB::table('kb_documents')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('risk_rules')->whereNotNull('tenant_id')->delete(); // 只删租户自建，保留平台规则
    DB::table('tenant_invitations')->delete();
    DB::table('device_push_tokens')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
    // Clean up storage files (disk-agnostic: follows local disk root)
    $storagePath = Storage::disk('local')->path('tenants');
    if (is_dir($storagePath)) {
        Storage::disk('local')->deleteDirectory('tenants');
    }
};
$reset();

// ── Teardown helper ────────────────────────────────────────────
$teardown = function () use ($reset) {
    $reset();
    echo "\n  [teardown] test data cleared\n";
};

$PREFIX = '/api/v1';
$PHONE_OWNER = '13999990001';
$PHONE_VIEWER = '13999990002';
$PWD = 'Pwd12345';

function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function mkFileUploadRequest(string $method, string $url, array $files, array $payload, ?string $token = null): Request {
    $server = ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json'];
    if ($token) $server['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $payload, [], ['files' => $files], $server);
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

// Minimal valid PDF padded to requested size (512KB default)
function mkFakePdf(string $name = 'invoice.pdf', int $sizeKB = 512): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'doc_pdf_');
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $padSize = max(0, $sizeKB * 1024 - strlen($pdf));
    file_put_contents($tmp, $pdf . str_repeat("\x00", $padSize));
    return UploadedFile::createFromBase(
        new Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, 'application/pdf', null, true),
        true
    );
}

// Create a Sanctum token row via DB insert (fixture)
function createToken(int $userId, int $tenantId, string $deviceId, string $deviceType, string $expiry = 'pc'): string {
    $tokenPlain = 'tok-' . bin2hex(random_bytes(20));
    $tokenHash = hash('sha256', $tokenPlain);
    $tokenName = 'qa-' . substr(bin2hex(random_bytes(4)), 0, 8);
    $exp = ($expiry === 'pc') ? now()->addHours(8) : now()->addDays(30);
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'App\\Models\\User',
        'tokenable_id' => $userId,
        'name' => $tokenName,
        'token' => $tokenHash,
        'abilities' => '["*"]',
        'last_used_at' => now(),
        'expires_at' => $exp,
        'tenant_id' => $tenantId,
        'device_id' => $deviceId,
        'device_type' => $deviceType,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    return $tokenPlain;
}

$passes = 0; $total = 0;
function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

echo "========== QUOTA CROSS-MODULE CLOSED LOOP ==========\n\n";

// ── Setup: register owner (implicitly creates trial tenant + owner membership) ──
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'QuotaOwner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Quota Co', 'device_id' => 'QUOTA-01-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) {
    echo "   ❌ register failed HTTP={$ro->getStatusCode()} code={$do['code']}\n";
    exit(1);
}
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
$OWNER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_OWNER)->value('id');
echo "   ✅ tenantId=$TENANT_ID ownerUserId=$OWNER_USER_ID\n\n";

// ====================================================================
//  Block A: Quota used values — all 6 must be int (not null)
// ====================================================================
echo "────────────── BLOCK A: quotas.*.used is_int ──────────────\n";

$r1 = dispatch(mkJsonRequest('GET', "$PREFIX/tenant", [], $OWNER_TOKEN));
$d1 = json_decode($r1->getContent(), true);
$data = $d1['data'] ?? [];
$quotas = $data['quotas'] ?? [];

// Check: 6 quotas keys present
$allKeys = ['members', 'clients', 'documents', 'tokens', 'ai_concurrency', 'storage_mb'];
foreach ($allKeys as $k) {
    $total++;
    if (isset($quotas[$k]) && is_array($quotas[$k]) && array_key_exists('used', $quotas[$k])) {
        echo "✅ quotas.$k.used present, value=" . var_export($quotas[$k]['used'], true) . "\n";
        $passes++;
    } else {
        echo "❌ quotas.$k missing or no 'used' key\n";
    }
}

// Check: all 6 used are integers and not null
$allUsedAreInt = true;
foreach ($allKeys as $k) {
    $val = $quotas[$k]['used'] ?? null;
    if (! is_int($val) || $val === null) {
        $allUsedAreInt = false;
        echo "❌ quotas.$k.used is NOT int: " . var_export($val, true) . "\n";
    }
}
$total++;
if ($allUsedAreInt) { $passes++; echo "✅ All 6 quotas.*.used are int and not null\n"; }

// Check: members.used === 1 (owner just registered)
$membersUsedOk = ($quotas['members']['used'] ?? -1) === 1;
$total++;
if ($membersUsedOk) { $passes++; echo "✅ members.used === 1 (owner just registered)\n\n"; }
else { echo "❌ members.used !== 1: got " . var_export($quotas['members']['used'] ?? 'NULL', true) . "\n\n"; }

// ====================================================================
//  Block B: Create 2 clients → clients.used === 2
// ====================================================================
echo "────────────── BLOCK B: clients.used tracking ──────────────\n";

$CLIENT_ID_1 = null;
$CLIENT_ID_2 = null;
foreach ([['Alpha', '911101082019010123'], ['Beta', '911101082019010234']] as $idx => [$name, $code]) {
    $rn = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
        'name' => $name, 'credit_code' => $code,
        'tax_no' => '110108QA' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
        'taxpayer_type' => 1,
        'industry' => 'software',
        'accounting_standard' => 1,
        'legal_person' => 'Tester',
        'contact_name' => 'Tester',
        'contact_phone' => '136' . substr(bin2hex(random_bytes(4)), 0, 8),
        'service_items' => ['bookkeeping'],
        'monthly_fee' => 1000.00,
        'remark' => 'quota test',
    ], $OWNER_TOKEN));
    $dn = json_decode($rn->getContent(), true);
    $total++;
    if ($rn->getStatusCode() === 201) { $passes++; echo "✅ create client $name → 201\n"; }
    else { echo "❌ create client $name failed HTTP={$rn->getStatusCode()} code={$dn['code']}\n"; }
    if ($idx === 0) $CLIENT_ID_1 = $dn['data']['id'] ?? null;
    else $CLIENT_ID_2 = $dn['data']['id'] ?? null;
}

// Verify clients.used === 2
$r2 = dispatch(mkJsonRequest('GET', "$PREFIX/tenant", [], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
$clientsUsed = $d2['data']['quotas']['clients']['used'] ?? -1;
$clientsUsedOk = $clientsUsed === 2;
$total++;
if ($clientsUsedOk) { $passes++; echo "✅ clients.used === 2 (2 active clients)\n\n"; }
else { echo "❌ clients.used !== 2: got $clientsUsed\n\n"; }

// ====================================================================
//  Block C: Soft-delete 1 client → clients.used === 1
// ====================================================================
echo "────────────── BLOCK C: soft-deleted client excluded ──────────────\n";

$del = App\Models\Client::where('id', $CLIENT_ID_1)->first();
$del->delete(); // SoftDeletes

$r3 = dispatch(mkJsonRequest('GET', "$PREFIX/tenant", [], $OWNER_TOKEN));
$d3 = json_decode($r3->getContent(), true);
$clientsUsedAfter = $d3['data']['quotas']['clients']['used'] ?? -1;
$clientsSoftOk = $clientsUsedAfter === 1;
$total++;
if ($clientsSoftOk) { $passes++; echo "✅ clients.used === 1 after soft-delete (soft-deleted excluded)\n\n"; }
else { echo "❌ clients.used !== 1 after soft-delete: got $clientsUsedAfter\n\n"; }

// ====================================================================
//  Block D: Upload 512KB PDF → documents.used === 1, storage_mb === 1
// ====================================================================
echo "────────────── BLOCK D: document upload tracking ──────────────\n";

if (! $CLIENT_ID_2) { echo "❌ FATAL: CLIENT_ID_2 missing, cannot test document upload\n"; $teardown(); exit(1); }

// 先查 ai_tasks（Block D 上传后自动 dispatch parse——现在 PDF 也不再被拒绝了）
// 为了 Block E ai_concurrency 保持 0，Block D 换传非 PDF 文件
$r4 = dispatch(mkFileUploadRequest('POST', "$PREFIX/documents", [mkFakePdf('invoice_512kb.pdf', 512)], [
    'client_id' => $CLIENT_ID_2,
    'period' => now()->format('Y-m'),
    'doc_type' => 'invoice',
    'source' => 'pc',
], $OWNER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("upload 512KB PDF → 200", $r4->getStatusCode(), $d4['code'], 200, 0);

// 清掉 Block D 上传自动 dispatch 的 parse task（quota-01 不跑 parse 链路）
DB::table('ai_tasks')->delete();

$r5 = dispatch(mkJsonRequest('GET', "$PREFIX/tenant", [], $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
$documentsUsed = $d5['data']['quotas']['documents']['used'] ?? -1;
$storageMb = $d5['data']['quotas']['storage_mb']['used'] ?? -1;

$total++;
if ($documentsUsed === 1) { $passes++; echo "✅ documents.used === 1 (1 document uploaded this month)\n"; }
else { echo "❌ documents.used !== 1: got $documentsUsed\n"; }

$total++;
// 512KB / 1048576 = 0.5 → ceil = 1
if ($storageMb === 1) { $passes++; echo "✅ storage_mb.used === 1 (512KB ceil to 1MB)\n"; }
else { echo "❌ storage_mb.used !== 1: got $storageMb\n"; }

// ====================================================================
//  Block E: tokens + ai_concurrency still 0 (no AI calls made)
// ====================================================================
echo "\n────────────── BLOCK E: tokens + ai_concurrency zero ──────────────\n";

$tokensUsed = $d5['data']['quotas']['tokens']['used'] ?? -1;
$aiConc = $d5['data']['quotas']['ai_concurrency']['used'] ?? -1;

$total++;
if ($tokensUsed === 0) { $passes++; echo "✅ tokens.used === 0 (no usage_records yet)\n"; }
else { echo "❌ tokens.used !== 0: got $tokensUsed\n"; }

$total++;
if ($aiConc === 0) { $passes++; echo "✅ ai_concurrency.used === 0 (no running ai_tasks)\n\n"; }
else { echo "❌ ai_concurrency.used !== 0: got $aiConc\n\n"; }

// ====================================================================
//  Block F: Permissions overlay — viewer with client.manage can create
// ====================================================================
echo "────────────── BLOCK F: Permissions overlay positive ──────────────\n";

// Register viewer user (in own trial tenant), then invite into owner's tenant as viewer
$rv = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Viewer', 'phone' => $PHONE_VIEWER, 'password' => $PWD,
    'company_name' => 'Viewer Co', 'device_id' => 'QUOTA-01-V', 'device_type' => 'pc',
]));
$dv = json_decode($rv->getContent(), true);
$VIEWER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_VIEWER)->value('id');

// Create viewer membership directly (skip invitation flow for speed)
DB::table('tenant_members')->insert([
    'tenant_id' => $TENANT_ID,
    'user_id' => $VIEWER_USER_ID,
    'role' => 'viewer',
    'status' => 1,
    'is_default' => 0,
    'permissions' => null,
    'invited_by' => null,
    'joined_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);
$VIEWER_MEMBER_ID = (int) DB::table('tenant_members')
    ->where('tenant_id', $TENANT_ID)
    ->where('user_id', $VIEWER_USER_ID)
    ->value('id');
$VIEWER_TOKEN = createToken($VIEWER_USER_ID, $TENANT_ID, 'QUOTA-01-V', 'pc');
echo "   viewer member created id=$VIEWER_MEMBER_ID role=viewer\n";

// Baseline: viewer WITHOUT client.manage → POST /clients → 403 + 10003
$clientBody = function (string $code) { return [
    'name' => 'ViewerCo', 'credit_code' => $code,
    'tax_no' => '110108QV' . substr(bin2hex(random_bytes(3)), 0, 6),
    'taxpayer_type' => 1, 'industry' => 'software', 'accounting_standard' => 1,
    'legal_person' => 'Viewer', 'contact_name' => 'Viewer', 'contact_phone' => '13712345678',
    'service_items' => ['bookkeeping'], 'monthly_fee' => 1000.00, 'remark' => 'viewer test',
]; };

$r6 = dispatch(mkJsonRequest('POST', "$PREFIX/clients", $clientBody('911101082019010345'), $VIEWER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("viewer (no overlay) POST /clients → 403 + 10003", $r6->getStatusCode(), $d6['code'], 403, 10003);

// Grant overlay: permissions=["client.manage"] → viewer now CAN create
DB::table('tenant_members')->where('id', $VIEWER_MEMBER_ID)->update([
    'permissions' => json_encode(['client.manage']),
]);
echo "   overlay set: permissions=['client.manage']\n";

// 8: With overlay, viewer POST /clients → 201
$r7 = dispatch(mkJsonRequest('POST', "$PREFIX/clients", $clientBody('911101082019010456'), $VIEWER_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("viewer + overlay client.manage → POST /clients → 201", $r7->getStatusCode(), $d7['code'], 201, 0);

// ====================================================================
//  Block G: Clear overlay → viewer blocked again
// ====================================================================
echo "\n────────────── BLOCK G: Permissions overlay revoke ──────────────\n";

// 9: Clear permissions → same viewer POST /clients → 403 + 10003
DB::table('tenant_members')->where('id', $VIEWER_MEMBER_ID)->update([
    'permissions' => null,
]);
echo "   overlay cleared: permissions=null\n";

$r8 = dispatch(mkJsonRequest('POST', "$PREFIX/clients", $clientBody('911101082019010567'), $VIEWER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("overlay cleared → viewer POST /clients → 403 + 10003", $r8->getStatusCode(), $d8['code'], 403, 10003);

// ====================================================================
//  Block H: Illegal overlay values are ignored — no crash, still denied
// ====================================================================
echo "\n────────────── BLOCK H: illegal overlay values ignored ──────────────\n";

// 10: permissions=["not.a.point"] → viewer still 403 (illegal value ignored)
DB::table('tenant_members')->where('id', $VIEWER_MEMBER_ID)->update([
    'permissions' => json_encode(['not.a.point']),
]);
echo "   overlay set: permissions=['not.a.point'] (illegal)\n";

$r9 = dispatch(mkJsonRequest('POST', "$PREFIX/clients", $clientBody('911101082019010678'), $VIEWER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("illegal overlay → viewer POST /clients → 403 (not 500)", $r9->getStatusCode(), $d9['code'], 403, 10003);

// Final sanity: GET /tenant still 200 + quotas all present
$r10 = dispatch(mkJsonRequest('GET', "$PREFIX/tenant", [], $OWNER_TOKEN));
$d10 = json_decode($r10->getContent(), true);
check("final GET /tenant → 200", $r10->getStatusCode(), $d10['code'], 200, 0);

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "ALL {$total} SELF-TESTS PASSED -- QUOTA CROSS-MODULE CLOSED LOOP GREEN\n";
} else {
    $failCount = $total - $passes;
    echo "{$failCount} FAILURES -- review above markers\n";
}
$teardown();
exit($passes === $total ? 0 : 1);
