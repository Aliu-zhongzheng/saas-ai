<?php
/**
 * Client minimal closed-loop test: POST + GET /clients (6 assertions).
 * 客户模块最小版自测：POST 建客户 + GET 列表，覆盖 401 守卫、配额、credit_code 唯一、权限。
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
    DB::table('clients')->delete(); // MUST before tenants FK RESTRICT
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete(); // MUST before tenants / tenant_members (FK RESTRICT)
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
};
$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13911112222';
$PHONE_REVIEWER = '13988887777';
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

echo "========== CLIENT UNIT 03 — MINIMAL CLOSED LOOP ==========\n\n";

// ── Setup: register owner (implicitly creates trial tenant + owner membership) ──
echo "[setup] Register owner ({$PHONE_OWNER})...\n";
$ro = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Owner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Client Co', 'device_id' => 'CLIENT-03-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) {
    echo "   ❌ register failed HTTP={$ro->getStatusCode()} code={$do['code']}\n";
    exit(1);
}
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
$QUOTA_ORIGINAL = (int) DB::table('tenants')->where('id', $TENANT_ID)->value('quota_clients');
echo "   ✅ tenantId=$TENANT_ID quota_clients=$QUOTA_ORIGINAL (default 10)\n";

// Register reviewer user (in own trial tenant) — later invited into owner's tenant
echo "[setup] Register reviewer ({$PHONE_REVIEWER})...\n";
$rr = dispatch(mk('POST', "$PREFIX/auth/register", [
    'name' => 'Reviewer', 'phone' => $PHONE_REVIEWER, 'password' => $PWD,
    'company_name' => 'Solo Co', 'device_id' => 'CLIENT-03-PC2', 'device_type' => 'pc',
]));
echo "   ✅ reviewer registered (has own trial tenant)\n";

// Owner invites reviewer → accept-invitation → reviewer joins T1 as reviewer role
echo "[setup] Owner invites reviewer into T1 with role=reviewer...\n";
$ri = dispatch(mk('POST', "$PREFIX/tenant/invitations", [
    'phone' => $PHONE_REVIEWER, 'role' => 'reviewer',
], $OWNER_TOKEN));
$di = json_decode($ri->getContent(), true);
$INV_CODE = $di['data']['code'];
echo "   invite code=$INV_CODE\n";

Cache::flush();
$ra = dispatch(mk('POST', "$PREFIX/auth/accept-invitation", [
    'code' => $INV_CODE, 'phone' => $PHONE_REVIEWER, 'password' => $PWD,
]));
$da = json_decode($ra->getContent(), true);
echo "   accept HTTP={$ra->getStatusCode()} code={$da['code']}\n";

// Now reviewer logs in to get their token (into T1 — their default tenant is still Solo, but they have membership in T1 too)
// Actually we need reviewer's token bound to T1. The switch-tenant flow would work, OR just create a raw Sanctum token.
// Simpler: directly create a token row for the reviewer's user_id with tenant_id=TENANT_ID.
$REVIEWER_USER_ID = (int) DB::table('users')->where('phone', $PHONE_REVIEWER)->value('id');
$REVIEWER_MEMBER_ID = (int) DB::table('tenant_members')
    ->where('tenant_id', $TENANT_ID)
    ->where('user_id', $REVIEWER_USER_ID)
    ->value('id');

// Create Sanctum token via model — easiest: use DB insert since this is a test fixture
$tokenPlain = 'rv-' . bin2hex(random_bytes(20));
$tokenHash = hash('sha256', $tokenPlain);
$tokenName = 'reviewer-test-' . substr(bin2hex(random_bytes(4)), 0, 8);
DB::table('personal_access_tokens')->insert([
    'tokenable_type' => 'App\\Models\\User',
    'tokenable_id' => $REVIEWER_USER_ID,
    'name' => $tokenName,
    'token' => $tokenHash,
    'abilities' => '["*"]',
    'last_used_at' => now(),
    'expires_at' => now()->addHours(8),
    'tenant_id' => $TENANT_ID,
    'device_id' => 'CLIENT-03-PC2',
    'device_type' => 'pc',
    'created_at' => now(),
    'updated_at' => now(),
]);
$REVIEWER_TOKEN = $tokenPlain;
echo "   ✅ reviewer token created (memberId=$REVIEWER_MEMBER_ID)\n\n";

// ====================================================================
//  Assertion 1: No token → 401 + 10002
// ====================================================================
echo "[1] POST /api/v1/clients WITHOUT token → 401 + code=10002\n";
$r1 = dispatch(mk('POST', "$PREFIX/clients", [
    'name' => 'NoAuth Co', 'taxpayer_type' => 1, 'accounting_standard' => 1,
]));
$d1 = json_decode($r1->getContent(), true);
check("no token → 401+10002", $r1->getStatusCode(), $d1['code'], 401, 10002);

// ====================================================================
//  Assertion 2: Owner creates client → 201 + data.id present
// ====================================================================
echo "\n[2] Owner POST /clients → 201 + data.id exists\n";
$r2 = dispatch(mk('POST', "$PREFIX/clients", [
    'name' => 'Alpha Tech Ltd',
    'credit_code' => '911101082019010123',
    'tax_no' => '110108MA01CLIENT1',
    'taxpayer_type' => 2,
    'industry' => 'software',
    'accounting_standard' => 2,
    'legal_person' => 'Zhang San',
    'contact_name' => 'Li Si',
    'contact_phone' => '13600001111',
    'service_items' => ['bookkeeping', 'tax_filing'],
    'monthly_fee' => 5000.00,
    'remark' => 'first client',
], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("owner create → 201", $r2->getStatusCode(), $d2['code'], 201, 0);
$hasId = ! empty($d2['data']['id']);
echo ($hasId ? '   ✅' : '   ❌') . " data.id present: id=" . ($d2['data']['id'] ?? 'MISSING') . "\n";
$passes += ($hasId ? 1 : 0); $total++;
$CLIENT_ID = $d2['data']['id'];

// Verify: owner_member_id defaulted to owner (client 2 needs this too)
$ownerMemberId = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('role', 'owner')->value('id');
$actualOwnerMemberId = DB::table('clients')->where('id', $CLIENT_ID)->value('owner_member_id');
echo ((int) $actualOwnerMemberId === $ownerMemberId ? '   ✅' : '   ❌') . " owner_member_id defaulted to owner's member id ($ownerMemberId)\n";
$passes += ((int) $actualOwnerMemberId === $ownerMemberId ? 1 : 0); $total++;

// service_start_date defaulted to today
$actualStartDate = DB::table('clients')->where('id', $CLIENT_ID)->value('service_start_date');
echo ($actualStartDate === today()->toDateString() ? '   ✅' : '   ❌') . " service_start_date defaulted to today: $actualStartDate\n";
$passes += ($actualStartDate === today()->toDateString() ? 1 : 0); $total++;

// ====================================================================
//  Assertion 3: Duplicate credit_code → 409 + 30001
// ====================================================================
echo "\n[3] Duplicate credit_code → 409 + 30001\n";
$r3 = dispatch(mk('POST', "$PREFIX/clients", [
    'name' => 'Beta Tech Ltd',
    'credit_code' => '911101082019010123', // same as [2]
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
], $OWNER_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("duplicate credit_code → 409 + 30001", $r3->getStatusCode(), $d3['code'], 409, 30001);

// ====================================================================
//  Assertion 4: GET list → 200 + items/total/page/per_page/last_page
// ====================================================================
echo "\n[4] GET /api/v1/clients → 200 + paginated envelope\n";
$r4 = dispatch(mk('GET', "$PREFIX/clients", [], $OWNER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("GET list → 200", $r4->getStatusCode(), $d4['code'], 200, 0);
$data = $d4['data'] ?? [];
$hasKeys = isset($data['items'], $data['total'], $data['page'], $data['per_page'], $data['last_page']);
$totalGte1 = ($data['total'] ?? 0) >= 1;
echo ($hasKeys ? '   ✅' : '   ❌') . " paginated keys present (items/total/page/per_page/last_page)\n";
$passes += ($hasKeys ? 1 : 0); $total++;
echo ($totalGte1 ? '   ✅' : '   ❌') . " total >= 1: total=" . ($data['total'] ?? 0) . "\n";
$passes += ($totalGte1 ? 1 : 0); $total++;

// ====================================================================
//  Assertion 5: Quota exhausted → 409 + 20002 (temp set quota_clients=1)
// ====================================================================
echo "\n[5] quota_clients=1 → second create → 409 + 20002 → restore original\n";
DB::table('tenants')->where('id', $TENANT_ID)->update(['quota_clients' => 1]);
$r5 = dispatch(mk('POST', "$PREFIX/clients", [
    'name' => 'Gamma Tech Ltd',
    'credit_code' => '911101082019020234', // new, non-duplicate
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
], $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
check("quota exhausted → 409 + 20002", $r5->getStatusCode(), $d5['code'], 409, 20002);
// Restore original quota
DB::table('tenants')->where('id', $TENANT_ID)->update(['quota_clients' => $QUOTA_ORIGINAL]);
echo "   ✅ quota restored to $QUOTA_ORIGINAL\n";

// ====================================================================
//  Assertion 6: reviewer (no client.manage) → 403 + 10003
// ====================================================================
echo "\n[6] reviewer role POST /clients → 403 + 10003\n";
$r6 = dispatch(mk('POST', "$PREFIX/clients", [
    'name' => 'Reviewer Attempt Co',
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
], $REVIEWER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("reviewer no perm → 403 + 10003", $r6->getStatusCode(), $d6['code'], 403, 10003);

// ====================================================================
//  Assertion 7: soft-deleted client with same credit_code → still 409 + 30001
// ====================================================================
echo "\n[7] Soft-deleted client + same credit_code → still 409 + 30001\n";
$SOFT_DEL_CODE = '911101082019030345';
// First create a fresh client with this code
$r7a = dispatch(mk('POST', "$PREFIX/clients", [
    'name' => 'Delta SoftDelete Co',
    'credit_code' => $SOFT_DEL_CODE,
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
], $OWNER_TOKEN));
$d7a = json_decode($r7a->getContent(), true);
$SOFT_DEL_ID = $d7a['data']['id'] ?? null;
if ($r7a->getStatusCode() !== 201) {
    echo "   ❌ setup create failed HTTP={$r7a->getStatusCode()} code={$d7a['code']}\n";
    exit(1);
}
echo "   created client id=$SOFT_DEL_ID credit_code=$SOFT_DEL_CODE\n";

// Now soft-delete it via Eloquent SoftDeletes
$del = App\Models\Client::where('id', $SOFT_DEL_ID)->first();
if (! $del) {
    echo "   ❌ cannot find client to soft-delete\n";
    exit(1);
}
$del->delete(); // sets deleted_at — SoftDeletes trait

// Verify: DB row now has deleted_at set
$hasDeletedAt = (bool) DB::table('clients')->where('id', $SOFT_DEL_ID)->whereNotNull('deleted_at')->exists();
echo ($hasDeletedAt ? '   ✅' : '   ❌') . " soft-delete effective: deleted_at IS NOT NULL\n";
$passes += ($hasDeletedAt ? 1 : 0); $total++;

// Now try POST /clients with SAME credit_code → expect 409 + 30001 (not 500)
$r7b = dispatch(mk('POST', "$PREFIX/clients", [
    'name' => 'Delta Rebuild Co (should be blocked)',
    'credit_code' => $SOFT_DEL_CODE,
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
], $OWNER_TOKEN));
$d7b = json_decode($r7b->getContent(), true);
check("soft-deleted credit_code → 409 + 30001 (not 500)", $r7b->getStatusCode(), $d7b['code'], 409, 30001);

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL CLIENT UNIT 03 SELF-TESTS PASSED — POST+GET /clients closed loop green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
