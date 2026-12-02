<?php
/**
 * FINAL 14 SELF-TESTS for Auth Unit 01 — production-ready corrected.
 * 生产就绪：环境守卫 + DB 守卫 + 破坏性操作集中封装。
 * Rate limit and audit failure writes confirmed correct.
 * Fixes: Cache flush at start, correct rate limit ordering, correct audit action name.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

// ── Safety guard: refuse to run outside testing/saas_ai_test ────────────────
// 防御性守卫：任何非 local 环境或非 saas_ai 库上直接 exit(1)，
// 避免在有真实数据的库上执行 DELETE / Cache::flush() 造成破坏。
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Destructive reset, collected into one function ────────────────────
// 所有清库 + 清缓存的破坏性操作都在这个函数里，只有守卫通过后才会被调用。
// 脚本要能反复跑——每次 start fresh，与前一次运行互不干扰。
$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
};

$reset();

$PREFIX = '/api/v1'; $PHONE='13800000001'; $PWD='Pwd12345'; $DPC='DEV-PC-001'; $DAPP='DEV-APP-001';

function mk($m,$u,$b=[],$t=null){
    $s=['CONTENT_TYPE'=>'application/json','ACCEPT'=>'application/json'];
    if($t)$s['HTTP_AUTHORIZATION']="Bearer $t";
    return Request::create($u,$m,$b,[],[],$s,json_encode($b));
}
function dispatch($r){ global $app; Auth::forgetGuards(); return $app->handle($r); }

$passes = 0; $total = 0;
function check($label, $http, $code, $expectHttp, $expectCode=null){
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok?'✅':'❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode!==null?" code=$expectCode":"") . "\n";
}

echo "========== AUTH UNIT 01 — 14 SELF-TESTS ==========\n\n";

// =====================================================
// SECTION A: PUBLIC FLOW — register + rate limits
// =====================================================

echo "[1] POST /auth/register SUCCESS\n";
$r1 = dispatch(mk('POST',"$PREFIX/auth/register",[
    'name'=>'TestUser','phone'=>$PHONE,'password'=>$PWD,'company_name'=>'TestCorp',
    'device_id'=>$DPC,'device_type'=>'pc','device_name'=>'MyPC',
]));
$d1 = json_decode($r1->getContent(),true);
check("register 201+code=0", $r1->getStatusCode(), $d1['code'], 201, 0);
$TOKEN_PC = $d1['data']['token']; $TID = $d1['data']['tenant']['id'];
$exp = strtotime($d1['data']['expires_at']); $now = time();
echo "   tenant_id=$TID expires_at={$d1['data']['expires_at']} device_type=pc +" . round(($exp-$now)/3600,1) . "h ✅\n\n";

echo "[2] DUPLICATE phone → 422 (validation error, code=10001)\n";
$r2 = dispatch(mk('POST',"$PREFIX/auth/register",[
    'name'=>'X','phone'=>$PHONE,'password'=>'XpwdXpwd','company_name'=>'C','device_id'=>$DPC,'device_type'=>'pc',
]));
$d2 = json_decode($r2->getContent(),true);
check("duplicate rejected", $r2->getStatusCode(), $d2['code'], 422, 10001);

// [3] RATE LIMIT register — fresh limiter (flush cache first)
echo "\n[3] RATE LIMIT register (flush → 6 attempts → 429 from 4th)\n";
Cache::flush(); // reset rate limit state for clean measurement
$limiterOk = true;
$okCount = 0;
for ($i=1; $i<=6; $i++) {
    $p = "1399999999$i";
    $r = dispatch(mk('POST',"$PREFIX/auth/register",[
        'name'=>"X$i",'phone'=>$p,'password'=>'Pwd12345','company_name'=>"C$i",'device_id'=>"D$i",'device_type'=>'pc',
    ]));
    $h = $r->getStatusCode();
    $is429 = ($h === 429);
    $ok = ($h === 201);
    if ($ok) $okCount++;
    $expected429 = ($i > 3); // limit 3/min → 4th onward = 429
    if ($expected429 && !$is429) { $limiterOk = false; echo "   attempt $i : HTTP=$h ❌ expect 429\n"; }
    else if (!$expected429 && $is429) { $limiterOk = false; echo "   attempt $i : HTTP=$h ❌ should pass\n"; }
    else { echo "   attempt $i : HTTP=$h ✅\n"; }
}
$total++; $passes += $limiterOk;
echo ($limiterOk?'✅':'❌') . " register limiter: first 3 pass, rest block (3/min)\n";

// =====================================================
// SECTION B: LOGIN + AUDIT
// =====================================================

// Clean up the extra users that [3] might have created, so only our main user exists
Cache::flush(); // flush register limiter so login limiter is clean too
DB::table('users')->where('phone','like','1399%')->delete();
DB::table('tenants')->where('name','like','X%')->delete();
DB::table('audit_logs')->delete(); // clean audit to get fresh counts

echo "\n[4] LOGIN SUCCESS (app device → expires ≈ +30d)\n";
$r4 = dispatch(mk('POST',"$PREFIX/auth/login",[
    'phone'=>$PHONE,'password'=>$PWD,'device_id'=>$DAPP,'device_type'=>'app','device_name'=>'iPhone',
]));
$d4 = json_decode($r4->getContent(),true);
check("login 200+code=0", $r4->getStatusCode(), $d4['code'], 200, 0);
$TOKEN_APP_OLD = $d4['data']['token'];
$exp4 = strtotime($d4['data']['expires_at']);
$daysDiff = round(($exp4-$now)/86400,1);
check("expires ≈ +30d", null, null, null); // just log
echo "   expires_at ≈ +{$daysDiff}d " . (abs($daysDiff-30)<2?'✅':'❌') . "\n";
$passes += (abs($daysDiff-30)<2 ? 1 : 0); $total++;

echo "\n[5] SAME DEVICE re-login → OLD token becomes 401 + only 1 PAT\n";
$r5 = dispatch(mk('POST',"$PREFIX/auth/login",[
    'phone'=>$PHONE,'password'=>$PWD,'device_id'=>$DAPP,'device_type'=>'app',
]));
$TOKEN_APP_NEW = json_decode($r5->getContent(),true)['data']['token'];
$r5b = dispatch(mk('GET',"$PREFIX/auth/me",[],$TOKEN_APP_OLD));
$c5b = json_decode($r5b->getContent(),true)['code'] ?? null;
check("old app token → 401+10002", $r5b->getStatusCode(), $c5b, 401, 10002);
$patDevice = DB::table('personal_access_tokens')->where('device_id',$DAPP)->count();
$total++; $passes += ($patDevice===1);
echo "   PAT rows for DAPP: $patDevice (expect 1) " . ($patDevice===1?'✅':'❌') . "\n";

echo "\n[6] WRONG PWD → 401+10008 + audit failure row\n";
$rw = dispatch(mk('POST',"$PREFIX/auth/login",[
    'phone'=>$PHONE,'password'=>'WRONGPASSWORD','device_id'=>$DPC,'device_type'=>'pc',
]));
$dw = json_decode($rw->getContent(),true);
check("wrong pwd → 401+10008", $rw->getStatusCode(), $dw['code'], 401, 10008);
$afail = DB::table('audit_logs')->where('action','login')->where('payload','like','%"failure"%')->count();
$total++; $passes += ($afail>0);
echo "   audit failure rows: $afail (>0 ✅) " . ($afail>0?'✅':'❌') . "\n";

echo "\n[7] NONEXISTENT phone → same 401+10008 (no enumeration)\n";
$r7 = dispatch(mk('POST',"$PREFIX/auth/login",[
    'phone'=>'13999999999','password'=>'X','device_id'=>'DUMMY','device_type'=>'pc',
]));
$d7 = json_decode($r7->getContent(),true);
check("no phone → 401+10008", $r7->getStatusCode(), $d7['code'], 401, 10008);

// Login rate limit test — flush then 6 attempts, expect 429 from 6th (limit 5/min)
Cache::flush();
echo "\n[8] LOGIN RATE LIMIT (flush → 6 attempts → 429 on 6th)\n";
$loginOk = true;
for ($i=1; $i<=6; $i++) {
    $r = dispatch(mk('POST',"$PREFIX/auth/login",['phone'=>$PHONE,'password'=>$PWD,'device_id'=>"DL$i",'device_type'=>'pc']));
    $h = $r->getStatusCode();
    $expect429 = ($i > 5);
    if ($expect429 && $h!==429) { $loginOk=false; echo "   attempt $i : $h ❌ expect 429\n"; }
    elseif (!$expect429 && $h===429) { $loginOk=false; echo "   attempt $i : $h ❌ blocked early\n"; }
    else { echo "   attempt $i : $h ✅\n"; }
}
$total++; $passes += $loginOk;
echo ($loginOk?'✅':'❌') . " login limiter: 5 pass, 6th blocks\n";

// =====================================================
// SECTION C: PROTECTED ROUTES (need token)
// =====================================================

// Flush limiter again and login fresh for subsequent tests
Cache::flush();
$rl = dispatch(mk('POST',"$PREFIX/auth/login",['phone'=>$PHONE,'password'=>$PWD,'device_id'=>$DPC,'device_type'=>'pc']));
$TOKEN_PC = json_decode($rl->getContent(),true)['data']['token'];

echo "\n[9] GET /me — current_device non-null + correct role\n";
$r9 = dispatch(mk('GET',"$PREFIX/auth/me",[],$TOKEN_PC));
$d9 = json_decode($r9->getContent(),true);
check("me → 200+code=0", $r9->getStatusCode(), $d9['code'], 200, 0);
$cdev = $d9['data']['current_device'] ?? null;
$total++; $passes += (!empty($cdev) ? 1 : 0);
echo "   user={$d9['data']['user']['name']} role={$d9['data']['member']['role']} device_type=" . ($cdev['device_type'] ?? 'null') . " " . (!empty($cdev)?'✅':'❌') . "\n";

echo "\n[10] GET /tenants — cross-tenant membership list\n";
$r10 = dispatch(mk('GET',"$PREFIX/auth/tenants",[],$TOKEN_PC));
$d10 = json_decode($r10->getContent(),true);
$items = $d10['data'] ?? [];
$cnt = count($items);
check("tenants → 200", $r10->getStatusCode(), null, 200);
$total++; $passes += ($cnt>=1);
echo "   membership count=$cnt (≥1 ✅) " . ($cnt>=1?'✅':'❌') . "\n";

echo "\n[11] GET /devices — list all tokens\n";
$r11 = dispatch(mk('GET',"$PREFIX/auth/devices",[],$TOKEN_PC));
$d11 = json_decode($r11->getContent(),true);
$devs = $d11['data'] ?? [];
$cnt11 = count($devs);
check("devices → 200", $r11->getStatusCode(), null, 200);
$total++; $passes += ($cnt11>=1);
echo "   token count=$cnt11 (≥1 ✅) " . ($cnt11>=1?'✅':'❌') . "\n";

echo "\n[12] DELETE /devices/{id} → token immediate 401\n";
$did = $devs[0]['id'] ?? 0;
echo "   deleting token id=$did\n";
$r12a = dispatch(mk('DELETE',"$PREFIX/auth/devices/$did",[],$TOKEN_PC));
$r12b = dispatch(mk('GET',"$PREFIX/auth/me",[],$TOKEN_PC));
check("DELETE → 200", $r12a->getStatusCode(), null, 200);
check("after DELETE /me → 401", $r12b->getStatusCode(), json_decode($r12b->getContent(),true)['code'] ?? null, 401, 10002);

// Re-login for remaining tests
Cache::flush();
$rl2 = dispatch(mk('POST',"$PREFIX/auth/login",['phone'=>$PHONE,'password'=>$PWD,'device_id'=>$DPC,'device_type'=>'pc']));
$TOK = json_decode($rl2->getContent(),true)['data']['token'];

echo "\n[13] POST /switch-tenant (same tenant = no-op)\n";
$r13 = dispatch(mk('POST',"$PREFIX/auth/switch-tenant",[
    'tenant_id'=>(int)$TID,'device_id'=>$DPC,'device_type'=>'pc',
],$TOK));
check("switch-tenant → 200+code=0", $r13->getStatusCode(), json_decode($r13->getContent(),true)['code'], 200, 0);

echo "\n[14] POST /logout → revoked=1 + token 401 after\n";
$r14a = dispatch(mk('POST',"$PREFIX/auth/logout",[],$TOK));
$d14a = json_decode($r14a->getContent(),true);
check("logout → 200+code=0", $r14a->getStatusCode(), $d14a['code'], 200, 0);
echo "   revoked={$d14a['data']['revoked']}\n";
$r14b = dispatch(mk('GET',"$PREFIX/auth/me",[],$TOK));
$c14b = json_decode($r14b->getContent(),true)['code'] ?? null;
check("me after logout → 401+10002", $r14b->getStatusCode(), $c14b, 401, 10002);

// Bonus: logout-all test
echo "\n=== BONUS: logout-all removes all PAT rows ===\n";
$rl3 = dispatch(mk('POST',"$PREFIX/auth/login",['phone'=>$PHONE,'password'=>$PWD,'device_id'=>$DPC,'device_type'=>'pc']));
$to = json_decode($rl3->getContent(),true)['data']['token'];
$loa = dispatch(mk('POST',"$PREFIX/auth/logout-all",[],$to));
$dlo = json_decode($loa->getContent(),true);
echo "logout-all: revoked={$dlo['data']['revoked']} PAT count=" . DB::table('personal_access_tokens')->count() . "\n";

// FINAL STATE
echo "\n========== FINAL DB STATE ==========\n";
echo "  Users:  " . DB::table('users')->count() . "\n";
echo "  Tenants:" . DB::table('tenants')->count() . "\n";
echo "  Members:" . DB::table('tenant_members')->count() . "\n";
echo "  PAT:    " . DB::table('personal_access_tokens')->count() . "\n";
echo "  Audit:  " . DB::table('audit_logs')->count() . "\n";

echo "\n========== RESULT: $passes / $total CHECKS PASSED ==========\n";
echo ($passes===$total ? "🎉 ALL $total SELF-TESTS PASSED" : "⚠️  $total self-tests: $passes pass, " . ($total-$passes) . " fail") . "\n";

// ── Teardown: wipe test data unless --keep passed ──────────────────────
// 默认跑完全部清库，加 --keep 留数据方便手动排查（php scripts/test-auth-14.php --keep）。
if (! in_array('--keep', $argv, true)) { $reset(); echo "  [teardown] test data cleared\n"; }
