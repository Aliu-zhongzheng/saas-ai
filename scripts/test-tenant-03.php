<?php
/**
 * Invitation accept V2 closed-loop test: password + new user creation path.
 * 响应契约变更：accept 新增 password + name 字段，支持未注册手机号签发 + 新用户 accept 创建账号。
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

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test\n"); exit(1);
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
$PHONE_TARGET = '13955556666'; // registered → accept in [4] → joins T1
$PHONE_TARGET2 = '13966667777'; // registered → stays in own tenant, used for [5]
$PHONE_UNKNOWN = '13999998888'; // NEVER registered
$PWD = 'Pwd12345';
$WRONG_PWD = 'Wrong12345';

function mk($m, $u, $b = [], $t = null) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($t) $s['HTTP_AUTHORIZATION'] = "Bearer $t";
    return Request::create($u, $m, $b, [], [], $s, json_encode($b));
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

$passes = 0; $total = 0;
function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

echo "========== INVITATION V2 — CLOSED LOOP ==========\n\n";

// ── Setup: register owner + target user ────────────────────────
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Owner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'InviteCo', 'device_id' => 'UNIT03-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
$OWNER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_OWNER)->value('id');
// Bump quota for test — default 2 blocks us from testing all 4 paths.
DB::table('tenants')->where('id', $TENANT_ID)->update(['quota_members' => 10]);
echo "   ✅ tenantId=$TENANT_ID ownerUserId=$OWNER_USER_ID quota bumped to 10\n";

echo "[setup] Register target ({$PHONE_TARGET})...\n";
$rt = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Target', 'phone' => $PHONE_TARGET, 'password' => $PWD,
    'company_name' => 'Solo Co', 'device_id' => 'UNIT03-PC2', 'device_type' => 'pc',
]));
$TARGET_USER_ID = (int) DB::table('users')->where('phone', $PHONE_TARGET)->value('id');
echo "   ✅ targetUserId=$TARGET_USER_ID (has their own trial tenant)\n";

echo "[setup] Register target2 ({$PHONE_TARGET2})...\n";
$rt2 = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Target2', 'phone' => $PHONE_TARGET2, 'password' => $PWD,
    'company_name' => 'Solo2 Co', 'device_id' => 'UNIT03-PC3', 'device_type' => 'pc',
]));
$TARGET2_USER_ID = (int) DB::table('users')->where('phone', $PHONE_TARGET2)->value('id');
echo "   ✅ target2UserId=$TARGET2_USER_ID (stays in own tenant, used for [5] wrong-pwd test)\n\n";

// ====================================================================
//  Part A: SEND — unregistered phone now works
// ====================================================================

// ── [1] POST /tenant/invitations — owner issues code for UNREGISTERED phone → 201 ──
echo "[1] POST invite for UNREGISTERED phone ({$PHONE_UNKNOWN}) → 201 (放开未注册限制)\n";
$r1 = dispatch(mk('POST', "$PREFIX/tenant/invitations", [
    'phone' => $PHONE_UNKNOWN, 'role' => 'accountant', 'remark' => 'cold invite',
], $OWNER_TOKEN));
$d1 = json_decode($r1->getContent(), true);
check("invite unknown → 201", $r1->getStatusCode(), $d1['code'], 201, 0);
$INV_CODE_NEW = $d1['data']['code'];
$INV_ID_NEW = (int) $d1['data']['id'];
echo "   code=$INV_CODE_NEW length=" . strlen($INV_CODE_NEW) . "\n";
$passes += (strlen($INV_CODE_NEW) === 10 ? 1 : 0); $total++;
echo (strlen($INV_CODE_NEW) === 10 ? '   ✅' : '   ❌') . " code length=10\n";

// ── [2] POST invite for known phone → 201 ──
echo "\n[2] POST invite for REGISTERED phone ({$PHONE_TARGET}) → 201\n";
$r2 = dispatch(mk('POST', "$PREFIX/tenant/invitations", [
    'phone' => $PHONE_TARGET, 'role' => 'reviewer',
], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("invite known → 201", $r2->getStatusCode(), $d2['code'], 201, 0);
$INV_CODE_EXIST = $d2['data']['code'];
$INV_ID_EXIST = (int) $d2['data']['id'];

// ====================================================================
//  Part B: ACCEPT — new user path + old user path
// ====================================================================

// ── [3] Accept with unknown phone + password → 201, user_created=true ──
echo "\n[3] Accept UNREGISTERED phone → 201 + user_created=true + is_default=1\n";
$r3 = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE_NEW, 'phone' => $PHONE_UNKNOWN, 'password' => $PWD,
]));
$d3 = json_decode($r3->getContent(), true);
check("accept new → 201", $r3->getStatusCode(), $d3['code'], 201, 0);
echo "   user_created=" . var_export($d3['data']['user_created'] ?? 'MISSING', true) . " is_default=" . var_export($d3['data']['is_default'] ?? 'MISSING', true) . "\n";
$passes += (($d3['data']['user_created'] ?? false) === true ? 1 : 0); $total++;
echo (($d3['data']['user_created'] ?? false) === true ? '   ✅' : '   ❌') . " user_created=true\n";
$passes += (($d3['data']['is_default'] ?? false) === true ? 1 : 0); $total++;
echo (($d3['data']['is_default'] ?? false) === true ? '   ✅' : '   ❌') . " is_default=1\n";

// Verify: new user in DB with correct name fallback, and NO orphan trial tenant
$newUserId = (int) $d3['data']['user_id'];
$newUserName = DB::table('users')->where('id', $newUserId)->value('name');
echo "   new user name='$newUserName' (expect '用户" . substr($PHONE_UNKNOWN, -4) . "')\n";
$passes += ($newUserName === '用户' . substr($PHONE_UNKNOWN, -4) ? 1 : 0); $total++;

// No orphan tenant — count tenants by user contact_phone = PHONE_UNKNOWN
$newUserTenantCount = DB::table('tenants')->where('contact_phone', $PHONE_UNKNOWN)->count();
echo "   tenants with contact_phone={$PHONE_UNKNOWN}: $newUserTenantCount (expect 0 — no trial tenant)\n";
$passes += ($newUserTenantCount === 0 ? 1 : 0); $total++;
echo ($newUserTenantCount === 0 ? '   ✅' : '   ❌') . " no orphan trial tenant created\n";

// Membership row with is_default=1
$memberRow3 = DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('user_id', $newUserId)->first();
$passes += ($memberRow3 && (int) $memberRow3->is_default === 1 ? 1 : 0); $total++;
echo ($memberRow3 && (int) $memberRow3->is_default === 1 ? '   ✅' : '   ❌') . " membership is_default=1\n";

// ── [4] Accept with registered phone + correct password → 201, user_created=false ──
echo "\n[4] Accept REGISTERED phone + correct password → 201 + user_created=false + is_default=0\n";
$r4 = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE_EXIST, 'phone' => $PHONE_TARGET, 'password' => $PWD,
]));
$d4 = json_decode($r4->getContent(), true);
check("accept known → 201", $r4->getStatusCode(), $d4['code'], 201, 0);
echo "   user_created=" . var_export($d4['data']['user_created'] ?? 'MISSING', true) . " is_default=" . var_export($d4['data']['is_default'] ?? 'MISSING', true) . "\n";
$passes += (($d4['data']['user_created'] ?? true) === false ? 1 : 0); $total++;
echo (($d4['data']['user_created'] ?? true) === false ? '   ✅' : '   ❌') . " user_created=false\n";
$passes += (($d4['data']['is_default'] ?? true) === false ? 1 : 0); $total++;
echo (($d4['data']['is_default'] ?? true) === false ? '   ✅' : '   ❌') . " is_default=0 (preserves their own default tenant)\n";

// ── [5] Accept registered phone + WRONG password → 401 + 10008, NO new member ──
echo "\n[5] Accept REGISTERED phone + WRONG password → 401 + 10008 (no new member)\n";
// Issue invite to PHONE_TARGET2 (registered but NOT in T1 — PHONE_TARGET already joined in [4])
$r5i = dispatch(mk('POST', "$PREFIX/tenant/invitations", [
    'phone' => $PHONE_TARGET2, 'role' => 'admin',
], $OWNER_TOKEN));
$INV_CODE3 = json_decode($r5i->getContent(), true)['data']['code'];
$INV_CODE3_ID = (int) json_decode($r5i->getContent(), true)['data']['id'];
echo "   issued third code=$INV_CODE3 for $PHONE_TARGET2\n";

$memberCountBefore = DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->count();
$r5 = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE3, 'phone' => $PHONE_TARGET2, 'password' => $WRONG_PWD,
]));
$d5 = json_decode($r5->getContent(), true);
check("wrong pwd → 401 + 10008", $r5->getStatusCode(), $d5['code'], 401, 10008);
$memberCountAfter = DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->count();
echo "   member count before=$memberCountBefore after=$memberCountAfter (should be SAME)\n";
$passes += ($memberCountAfter === $memberCountBefore ? 1 : 0); $total++;
echo ($memberCountAfter === $memberCountBefore ? '   ✅' : '   ❌') . " no member row created on wrong password\n";

// ====================================================================
//  Part C: Boundary cases
// ====================================================================

// ── [6] Accept USED code → 403 + 20008 ──
echo "\n[6] Accept USED code → 403 + 20008\n";
$r6 = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE_NEW, 'phone' => $PHONE_UNKNOWN, 'password' => $PWD,
]));
$d6 = json_decode($r6->getContent(), true);
check("used code → 20008", $r6->getStatusCode(), $d6['code'], 403, 20008);

// ── [7] Accept WRONG phone (on a USED code → 20008, unified) ──
// INV_CODE_EXIST was USED in [4] so FindInvitationByCodeAction returns 20008 regardless of phone.
echo "\n[7] Accept WRONG phone (code already USED → 20008 unified) → 403 + 20008\n";
$r7 = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE_EXIST, 'phone' => '13900000000', 'password' => $PWD,
]));
$d7 = json_decode($r7->getContent(), true);
check("wrong/used phone/code → 20008", $r7->getStatusCode(), $d7['code'], 403, 20008);

// ── [8] DELETE /tenant/invitations/{id} — revoke INV_ID3 (UNUSED) → 200 + envelope ──
// INV_CODE3 was issued to PHONE_TARGET2 in [5] and never used — safe to revoke.
echo "\n[8] DELETE revoke UNUSED code → 200 + envelope (code=0)\n";
$r8 = dispatch(mk('DELETE', "$PREFIX/tenant/invitations/$INV_CODE3_ID", [], $OWNER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("revoke → 200", $r8->getStatusCode(), $d8['code'], 200, 0);
echo "   data=" . json_encode($d8['data'] ?? null) . "\n";

// ── [9] Accept REVOKED code → 403 + 20008 ──
// Cache::flush() before boundary tests — accept-invitation throttle 5/min, we've issued 7+ calls.
Cache::flush();
echo "\n[9] Accept REVOKED code → 403 + 20008\n";
$r9 = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE3, 'phone' => $PHONE_TARGET2, 'password' => $PWD,
]));
$d9 = json_decode($r9->getContent(), true);
check("revoked → 20008", $r9->getStatusCode(), $d9['code'], 403, 20008);

// ── [10] Accept GARBAGE code → 403 + 20008 ──
Cache::flush();
echo "\n[10] Accept GARBAGE code → 403 + 20008\n";
$r10 = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => 'XXXXXXXXXX', 'phone' => $PHONE_TARGET, 'password' => $PWD,
]));
$d10 = json_decode($r10->getContent(), true);
check("garbage → 20008", $r10->getStatusCode(), $d10['code'], 403, 20008);

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL INVITATION V2 TESTS PASSED\n";
} else {
    echo "💥 FAILURES\n";
    exit(1);
}
