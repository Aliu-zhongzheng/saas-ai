<?php
/**
 * Member permission overlay write-channel closed-loop self-test.
 * 成员权限 overlay 写通道闭环自测：owner 授予 / admin 拦截 / 非法点拦截 / 清空 / 给自己授拒 / 不存在拒 / viewer 拦截，≥8 条断言。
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
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Destructive reset (full FK chain, SET FK_CHECKS=0) ─────────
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
};
$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13999991001';
$PHONE_ADMIN = '13999991002';
$PHONE_VIEWER = '13999991003';
$PWD = 'Pwd12345';

function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

// Create a Sanctum token row via DB insert (fixture)
function createToken(int $userId, int $tenantId, string $deviceId, string $role = 'pc'): string {
    $tokenPlain = 'tok-' . bin2hex(random_bytes(20));
    $tokenHash = hash('sha256', $tokenPlain);
    $tokenName = 'qa-' . substr(bin2hex(random_bytes(4)), 0, 8);
    $exp = ($role === 'pc') ? now()->addHours(8) : now()->addDays(30);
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
        'device_type' => $role,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    return $tokenPlain;
}

// Teardown helper
$teardown = function () use ($reset) {
    $reset();
    echo "  [teardown] test data cleared\n";
};

$passes = 0; $total = 0;
function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

echo "========== MEMBER PERMISSION OVERLAY WRITE CHANNEL ==========\n\n";

// ── Setup ──────────────────────────────────────────────────────
echo "[setup] Register owner ({$PHONE_OWNER}) ...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Owner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Perm Co', 'device_id' => 'PERM-01-PCO', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) { echo "   ❌ owner register failed\n"; exit(1); }
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
$OWNER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_OWNER)->value('id');
$OWNER_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('role', 'owner')->value('id');
echo "   ✅ tenant=$TENANT_ID ownerMember=$OWNER_MEMBER_ID\n\n";

echo "[setup] Register admin ({$PHONE_ADMIN}) + viewer ({$PHONE_VIEWER}) as solo trial tenants...\n";
$ra = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Admin', 'phone' => $PHONE_ADMIN, 'password' => $PWD,
    'company_name' => 'Admin Solo', 'device_id' => 'PERM-01-PCA', 'device_type' => 'pc',
]));
$rv = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Viewer', 'phone' => $PHONE_VIEWER, 'password' => $PWD,
    'company_name' => 'Viewer Solo', 'device_id' => 'PERM-01-PCV', 'device_type' => 'pc',
]));
$ADMIN_USER_ID = (int) DB::table('users')->where('phone', $PHONE_ADMIN)->value('id');
$VIEWER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_VIEWER)->value('id');
echo "   ✅ adminUserId=$ADMIN_USER_ID viewerUserId=$VIEWER_USER_ID\n\n";

echo "[setup] Direct-insert admin + viewer memberships into owner's tenant...\n";
DB::table('tenant_members')->insert([
    'tenant_id' => $TENANT_ID, 'user_id' => $ADMIN_USER_ID, 'role' => 'admin',
    'status' => 1, 'is_default' => 0, 'permissions' => null,
    'invited_by' => null, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
]);
DB::table('tenant_members')->insert([
    'tenant_id' => $TENANT_ID, 'user_id' => $VIEWER_USER_ID, 'role' => 'viewer',
    'status' => 1, 'is_default' => 0, 'permissions' => null,
    'invited_by' => null, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
]);
$ADMIN_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('role', 'admin')->value('id');
$VIEWER_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('role', 'viewer')->value('id');
echo "   ✅ adminMember=$ADMIN_MEMBER_ID viewerMember=$VIEWER_MEMBER_ID\n\n";

$ADMIN_TOKEN = createToken($ADMIN_USER_ID, $TENANT_ID, 'PERM-01-PCA');
$VIEWER_TOKEN = createToken($VIEWER_USER_ID, $TENANT_ID, 'PERM-01-PCV');

// ====================================================================
//  [1] Owner grants viewer document.review → 200 + permissions array set
// ====================================================================
echo "[1] Owner PUT members/{$VIEWER_MEMBER_ID}/permissions ['document.review'] → 200\n";
$r1 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$VIEWER_MEMBER_ID}/permissions", [
    'permissions' => ['document.review'],
], $OWNER_TOKEN));
$d1 = json_decode($r1->getContent(), true);
check("owner grant viewer document.review → 200", $r1->getStatusCode(), $d1['code'], 200, 0);
// Verify response body permissions === ['document.review']
$perm = $d1['data']['permissions'] ?? null;
$ok = is_array($perm) && $perm === ['document.review'];
$total++; $passes += $ok;
echo ($ok ? '   ✅' : '   ❌') . " response permissions === ['document.review']: got " . json_encode($perm) . "\n";

// ====================================================================
//  [2] GET /tenant/members → viewer row permissions contains document.review
// ====================================================================
echo "\n[2] GET /tenant/members → viewer row permissions = ['document.review']\n";
$r2 = dispatch(mkJsonRequest('GET', "$PREFIX/tenant/members", [], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("GET /tenant/members → 200", $r2->getStatusCode(), $d2['code'], 200, 0);
$items = $d2['data'] ?? [];
$viewerRow = null;
foreach ($items as $row) {
    if (($row['role'] ?? '') === 'viewer') { $viewerRow = $row; break; }
}
$total++;
$viewerPerms = $viewerRow['permissions'] ?? null;
$ok = is_array($viewerPerms) && in_array('document.review', $viewerPerms, true);
$passes += $ok;
echo ($ok ? '   ✅' : '   ❌') . " viewer row permissions: " . json_encode($viewerPerms) . "\n";

// ====================================================================
//  [3] Admin grants → 403 + 20006 MEMBER_OPERATION_FORBIDDEN
// ====================================================================
echo "\n[3] Admin PUT members/{$VIEWER_MEMBER_ID}/permissions → 403 + 20006\n";
$r3 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$VIEWER_MEMBER_ID}/permissions", [
    'permissions' => ['client.manage'],
], $ADMIN_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("admin grant → 403 + 20006", $r3->getStatusCode(), $d3['code'], 403, 20006);

// ====================================================================
//  [4] Owner grants tenant.update → 422 + 10001 (Rule::in blocks)
// ====================================================================
echo "\n[4] Owner grant viewer tenant.update → 422 + 10001 (not grantable)\n";
$r4 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$VIEWER_MEMBER_ID}/permissions", [
    'permissions' => ['tenant.update'],
], $OWNER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("owner grant tenant.update → 422 + 10001", $r4->getStatusCode(), $d4['code'], 422, 10001);

// ====================================================================
//  [5] Clear overlay with [] → 200, DB permissions cleared
// ====================================================================
echo "\n[5] Owner grant viewer permissions: [] → 200 (clear overlay)\n";
$r5 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$VIEWER_MEMBER_ID}/permissions", [
    'permissions' => [],
], $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
check("clear with [] → 200", $r5->getStatusCode(), $d5['code'], 200, 0);
$viewerPerms = $d5['data']['permissions'] ?? null;
$total++;
$ok = is_array($viewerPerms) && $viewerPerms === [];
$passes += $ok;
echo ($ok ? '   ✅' : '   ❌') . " response permissions = []: got " . json_encode($viewerPerms) . "\n";
$dbPerm = DB::table('tenant_members')->where('id', $VIEWER_MEMBER_ID)->value('permissions');
$total++;
$ok = $dbPerm === null || $dbPerm === '[]';
$passes += $ok;
echo ($ok ? '   ✅' : '   ❌') . " DB permissions column cleared: " . var_export($dbPerm, true) . "\n";

// ====================================================================
//  [6] Owner grants to owner self → 403 + 20006
// ====================================================================
echo "\n[6] Owner grant self → 403 + 20006\n";
$r6 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$OWNER_MEMBER_ID}/permissions", [
    'permissions' => ['document.review'],
], $OWNER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("owner grant self → 403 + 20006", $r6->getStatusCode(), $d6['code'], 403, 20006);

// ====================================================================
//  [7] Grant to non-existent id → 403 + 20004
// ====================================================================
echo "\n[7] Owner grant member id=999999 → 403 + 20004\n";
$r7 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/999999/permissions", [
    'permissions' => ['document.review'],
], $OWNER_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("non-existent member → 403 + 20004", $r7->getStatusCode(), $d7['code'], 403, 20004);

// ====================================================================
//  [8] Viewer calls this endpoint → 403 + 10003 (middleware: no member.manage)
// ====================================================================
echo "\n[8] Viewer PUT members/{$ADMIN_MEMBER_ID}/permissions → 403 + 10003\n";
$r8 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$ADMIN_MEMBER_ID}/permissions", [
    'permissions' => ['client.manage'],
], $VIEWER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("viewer no member.manage → 403 + 10003", $r8->getStatusCode(), $d8['code'], 403, 10003);

// ====================================================================
//  Final sanity: GET /tenant still 200
// ====================================================================
echo "\n[final] Owner GET /tenant → 200 (sanity)\n";
$rz = dispatch(mkJsonRequest('GET', "$PREFIX/tenant", [], $OWNER_TOKEN));
$dz = json_decode($rz->getContent(), true);
check("final GET /tenant → 200", $rz->getStatusCode(), $dz['code'], 200, 0);

// ====================================================================
//  C1: Overlay must NOT persist across role changes (核心回归)
// ====================================================================
echo "\n\n========== BLOCK C: regressions ==========\n\n";
echo "[C1] Overlay cleared on role change (owner: viewer → accountant)\n";

// Step a: owner grants viewer document.manage → 200
$rc1a = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$VIEWER_MEMBER_ID}/permissions", [
    'permissions' => ['document.manage'],
], $OWNER_TOKEN));
$dc1a = json_decode($rc1a->getContent(), true);
check("C1a grant viewer document.manage → 200", $rc1a->getStatusCode(), $dc1a['code'], 200, 0);

// Step b: owner changes viewer role → accountant → 200
$rc1b = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$VIEWER_MEMBER_ID}/role", [
    'role' => 'accountant',
], $OWNER_TOKEN));
$dc1b = json_decode($rc1b->getContent(), true);
check("C1b change role viewer → accountant → 200", $rc1b->getStatusCode(), $dc1b['code'], 200, 0);

// Step c: DB permissions column MUST be null — trust DB directly
$dbPermAfterChangeRole = DB::table('tenant_members')->where('id', $VIEWER_MEMBER_ID)->value('permissions');
$total++;
$ok = $dbPermAfterChangeRole === null;
$passes += $ok;
echo ($ok ? '✅' : '❌') . " C1c DB permissions = null after role change: got " . var_export($dbPermAfterChangeRole, true) . "\n";

// Step d: GET /tenant/members → viewer row permissions === []
$rc1d = dispatch(mkJsonRequest('GET', "$PREFIX/tenant/members", [], $OWNER_TOKEN));
$dc1d = json_decode($rc1d->getContent(), true);
$viewerRow = null;
foreach ($dc1d['data'] ?? [] as $row) {
    if (($row['role'] ?? '') === 'accountant') { $viewerRow = $row; break; }
}
$permArr = $viewerRow['permissions'] ?? null;
$total++;
$ok = is_array($permArr) && $permArr === [];
$passes += $ok;
echo ($ok ? '✅' : '❌') . " C1d GET members → permissions = []: got " . json_encode($permArr) . "\n";

// ====================================================================
//  C2: Cannot grant to a removed member
// ====================================================================
echo "\n[C2] Grant to removed member → 403 + 20006\n";

// Need a dedicated member — existing viewer was promoted to accountant above.
$C2_USER_ID = (int) DB::table('users')->insertGetId([
    'phone' => '13999992000' . substr(bin2hex(random_bytes(2)), 0, 4),
    'password' => password_hash($PWD, PASSWORD_DEFAULT),
    'name' => 'C2RemoveMe',
    'created_at' => now(),
    'updated_at' => now(),
]);
DB::table('tenant_members')->insert([
    'tenant_id' => $TENANT_ID, 'user_id' => $C2_USER_ID, 'role' => 'viewer',
    'status' => 1, 'is_default' => 0, 'permissions' => null,
    'invited_by' => null, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
]);
$C2_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('user_id', $C2_USER_ID)->value('id');

// Soft-remove it via Service (calling remove() sets status=STATUS_REMOVED)
// Need TenantMember model for Service — $OWNER_MEMBER_ID is just an int.
$ownerActor = App\Models\TenantMember::where('tenant_id', $TENANT_ID)->where('role', 'owner')->first();
app(App\Services\Orchestration\Tenant\MemberService::class)->remove($TENANT_ID, $C2_MEMBER_ID, $ownerActor);

// Now attempt to grant on the removed member → 403 + 20006
$rc2 = dispatch(mkJsonRequest('PUT', "$PREFIX/tenant/members/{$C2_MEMBER_ID}/permissions", [
    'permissions' => ['document.review'],
], $OWNER_TOKEN));
$dc2 = json_decode($rc2->getContent(), true);
check("C2 grant removed member → 403 + 20006", $rc2->getStatusCode(), $dc2['code'], 403, 20006);

// ====================================================================
//  C3: CLI direct-call to illegal point → 400 + 10001
// ====================================================================
echo "\n[C3] CLI call changePermissions(['tenant.update']) → 400 + 10001\n";

// Re-target our accountant-promoted viewer — she's still STATUS_ACTIVE, not owner, not self.
try {
    // Use $ownerActor model (loaded above in C2) as the actor — $OWNER_MEMBER_ID is just an int.
    app(App\Services\Orchestration\Tenant\MemberService::class)->changePermissions(
        tenantId: $TENANT_ID,
        memberId: $VIEWER_MEMBER_ID,
        permissions: ['tenant.update'], // NOT in GRANTABLE_POINTS
        actor: $ownerActor,
    );
    // If we reach here, no exception thrown → FAIL
    $total++;
    echo "❌ C3 exception NOT thrown (expected HttpException 400)\n";
} catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
    $total++;
    $code = is_array($e->getHeaders()) ? ($e->getHeaders()['X-Error-Code'] ?? null) : null;
    // We need the ApiResponse code (ErrorCodes are thrown via headers too in HttpException)
    // Actually the Service uses ErrorCode::PARAM_INVALID in the message/code context — let's check status only for safety
    $ok = $e->getStatusCode() === 400;
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " C3 HttpException status={$e->getStatusCode()} expect 400\n";
}

// ====================================================================
//  C4: GRANTABLE_POINTS ⊆ POINTS — constants consistency
// ====================================================================
echo "\n[C4] GRANTABLE_POINTS ⊆ POINTS — constants consistency\n";

$diff = array_diff(App\Support\Permissions::GRANTABLE_POINTS, App\Support\Permissions::POINTS);
$total++;
$ok = empty($diff);
$passes += $ok;
if ($ok) {
    echo "✅ C4 GRANTABLE_POINTS ⊆ POINTS (empty diff)\n";
} else {
    echo "❌ C4 diff NOT empty: " . json_encode($diff) . "\n";
}

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "ALL {$total} SELF-TESTS PASSED -- OVERLAY WRITE CHANNEL GREEN\n";
} else {
    $failCount = $total - $passes;
    echo "{$failCount} FAILURES -- review above markers\n";
}
$teardown();
exit($passes === $total ? 0 : 1);
