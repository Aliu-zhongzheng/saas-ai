<?php
/**
 * Unit 10 usage panel — summary / trend / tasks (read-only).
 *
 * Covers (U1-U28, ≥24 required):
 *   U1  空租户 summary → 200 + calls=0 + by_type=[] + cost=0
 *   U2  空租户 trend days=30 → 30 个点全 0
 *   U3  空租户 tasks → items=[] + total=0
 *   U4  造 3 条 billable usage
 *   U5  summary calls=3
 *   U6  summary totals.total_tokens = 三条之和（脚本内自己算）
 *   U7  summary totals.cost = 三条 billable cost 之和，保留 4 位
 *   U8  by_type 长度=2，kb_query.calls=2，ocr_extract.calls=1
 *   U9  by_type 各项 pct 之和 = 100 ± 0.5
 *   U10 by_member 长度=2，owner member calls=2
 *   U11 quota.tokens_used === totals.total_tokens
 *   U12 quota.used_pct 计算正确
 *   U13 造一条 is_billable=0 → cost 不含它、non_billable_calls=1
 *   U14 造一条上月记录 → 本月 summary 不含
 *   U15 period=2026-13 → 422 + 10001
 *   U16 period=abc → 422 + 10001
 *   U17 period 缺省 → 等价当月
 *   U18 trend days=7 → 恰好 7 个点 + 升序
 *   U19 days=13 → 422 + 10001
 *   U20 跨租户：T2 调 summary → 全 0
 *   U21 viewer 调 summary → 403 + 10003
 *   U22 accountant 调 summary → 200
 *   U23 未登录 → 401 + 10002
 *   U24 tasks per_page=2 → items=2 + total + last_page
 *   U25 tasks per_page=1000 → 422
 *   U26 tasks task_type=nonsense → 422
 *   U27 只读性：三个接口各调一次后 usage_records 行数不变
 *   U28 精度：cost_amount=0.0015×3 → cost === 0.0045
 *
 * 纯 DB 插入假数据 + 走全管道，零真实 API 调用。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('audit_logs')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
};
$reset();

function check($label, $ok) {
    global $passes, $total;
    $total++; $passes += $ok;
    echo ($ok ? '  ✅' : '  ❌') . " {$label}\n";
}
function buildRequestWithContext(string $method, string $url, array $query, int $tenantId, string $token): Request {
    $qs = http_build_query($query);
    $fullUrl = $qs !== '' ? $url . '?' . $qs : $url;
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    return Request::create($fullUrl, $method, [], [], [], $s, null);
}
function dispatchFix(Request $r) {
    global $app;
    \Illuminate\Support\Facades\Auth::forgetGuards();
    return $app->handle($r);
}
function jsonBody($resp): array { return json_decode($resp->getContent(), true) ?? []; }
/**
 * 造一条 ai_tasks 记录（所有 NOT NULL 列都填），返回 id。
 * idempotency_key 必须 36 字符，用 Str::uuid() 生成。
 */
function mkAiTask(int $tenantId, string $type, int $memberId, $occurredAt): int {
    DB::table('ai_tasks')->insert([
        'tenant_id'   => $tenantId,
        'type'        => $type,
        'status'      => AiTask::STATUS_SUCCESS,
        'provider'    => 'deepseek',
        'model'       => 'deepseek-flash',
        'priority'    => 0,
        'prompt_version' => 'test-v1',
        'input_tokens'  => 0,
        'output_tokens' => 0,
        'total_tokens'  => 0,
        'cost_amount'   => 0,
        'latency_ms'    => 0,
        'retry_count'   => 0,
        'idempotency_key' => \Illuminate\Support\Str::uuid()->toString(),
        'requested_by'  => $memberId,
        'queued_at'     => $occurredAt,
        'started_at'    => $occurredAt,
        'finished_at'   => $occurredAt,
        'created_at'    => $occurredAt,
        'updated_at'    => $occurredAt,
    ]);
    return (int) DB::getPdo()->lastInsertId();
}

