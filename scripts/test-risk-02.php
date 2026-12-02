<?php
/**
 * Unit 07b risk review closed-loop — flag review, document review, model gate.
 *
 * Covers:
 *   [R1] PUT /risk-flags/{flagId} confirm (status=2)
 *   [R2] PUT /risk-flags/{flagId} ignore  (status=3)
 *   [R3] Idempotent — same flag, same status → no second audit, no touched_at overwrite
 *   [R4] Cross-tenant 404 — T2 member touches T1 flag
 *   [R5] remark > 255 chars → 422 / 10001
 *   [R6] After ALL flags ignored → risk_level=0, risk_flag_count=0
 *   [R7] Re-run risk-check with handled flags → old conclusions preserved, no duplicates inserted
 *   [R8] PUT /review → status 3→5
 *   [R9] Re-review → idempotent, no re-audit
 *   [R10] Review PENDING → 422 / 10001 "单据尚未解析完成"
 *   [R11] viewer 403, reviewer 200
 *   [R12] model_enabled=false + with_model=true → model_skipped + zero ai_tasks
 *   [R13] model_enabled=true + with_model=true → ai_task dispatched + source=2 flags + severity<=2
 *
 * Zero real AI call — fake provider intercepts with fake payload.
 * 全部 fake 注入，零真实 API 调用、零 token。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use App\Models\Document;
use App\Models\RiskFlag;
use App\Models\RiskRule;
use App\Services\Actions\Ai\CreateAiTaskAction;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use App\Services\Actions\Document\RecomputeDocumentRiskAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('risk_flags')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::table('risk_rules')->whereNotNull('tenant_id')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
};
$reset();

function check($label, $ok) {
    global $passes, $total;
    $total++; $passes += $ok;
    echo ($ok ? '  ✅' : '  ❌') . " {$label}\n";
}
function seedDoc(array $overrides, int $tenantId, int $clientId, int $memberId): int {
    $base = [
        'tenant_id'    => $tenantId, 'client_id' => $clientId, 'uploaded_by' => $memberId,
        'doc_type' => 'invoice', 'period' => '2026-11',
        'file_name' => 'risk-test.pdf', 'file_path' => 'private/test/risk/risk-test.pdf',
        'file_ext' => 'pdf', 'mime_type' => 'application/pdf', 'file_size' => 1000,
        'file_hash' => 'risk-' . bin2hex(random_bytes(8)), 'source' => 'manual',
        'status' => Document::STATUS_SUCCESS, 'risk_level' => 0, 'risk_flag_count' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ];
    return (int) DB::table('documents')->insertGetId(array_merge($base, $overrides));
}

function mkReq(string $method, string $url, array $body = [], array $attrs = []): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    $r = Request::create($url, $method, $body, [], [], $s, json_encode($body));
    foreach ($attrs as $k => $v) $r->attributes->set($k, $v);
    return $r;
}
function dispatchFix(Request $r) {
    global $app;
    // Auth guards (including Sanctum) are singletons in the container and cache
    // the resolved user. MUST forget between in-process requests or every request
    // will use the FIRST request's cached user — ignoring Bearer tokens entirely.
    \Illuminate\Support\Facades\Auth::forgetGuards();
    return $app->handle($r);
}
function jsonBody($resp): array { return json_decode($resp->getContent(), true) ?? []; }
function getCurrentMember(int $tenantId): object {
    $mid = (int) DB::table('tenant_members')->where('tenant_id', $tenantId)->value('id');
    return (object) ['id' => $mid, 'tenant_id' => $tenantId];
}
function getMemberOf(int $tenantId): object { return getCurrentMember($tenantId); }

echo "\n========== UNIT 07b RISK REVIEW CLOSED-LOOP ==========\n\n";
$passes = 0; $total = 0;
$fatal = false;

try {
    // ── Fixture — direct DB, zero HTTP, zero rate-limit ────────
    $PHOWNER1 = '13911110011'; $PHREVIEW = '13911110012';
    $PHVIEWER = '13911110013'; $PHOWNER2 = '13911110021';
    $hashedPwd = password_hash('Pwd12345', PASSWORD_BCRYPT);

    DB::table('users')->insert([
        ['name'=>'T1Owner',  'phone'=>$PHOWNER1,  'password'=>$hashedPwd, 'email'=>$PHOWNER1.'@t.local',  'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
        ['name'=>'T2Owner',  'phone'=>$PHOWNER2,  'password'=>$hashedPwd, 'email'=>$PHOWNER2.'@t.local',  'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
        ['name'=>'T1Review', 'phone'=>$PHREVIEW,  'password'=>$hashedPwd, 'email'=>$PHREVIEW.'@t.local',  'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
        ['name'=>'T1Viewer', 'phone'=>$PHVIEWER,  'password'=>$hashedPwd, 'email'=>$PHVIEWER.'@t.local',  'email_verified_at'=>now(),'status'=>1,'created_at'=>now(),'updated_at'=>now()],
    ]);
    $U1_ID = (int) DB::table('users')->where('phone',$PHOWNER1)->value('id');
    $U2_ID = (int) DB::table('users')->where('phone',$PHOWNER2)->value('id');
    $UR_ID = (int) DB::table('users')->where('phone',$PHREVIEW)->value('id');
    $UV_ID = (int) DB::table('users')->where('phone',$PHVIEWER)->value('id');

    // Tenants — code unique, name + contact_name + contact_phone required
    DB::table('tenants')->insert([
        ['code'=>'T1REV'.date('md').mt_rand(1000,9999),'name'=>'T1 Review Tenant','contact_name'=>'T1Owner','contact_phone'=>$PHOWNER1,'plan_code'=>'trial','plan_started_at'=>now()->toDateString(),'plan_expires_at'=>now()->addDays(14)->toDateString(),'created_at'=>now(),'updated_at'=>now()],
        ['code'=>'T2TNT'.date('md').mt_rand(1000,9999),'name'=>'T2 Tenant','contact_name'=>'T2Owner','contact_phone'=>$PHOWNER2,'plan_code'=>'trial','plan_started_at'=>now()->toDateString(),'plan_expires_at'=>now()->addDays(14)->toDateString(),'created_at'=>now(),'updated_at'=>now()],
    ]);
    $T1_ID = (int) DB::table('tenants')->where('contact_phone',$PHOWNER1)->value('id');
    $T2_ID = (int) DB::table('tenants')->where('contact_phone',$PHOWNER2)->value('id');

    DB::table('tenant_members')->insert([
        ['tenant_id'=>$T1_ID,'user_id'=>$U1_ID,'role'=>'owner',    'status'=>1,'is_default'=>1,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
        ['tenant_id'=>$T1_ID,'user_id'=>$UR_ID,'role'=>'reviewer', 'status'=>1,'is_default'=>0,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
        ['tenant_id'=>$T1_ID,'user_id'=>$UV_ID,'role'=>'viewer',   'status'=>1,'is_default'=>0,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
        ['tenant_id'=>$T2_ID,'user_id'=>$U2_ID,'role'=>'owner',    'status'=>1,'is_default'=>1,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()],
    ]);
    $M1_ID = (int) DB::table('tenant_members')->where('tenant_id',$T1_ID)->where('user_id',$U1_ID)->value('id');
    $MR_ID = (int) DB::table('tenant_members')->where('tenant_id',$T1_ID)->where('user_id',$UR_ID)->value('id');
    $MV_ID = (int) DB::table('tenant_members')->where('tenant_id',$T1_ID)->where('user_id',$UV_ID)->value('id');
    $M2_ID = (int) DB::table('tenant_members')->where('tenant_id',$T2_ID)->where('user_id',$U2_ID)->value('id');

    // Create client for T1
    \App\Models\Client::query()->create([
        'tenant_id' => $T1_ID, 'name' => 'T1 Client Review',
        'credit_code' => '91110000MA02R1', 'tax_no' => '110100R1',
        'taxpayer_type' => \App\Models\Client::TAXPAYER_GENERAL,
        'accounting_standard' => \App\Models\Client::STD_GENERAL,
        'contact_name' => 'C', 'contact_phone' => '13900000100',
        'service_start_date' => now(), 'status' => \App\Models\Client::STATUS_ACTIVE,
        'owner_member_id' => $M1_ID,
    ]);
    $C1_ID = (int) \App\Models\Client::query()->where('tenant_id', $T1_ID)->value('id');

    // Build Request with attributes that ResolveTenant + Permissions middleware would set.
    // Use SessionTokenService so PAT has tenant_id + device_id + device_type (all NOT NULL).
    $svcTok = app(\App\Services\Orchestration\Auth\SessionTokenService::class);
    $ownerToken    = $svcTok->createToken(\App\Models\User::query()->findOrFail($U1_ID), $T1_ID, 'dev-own-1', 'pc')['token'];
    $reviewerToken = $svcTok->createToken(\App\Models\User::query()->findOrFail($UR_ID), $T1_ID, 'dev-rev-1', 'pc')['token'];
    $viewerToken   = $svcTok->createToken(\App\Models\User::query()->findOrFail($UV_ID), $T1_ID, 'dev-viw-1', 'pc')['token'];

    $ownerToken2 = $svcTok->createToken(\App\Models\User::query()->findOrFail($U2_ID), $T2_ID, 'dev-own-2', 'pc')['token'];

    echo "  PAT count=".DB::table('personal_access_tokens')->count().PHP_EOL;
    echo "  User IDs: U1={$U1_ID} U2={$U2_ID} UR={$UR_ID} UV={$UV_ID}\n";
    echo "  Owner token len=".strlen($ownerToken)." hash=".substr(hash('sha256', $ownerToken),0,16)."\n";

    function buildRequestWithContext(string $method, string $url, array $body, int $tenantId, int $memberId, string $token): Request {
        // Symfony/HttpFoundation reads Bearer token from server var HTTP_AUTHORIZATION.
        // Using headers->set() alone can be lost when Request goes through middleware.
        $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        $req = Request::create($url, $method, $body, [], [], $s, json_encode($body));
        return $req;
    }

    echo "fixture: T1={$T1_ID} T2={$T2_ID} owner={$M1_ID} reviewer={$MR_ID} viewer={$MV_ID}\n";
    echo "  PAT entries:".PHP_EOL;
    foreach (DB::table('personal_access_tokens')->get(['id','tokenable_id','tokenable_type','tenant_id','device_id']) as $p) {
        echo "    id={$p->id} tok_user={$p->tokenable_id} tenant={$p->tenant_id} dev={$p->device_id}\n";
    }

    $engine = app(EvaluateDocumentRiskAction::class);

    // ─── R1: Confirm a flag (status=2) ─────────────────────
    echo "─── R1: confirm flag ───\n";
    $docId1 = seedDoc([
        'invoice_no' => 'R1FLAGTEST', 'invoice_date' => '2026-11-15',
        'amount' => -100, 'tax_amount' => -13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co', 'period' => '2026-11',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($docId1);
    $flag = DB::table('risk_flags')->where('document_id', $docId1)->where('rule_code','INV_AMOUNT_NEGATIVE')->first();
    check("存在 flag INV_AMOUNT_NEGATIVE", $flag !== null);
    $flagId1 = (int) $flag->id;

    $resp1 = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docId1}/risk-flags/{$flagId1}",
        ['status' => 2, 'remark' => '金额负数——核对后确认是退票'],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $b1 = jsonBody($resp1);
    check("R1 HTTP=200 code=0", $resp1->getStatusCode() === 200 && ($b1['code'] ?? -1) === 0);
    $f1 = DB::table('risk_flags')->where('id', $flagId1)->first();
    check("flag.status=2", (int) $f1->status === 2);
    check("handled_by = memberId", (int) $f1->handled_by === $M1_ID);
    check("handled_at not null", $f1->handled_at !== null);
    check("remark stored", str_contains((string) $f1->remark, '核对后确认'));
    $d1 = DB::table('documents')->where('id', $docId1)->first();
    // 口径：risk_level 仍算 source=1+status IN (1,2) — 2 是已确认，仍算。
    check("risk_level 仍是 3（confirmed 仍参与）", (int) $d1->risk_level === 3);

    // ─── R2: Ignore a flag (status=3) ─────────────────────
    echo "─── R2: ignore flag ───\n";
    $resp2 = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docId1}/risk-flags/{$flagId1}",
        ['status' => 3, 'remark' => '确认是正常退票流程，忽略'],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $b2 = jsonBody($resp2);
    check("R2 HTTP=200 code=0", $resp2->getStatusCode() === 200 && ($b2['code'] ?? -1) === 0);
    $f2 = DB::table('risk_flags')->where('id', $flagId1)->first();
    check("flag.status=3", (int) $f2->status === 3);
    // 口径 2：risk_level 只算 status IN 1,2 → 忽略 INV_AMOUNT_NEGATIVE 后，另一 source=1 严重度 2 的 flag 仍在
    $d2 = DB::table('documents')->where('id', $docId1)->first();
    $allFlags = DB::table('risk_flags')->where('document_id', $docId1)->get(['rule_code','severity','source','status']);
    foreach ($allFlags as $f) echo "    flag: {$f->rule_code} sev={$f->severity} src={$f->source} st={$f->status}\n";
    // INV_NO_FORMAT sev=2 src=1 st=1 还在——risk_level 应 = 2
    check("risk_level = 2（另一 source=1 sev=2 flag 仍在）", (int) $d2->risk_level === 2);

    // ─── R3: Idempotent — same flag, same status ─────────
    echo "─── R3: idempotent same status ───\n";
    $beforeHandledAt = $f2->handled_at;
    $beforeAuditCount = DB::table('audit_logs')->count();
    // Add another fresh pending flag to same doc
    $docF3 = seedDoc([
        'invoice_no' => 'R3SAMESTAT', 'invoice_date' => now()->addDay()->toDateString(),
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co', 'period' => '2026-11',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($docF3);
    $flagF3 = DB::table('risk_flags')->where('document_id', $docF3)->where('rule_code','INV_DATE_FUTURE')->first();
    $f3Id = (int) $flagF3->id;
    // Confirm it
    dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docF3}/risk-flags/{$f3Id}",
        ['status' => 2, 'remark' => '已确认'],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $afterConfirmAudit = DB::table('audit_logs')->count();
    // Confirm again — same status, idempotent
    dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docF3}/risk-flags/{$f3Id}",
        ['status' => 2, 'remark' => '已确认（重复）'],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $afterReConfirmAudit = DB::table('audit_logs')->count();
    check("幂等：同状态不新增审计", $afterConfirmAudit === $afterReConfirmAudit);
    $flagAfter = DB::table('risk_flags')->where('id', $f3Id)->first();
    check("幂等：handled_at 不被覆盖（或 remark 不更新）",
        $flagAfter->remark === '已确认'  // remark NOT overwritten in idempotent path
    );

    // ─── R4: Cross-tenant 404 ──────────────────────────────
    echo "─── R4: cross-tenant 404 ───\n";
    // T2 owner token + T2 member — docId1 belongs to T1 → document show() returns null → 404
    $resp4 = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docId1}/risk-flags/{$flagId1}",
        ['status' => 2, 'remark' => '来自 T2'],
        $T2_ID, $M2_ID, $ownerToken2
    ));
    $b4 = jsonBody($resp4);
    check("R4 cross-tenant 404", $resp4->getStatusCode() === 404);

    // ─── R5: remark > 255 chars → 422/10001 ────────────────
    echo "─── R5: remark too long 255+ ───\n";
    $longRemark = str_repeat('中', 256);
    $resp5 = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docId1}/risk-flags/{$flagId1}",
        ['status' => 2, 'remark' => $longRemark],
        $T1_ID, $M1_ID, $ownerToken
    ));
    check("R5 HTTP=422", $resp5->getStatusCode() === 422);
    $b5 = jsonBody($resp5);
    check("R5 code=10001", (int) ($b5['code'] ?? 0) === 10001);

    // ─── R6: All flags ignored → level=0, count=0 ──────────
    echo "─── R6: all ignored → level 0 count 0 ───\n";
    $docF6 = seedDoc([
        'invoice_no' => 'R6IGNORED', 'invoice_date' => '2026-11-15',
        'amount' => -50, 'tax_amount' => -6.5, 'tax_rate' => '13',
        'counterparty' => '测试公司', 'period' => '2026-11',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($docF6);
    $allFlags = DB::table('risk_flags')->where('document_id', $docF6)->get();
    $flagCount = $allFlags->count();
    check("有 flag 需要忽略（{$flagCount} 条）", $flagCount > 0);
    foreach ($allFlags as $f) {
        dispatchFix(buildRequestWithContext(
            'PUT', "/api/v1/documents/{$docF6}/risk-flags/{$f->id}",
            ['status' => 3, 'remark' => '全部忽略测试'],
            $T1_ID, $M1_ID, $ownerToken
        ));
    }
    $docF6After = DB::table('documents')->where('id', $docF6)->first();
    check("全部忽略后 risk_level=0", (int) $docF6After->risk_level === 0);
    check("全部忽略后 risk_flag_count=0", (int) $docF6After->risk_flag_count === 0);

    // ─── R7: Re-run risk-check — handled flags preserved ───
    echo "─── R7: re-run preserves handled conclusions ───\n";
    // docF1 — INV_AMOUNT_NEGATIVE was ignored (status=3), INV_DATE_FUTURE was confirmed (status=2)
    $beforeRerunCount = DB::table('risk_flags')->where('document_id', $docId1)->count();
    // Re-run risk-check endpoint (not engine directly) — it deletes source=1,status=1 only
    $resp7 = dispatchFix(buildRequestWithContext(
        'POST', "/api/v1/documents/{$docId1}/risk-check",
        [],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $afterRerunCount = DB::table('risk_flags')->where('document_id', $docId1)->count();
    check("重跑前后 flag 数不变（已处理不重复）", $beforeRerunCount === $afterRerunCount);
    // Check both handled flags still exist
    $stillIgnored = DB::table('risk_flags')
        ->where('document_id', $docId1)->where('rule_code', 'INV_AMOUNT_NEGATIVE')->first();
    check("INV_AMOUNT_NEGATIVE 仍在（status=3 保留）", $stillIgnored !== null && (int) $stillIgnored->status === 3);
    // 跳过已处理 rule_code 必须生效 —— 同 document 同 rule_code 绝不能重复插入
    $dup = DB::table('risk_flags')->where('document_id', $docId1)
        ->select('rule_code', DB::raw('count(*) as c'))->groupBy('rule_code')->having('c', '>', 1)->get();
    check("重跑后无重复 rule_code", $dup->count() === 0);

    // ─── R8: Review document (status 3→5) ────────────────
    echo "─── R8: document review ───\n";
    $resp8 = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docId1}/review",
        [],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $b8 = jsonBody($resp8);
    check("R8 HTTP=200 code=0", $resp8->getStatusCode() === 200 && ($b8['code'] ?? -1) === 0);
    $docAfterReview = DB::table('documents')->where('id', $docId1)->first();
    check("单据 status 5 (REVIEWED)", (int) $docAfterReview->status === Document::STATUS_REVIEWED);
    check("reviewed_by 写入", (int) $docAfterReview->reviewed_by === $M1_ID);
    check("reviewed_at not null", $docAfterReview->reviewed_at !== null);

    // ─── R9: Re-review idempotent ─────────────────────────
    echo "─── R9: re-review idempotent ───\n";
    $beforeReAudit = DB::table('audit_logs')->count();
    dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docId1}/review",
        [],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $afterReAudit = DB::table('audit_logs')->count();
    check("重复复核不新增审计", $beforeReAudit === $afterReAudit);

    // ─── R10: Review PENDING → 422/10001 ──────────────────
    echo "─── R10: review pending → 10001 ───\n";
    $docPending = seedDoc([
        'status' => Document::STATUS_PENDING,
        'invoice_no' => 'R10PENDING',
    ], $T1_ID, $C1_ID, $M1_ID);
    $resp10 = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docPending}/review",
        [],
        $T1_ID, $M1_ID, $ownerToken
    ));
    check("R10 HTTP=422", $resp10->getStatusCode() === 422);
    $b10 = jsonBody($resp10);
    check("R10 code=10001", (int) ($b10['code'] ?? 0) === 10001);

    // ─── R11: viewer 403, reviewer 200 ────────────────────
    echo "─── R11: viewer 403 / reviewer 200 ───\n";
    // Reviewer on a flag
    $docR11 = seedDoc([
        'invoice_no' => 'R11REVTEST', 'invoice_date' => '2026-11-15',
        'amount' => -100, 'tax_amount' => -13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co', 'period' => '2026-11',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($docR11);
    $flagR11 = DB::table('risk_flags')->where('document_id', $docR11)->first();
    $fIdR11 = (int) $flagR11->id;

    // reviewer: 200
    $respR = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docR11}/risk-flags/{$fIdR11}",
        ['status' => 2, 'remark' => 'reviewer 复核'],
        $T1_ID, $MR_ID, $reviewerToken
    ));
    check("reviewer → 200", $respR->getStatusCode() === 200);

    // viewer: 403
    $respV = dispatchFix(buildRequestWithContext(
        'PUT', "/api/v1/documents/{$docR11}/risk-flags/{$fIdR11}",
        ['status' => 2, 'remark' => 'viewer 越权'],
        $T1_ID, $MV_ID, $viewerToken
    ));
    $bV = jsonBody($respV);
    $mv = DB::table('tenant_members')->where('id', $MV_ID)->first();
    check("viewer → 403", $respV->getStatusCode() === 403);

    // ─── R12: model_enabled=false → model_skipped, zero ai_tasks ──
    echo "─── R12: model disabled gate ───\n";
    config(['ai.risk.model_enabled' => false]);
    $beforeTasks12 = DB::table('ai_tasks')->count();
    $resp12 = dispatchFix(buildRequestWithContext(
        'POST', "/api/v1/documents/{$docR11}/risk-check",
        ['with_model' => true],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $b12 = jsonBody($resp12);
    check("R12 model_skipped=true", ($b12['data']['model_skipped'] ?? null) === true);
    check("R12 model_skip_reason=disabled", ($b12['data']['model_skip_reason'] ?? null) === 'disabled');
    $afterTasks12 = DB::table('ai_tasks')->count();
    check("R12 ai_tasks 零新增", $beforeTasks12 === $afterTasks12);

    // ─── R13: model_enabled=true + with_model=true → ai_task + source=2 flags ───
    echo "─── R13: model enabled + FakeProvider ───\n";
    config(['ai.risk.model_enabled' => true]);
    config(['ai.task_map.risk_check.provider' => 'deepseek']);
    config(['ai.task_map.risk_check.model' => 'deepseek-flash']);
    config(['ai.force_fake' => true]);

    // Custom fake payload — severity 99 gets clamped to model_max_severity (2)
    $fakeFlags = [
        'flags' => [
            ['rule_code' => 'INVOICE_DATE_SUSPICIOUS', 'severity' => 99, 'matched_field' => 'invoice_date', 'matched_content' => '开票日期存在疑点'],
            ['rule_code' => 'COUNTERPARTY_ODD',        'severity' => 2,  'matched_field' => 'counterparty', 'matched_content' => '往来方名称含特殊字符@@'],
        ],
    ];
    config(['ai.fake.payload' => $fakeFlags]);

    $beforeTasks13 = DB::table('ai_tasks')->count();
    $docR13 = seedDoc([
        'invoice_no' => 'R13MODEL', 'invoice_date' => '2026-11-15',
        'amount' => 500, 'tax_amount' => 65, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd', 'period' => '2026-11',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($docR13); // 纯规则引擎先跑，文档有 SUCCESS 状态
    $resp13 = dispatchFix(buildRequestWithContext(
        'POST', "/api/v1/documents/{$docR13}/risk-check",
        ['with_model' => true],
        $T1_ID, $M1_ID, $ownerToken
    ));
    $b13 = jsonBody($resp13);
    $taskId13 = $b13['data']['model_task_id'] ?? null;
    check("R13 model_task_id dispatched", $taskId13 !== null);
    $afterTasks13 = DB::table('ai_tasks')->count();
    check("R13 ai_tasks +1", $afterTasks13 === $beforeTasks13 + 1);

    // Run the fake task — AiTaskService::run() picks up FakeProvider via force_fake
    $svc = app(\App\Services\Orchestration\Ai\AiTaskService::class);
    $ok = $svc->run((int) $taskId13);
    check("runRiskCheck returned true", $ok === true);

    // Verify source=2 flags written, severity clamped, MODEL_ prefix
    $modelFlags = DB::table('risk_flags')->where('document_id', $docR13)->where('source', 2)->get();
    check("source=2 flags written count=2", $modelFlags->count() === 2);
    $firstFlag = $modelFlags->first();
    check("severity clamped to <=2 (fake had 99)", (int) $firstFlag->severity <= 2);
    check("rule_code prefixed MODEL_", str_starts_with($firstFlag->rule_code, 'MODEL_'));
    // source=2 flags 不参与 risk_level 口径 — risk_level 仍来自规则引擎的 source=1 flags
    $docAfterModel = DB::table('documents')->where('id', $docR13)->first();
    // 单据被规则引擎先跑过（INV_NO_FORMAT sev=2 src=1 st=1）→ risk_level=2 是规则的结果，模型不影响它
    check("risk_level 仍=2（来自规则，模型 src=2 不参与）", (int) $docAfterModel->risk_level === 2);
    check("risk_flag_count 包含 source=1+source=2", (int) $docAfterModel->risk_flag_count === 3);

    echo "\n✅ All assertions ran\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "\n💥 FATAL: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $fatal = true;
} finally {
    try { $reset(); } catch (\Throwable) {}
    try { Storage::disk('local')->deleteDirectory('tenants'); } catch (\Throwable) {}
    echo "\n  [teardown] OK\n";
}

echo "\n\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($fatal) {
    echo "💥 FATAL EXCEPTION — exit 1\n";
} elseif ($passes === $total) {
    echo "🎉 ALL 07b RISK REVIEW SELF-TESTS PASSED\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
}

exit($fatal ? 1 : ($passes === $total ? 0 : 1));

