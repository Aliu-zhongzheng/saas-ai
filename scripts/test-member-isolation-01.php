<?php
/**
 * Batch 08 — Multi-tenant isolation专项验证.
 * Blocks A~D, ≥40 assertions. 全链路 HTTP + CLI scope + DB断言.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Destructive reset (full FK chain) ─────────────────────────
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
    DB::table('risk_rules')->whereNotNull('tenant_id')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('device_push_tokens')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');

    // Clean storage (disk-agnostic: follows local disk root)
    $storagePath = Storage::disk('local')->path('tenants');
    if (is_dir($storagePath)) {
        Storage::disk('local')->deleteDirectory('tenants');
    }
    $tmpDir = config('export.tmp_dir');
    if (is_dir($tmpDir)) {
        foreach (glob($tmpDir . '/*.xlsx') as $f) { @unlink($f); }
    }
};

// ── Helpers ─────────────────────────────────────────────────────
$passes = 0; $total = 0; $fatal = false;

function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

function checkJson($label, $resp, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $http = $resp->getStatusCode();
    $d = json_decode($resp->getContent(), true);
    $code = $d['code'] ?? null;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "");
    if (! $ok) echo "  body=" . substr($resp->getContent(), 0, 300);
    echo "\n";
    return $d;
}

function mkReq(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}

function mkReqAccept(string $method, string $url, array $body = [], ?string $token = null, string $accept = 'application/json'): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => $accept];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}

function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

// Create a Sanctum token row via DB insert (fixture)
function createToken(int $userId, int $tenantId, string $deviceId, string $deviceType = 'pc'): string {
    $tokenPlain = 'tok-' . bin2hex(random_bytes(20));
    $tokenHash = hash('sha256', $tokenPlain);
    $tokenName = 'qa-' . substr(bin2hex(random_bytes(4)), 0, 8);
    $exp = ($deviceType === 'pc') ? now()->addHours(8) : now()->addDays(30);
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

$PREFIX = '/api/v1';

try {
    $reset();

    echo "========== MULTI-TENANT ISOLATION — A/B/C/D ==========\n\n";

    // ====================================================================
    //  DATA PREP
    // ====================================================================
    echo "[setup] Register T1 owner (13999993001) + T2 owner (13999993002)...\n";
    $r1 = dispatch(mkReq('POST', "$PREFIX/auth/register", [
        'name' => 'T1Owner', 'phone' => '13999993001', 'password' => 'Pwd12345',
        'company_name' => 'T1 Company Alpha', 'device_id' => 'ISO-01-T1', 'device_type' => 'pc',
    ]));
    $d1 = json_decode($r1->getContent(), true);
    if ($r1->getStatusCode() !== 201) { echo "   ❌ T1 owner register failed: " . $r1->getContent() . "\n"; $fatal = true; throw new RuntimeException('T1 owner register failed'); }
    $T1_OWNER_TOKEN = $d1['data']['token'];
    $T1_ID = (int) DB::table('tenants')->where('contact_phone', '13999993001')->value('id');
    $T1_OWNER_UID = (int) DB::table('users')->where('phone', '13999993001')->value('id');
    $T1_OWNER_MID = (int) DB::table('tenant_members')->where('tenant_id', $T1_ID)->where('role', 'owner')->value('id');
    $T1_COMPANY = DB::table('tenants')->where('id', $T1_ID)->value('name');
    echo "   ✅ T1 id=$T1_ID name=$T1_COMPANY\n";

    $r2 = dispatch(mkReq('POST', "$PREFIX/auth/register", [
        'name' => 'T2Owner', 'phone' => '13999993002', 'password' => 'Pwd12345',
        'company_name' => 'T2 Company Beta', 'device_id' => 'ISO-01-T2', 'device_type' => 'pc',
    ]));
    $d2 = json_decode($r2->getContent(), true);
    if ($r2->getStatusCode() !== 201) { echo "   ❌ T2 owner register failed\n"; $fatal = true; throw new RuntimeException('T2 owner register failed'); }
    $T2_OWNER_TOKEN = $d2['data']['token'];
    $T2_ID = (int) DB::table('tenants')->where('contact_phone', '13999993002')->value('id');
    $T2_OWNER_UID = (int) DB::table('users')->where('phone', '13999993002')->value('id');
    $T2_COMPANY = DB::table('tenants')->where('id', $T2_ID)->value('name');
    echo "   ✅ T2 id=$T2_ID name=$T2_COMPANY\n\n";

    // ── T1 members: admin / accountant / reviewer / viewer (DB direct insert to bypass register rate limit) ──────────
    echo "[setup] Direct-insert 4 member users (admin/accountant/reviewer/viewer) into users table...\n";
    $roles = ['admin', 'accountant', 'reviewer', 'viewer'];
    $PHONES = [
        'admin'      => '13999993011',
        'accountant' => '13999993012',
        'reviewer'   => '13999993013',
        'viewer'     => '13999993014',
    ];
    $USER_IDS = [];
    foreach ($roles as $role) {
        $phone = $PHONES[$role];
        // DB direct insert — users table has no BelongsToTenant, safe.
        $USER_IDS[$role] = DB::table('users')->insertGetId([
            'name' => ucfirst($role),
            'phone' => $phone,
            'email' => $phone . '@iso.local',
            'password' => password_hash('Pwd12345', PASSWORD_BCRYPT),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        echo "   ✅ $role uid={$USER_IDS[$role]}\n";
    }

    // Direct-insert into T1 tenant_members
    $MEMBER_IDS = [];
    foreach ($roles as $role) {
        DB::table('tenant_members')->insert([
            'tenant_id' => $T1_ID,
            'user_id' => $USER_IDS[$role],
            'role' => $role,
            'status' => 1,
            'is_default' => 0,
            'permissions' => null,
            'invited_by' => null,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $MEMBER_IDS[$role] = (int) DB::table('tenant_members')
            ->where('tenant_id', $T1_ID)->where('user_id', $USER_IDS[$role])->value('id');
        echo "   ✅ inserted T1 $role mid={$MEMBER_IDS[$role]}\n";
    }

    // Create Sanctum tokens for all T1 members
    $MEMBER_TOKENS = [];
    foreach ($roles as $role) {
        $MEMBER_TOKENS[$role] = createToken($USER_IDS[$role], $T1_ID, 'ISO-01-T1-' . $role);
    }

    // Also create T2 owner's token via createToken helper for consistency
    // (register already gave us $T2_OWNER_TOKEN, we keep that)
    echo "\n";

    // ── T1 client + T2 client ─────────────────────────────────────
    echo "[setup] Insert T1 client + T2 client...\n";
    $T1_CLIENT_ID = (int) DB::table('clients')->insertGetId([
        'tenant_id' => $T1_ID,
        'name' => 'T1 Alpha Client',
        'credit_code' => '911101082024030101',
        'taxpayer_type' => 1,
        'accounting_standard' => 1,
        'owner_member_id' => $T1_OWNER_MID,
        'service_start_date' => today(),
        'status' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $T2_CLIENT_ID = (int) DB::table('clients')->insertGetId([
        'tenant_id' => $T2_ID,
        'name' => 'T2 Beta Client',
        'credit_code' => '911101082024030102',
        'taxpayer_type' => 1,
        'accounting_standard' => 1,
        'owner_member_id' => $T2_OWNER_MID ?? (int) DB::table('tenant_members')->where('tenant_id', $T2_ID)->where('role', 'owner')->value('id'),
        'service_start_date' => today(),
        'status' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    echo "   ✅ T1 client=$T1_CLIENT_ID name=T1 Alpha Client\n";
    echo "   ✅ T2 client=$T2_CLIENT_ID name=T2 Beta Client\n\n";

    // ── T1 document + T2 document ──────────────────────────────────
    echo "[setup] Insert T1 document (status=3) + T2 document (status=3)...\n";
    $T1_DOC_ID = (int) DB::table('documents')->insertGetId([
        'tenant_id' => $T1_ID,
        'client_id' => $T1_CLIENT_ID,
        'uploaded_by' => $T1_OWNER_MID,
        'doc_type' => 'invoice',
        'period' => '2026-11',
        'file_name' => 't1-inv-001.pdf',
        'file_path' => 'private/tenants/t1-inv-001.pdf',
        'file_ext' => 'pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 1000,
        'file_hash' => hash('sha256', 't1-inv-001-' . uniqid('', true)),
        'source' => 'pc',
        'status' => 3,
        'amount' => 10000.00,
        'invoice_no' => 'T1-INV-001',
        'invoice_date' => '2026-11-15',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $T2_DOC_ID = (int) DB::table('documents')->insertGetId([
        'tenant_id' => $T2_ID,
        'client_id' => $T2_CLIENT_ID,
        'uploaded_by' => (int) DB::table('tenant_members')->where('tenant_id', $T2_ID)->where('role', 'owner')->value('id'),
        'doc_type' => 'invoice',
        'period' => '2026-11',
        'file_name' => 't2-inv-002.pdf',
        'file_path' => 'private/tenants/t2-inv-002.pdf',
        'file_ext' => 'pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 2000,
        'file_hash' => hash('sha256', 't2-inv-002-' . uniqid('', true)),
        'source' => 'pc',
        'status' => 3,
        'amount' => 20000.00,
        'invoice_no' => 'T2-INV-002',
        'invoice_date' => '2026-11-16',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    echo "   ✅ T1 doc=$T1_DOC_ID amount=10000 inv=T1-INV-001\n";
    echo "   ✅ T2 doc=$T2_DOC_ID amount=20000 inv=T2-INV-002\n";

    // P2-1: risk_flags baseline for T2 doc — 1 row pre-seeded so B8 proves "越权请求既没新增也没删除"
    // risk_flags reset clears everything first, so T2 starts from this known baseline
    DB::table('risk_flags')->insert([
        'tenant_id'         => $T2_ID,
        'document_id'       => $T2_DOC_ID,
        'client_id'         => $T2_CLIENT_ID,
        'rule_id'           => null,
        'rule_code'         => 'BASELINE_PROBE',
        'severity'          => 1,
        'source'            => 1,   // source=1 = 规则初筛
        'matched_field'     => 'invoice_no',
        'matched_content'   => 'T2-INV-002',
        'status'            => 1,   // 未处理
        'handled_by'        => null,
        'handled_at'        => null,
        'remark'            => 'baseline for isolation B8',
        'created_at'        => now(),
        'updated_at'        => now(),
    ]);
    echo "   ✅ T2 risk_flags baseline row inserted (rule_code=BASELINE_PROBE)\n\n";

    // ====================================================================
    //  BLOCK A — Identity & Context (8)
    // ====================================================================
    echo "===== BLOCK A — Identity & Context (8) =====\n\n";

    // A1: T1 owner GET /tenant → 200 + name
    echo "[A1] T1 owner GET /tenant → 200 + company_name match\n";
    $rA1 = dispatch(mkReq('GET', "$PREFIX/tenant", [], $T1_OWNER_TOKEN));
    $dA1 = checkJson("A1 T1 owner GET /tenant → 200", $rA1, 200, 0);
    $okA1 = ($dA1['data']['name'] ?? '') === $T1_COMPANY;
    $total++; $passes += $okA1;
    echo ($okA1 ? '   ✅' : '   ❌') . " data.name={$dA1['data']['name']} expect $T1_COMPANY\n\n";

    // A2: T2 owner GET /tenant → 200 + name
    echo "[A2] T2 owner GET /tenant → 200 + company_name match\n";
    $rA2 = dispatch(mkReq('GET', "$PREFIX/tenant", [], $T2_OWNER_TOKEN));
    $dA2 = checkJson("A2 T2 owner GET /tenant → 200", $rA2, 200, 0);
    $okA2 = ($dA2['data']['name'] ?? '') === $T2_COMPANY;
    $total++; $passes += $okA2;
    echo ($okA2 ? '   ✅' : '   ❌') . " data.name={$dA2['data']['name']} expect $T2_COMPANY\n\n";

    // A3: Fake token — T1 owner's user_id with tenant_id=T2 (user is NOT T2 member)
    echo "[A3] Fake token: T1 owner uid + T2 tenant_id → 403 + 20003, token deleted\n";
    $fakeToken = createToken($T1_OWNER_UID, $T2_ID, 'ISO-FAKE-A3');
    $rA3 = dispatch(mkReq('GET', "$PREFIX/tenant", [], $fakeToken));
    $dA3 = checkJson("A3 fake token → 403 + 20003", $rA3, 403, 20003);
    // DB: token row should be deleted
    $tokenExistsA3 = DB::table('personal_access_tokens')->where('tokenable_id', $T1_OWNER_UID)->where('device_id', 'ISO-FAKE-A3')->exists();
    $okA3 = ! $tokenExistsA3;
    $total++; $passes += $okA3;
    echo ($okA3 ? '   ✅' : '   ❌') . " token row in DB after call: " . ($tokenExistsA3 ? 'STILL EXISTS (FAIL)' : 'DELETED (OK)') . "\n\n";

    // A4: Same user is member of both T1 and T2 — two tokens, independent
    // We need one user with membership in both tenants. Use T2 owner's user_id, add membership in T1.
    echo "[A4] Same user member of T1+T2 — two tokens, independent context\n";
    DB::table('tenant_members')->insert([
        'tenant_id' => $T1_ID,
        'user_id' => $T2_OWNER_UID,
        'role' => 'viewer',
        'status' => 1,
        'is_default' => 0,
        'permissions' => null,
        'invited_by' => null,
        'joined_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $userT2AsT1Token = createToken($T2_OWNER_UID, $T1_ID, 'ISO-A4-T1');
    $userT2AsT2Token = createToken($T2_OWNER_UID, $T2_ID, 'ISO-A4-T2');

    $rA4a = dispatch(mkReq('GET', "$PREFIX/tenant", [], $userT2AsT1Token));
    $dA4a = json_decode($rA4a->getContent(), true);
    $okA4a = $dA4a['code'] === 0 && ($dA4a['data']['name'] ?? '') === $T1_COMPANY;
    $total++; $passes += $okA4a;
    echo ($okA4a ? '   ✅' : '   ❌') . " T1-token → name={$dA4a['data']['name']} expect $T1_COMPANY\n";

    $rA4b = dispatch(mkReq('GET', "$PREFIX/tenant", [], $userT2AsT2Token));
    $dA4b = json_decode($rA4b->getContent(), true);
    $okA4b = $dA4b['code'] === 0 && ($dA4b['data']['name'] ?? '') === $T2_COMPANY;
    $total++; $passes += $okA4b;
    echo ($okA4b ? '   ✅' : '   ❌') . " T2-token → name={$dA4b['data']['name']} expect $T2_COMPANY\n\n";

    // A5: T1 accountant member status changed from 1→2, old token → 403 + 20003, token deleted
    echo "[A5] T1 accountant status 1→2 → old token 403+20003, token deleted\n";
    DB::table('tenant_members')->where('id', $MEMBER_IDS['accountant'])->update(['status' => 2]);
    $rA5 = dispatch(mkReq('GET', "$PREFIX/tenant", [], $MEMBER_TOKENS['accountant']));
    $dA5 = checkJson("A5 suspended member → 403 + 20003", $rA5, 403, 20003);
    $tokenExistsA5 = DB::table('personal_access_tokens')->where('tokenable_id', $USER_IDS['accountant'])->where('device_id', 'ISO-01-T1-accountant')->exists();
    $okA5 = ! $tokenExistsA5;
    $total++; $passes += $okA5;
    echo ($okA5 ? '   ✅' : '   ❌') . " token row: " . ($tokenExistsA5 ? 'STILL EXISTS' : 'DELETED') . "\n\n";

    // A6: Accountant restored → new token works
    echo "[A6] Accountant restored status=1 → new token → 200\n";
    DB::table('tenant_members')->where('id', $MEMBER_IDS['accountant'])->update(['status' => 1]);
    $accountantNewToken = createToken($USER_IDS['accountant'], $T1_ID, 'ISO-01-T1-accountant-v2');
    $rA6 = dispatch(mkReq('GET', "$PREFIX/tenant", [], $accountantNewToken));
    $dA6 = checkJson("A6 restored member → 200", $rA6, 200, 0);
    echo "\n";

    // A7: Member removed (status=3) → token 403+20003
    echo "[A7] T1 reviewer status 3 (removed) → token 403+20003, token deleted\n";
    $reviewerToken = $MEMBER_TOKENS['reviewer']; // may have been used already, create fresh
    $reviewerToken = createToken($USER_IDS['reviewer'], $T1_ID, 'ISO-01-T1-reviewer-v2');
    DB::table('tenant_members')->where('id', $MEMBER_IDS['reviewer'])->update(['status' => 3]);
    $rA7 = dispatch(mkReq('GET', "$PREFIX/tenant", [], $reviewerToken));
    $dA7 = checkJson("A7 removed member → 403 + 20003", $rA7, 403, 20003);
    $tokenExistsA7 = DB::table('personal_access_tokens')->where('tokenable_id', $USER_IDS['reviewer'])->where('device_id', 'ISO-01-T1-reviewer-v2')->exists();
    $okA7 = ! $tokenExistsA7;
    $total++; $passes += $okA7;
    echo ($okA7 ? '   ✅' : '   ❌') . " token row: " . ($tokenExistsA7 ? 'STILL EXISTS' : 'DELETED') . "\n\n";

    // A8: T2 tenant status → 0 → T2 owner token 403+20001, token deleted; restore after
    echo "[A8] T2 status 0 → T2 owner token 403+20001, token deleted; restore after\n";
    $t2OwnerFreshToken = createToken($T2_OWNER_UID, $T2_ID, 'ISO-A8-T2-FRESH');
    DB::table('tenants')->where('id', $T2_ID)->update(['status' => 0]);
    $rA8 = dispatch(mkReq('GET', "$PREFIX/tenant", [], $t2OwnerFreshToken));
    $dA8 = checkJson("A8 disabled tenant → 403 + 20001", $rA8, 403, 20001);
    $tokenExistsA8 = DB::table('personal_access_tokens')->where('device_id', 'ISO-A8-T2-FRESH')->exists();
    $okA8 = ! $tokenExistsA8;
    $total++; $passes += $okA8;
    echo ($okA8 ? '   ✅' : '   ❌') . " token row: " . ($tokenExistsA8 ? 'STILL EXISTS' : 'DELETED') . "\n";
    // Restore T2 for BLOCK B
    DB::table('tenants')->where('id', $T2_ID)->update(['status' => 1]);
    echo "   → T2 status restored to 1\n\n";

    // ====================================================================
    //  BLOCK B — Cross-tenant lateral (14)
    //  Expect: cross-tenant → 404 + 10004, target data zero change in DB
    // ====================================================================
    echo "===== BLOCK B — Cross-tenant lateral (14) =====\n\n";

    $t2OwnerWorkingToken = createToken($T2_OWNER_UID, $T2_ID, 'ISO-B-T2-WORKING');

    // B1: T1 token GET /clients/{T2_CLIENT} → 404
    echo "[B1] T1 token GET /clients/$T2_CLIENT_ID → 404 + 10004\n";
    $rB1 = dispatch(mkReq('GET', "$PREFIX/clients/$T2_CLIENT_ID", [], $T1_OWNER_TOKEN));
    $dB1 = checkJson("B1 GET T2 client → 404", $rB1, 404, 10004);
    echo "\n";

    // B2: T1 token PUT /clients/{T2_CLIENT} → 404; DB name unchanged
    echo "[B2] T1 token PUT /clients/$T2_CLIENT_ID → 404; DB name unchanged\n";
    $t2ClientNameBefore = DB::table('clients')->where('id', $T2_CLIENT_ID)->value('name');
    $rB2 = dispatch(mkReq('PUT', "$PREFIX/clients/$T2_CLIENT_ID", [
        'name' => 'HACKED-NAME',
    ], $T1_OWNER_TOKEN));
    $dB2 = checkJson("B2 PUT T2 client → 404", $rB2, 404, 10004);
    $t2ClientNameAfter = DB::table('clients')->where('id', $T2_CLIENT_ID)->value('name');
    $okB2 = $t2ClientNameBefore === $t2ClientNameAfter;
    $total++; $passes += $okB2;
    echo ($okB2 ? '   ✅' : '   ❌') . " DB name unchanged: '$t2ClientNameAfter' (before='$t2ClientNameBefore')\n\n";

    // B3: T1 token DELETE /clients/{T2_CLIENT} → 404; DB not soft-deleted
    echo "[B3] T1 token DELETE /clients/$T2_CLIENT_ID → 404; T2 client not soft-deleted\n";
    $rB3 = dispatch(mkReq('DELETE', "$PREFIX/clients/$T2_CLIENT_ID", [], $T1_OWNER_TOKEN));
    $dB3 = checkJson("B3 DELETE T2 client → 404", $rB3, 404, 10004);
    $t2ClientDelAt = DB::table('clients')->where('id', $T2_CLIENT_ID)->value('deleted_at');
    $okB3 = $t2ClientDelAt === null;
    $total++; $passes += $okB3;
    echo ($okB3 ? '   ✅' : '   ❌') . " T2 client deleted_at: " . var_export($t2ClientDelAt, true) . "\n\n";

    // B4: T1 token GET /clients list → 200; count === T1 only, no T2 name
    echo "[B4] T1 token GET /clients → 200; count=T1 only, no T2 name\n";
    $rB4 = dispatch(mkReq('GET', "$PREFIX/clients", [], $T1_OWNER_TOKEN));
    $dB4 = checkJson("B4 GET clients list → 200", $rB4, 200, 0);
    // paginated: ApiResponse::paginated returns {items, total, page, per_page, last_page}
    $itemsB4 = $dB4['data']['items'] ?? [];
    $cntT1 = count($itemsB4);
    $hasT2 = false;
    foreach ($itemsB4 as $row) { if (($row['name'] ?? '') === 'T2 Beta Client') { $hasT2 = true; break; } }
    $okB4 = $cntT1 === 1 && ! $hasT2;
    $total++; $passes += $okB4;
    echo ($okB4 ? '   ✅' : '   ❌') . " count=$cntT1 hasT2Name=" . ($hasT2 ? 'YES(FAIL)' : 'no') . "\n\n";

    // B5: T1 token GET /documents/{T2_DOC} → 404
    echo "[B5] T1 token GET /documents/$T2_DOC_ID → 404 + 10004\n";
    $rB5 = dispatch(mkReq('GET', "$PREFIX/documents/$T2_DOC_ID", [], $T1_OWNER_TOKEN));
    $dB5 = checkJson("B5 GET T2 doc → 404", $rB5, 404, 10004);
    echo "\n";

    // B6: T1 token GET /documents/{T2_DOC}/file → 404
    echo "[B6] T1 token GET /documents/$T2_DOC_ID/file → 404 + 10004\n";
    $rB6 = dispatch(mkReq('GET', "$PREFIX/documents/$T2_DOC_ID/file", [], $T1_OWNER_TOKEN));
    $dB6 = checkJson("B6 GET T2 doc/file → 404", $rB6, 404, 10004);
    echo "\n";

    // B7: T1 token DELETE /documents/{T2_DOC} → 404; DB not soft-deleted
    echo "[B7] T1 token DELETE /documents/$T2_DOC_ID → 404; T2 doc not soft-deleted\n";
    $rB7 = dispatch(mkReq('DELETE', "$PREFIX/documents/$T2_DOC_ID", [], $T1_OWNER_TOKEN));
    $dB7 = checkJson("B7 DELETE T2 doc → 404", $rB7, 404, 10004);
    $t2DocDelAt = DB::table('documents')->where('id', $T2_DOC_ID)->value('deleted_at');
    $okB7 = $t2DocDelAt === null;
    $total++; $passes += $okB7;
    echo ($okB7 ? '   ✅' : '   ❌') . " T2 doc deleted_at: " . var_export($t2DocDelAt, true) . "\n\n";

    // B8: T1 token POST /documents/{T2_DOC}/risk-check → 404; risk_flags unchanged (baseline still 1)
    echo "[B8] T1 token POST /documents/$T2_DOC_ID/risk-check → 404; risk_flags still 1 (baseline preserved)\n";
    $rB8 = dispatch(mkReq('POST', "$PREFIX/documents/$T2_DOC_ID/risk-check", [], $T1_OWNER_TOKEN));
    $dB8 = checkJson("B8 POST risk-check T2 doc → 404", $rB8, 404, 10004);
    // Baseline row inserted in fixture: expect still 1 after the 404 call (neither deleted nor new added)
    $cntFlagsT2 = DB::table('risk_flags')->where('document_id', $T2_DOC_ID)->count();
    $okB8 = $cntFlagsT2 === 1;
    $total++; $passes += $okB8;
    echo ($okB8 ? '   ✅' : '   ❌') . " risk_flags for T2 doc: $cntFlagsT2 expect 1 (BASELINE_PROBE preserved)\n\n";

    // B9: T1 token GET /documents/{T2_DOC}/risk-flags → 404
    echo "[B9] T1 token GET /documents/$T2_DOC_ID/risk-flags → 404 + 10004\n";
    $rB9 = dispatch(mkReq('GET', "$PREFIX/documents/$T2_DOC_ID/risk-flags", [], $T1_OWNER_TOKEN));
    $dB9 = checkJson("B9 GET T2 doc risk-flags → 404", $rB9, 404, 10004);
    echo "\n";

    // B10: T1 token PUT /documents/{T2_DOC}/review → 404; T2 doc status unchanged
    echo "[B10] T1 token PUT /documents/$T2_DOC_ID/review → 404; T2 doc status still 3\n";
    $rB10 = dispatch(mkReq('PUT', "$PREFIX/documents/$T2_DOC_ID/review", [
        'action' => 'approve',
    ], $T1_OWNER_TOKEN));
    $dB10 = checkJson("B10 PUT review T2 doc → 404", $rB10, 404, 10004);
    $t2DocStatus = DB::table('documents')->where('id', $T2_DOC_ID)->value('status');
    $okB10 = (int) $t2DocStatus === 3;
    $total++; $passes += $okB10;
    echo ($okB10 ? '   ✅' : '   ❌') . " T2 doc status=$t2DocStatus expect 3\n\n";

    // B11: T1 token PUT /documents/{T1_DOC}/client → client_id=T2_CLIENT_ID → 404; T1 doc unchanged
    echo "[B11] T1 token PUT /documents/$T1_DOC_ID/client → client_id=T2_CLIENT_ID → 404\n";
    $t1DocClientBefore = DB::table('documents')->where('id', $T1_DOC_ID)->value('client_id');
    $rB11 = dispatch(mkReq('PUT', "$PREFIX/documents/$T1_DOC_ID/client", [
        'client_id' => $T2_CLIENT_ID,
        'reason' => 'Cross-tenant test',
    ], $T1_OWNER_TOKEN));
    $dB11 = checkJson("B11 PUT client cross-tenant → 404", $rB11, 404, 10004);
    $t1DocClientAfter = DB::table('documents')->where('id', $T1_DOC_ID)->value('client_id');
    $okB11 = (int) $t1DocClientBefore === (int) $t1DocClientAfter;
    $total++; $passes += $okB11;
    echo ($okB11 ? '   ✅' : '   ❌') . " T1 doc client_id before=$t1DocClientBefore after=$t1DocClientAfter\n\n";

    // B12: T1 token POST export selection [T1_DOC_ID, T2_DOC_ID] → 400 + 60002
    echo "[B12] T1 token export selection [T1_doc, T2_doc] → 400 + 60002\n";
    $rB12 = dispatch(mkReq('POST', "$PREFIX/documents/export", [
        'mode' => 'selection',
        'document_ids' => [$T1_DOC_ID, $T2_DOC_ID],
    ], $T1_OWNER_TOKEN));
    $dB12 = checkJson("B12 selection cross-tenant mix → 400 + 60002", $rB12, 400, 60002);
    echo "\n";

    // B13: T1 token POST export selection [T2_DOC_ID] → 400 + 60002
    echo "[B13] T1 token export selection [T2_doc only] → 400 + 60002\n";
    $rB13 = dispatch(mkReq('POST', "$PREFIX/documents/export", [
        'mode' => 'selection',
        'document_ids' => [$T2_DOC_ID],
    ], $T1_OWNER_TOKEN));
    $dB13 = checkJson("B13 selection only T2 doc → 400 + 60002", $rB13, 400, 60002);
    echo "\n";

    // B14: T1 token POST export filter client_id=T2_CLIENT → HTTP 200 + valid xlsx + 0 data rows
    // 过滤 client_id 属于 T2，BelongsToTenant scope 自动排除 → 命中 0 行是正常业务结果，
    // 不是错误（与 selection 模式的 60002 语义不同）。修复 P0-1 后此处必须返回 200。
    echo "[B14] T1 token export filter client_id=T2 → HTTP 200 + valid xlsx + 0 data rows\n";
    $rB14 = dispatch(mkReqAccept('POST', "$PREFIX/documents/export", [
        'mode' => 'filter',
        'client_id' => $T2_CLIENT_ID,
    ], $T1_OWNER_TOKEN, 'application/octet-stream'));
    $httpB14 = $rB14->getStatusCode();
    $strict200 = $httpB14 === 200;
    echo ($strict200 ? '   ✅' : '   ❌') . " HTTP=$httpB14 expect 200";
    if (! $strict200) {
        echo " body=" . substr($rB14->getContent(), 0, 300);
    }
    echo "\n";
    $total++; $passes += ($strict200 ? 1 : 0);

    $fileB14 = $rB14->getFile()?->getPathname();
    $fileOk = $fileB14 && file_exists($fileB14);
    echo ($fileOk ? '   ✅' : '   ❌') . " xlsx file exists: " . ($fileB14 ?? 'NULL') . "\n";
    $total++; $passes += ($fileOk ? 1 : 0);

    if ($fileOk) {
        $readerB14 = new \OpenSpout\Reader\XLSX\Reader();
        $readerB14->open($fileB14);
        $countRows = 0;
        foreach ($readerB14->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) { $countRows++; }
        }
        $readerB14->close();
        // minus disclaimer row + header row (same convention as test-export-01);
        // the blank spacer row is not emitted by the writer.
        // 减去免责声明行 + 表头行（与 test-export-01 口径一致）；空白分隔行不会写入。
        $dataRows = $countRows - 2;
        $rowsOk = $dataRows === 0;
        echo ($rowsOk ? '   ✅' : '   ❌') . " data_rows=$dataRows expect 0 (T2 data not leaked)\n";
        $total++; $passes += ($rowsOk ? 1 : 0);
    } else {
        echo "   ❌ cannot open xlsx for row count — file missing or broken\n";
        $total++; $passes += 0;
    }
    echo "\n";

    // ====================================================================
    //  BLOCK C — Role permission matrix (14)
    //  No permission → 403 + 10003; member ops forbidden → 403 + 20006
    // ====================================================================
    echo "===== BLOCK C — Role permission matrix (14) =====\n\n";

    // Pre-BLOCK-C fix: reviewer status was set to 3 (removed) in A7 — restore it
    // and reissue tokens (ResolveTenant auto-deleted old ones).
    echo "[pre-C] Restore reviewer status=1; reissue all member tokens...\n";
    DB::table('tenant_members')->where('id', $MEMBER_IDS['reviewer'])->update(['status' => 1]);
    // accountant was already restored in A6; ensure status=1 too
    DB::table('tenant_members')->where('id', $MEMBER_IDS['accountant'])->update(['status' => 1]);
    DB::table('tenant_members')->where('id', $MEMBER_IDS['admin'])->update(['status' => 1]);
    DB::table('tenant_members')->where('id', $MEMBER_IDS['viewer'])->update(['status' => 1]);
    // Reissue all 4 member tokens — old ones may have been auto-revoked
    foreach ($roles as $role) {
        $MEMBER_TOKENS[$role] = createToken($USER_IDS[$role], $T1_ID, 'ISO-01-T1-' . $role . '-blockc');
    }
    echo "   ✅ all member status=1, tokens reissued\n\n";

    // C1: viewer POST /clients → 403 + 10003
    echo "[C1] viewer POST /clients → 403 + 10003\n";
    $rC1 = dispatch(mkReq('POST', "$PREFIX/clients", [
        'name' => 'ViewerClient', 'taxpayer_type' => 1, 'accounting_standard' => 1,
        'service_start_date' => today(),
    ], $MEMBER_TOKENS['viewer']));
    $dC1 = checkJson("C1 viewer no client.manage", $rC1, 403, 10003);
    echo "\n";

    // C2: viewer POST /documents → 403 + 10003
    echo "[C2] viewer POST /documents (upload) → 403 + 10003\n";
    $rC2 = dispatch(mkReq('POST', "$PREFIX/documents", [], $MEMBER_TOKENS['viewer']));
    $dC2 = checkJson("C2 viewer no document.manage", $rC2, 403, 10003);
    echo "\n";

    // C3: viewer POST /documents/export → 403 + 10003
    echo "[C3] viewer POST /documents/export → 403 + 10003\n";
    $rC3 = dispatch(mkReq('POST', "$PREFIX/documents/export", ['mode' => 'filter'], $MEMBER_TOKENS['viewer']));
    $dC3 = checkJson("C3 viewer no export.run", $rC3, 403, 10003);
    echo "\n";

    // C4: viewer POST /documents/{T1_DOC}/risk-check → 403 + 10003
    echo "[C4] viewer POST /documents/$T1_DOC_ID/risk-check → 403 + 10003\n";
    $rC4 = dispatch(mkReq('POST', "$PREFIX/documents/$T1_DOC_ID/risk-check", [], $MEMBER_TOKENS['viewer']));
    $dC4 = checkJson("C4 viewer no risk.run", $rC4, 403, 10003);
    echo "\n";

    // C5: viewer PUT /documents/{T1_DOC}/review → 403 + 10003
    echo "[C5] viewer PUT /documents/$T1_DOC_ID/review → 403 + 10003\n";
    $rC5 = dispatch(mkReq('PUT', "$PREFIX/documents/$T1_DOC_ID/review", ['action' => 'approve'], $MEMBER_TOKENS['viewer']));
    $dC5 = checkJson("C5 viewer no document.review", $rC5, 403, 10003);
    echo "\n";

    // C6: viewer PUT /tenant → 403 + 10003
    echo "[C6] viewer PUT /tenant → 403 + 10003\n";
    $rC6 = dispatch(mkReq('PUT', "$PREFIX/tenant", ['name' => 'HACKED'], $MEMBER_TOKENS['viewer']));
    $dC6 = checkJson("C6 viewer no tenant.update", $rC6, 403, 10003);
    echo "\n";

    // C7: viewer PUT /tenant/members/{viewer_self}/role → 403 + 10003
    echo "[C7] viewer PUT /tenant/members/{$MEMBER_IDS['viewer']}/role → 403 + 10003\n";
    $rC7 = dispatch(mkReq('PUT', "$PREFIX/tenant/members/{$MEMBER_IDS['viewer']}/role", [
        'role' => 'admin',
    ], $MEMBER_TOKENS['viewer']));
    $dC7 = checkJson("C7 viewer no member.manage", $rC7, 403, 10003);
    echo "\n";

    // C8: reviewer GET /documents/{T1_DOC} → 200 (read-only OK)
    echo "[C8] reviewer GET /documents/$T1_DOC_ID → 200 (read-only)\n";
    $rC8 = dispatch(mkReq('GET', "$PREFIX/documents/$T1_DOC_ID", [], $MEMBER_TOKENS['reviewer']));
    $dC8 = checkJson("C8 reviewer read-only doc → 200", $rC8, 200, 0);
    echo "\n";

    // C9: reviewer PUT /documents/{T1_DOC}/review approve → 200; DB status=5
    echo "[C9] reviewer PUT /documents/$T1_DOC_ID/review → 200; DB status=5\n";
    $t1StatusBefore = DB::table('documents')->where('id', $T1_DOC_ID)->value('status');
    $rC9 = dispatch(mkReq('PUT', "$PREFIX/documents/$T1_DOC_ID/review", ['action' => 'approve'], $MEMBER_TOKENS['reviewer']));
    $dC9 = checkJson("C9 reviewer approve → 200", $rC9, 200, 0);
    $t1StatusAfter = DB::table('documents')->where('id', $T1_DOC_ID)->value('status');
    $okC9 = (int) $t1StatusAfter === 5;
    $total++; $passes += $okC9;
    echo ($okC9 ? '   ✅' : '   ❌') . " status before=$t1StatusBefore after=$t1StatusAfter expect 5\n\n";

    // C10: reviewer POST /documents (upload) → 403 + 10003
    echo "[C10] reviewer POST /documents (upload) → 403 + 10003\n";
    $rC10 = dispatch(mkReq('POST', "$PREFIX/documents", [], $MEMBER_TOKENS['reviewer']));
    $dC10 = checkJson("C10 reviewer no document.manage", $rC10, 403, 10003);
    echo "\n";

    // C11: accountant PUT /tenant/members/{viewer}/role → 403 + 10003
    echo "[C11] accountant PUT /tenant/members/{$MEMBER_IDS['viewer']}/role → 403 + 10003\n";
    $rC11 = dispatch(mkReq('PUT', "$PREFIX/tenant/members/{$MEMBER_IDS['viewer']}/role", [
        'role' => 'admin',
    ], $accountantNewToken));
    $dC11 = checkJson("C11 accountant no member.manage", $rC11, 403, 10003);
    echo "\n";

    // C12: admin PUT /tenant → 403 + 10003
    echo "[C12] admin PUT /tenant → 403 + 10003 (no tenant.update)\n";
    $rC12 = dispatch(mkReq('PUT', "$PREFIX/tenant", ['name' => 'AdminHack'], $MEMBER_TOKENS['admin']));
    $dC12 = checkJson("C12 admin no tenant.update", $rC12, 403, 10003);
    echo "\n";

    // C13: admin DELETE /tenant/members/{owner_member_id} → 403 + 20006
    echo "[C13] admin DELETE /tenant/members/$T1_OWNER_MID → 403 + 20006 (cannot remove owner)\n";
    $rC13 = dispatch(mkReq('DELETE', "$PREFIX/tenant/members/$T1_OWNER_MID", [], $MEMBER_TOKENS['admin']));
    $dC13 = checkJson("C13 admin cannot remove owner → 403 + 20006", $rC13, 403, 20006);
    echo "\n";

    // C14: viewer granted overlay ['export.run'] → export 200; clear overlay → export 403
    echo "[C14] viewer overlay grant export.run → export 200; clear → 403\n";
    // Grant
    $rC14a = dispatch(mkReq('PUT', "$PREFIX/tenant/members/{$MEMBER_IDS['viewer']}/permissions", [
        'permissions' => ['export.run'],
    ], $T1_OWNER_TOKEN));
    $dC14a = checkJson("C14a owner grant viewer export.run → 200", $rC14a, 200, 0);

    // Export with filter (should find T1 doc from earlier — but it's now status=5 approved, still exists)
    $rC14b = dispatch(mkReqAccept('POST', "$PREFIX/documents/export", [
        'mode' => 'filter', 'period' => '2026-11',
    ], $MEMBER_TOKENS['viewer'], 'application/octet-stream'));
    $httpC14b = $rC14b->getStatusCode();
    $okC14b = $httpC14b === 200;
    $total++; $passes += $okC14b;
    echo ($okC14b ? '   ✅' : '   ❌') . " C14b viewer with overlay → HTTP=$httpC14b expect 200\n";

    // Clear overlay
    $rC14c = dispatch(mkReq('PUT', "$PREFIX/tenant/members/{$MEMBER_IDS['viewer']}/permissions", [
        'permissions' => [],
    ], $T1_OWNER_TOKEN));
    $dC14c = checkJson("C14c owner clear viewer overlay → 200", $rC14c, 200, 0);

    // Export again → 403
    $rC14d = dispatch(mkReq('POST', "$PREFIX/documents/export", [
        'mode' => 'filter', 'period' => '2026-11',
    ], $MEMBER_TOKENS['viewer']));
    $dC14d = checkJson("C14d viewer cleared → 403 + 10003", $rC14d, 403, 10003);
    echo "\n";

    // ====================================================================
    //  BLOCK D — Queue context isolation (5)
    //  Script itself is CLI context — equivalent to queue worker
    // ====================================================================
    echo "===== BLOCK D — Queue context isolation (5) =====\n\n";

    // Pre-BLOCK-D cleanup: HTTP requests left residual tenant_id in TWO places:
    //   1) app container via ResolveTenant::handle → app()->instance('current_tenant_id', ...)
    //   2) request()->attributes via ResolveTenant → $request->attributes->set('tenant_id', ...)
    // Both must be flushed because BelongsToTenant reads BOTH sources.
    echo "[pre-D] Clear residual container + request attributes from HTTP phase...\n";
    app()->forgetInstance('current_tenant_id');
    Auth::forgetGuards();
    // Rebind a FRESH request so request()->user() returns null and attributes are empty.
    // This also clears the Sanctum token cache that resolveCurrentTenantId reads as fallback #2.
    $app->instance('request', Illuminate\Http\Request::create('/'));
    request()->attributes->remove('tenant_id');
    request()->attributes->remove('current_member');
    echo "   ✅ container + request + auth guards cleared\n\n";

    // D1: Baseline — no container binding → no tenant_id in SQL
    echo "[D1] Baseline CLI: no container → SQL no tenant_id (info only)\n";
    $sqlD1 = App\Models\Document::query()->toSql();
    echo "    SQL: $sqlD1\n";
    echo (str_contains($sqlD1, 'tenant_id') ? '    ❌' : '    ✅') . " baseline has no tenant_id\n\n";

    // D2: Inject T1_ID → SQL contains tenant_id = ?
    echo "[D2] app()->instance('current_tenant_id', $T1_ID) → SQL has tenant_id = ?\n";
    app()->instance('current_tenant_id', $T1_ID);
    $sqlD2 = App\Models\Document::query()->toSql();
    $bindD2 = App\Models\Document::query()->getBindings();
    echo "    SQL: $sqlD2\n";
    echo "    Bindings: " . json_encode($bindD2) . "\n";
    $hasTenantD2 = str_contains($sqlD2, 'tenant_id');
    $firstBindIsT1 = isset($bindD2[0]) && (int) $bindD2[0] === $T1_ID;
    $okD2 = $hasTenantD2 && $firstBindIsT1;
    $total++; $passes += $okD2;
    echo ($okD2 ? '    ✅' : '    ❌') . " has_tenant_id=$hasTenantD2 first_bind=$bindD2[0] expect T1=$T1_ID\n\n";

    // D3: count() === 1 (T1 doc only, not 2)
    echo "[D3] Document::count() === 1 (T1 only, must NOT see T2)\n";
    $cntD3 = App\Models\Document::count();
    $okD3 = $cntD3 === 1;
    $total++; $passes += $okD3;
    echo ($okD3 ? '    ✅' : '    ❌') . " count=$cntD3 expect 1\n\n";

    // D4: forgetInstance → SQL back to no tenant_id
    echo "[D4] app()->forgetInstance('current_tenant_id') → SQL no tenant_id\n";
    app()->forgetInstance('current_tenant_id');
    $sqlD4 = App\Models\Document::query()->toSql();
    $okD4 = ! str_contains($sqlD4, 'tenant_id');
    $total++; $passes += $okD4;
    echo "    SQL: $sqlD4\n";
    echo ($okD4 ? '    ✅' : '    ❌') . " residual check: no tenant_id present\n\n";

    // D5: RunAiTaskJob.php source contains both 'current_tenant_id' and 'forgetInstance'
    echo "[D5] Source contract: RunAiTaskJob.php has current_tenant_id + forgetInstance\n";
    $srcJob = file_get_contents(base_path('app/Jobs/RunAiTaskJob.php'));
    $hasInstance = substr_count($srcJob, 'current_tenant_id') >= 1;
    $hasForget = substr_count($srcJob, 'forgetInstance') >= 1;
    $okD5 = $hasInstance && $hasForget;
    $total++; $passes += $okD5;
    echo ($okD5 ? '    ✅' : '    ❌') . " has_current_tenant_id=$hasInstance has_forgetInstance=$hasForget\n\n";

} catch (\Throwable $e) {
    $fatal = true;
    echo "\n!!! FATAL: " . $e->getMessage() . "\n";
    echo "  File: " . $e->getFile() . ":" . $e->getLine() . "\n";
} finally {
    // Clean up
    echo "\n[finally] Running teardown reset + storage cleanup...\n";
    $reset();

    // Final DB state — 真断言（之前只是 echo，不管怎样都 exit 0）
    // reset() 后平台规则 (tenant_id IS NULL) 必须完整保留 8 条，
    // 业务表（documents/clients/risk_flags/ai_tasks/usage_records）必须全清。
    $docCnt = (int) DB::table('documents')->count();
    $cliCnt = (int) DB::table('clients')->count();
    $rfCnt  = (int) DB::table('risk_flags')->count();
    $atCnt  = (int) DB::table('ai_tasks')->count();
    $urCnt  = (int) DB::table('usage_records')->count();
    $rrCnt  = (int) DB::table('risk_rules')->count();
    echo "\n[DB-STATE] documents=$docCnt clients=$cliCnt risk_flags=$rfCnt ai_tasks=$atCnt usage_records=$urCnt risk_rules=$rrCnt\n";
    echo "           (expect 0 0 0 0 0 8 — risk_rules platform-level preserved)\n";

    // 真实断言：6 条全过才算 OK
    if ($docCnt !== 0) { echo "  ❌ documents SHOULD be 0, got {$docCnt}\n"; $fatal = true; }
    if ($cliCnt !== 0) { echo "  ❌ clients SHOULD be 0, got {$cliCnt}\n"; $fatal = true; }
    if ($rfCnt  !== 0) { echo "  ❌ risk_flags SHOULD be 0, got {$rfCnt}\n"; $fatal = true; }
    if ($atCnt  !== 0) { echo "  ❌ ai_tasks SHOULD be 0, got {$atCnt}\n"; $fatal = true; }
    if ($urCnt  !== 0) { echo "  ❌ usage_records SHOULD be 0, got {$urCnt}\n"; $fatal = true; }
    if ($rrCnt  !== 8) { echo "  ❌ risk_rules SHOULD be 8 (platform rules preserved), got {$rrCnt}\n"; $fatal = true; }
    if ($docCnt === 0 && $cliCnt === 0 && $rfCnt === 0 && $atCnt === 0 && $urCnt === 0 && $rrCnt === 8) {
        echo "  ✅ ALL 6 DB-STATE assertions passed\n";
    }

    echo "\n========== RESULT ==========\n";
    echo "Passes: $passes / $total\n";
    echo "Exit: " . ($fatal ? 1 : ($passes === $total ? 0 : 1)) . "\n";
    exit($fatal ? 1 : ($passes === $total ? 0 : 1));
}