echo "\n========== UNIT 10 USAGE PANEL ==========\n\n";
$passes = 0; $total = 0;
$fatal = false;

try {
    // ── Fixture ────────────────────────────────────────────
    $PHOWNER1 = '13911110011'; $PHACC = '13911110012';
    $PHVIEWER = '13911110013'; $PHOWNER2 = '13911110021';
    $hashedPwd = password_hash('Pwd12345', PASSWORD_BCRYPT);

    DB::table('users')->insert([
        ['name'=>'T1Owner',  'phone'=>$PHOWNER1,'password'=>$hashedPwd,'email'=>$PHOWNER1.'@t.local', 'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
        ['name'=>'T1Acc',    'phone'=>$PHACC,    'password'=>$hashedPwd,'email'=>$PHACC.'@t.local',     'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
        ['name'=>'T1Viewer', 'phone'=>$PHVIEWER, 'password'=>$hashedPwd,'email'=>$PHVIEWER.'@t.local',  'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
        ['name'=>'T2Owner',  'phone'=>$PHOWNER2, 'password'=>$hashedPwd,'email'=>$PHOWNER2.'@t.local',  'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
    ]);
    $U1_ID = (int) DB::table('users')->where('phone',$PHOWNER1)->value('id');
    $UA_ID = (int) DB::table('users')->where('phone',$PHACC)->value('id');
    $UV_ID = (int) DB::table('users')->where('phone',$PHVIEWER)->value('id');
    $U2_ID = (int) DB::table('users')->where('phone',$PHOWNER2)->value('id');

    DB::table('tenants')->insert([
        ['code'=>'T1USG'.date('md').mt_rand(1000,9999),'name'=>'T1 Usage Tenant','contact_name'=>'T1Owner','contact_phone'=>$PHOWNER1,'plan_code'=>'trial','plan_started_at'=>now()->toDateString(),'plan_expires_at'=>now()->addDays(14)->toDateString(),'quota_tokens_monthly'=>1000000,'created_at'=>now(),'updated_at'=>now()],
        ['code'=>'T2USG'.date('md').mt_rand(1000,9999),'name'=>'T2 Usage Tenant','contact_name'=>'T2Owner','contact_phone'=>$PHOWNER2,'plan_code'=>'trial','plan_started_at'=>now()->toDateString(),'plan_expires_at'=>now()->addDays(14)->toDateString(),'quota_tokens_monthly'=>1000000,'created_at'=>now(),'updated_at'=>now()],
    ]);
    $T1_ID = (int) DB::table('tenants')->where('contact_phone',$PHOWNER1)->value('id');
    $T2_ID = (int) DB::table('tenants')->where('contact_phone',$PHOWNER2)->value('id');

    DB::table('tenant_members')->insert([
        ['tenant_id'=>$T1_ID,'user_id'=>$U1_ID,'role'=>'owner',     'status'=>1,'is_default'=>1,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
        ['tenant_id'=>$T1_ID,'user_id'=>$UA_ID,'role'=>'accountant','status'=>1,'is_default'=>0,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
        ['tenant_id'=>$T1_ID,'user_id'=>$UV_ID,'role'=>'viewer',   'status'=>1,'is_default'=>0,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
        ['tenant_id'=>$T2_ID,'user_id'=>$U2_ID,'role'=>'owner',    'status'=>1,'is_default'=>1,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
    ]);
    $M1_ID = (int) DB::table('tenant_members')->where('tenant_id',$T1_ID)->where('user_id',$U1_ID)->value('id');
    $MA_ID = (int) DB::table('tenant_members')->where('tenant_id',$T1_ID)->where('user_id',$UA_ID)->value('id');
    $MV_ID = (int) DB::table('tenant_members')->where('tenant_id',$T1_ID)->where('user_id',$UV_ID)->value('id');
    $M2_ID = (int) DB::table('tenant_members')->where('tenant_id',$T2_ID)->where('user_id',$U2_ID)->value('id');

    $svcTok = app(\App\Services\Orchestration\Auth\SessionTokenService::class);
    $ownerToken   = $svcTok->createToken(\App\Models\User::query()->findOrFail($U1_ID), $T1_ID, 'dev-own-usage', 'pc')['token'];
    $accToken     = $svcTok->createToken(\App\Models\User::query()->findOrFail($UA_ID), $T1_ID, 'dev-acc-usage', 'pc')['token'];
    $viewerToken  = $svcTok->createToken(\App\Models\User::query()->findOrFail($UV_ID), $T1_ID, 'dev-viw-usage', 'pc')['token'];
    $ownerTokenT2 = $svcTok->createToken(\App\Models\User::query()->findOrFail($U2_ID), $T2_ID, 'dev-own-usage2', 'pc')['token'];

    echo "fixture: T1={$T1_ID} T2={$T2_ID} owner={$M1_ID} acc={$MA_ID} viewer={$MV_ID}\n";

    // ─── U1/U2/U3: 空数据 ──────────────────────────────────
    echo "─── U1/U2/U3: empty tenant ───\n";
    $resp1 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b1 = jsonBody($resp1);
    check("U1 HTTP=200 code=0", $resp1->getStatusCode() === 200 && ($b1['code'] ?? -1) === 0);
    $d1 = $b1['data'] ?? [];
    check("U1 calls=0", ($d1['totals']['calls'] ?? -1) === 0);
    check("U1 total_tokens=0", ($d1['totals']['total_tokens'] ?? -1) === 0);
    check("U1 cost=0", bccomp((string)($d1['totals']['cost'] ?? -1), '0.0000', 4) === 0);
    check("U1 by_type=[]", ($d1['by_type'] ?? null) === []);
    check("U1 by_member=[]", ($d1['by_member'] ?? null) === []);
    check("U1 quota not null", isset($d1['quota']) && is_array($d1['quota']));

    $resp2 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/trend', ['days'=>30], $T1_ID, $ownerToken));
    $b2 = jsonBody($resp2);
    check("U2 HTTP=200", $resp2->getStatusCode() === 200);
    $pts = $b2['data']['points'] ?? [];
    check("U2 恰好 30 个点", count($pts) === 30);
    $allZero = true;
    foreach ($pts as $p) {
        if (($p['calls'] ?? 1) !== 0 || ($p['total_tokens'] ?? 1) !== 0) { $allZero = false; break; }
    }
    check("U2 全 0", $allZero);

    $resp3 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/tasks', [], $T1_ID, $ownerToken));
    $b3 = jsonBody($resp3);
    check("U3 HTTP=200", $resp3->getStatusCode() === 200);
    check("U3 items=[]", ($b3['data']['items'] ?? null) === []);
    check("U3 total=0", ($b3['data']['total'] ?? -1) === 0);

    // ─── U4: 造 3 条 billable usage ──────────────────────
    echo "─── U4/U5/U6/U7/U8/U9/U10/U11/U12: seed 3 billable ───\n";
    $today = now();
    // 本月内的另一天（避免月初跑时 yesterday 属于上月）
    $otherDay = now()->copy()->startOfMonth()->addDays(5);

    $tid1 = mkAiTask($T1_ID, 'kb_query',     $M1_ID, $today);
    $tid2 = mkAiTask($T1_ID, 'kb_query',     $M1_ID, $today);
    $tid3 = mkAiTask($T1_ID, 'ocr_extract',  $MA_ID, $otherDay);

    DB::table('usage_records')->insert([
        [
            'tenant_id'=>$T1_ID, 'ai_task_id'=>$tid1, 'tenant_member_id'=>$M1_ID,
            'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'kb_query',
            'input_tokens'=>100,'output_tokens'=>50,'total_tokens'=>150,
            'unit_price_input'=>0.0010,'unit_price_output'=>0.0020,'cost_amount'=>0.0015,
            'request_id'=>'U4-R1','is_billable'=>true,'billing_period'=>$today->format('Y-m'),
            'occurred_at'=>$today, 'created_at'=>$today,
        ],
        [
            'tenant_id'=>$T1_ID, 'ai_task_id'=>$tid2, 'tenant_member_id'=>$M1_ID,
            'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'kb_query',
            'input_tokens'=>80,'output_tokens'=>40,'total_tokens'=>120,
            'unit_price_input'=>0.0010,'unit_price_output'=>0.0020,'cost_amount'=>0.0015,
            'request_id'=>'U4-R2','is_billable'=>true,'billing_period'=>$today->format('Y-m'),
            'occurred_at'=>$today, 'created_at'=>$today,
        ],
        [
            'tenant_id'=>$T1_ID, 'ai_task_id'=>$tid3, 'tenant_member_id'=>$MA_ID,
            'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'ocr_extract',
            'input_tokens'=>50,'output_tokens'=>30,'total_tokens'=>80,
            'unit_price_input'=>0.0010,'unit_price_output'=>0.0020,'cost_amount'=>0.0015,
            'request_id'=>'U4-R3','is_billable'=>true,'billing_period'=>$otherDay->format('Y-m'),
            'occurred_at'=>$otherDay, 'created_at'=>$otherDay,
        ],
    ]);
    echo "  → 3 billable inserted\n";

    $resp4 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b4 = jsonBody($resp4);
    $d4 = $b4['data'];

    check("U5 calls=3", ($d4['totals']['calls'] ?? -1) === 3);

    // U6: 脚本内自己算（本月范围）
    $rows = DB::table('usage_records')->where('tenant_id', $T1_ID)
        ->whereBetween('occurred_at', [now()->startOfMonth(), now()->endOfMonth()])
        ->select(['total_tokens','cost_amount','is_billable'])->get();
    $expectedTotal = 0;
    $expectedCost = '0.0000';
    foreach ($rows as $r) {
        $expectedTotal += (int)$r->total_tokens;
        if ((bool)$r->is_billable) {
            $expectedCost = bcadd($expectedCost, (string)$r->cost_amount, 4);
        }
    }
    check("U6 total_tokens = 脚本算的 {$expectedTotal}", ($d4['totals']['total_tokens'] ?? -1) === $expectedTotal);

    // U7
    $apiCost = number_format((float)($d4['totals']['cost'] ?? 0), 4, '.', '');
    check("U7 cost = 脚本算的 {$expectedCost}", bccomp($apiCost, $expectedCost, 4) === 0);
    echo "    apiCost={$apiCost} expectedCost={$expectedCost}\n";

    // U8
    $byType = $d4['by_type'] ?? [];
    check("U8 by_type 长度=2", count($byType) === 2);
    $kbq = null; $ocr = null;
    foreach ($byType as $t) {
        if ($t['task_type'] === 'kb_query') $kbq = $t;
        if ($t['task_type'] === 'ocr_extract') $ocr = $t;
    }
    check("U8 kb_query.calls=2", ($kbq['calls'] ?? -1) === 2);
    check("U8 ocr_extract.calls=1", ($ocr['calls'] ?? -1) === 1);

    // U9: pct 之和 = 100 ± 0.5
    $pctSum = 0.0;
    foreach ($byType as $t) $pctSum += (float)$t['pct'];
    check("U9 pct sum ≈ 100 (actual {$pctSum})", abs($pctSum - 100.0) <= 0.5);

    // U10: by_member 长度=2，owner calls=2
    $byMem = $d4['by_member'] ?? [];
    check("U10 by_member 长度=2", count($byMem) === 2);
    $memOwner = null;
    foreach ($byMem as $m) {
        if ((int)$m['member_id'] === $M1_ID) $memOwner = $m;
    }
    check("U10 owner calls=2", ($memOwner['calls'] ?? -1) === 2);

    // U11: quota.tokens_used === totals.total_tokens
    check("U11 quota.tokens_used === totals.total_tokens",
        ($d4['quota']['tokens_used'] ?? null) === $d4['totals']['total_tokens']);

    // U12: quota.used_pct
    $limit = (int)$d4['quota']['tokens_limit'];
    $used = (int)$d4['quota']['tokens_used'];
    $usedPctExpected = round($used / $limit * 100, 2);
    check("U12 used_pct ≈ {$usedPctExpected}",
        abs((float)($d4['quota']['used_pct'] ?? 0) - $usedPctExpected) <= 0.01);

    // ─── U13: +1 non_billable ──────────────────────────────
    echo "─── U13: +1 non_billable ───\n";
    $tidNB = mkAiTask($T1_ID, 'kb_query', $MA_ID, $today);
    DB::table('usage_records')->insert([
        'tenant_id'=>$T1_ID, 'ai_task_id'=>$tidNB, 'tenant_member_id'=>$MA_ID,
        'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'kb_query',
        'input_tokens'=>10,'output_tokens'=>5,'total_tokens'=>15,
        'unit_price_input'=>0,'unit_price_output'=>0,'cost_amount'=>0,
        'request_id'=>'U4-REQ-NB','is_billable'=>false,'billing_period'=>$today->format('Y-m'),
        'occurred_at'=>$today, 'created_at'=>$today,
    ]);
    $resp13 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b13 = jsonBody($resp13);
    $d13 = $b13['data'];
    check("U13 calls=4", ($d13['totals']['calls'] ?? -1) === 4);
    check("U13 total_tokens=365", ($d13['totals']['total_tokens'] ?? -1) === 365);
    check("U13 cost 不含 non_billable (仍 0.0045)",
        bccomp((string)($d13['totals']['cost'] ?? 0), '0.0045', 4) === 0);
    check("U13 non_billable_calls=1", ($d13['totals']['non_billable_calls'] ?? -1) === 1);

    // ─── U14: +1 上月 ───────────────────────────────────────
    echo "─── U14: cross-month exclusion ───\n";
    $lastMonth = now()->copy()->subMonth();
    $tidCross = mkAiTask($T1_ID, 'kb_query', $M1_ID, $lastMonth);
    DB::table('usage_records')->insert([
        'tenant_id'=>$T1_ID, 'ai_task_id'=>$tidCross, 'tenant_member_id'=>$M1_ID,
        'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'kb_query',
        'input_tokens'=>9999,'output_tokens'=>9999,'total_tokens'=>19998,
        'unit_price_input'=>0.0010,'unit_price_output'=>0.0020,'cost_amount'=>99.9999,
        'request_id'=>'U4-REQ-CROSS','is_billable'=>true,'billing_period'=>$lastMonth->format('Y-m'),
        'occurred_at'=>$lastMonth, 'created_at'=>$lastMonth,
    ]);
    $resp14 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b14 = jsonBody($resp14);
    check("U14 calls 仍是 4 (上月不算)", ($b14['data']['totals']['calls'] ?? -1) === 4);
    check("U14 total_tokens 仍是 365 (上月不算)", ($b14['data']['totals']['total_tokens'] ?? -1) === 365);

    // ─── U15/U16: period 非法 ──────────────────────────────
    echo "─── U15/U16: invalid period ───\n";
    $resp15 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', ['period'=>'2026-13'], $T1_ID, $ownerToken));
    check("U15 period=2026-13 → 422", $resp15->getStatusCode() === 422);
    check("U15 code=10001", (int)(jsonBody($resp15)['code'] ?? 0) === 10001);

    $resp16 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', ['period'=>'abc'], $T1_ID, $ownerToken));
    check("U16 period=abc → 422", $resp16->getStatusCode() === 422);
    check("U16 code=10001", (int)(jsonBody($resp16)['code'] ?? 0) === 10001);

    // ─── U17: period 缺省 = 当月 ───────────────────────────
    echo "─── U17: period default ───\n";
    $resp17a = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $resp17b = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', ['period'=>now()->format('Y-m')], $T1_ID, $ownerToken));
    $b17a = jsonBody($resp17a); $b17b = jsonBody($resp17b);
    check("U17 default = explicit month",
        ($b17a['data']['totals']['calls'] ?? -1) === ($b17b['data']['totals']['calls'] ?? -1)
        && bccomp((string)($b17a['data']['totals']['cost'] ?? 0), (string)($b17b['data']['totals']['cost'] ?? 0), 4) === 0
    );

    // ─── U18/U19: trend ────────────────────────────────────
    echo "─── U18/U19: trend ───\n";
    $resp18 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/trend', ['days'=>7], $T1_ID, $ownerToken));
    $b18 = jsonBody($resp18);
    $pts18 = $b18['data']['points'] ?? [];
    check("U18 days=7 → 恰好 7 点", count($pts18) === 7);
    check("U18 升序", $pts18[0]['date'] <= $pts18[6]['date']);

    $resp19 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/trend', ['days'=>13], $T1_ID, $ownerToken));
    check("U19 days=13 → 422", $resp19->getStatusCode() === 422);
    check("U19 code=10001", (int)(jsonBody($resp19)['code'] ?? 0) === 10001);

    // ─── U20: 跨租户 ───────────────────────────────────────
    echo "─── U20: cross-tenant ───\n";
    $resp20 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T2_ID, $ownerTokenT2));
    $b20 = jsonBody($resp20);
    check("U20 T2 calls=0", ($b20['data']['totals']['calls'] ?? -1) === 0);

    // ─── U21/U22/U23: 权限 ──────────────────────────────────
    echo "─── U21/U22/U23: permissions ───\n";
    $resp21 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $viewerToken));
    check("U21 viewer → 403", $resp21->getStatusCode() === 403);
    check("U21 code=10003", (int)(jsonBody($resp21)['code'] ?? 0) === 10003);

    $resp22 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $accToken));
    check("U22 accountant → 200", $resp22->getStatusCode() === 200);

    // 未登录：直接发请求（不带 Authorization）
    $sNoAuth = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    $rNoAuth = Request::create('/api/v1/usage/summary', 'GET', [], [], [], $sNoAuth, null);
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $resp23 = $app->handle($rNoAuth);
    check("U23 未登录 → 401", $resp23->getStatusCode() === 401);

    // ─── U24/U25/U26: tasks 分页 ────────────────────────────
    echo "─── U24/U25/U26: tasks pagination ───\n";
    // U24 需要 tasks=4 条（3 billable + 1 non_billable）
    $resp24 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/tasks', ['page'=>1, 'per_page'=>2], $T1_ID, $ownerToken));
    $b24 = jsonBody($resp24);
    check("U24 per_page=2 → items=2", count($b24['data']['items'] ?? []) === 2);
    check("U24 total=5", ($b24['data']['total'] ?? -1) === 5);
    check("U24 last_page=3", ($b24['data']['last_page'] ?? -1) === 3);

    $resp25 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/tasks', ['per_page'=>1000], $T1_ID, $ownerToken));
    check("U25 per_page=1000 → 422", $resp25->getStatusCode() === 422);

    $resp26 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/tasks', ['task_type'=>'nonsense'], $T1_ID, $ownerToken));
    check("U26 task_type=nonsense → 422", $resp26->getStatusCode() === 422);

    // ─── U27: 只读性 ───────────────────────────────────────
    echo "─── U27: read-only guarantee ───\n";
    $beforeRows = DB::table('usage_records')->count();
    dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/trend', ['days'=>7], $T1_ID, $ownerToken));
    dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/tasks', ['per_page'=>5], $T1_ID, $ownerToken));
    $afterRows = DB::table('usage_records')->count();
    check("U27 usage_records 行数不变 ({$beforeRows}=={$afterRows})", $beforeRows === $afterRows);

    // ─── U28: 精度 ─────────────────────────────────────────
    echo "─── U28: cost precision ───\n";
    // 清掉现有 usage + ai_tasks，重新精确造 3 条 0.0015
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    $costSum = '0.0000';
    for ($i = 0; $i < 3; $i++) {
        $tid = mkAiTask($T1_ID, 'kb_query', $M1_ID, $today);
        DB::table('usage_records')->insert([
            'tenant_id'=>$T1_ID, 'ai_task_id'=>$tid, 'tenant_member_id'=>$M1_ID,
            'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'kb_query',
            'input_tokens'=>10,'output_tokens'=>5,'total_tokens'=>15,
            'unit_price_input'=>0.0010,'unit_price_output'=>0.0020,'cost_amount'=>0.0015,
            'request_id'=>'U28-R'.$i,'is_billable'=>true,'billing_period'=>$today->format('Y-m'),
            'occurred_at'=>$today, 'created_at'=>$today,
        ]);
        $costSum = bcadd($costSum, '0.0015', 4);
    }
    echo "    expected cost = {$costSum}\n";
    $resp28 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b28 = jsonBody($resp28);
    $apiCost28 = number_format((float)($b28['data']['totals']['cost'] ?? -1), 4, '.', '');
    echo "    api cost = {$apiCost28}\n";
    check("U28 精度：cost === 0.0045", bccomp($apiCost28, '0.0045', 4) === 0);

    // ─── U31/U32/U33: input_tokens / output_tokens 真值 ──────
    echo "─── U31/U32/U33: input/output 真值 ───\n";
    // 清掉现有，用精确数字造两条
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();

    // R1: input=354, output=97, total=451, billable
    $tid = mkAiTask($T1_ID, 'kb_query', $M1_ID, $today);
    DB::table('usage_records')->insert([
        'tenant_id'=>$T1_ID, 'ai_task_id'=>$tid, 'tenant_member_id'=>$M1_ID,
        'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'kb_query',
        'input_tokens'=>354,'output_tokens'=>97,'total_tokens'=>451,
        'unit_price_input'=>0.0010,'unit_price_output'=>0.0020,'cost_amount'=>0.0015,
        'request_id'=>'U31-R1','is_billable'=>true,'billing_period'=>$today->format('Y-m'),
        'occurred_at'=>$today, 'created_at'=>$today,
    ]);

    $resp31 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b31 = jsonBody($resp31);
    echo "    U31 api input_tokens={$b31['data']['totals']['input_tokens']} (expected 354)\n";
    check("U31 summary.input_tokens === 354", ($b31['data']['totals']['input_tokens'] ?? -1) === 354);
    echo "    U31 api output_tokens={$b31['data']['totals']['output_tokens']} (expected 97)\n";
    check("U31 summary.output_tokens === 97", ($b31['data']['totals']['output_tokens'] ?? -1) === 97);

    // U32: +1 is_billable=0 记录 input=100, output=50 → totals.output_tokens 含这 50
    $tid32 = mkAiTask($T1_ID, 'kb_query', $MA_ID, $today);
    DB::table('usage_records')->insert([
        'tenant_id'=>$T1_ID, 'ai_task_id'=>$tid32, 'tenant_member_id'=>$MA_ID,
        'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'kb_query',
        'input_tokens'=>100,'output_tokens'=>50,'total_tokens'=>150,
        'unit_price_input'=>0,'unit_price_output'=>0,'cost_amount'=>0,
        'request_id'=>'U32-R1','is_billable'=>false,'billing_period'=>$today->format('Y-m'),
        'occurred_at'=>$today, 'created_at'=>$today,
    ]);
    $resp32 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b32 = jsonBody($resp32);
    echo "    U32 api output_tokens={$b32['data']['totals']['output_tokens']} (expected 147)\n";
    check("U32 output_tokens 含 non_billable (97+50=147)", ($b32['data']['totals']['output_tokens'] ?? -1) === 147);
    echo "    U32 api input_tokens={$b32['data']['totals']['input_tokens']} (expected 454)\n";
    check("U32 input_tokens 含 non_billable (354+100=454)", ($b32['data']['totals']['input_tokens'] ?? -1) === 454);

    // U33: 三条记录 input 之和 === totals.input_tokens（脚本内自己算再比）
    // 再造第 3 条
    $tid33 = mkAiTask($T1_ID, 'ocr_extract', $MA_ID, $otherDay);
    DB::table('usage_records')->insert([
        'tenant_id'=>$T1_ID, 'ai_task_id'=>$tid33, 'tenant_member_id'=>$MA_ID,
        'provider'=>'deepseek','model'=>'deepseek-flash','task_type'=>'ocr_extract',
        'input_tokens'=>200,'output_tokens'=>80,'total_tokens'=>280,
        'unit_price_input'=>0.0010,'unit_price_output'=>0.0020,'cost_amount'=>0.0020,
        'request_id'=>'U33-R1','is_billable'=>true,'billing_period'=>$otherDay->format('Y-m'),
        'occurred_at'=>$otherDay, 'created_at'=>$otherDay,
    ]);
    $sumInput = 0;
    $sumOutput = 0;
    foreach (DB::table('usage_records')->where('tenant_id', $T1_ID)
        ->whereBetween('occurred_at', [now()->startOfMonth(), now()->endOfMonth()])
        ->select(['input_tokens','output_tokens'])->get() as $r) {
        $sumInput += (int)$r->input_tokens;
        $sumOutput += (int)$r->output_tokens;
    }
    $resp33 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b33 = jsonBody($resp33);
    $apiInput = (int)($b33['data']['totals']['input_tokens'] ?? -1);
    $apiOutput = (int)($b33['data']['totals']['output_tokens'] ?? -1);
    echo "    U33 script sum input={$sumInput}, api={$apiInput}\n";
    echo "    U33 script sum output={$sumOutput}, api={$apiOutput}\n";
    check("U33 totals.input_tokens === 脚本算的 {$sumInput}", $apiInput === $sumInput);
    check("U33 totals.output_tokens === 脚本算的 {$sumOutput}", $apiOutput === $sumOutput);

    // ─── U34/U35: QuotaService 数据源 —— 改 tenants.quota_tokens_monthly ──
    echo "─── U34/U35: QuotaService 数据源 ───\n";
    // 先确保有一条 usage，用来算 used_pct
    DB::table('tenants')->where('id', $T1_ID)->update(['quota_tokens_monthly' => 0]);
    $resp34 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b34 = jsonBody($resp34);
    $limit34 = (int)($b34['data']['quota']['tokens_limit'] ?? -1);
    $pct34 = (float)($b34['data']['quota']['used_pct'] ?? -1);
    echo "    U34 tokens_limit={$limit34} (expected 0)\n";
    echo "    U34 used_pct={$pct34} (expected 0)\n";
    check("U34 tokens_limit === 0 (无 1000000 兜底)", $limit34 === 0);
    check("U34 used_pct === 0", bccomp((string)$pct34, '0.00', 2) === 0);

    // U35: 改回 1000000
    DB::table('tenants')->where('id', $T1_ID)->update(['quota_tokens_monthly' => 1000000]);
    $resp35 = dispatchFix(buildRequestWithContext('GET', '/api/v1/usage/summary', [], $T1_ID, $ownerToken));
    $b35 = jsonBody($resp35);
    $limit35 = (int)($b35['data']['quota']['tokens_limit'] ?? -1);
    echo "    U35 tokens_limit={$limit35} (expected 1000000)\n";
    check("U35 tokens_limit === 1000000", $limit35 === 1000000);

    echo "\n✅ All assertions ran\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "\n💥 FATAL: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $fatal = true;
} finally {
    try { $reset(); } catch (\Throwable) {}
    echo "\n  [teardown] OK\n";
}

echo "\n\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($fatal) {
    echo "💥 FATAL EXCEPTION — exit 1\n";
} elseif ($passes === $total) {
    echo "🎉 ALL 10 USAGE PANEL SELF-TESTS PASSED\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
}

exit($fatal ? 1 : ($passes === $total ? 0 : 1));

