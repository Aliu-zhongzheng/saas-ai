<?php
/**
 * GET + PUT /tenant closed-loop self-tests.
 * 4 assertions: GET 无 token → 401; register+GET → 200; PUT 更新字段 → 200; GET 验证字段已变。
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

// ── Destructive reset ────────────────────────────────────────────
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
$PHONE = '13911112222';
$PWD = 'Pwd12345';
$DPC = 'TENANT-UNIT-PC';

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

echo "========== TENANT UNIT 02 — GET + PUT /tenant CLOSED LOOP ==========\n\n";

// ── [1] No token → 401 + 10002 ────────────────────────────────
echo "[1] GET /api/v1/tenant WITHOUT token → 401 + code=10002\n";
$r1 = dispatch(mk('GET', "$PREFIX/tenant"));
$d1 = json_decode($r1->getContent(), true);
check("no token → 401+10002", $r1->getStatusCode(), $d1['code'], 401, 10002);

echo "\n[2] Register fresh user → token + GET /tenant → 200 + quotas.members limit=2 used=1\n";
$r2 = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'TenantTest', 'phone' => $PHONE, 'password' => $PWD,
    'company_name' => 'Unit02 Test', 'device_id' => $DPC, 'device_type' => 'pc',
]));
$d2 = json_decode($r2->getContent(), true);
if ($r2->getStatusCode() !== 201) {
    echo "   ❌ register failed HTTP={$r2->getStatusCode()} code={$d2['code']} msg={$d2['message']}\n";
    exit(1);
}
$TOKEN = $d2['data']['token'];
echo "   ✅ register 201 token obtained\n";

$r3 = dispatch(mk('GET', "$PREFIX/tenant", [], $TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("GET /tenant → 200", $r3->getStatusCode(), $d3['code'], 200, 0);

$data = $d3['data'] ?? [];
$quotas = $data['quotas'] ?? [];
$membersQuota = $quotas['members'] ?? [];
$limitOk = ($membersQuota['limit'] === 2);
$usedOk = ($membersQuota['used'] === 1);
echo ($limitOk ? '   ✅' : '   ❌') . " members.limit=2 (quota_members default)\n";
echo ($usedOk ? '   ✅' : '   ❌') . " members.used=1 (owner just registered)\n";
$passes += ($limitOk ? 1 : 0) + ($usedOk ? 1 : 0);
$total += 2;

// ── [3] PUT /tenant — owner updates basic fields → 200 ───────
echo "\n[3] PUT /api/v1/tenant (owner) → update short_name + contact_email → 200\n";
$NEW_SHORT = '代账简化版';
$NEW_EMAIL = 'ops@unit02.test';
$r4 = dispatch(mk('PUT', "$PREFIX/tenant", [
    'short_name' => $NEW_SHORT,
    'contact_email' => $NEW_EMAIL,
], $TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("PUT /tenant → 200", $r4->getStatusCode(), $d4['code'], 200, 0);

// ── [4] GET /tenant again → verify fields persisted ─────────
echo "\n[4] GET /api/v1/tenant again → verify PUT persisted short_name + contact_email\n";
$r5 = dispatch(mk('GET', "$PREFIX/tenant", [], $TOKEN));
$d5 = json_decode($r5->getContent(), true);
$data2 = $d5['data'] ?? [];
$contact = $data2['contact'] ?? [];

$shortOk = ($data2['short_name'] === $NEW_SHORT);
$emailOk = ($contact['contact_email'] === $NEW_EMAIL);
echo ($shortOk ? '   ✅' : '   ❌') . " short_name persisted: got " . var_export($data2['short_name'], true) . " expect '$NEW_SHORT'\n";
echo ($emailOk ? '   ✅' : '   ❌') . " contact_email persisted: got " . var_export($contact['contact_email'], true) . " expect '$NEW_EMAIL'\n";
$passes += ($shortOk ? 1 : 0) + ($emailOk ? 1 : 0);
$total += 2;

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL " . $total . " SELF-TESTS PASSED — GET+PUT /tenant closed loop green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
