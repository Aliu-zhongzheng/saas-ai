<?php
/**
 * Member management self-test: 3 endpoints + business constraints.
 * 成员管理 3 接口闭环：owner 列表、改角色、移除 + 业务约束（改 owner / 自移除 403）。
 * 注：第二成员用 DB 直插 tenant_members（accept 接口还没写）。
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

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test\n");
    exit(1);
}

$reset = function () {
    Cache::flush();
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete(); // MUST before tenants (FK RESTRICT)
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
};
$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13911112222';
$PHONE_ADMIN = '13922223333';
$PWD = 'Pwd12345';

function mk($m, $u, $b = [], $t = null) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($t) $s['HTTP_AUTHORIZATION'] = "Bearer $t";
    return Request::create($u, $m, $b, [], [], $s, json_encode($b));
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

$passes = 0;
$total = 0;
function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

echo "========== MEMBER MANAGEMENT — 3 ENDPOINTS ==========\n\n";

// ── Setup: register owner + admin ────────────────────────────────
echo "[setup] Register owner (13911112222)...\n";
$ro = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Owner Zhang', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'MemberTest Co', 'device_id' => 'UNIT02-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
$OWNER_TOKEN = $do['data']['token'];
$OWNER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_OWNER)->value('id');
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
$OWNER_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('user_id', $OWNER_USER_ID)->value('id');
echo "   owner userId=$OWNER_USER_ID tenantId=$TENANT_ID memberId=$OWNER_MEMBER_ID\n";

echo "[setup] Register second user (13922223333) — will be inserted as admin via DB...\n";
$ra = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Admin Li', 'phone' => $PHONE_ADMIN, 'password' => $PWD,
    'company_name' => 'Admin Solo', 'device_id' => 'UNIT02-PC2', 'device_type' => 'pc',
]));
$da = json_decode($ra->getContent(), true);
$ADMIN_TOKEN = $da['data']['token'];
$ADMIN_USER_ID = (int) DB::table('users')->where('phone', $PHONE_ADMIN)->value('id');
echo "   admin userId=$ADMIN_USER_ID (in their own tenant)\n";

// Force-insert admin into owner's tenant (bypass invite flow)
$ADMIN_MEMBER_ID = DB::table('tenant_members')->insertGetId([
    'tenant_id' => $TENANT_ID,
    'user_id' => $ADMIN_USER_ID,
    'role' => 'admin',
    'status' => 1,
    'is_default' => 0,
    'permissions' => null,
    'invited_by' => $OWNER_MEMBER_ID,
    'joined_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);
echo "   ✅ force-inserted admin memberId=$ADMIN_MEMBER_ID into owner's tenant\n";

// Register third user + force-insert as accountant for [6] perm test
$PHONE_ACC = '13933334444';
echo "[setup] Register third user (13933334444) — will be inserted as accountant...\n";
$rc = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Acc Wang', 'phone' => $PHONE_ACC, 'password' => $PWD,
    'company_name' => 'Acc Solo', 'device_id' => 'UNIT02-PC3', 'device_type' => 'pc',
]));
$da2 = json_decode($rc->getContent(), true);
$ACC_USER_ID = (int) DB::table('users')->where('phone', $PHONE_ACC)->value('id');
$ACC_MEMBER_ID = DB::table('tenant_members')->insertGetId([
    'tenant_id' => $TENANT_ID,
    'user_id' => $ACC_USER_ID,
    'role' => 'accountant',
    'status' => 1,
    'is_default' => 0,
    'permissions' => null,
    'invited_by' => $OWNER_MEMBER_ID,
    'joined_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);
echo "   ✅ force-inserted accountant memberId=$ACC_MEMBER_ID\n";

// Generate Sanctum PAT for accountant user — MUST set tenant_id pointing to owner's tenant.
// createToken() 签名不支持 tenant_id 扩列——Auth 模块是手动 PersonalAccessToken::create() 传的。
// 这里用 DB::table 直接 insert，plainTextToken = hash('sha256', $plain) 存 DB。
$ACC_TOKEN = null;
try {
    $plain = 'acc-plain-' . bin2hex(random_bytes(20));
    $hash = hash('sha256', $plain);
    DB::table('personal_access_tokens')->insert([
        'tokenable_id' => $ACC_USER_ID,
        'tokenable_type' => 'App\Models\User',
        'name' => 'TestAcc-PC',
        'token' => $hash,
        'abilities' => json_encode(['*']),
        'tenant_id' => $TENANT_ID,
        'device_id' => 'TEST-ACC',
        'device_type' => 'pc',
        'expires_at' => now()->addDays(8),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $ACC_TOKEN = $plain;
    echo "   ✅ accountant token generated with tenant_id=$TENANT_ID (plain length=" . strlen($plain) . ")\n\n";
} catch (\Exception $e) {
    echo "   ❌ token generation failed: " . $e->getMessage() . "\n\n";
}

// ── [1] GET /tenant/members (owner) → 200 + 3 members (owner + admin + accountant) ─────────
echo "[1] GET /tenant/members (owner) → 200 + 3 members (owner + admin + accountant)\n";
$r1 = dispatch(mk('GET', "$PREFIX/tenant/members", [], $OWNER_TOKEN));
$d1 = json_decode($r1->getContent(), true);
check("GET members → 200", $r1->getStatusCode(), $d1['code'], 200, 0);
$count = count($d1['data'] ?? []);
echo "   member count=$count\n";
$passes += ($count === 3 ? 1 : 0); $total++;
echo ($count === 3 ? '   ✅' : '   ❌') . " expected 3 members (owner + 2 force-inserted)\n";

// ── [2] PUT /tenant/members/{admin_id}/role → owner changes admin to accountant ──
echo "\n[2] PUT /tenant/members/{$ADMIN_MEMBER_ID}/role (owner → accountant) → 200\n";
$r2 = dispatch(mk('PUT', "$PREFIX/tenant/members/$ADMIN_MEMBER_ID/role", [
    'role' => 'accountant',
], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("PUT role → 200", $r2->getStatusCode(), $d2['code'], 200, 0);
$roleAfter = $d2['data']['role'] ?? 'MISSING';
echo "   role after PUT = $roleAfter\n";
$passes += ($roleAfter === 'accountant' ? 1 : 0); $total++;
echo ($roleAfter === 'accountant' ? '   ✅' : '   ❌') . " role persisted to accountant\n";

// ── [3] PUT /tenant/members/{owner_id}/role → owner tries to demote self ──
echo "\n[3] PUT /tenant/members/{$OWNER_MEMBER_ID}/role (owner tries to demote self) → 403 + 20006\n";
$r3 = dispatch(mk('PUT', "$PREFIX/tenant/members/$OWNER_MEMBER_ID/role", [
    'role' => 'admin',
], $OWNER_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("PUT self → 403 + 20006", $r3->getStatusCode(), $d3['code'], 403, 20006);

// ── [4] DELETE /tenant/members/{admin_id} (owner removes admin) → 204 ──
echo "\n[4] DELETE /tenant/members/{$ADMIN_MEMBER_ID} (owner removes admin) → 204\n";
$r4 = dispatch(mk('DELETE', "$PREFIX/tenant/members/$ADMIN_MEMBER_ID", [], $OWNER_TOKEN));
$http4 = $r4->getStatusCode();
$d4 = json_decode($r4->getContent(), true);
$code4 = is_array($d4) ? ($d4['code'] ?? 'NO_CODE') : 'NO_BODY';
echo "   HTTP=$http4 body_type=" . gettype($d4) . " code=$code4\n";
check("DELETE admin → 200", $http4, $code4, 200, 0);

// Verify status changed to 0
$status = DB::table('tenant_members')->where('id', $ADMIN_MEMBER_ID)->value('status');
echo "   DB status after DELETE = $status (expect 0)\n";
$passes += ((int) $status === 0 ? 1 : 0); $total++;
echo ((int) $status === 0 ? '   ✅' : '   ❌') . " soft-delete verified\n";

// ── [5] DELETE /tenant/members/{owner_id} → owner tries to remove self ──
echo "\n[5] DELETE /tenant/members/{$OWNER_MEMBER_ID} (owner removes self) → 403 + 20006\n";
$r5 = dispatch(mk('DELETE', "$PREFIX/tenant/members/$OWNER_MEMBER_ID", [], $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
check("DELETE self → 403 + 20006", $r5->getStatusCode(), $d5['code'], 403, 20006);

// ── [6] accountant (no member.manage) tries to PUT role → perm middleware 403 ──
echo "\n[6] accountant (no member.manage) PUT role → 403 + 10003 (perm middleware)\n";
$r6 = dispatch(mk('PUT', "$PREFIX/tenant/members/$ADMIN_MEMBER_ID/role", [
    'role' => 'reviewer',
], $ACC_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("accountant no perm → 403", $r6->getStatusCode(), $d6['code'], 403, 10003);

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL MEMBER MANAGEMENT TESTS PASSED\n";
} else {
    echo "💥 FAILURES\n";
    exit(1);
}
