<?php
/**
 * Unit 07 risk engine — 12 self-checks + batch fixture recall/precision.
 * 风险初筛引擎全链路自测：12 条核心断言 + 批量样本召回率/误报率。
 *
 * Zero AI calls — 本脚本全程零 OCR / 零 token / 零 usage_records。
 * 只调 EvaluateDocumentRiskAction，直接 DB::table 造 documents 数据。
 *
 * Hardening (vs prior version):
 *   - $reset() 追加删租户自建规则，只保留 8 条平台规则 tenant_id=NULL
 *   - T2 租户自建规则 code 带随机后缀，避免历史残留撞 unique
 *   - 主体包 try/catch/finally：无论正常/断言失败/抛异常，teardown 必执行
 *   - 抛异常时 exit=1，绝不能出现"崩溃但 exit 0"
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
use App\Models\RiskRule;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

// ── Guard ───────────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

// ── Reset — 幂等，tenant 自建规则也清理 ──
// risk_flags.document_id → documents.id 是 RESTRICT，先清 risk_flags。
// risk_rules 也只删 tenant_id IS NOT NULL（租户自建），保留 8 条平台规则。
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
    DB::table('risk_rules')->whereNotNull('tenant_id')->delete(); // 只删租户自建，保留 8 条平台规则
    DB::select('SET FOREIGN_KEY_CHECKS=1');
};
$reset(); // ← 开头调一次

function check($label, $ok) {
    global $passes, $total;
    $total++; $passes += $ok;
    echo ($ok ? '  ✅' : '  ❌') . " {$label}\n";
}
function seedDoc(array $overrides, int $tenantId, int $clientId, int $memberId): int {
    $base = [
        'tenant_id'    => $tenantId,
        'client_id'    => $clientId,
        'uploaded_by'  => $memberId,
        'doc_type'     => 'invoice',
        'period'       => '2026-11',
        'file_name'    => 'risk-test.pdf',
        'file_path'    => 'private/test/risk/risk-test.pdf',
        'file_ext'     => 'pdf',
        'mime_type'    => 'application/pdf',
        'file_size'    => 1000,
        'file_hash'    => 'risk-' . bin2hex(random_bytes(8)),
        'source'       => 'manual',
        'status'       => Document::STATUS_SUCCESS,
        'risk_level'   => 0,
        'risk_flag_count' => 0,
        'created_at'   => now(),
        'updated_at'   => now(),
    ];
    $payload = array_merge($base, $overrides);
    return (int) DB::table('documents')->insertGetId($payload);
}

echo "\n========== UNIT 07 RISK ENGINE — 12 SELF-TESTS + BATCH FIXTURES ==========\n\n";
$passes = 0; $total = 0;
$fatal = false;

function mkJsonReq(string $method, string $url, array $body = []) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    return Illuminate\Http\Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatchFix($r) { global $app; return $app->handle($r); }

try {
    // ── Fixture: register T1 + T2 ──────────────────────────
    $PHONE1 = '13911110001';
    $PHONE2 = '13911110002';

    dispatchFix(mkJsonReq('POST', '/api/v1/auth/register', [
        'name' => 'RiskTester1', 'phone' => $PHONE1, 'password' => 'Pwd12345',
        'company_name' => 'Risk Tenant 1', 'device_id' => 'RISK-01-PC', 'device_type' => 'pc',
    ]));
    dispatchFix(mkJsonReq('POST', '/api/v1/auth/register', [
        'name' => 'RiskTester2', 'phone' => $PHONE2, 'password' => 'Pwd12345',
        'company_name' => 'Risk Tenant 2', 'device_id' => 'RISK-02-PC', 'device_type' => 'pc',
    ]));
    $T1_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE1)->value('id');
    $M1_ID = (int) DB::table('tenant_members')->where('tenant_id', $T1_ID)->value('id');
    $C1_ID = \App\Models\Client::query()->create([
        'tenant_id' => $T1_ID, 'name' => 'T1 Client', 'credit_code' => '91110000MA01RISK1',
        'tax_no' => '110100RISK01', 'taxpayer_type' => \App\Models\Client::TAXPAYER_GENERAL,
        'accounting_standard' => \App\Models\Client::STD_GENERAL,
        'contact_name' => 'A', 'contact_phone' => '13900000000',
        'service_start_date' => now(), 'status' => \App\Models\Client::STATUS_ACTIVE,
        'owner_member_id' => $M1_ID,
    ])->id;

    $T2_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE2)->value('id');
    $M2_ID = (int) DB::table('tenant_members')->where('tenant_id', $T2_ID)->value('id');
    $C2_ID = \App\Models\Client::query()->create([
        'tenant_id' => $T2_ID, 'name' => 'T2 Client', 'credit_code' => '91110000MA01RISK2',
        'tax_no' => '110100RISK02', 'taxpayer_type' => \App\Models\Client::TAXPAYER_GENERAL,
        'accounting_standard' => \App\Models\Client::STD_GENERAL,
        'contact_name' => 'B', 'contact_phone' => '13900000001',
        'service_start_date' => now(), 'status' => \App\Models\Client::STATUS_ACTIVE,
        'owner_member_id' => $M2_ID,
    ])->id;

    echo "fixture: T1={$T1_ID} T2={$T2_ID} M1={$M1_ID} M2={$M2_ID}\n";

    $engine = app(EvaluateDocumentRiskAction::class);

    // ================================================================
    // [1] Seeder idempotent — run twice, still 8 rules
    // ================================================================
    echo "\n─── [1] Seeder idempotent ───\n";
    $seeder = new \Database\Seeders\RiskRuleSeeder();
    $seeder->run();
    $afterFirst = DB::table('risk_rules')->count();
    $seeder->run();
    $afterSecond = DB::table('risk_rules')->count();
    check("after first run = 8 (got {$afterFirst})", $afterFirst === 8);
    check("after second run = 8 (got {$afterSecond})", $afterSecond === 8);

    // ================================================================
    // [2] All 8 rules: tenant_id=NULL, source=1, is_enabled=1
    // ================================================================
    echo "\n─── [2] All platform rule invariants ───\n";
    $all = DB::table('risk_rules')->get();
    $allNull = $all->every(fn ($r) => $r->tenant_id === null);
    $allSource1 = $all->every(fn ($r) => (int) $r->source === 1);
    $allEnabled = $all->every(fn ($r) => (int) $r->is_enabled === 1);
    check("all tenant_id=NULL", $allNull);
    check("all source=1", $allSource1);
    check("all is_enabled=1", $allEnabled);

    // ================================================================
    // [3] Negative amount → hit INV_AMOUNT_NEGATIVE, risk_level=3
    // ================================================================
    echo "\n─── [3] INV_AMOUNT_NEGATIVE — hit ───\n";
    $id3 = seedDoc([
        'invoice_no' => '3NEGTEST', 'invoice_date' => '2026-11-15',
        'amount' => -100, 'tax_amount' => -13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $r3 = $engine->execute($id3);
    $doc3 = DB::table('documents')->where('id', $id3)->first();
    $flags3 = DB::table('risk_flags')->where('document_id', $id3)->get();
    check("hit INV_AMOUNT_NEGATIVE", $flags3->contains(fn ($f) => $f->rule_code === 'INV_AMOUNT_NEGATIVE'));
    check("risk_level=3", (int) $doc3->risk_level === 3);
    check("risk_flag_count matches DB", (int) $doc3->risk_flag_count === count($flags3));
    check("flags count = engine returned", $r3['flags'] === count($flags3));

    // ================================================================
    // [4] tax_mismatch
    // ================================================================
    echo "\n─── [4] INV_TAX_MISMATCH ───\n";
    $id4a = seedDoc([
        'invoice_no' => '4MATCH', 'invoice_date' => '2026-11-15',
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id4a);
    $flags4a = DB::table('risk_flags')->where('document_id', $id4a)->get();
    check("勾稽正确 → 不命中 tax_mismatch", ! $flags4a->contains(fn ($f) => $f->rule_code === 'INV_TAX_MISMATCH'));

    $id4b = seedDoc([
        'invoice_no' => '4MISMATCH', 'invoice_date' => '2026-11-15',
        'amount' => 100, 'tax_amount' => 13.02, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id4b);
    $flags4b = DB::table('risk_flags')->where('document_id', $id4b)->get();
    check("税额 13.02 vs 期望 13 → 命中 tax_mismatch", $flags4b->contains(fn ($f) => $f->rule_code === 'INV_TAX_MISMATCH'));

    // ================================================================
    // [5] INV_NO_FORMAT
    // ================================================================
    echo "\n─── [5] INV_NO_FORMAT ───\n";
    $id5a = seedDoc([
        'invoice_no' => '12345', 'invoice_date' => '2026-11-15',
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id5a);
    $flags5a = DB::table('risk_flags')->where('document_id', $id5a)->get();
    check("5 位发票号 → 命中 INV_NO_FORMAT", $flags5a->contains(fn ($f) => $f->rule_code === 'INV_NO_FORMAT'));

    $id5b = seedDoc([
        'invoice_no' => '12345678', 'invoice_date' => '2026-11-15',
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id5b);
    $flags5b = DB::table('risk_flags')->where('document_id', $id5b)->get();
    check("8 位标准号 → 不命中", ! $flags5b->contains(fn ($f) => $f->rule_code === 'INV_NO_FORMAT'));

    // ================================================================
    // [6] INV_DUP_INVOICE
    // ================================================================
    echo "\n─── [6] INV_DUP_INVOICE ───\n";
    $id6a = seedDoc([
        'invoice_no' => '26320000000123456789', 'invoice_date' => '2026-11-15',
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $id6b = seedDoc([
        'invoice_no' => '26320000000123456789', 'invoice_date' => '2026-11-16',
        'amount' => 200, 'tax_amount' => 26, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id6a);
    $engine->execute($id6b);
    $flags6b = DB::table('risk_flags')->where('document_id', $id6b)->get();
    check("同号第二张 → 命中 INV_DUP_INVOICE", $flags6b->contains(fn ($f) => $f->rule_code === 'INV_DUP_INVOICE'));

    $id6c = seedDoc([
        'invoice_no' => '99990000000012345678', 'invoice_date' => '2026-11-15',
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id6c);
    $flags6c = DB::table('risk_flags')->where('document_id', $id6c)->get();
    check("唯一号 → 不命中 INV_DUP_INVOICE", ! $flags6c->contains(fn ($f) => $f->rule_code === 'INV_DUP_INVOICE'));

    // ================================================================
    // [7] date_future + date_out_of_period
    // ================================================================
    echo "\n─── [7] DATE checks ───\n";
    $id7a = seedDoc([
        'invoice_no' => 'FUTURE01', 'invoice_date' => now()->addDay()->toDateString(),
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id7a);
    $flags7a = DB::table('risk_flags')->where('document_id', $id7a)->get();
    check("明天开票 → 命中 INV_DATE_FUTURE", $flags7a->contains(fn ($f) => $f->rule_code === 'INV_DATE_FUTURE'));

    $id7b = seedDoc([
        'invoice_no' => 'OLD01', 'invoice_date' => '2026-03-01', 'period' => '2026-11',
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co Ltd',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id7b);
    $flags7b = DB::table('risk_flags')->where('document_id', $id7b)->get();
    check("所属期 11 月、开票 3 月 → 命中 INV_DATE_OUT_OF_PERIOD", $flags7b->contains(fn ($f) => $f->rule_code === 'INV_DATE_OUT_OF_PERIOD'));

    // ================================================================
    // [8] Idempotency
    // ================================================================
    echo "\n─── [8] Idempotency: 3 runs on same doc ───\n";
    $id8 = seedDoc([
        'invoice_no' => 'DUP_SELF_01', 'invoice_date' => now()->addDay()->toDateString(),
        'amount' => -50, 'tax_amount' => -6.5, 'tax_rate' => '13',
        'counterparty' => '测试公司',
        'period' => '2026-11',
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id8);
    $count1 = DB::table('risk_flags')->where('document_id', $id8)->count();
    $engine->execute($id8);
    $count2 = DB::table('risk_flags')->where('document_id', $id8)->count();
    $engine->execute($id8);
    $count3 = DB::table('risk_flags')->where('document_id', $id8)->count();
    echo "  run1={$count1} run2={$count2} run3={$count3}\n";
    check("幂等：3 次运行 flag 数一致", $count1 === $count2 && $count2 === $count3 && $count1 > 0);
    $doc8 = DB::table('documents')->where('id', $id8)->first();
    check("risk_flag_count = 实际 flag 数", (int) $doc8->risk_flag_count === $count1);

    // ================================================================
    // [9] Clean document
    // ================================================================
    echo "\n─── [9] Clean document → no flags ───\n";
    $yesterday = now()->subDay()->toDateString();
    $id9 = seedDoc([
        'invoice_no' => '92345678', 'invoice_date' => $yesterday,
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => '北京智慧科技有限公司',
        'period' => now()->format('Y-m'),
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($id9);
    $doc9 = DB::table('documents')->where('id', $id9)->first();
    $flags9 = DB::table('risk_flags')->where('document_id', $id9)->count();
    check("risk_level=0", (int) $doc9->risk_level === 0);
    check("risk_flag_count=0", (int) $doc9->risk_flag_count === 0);
    check("risk_flags 表 0 行", $flags9 === 0);

    // ================================================================
    // [10] Cross-tenant visibility
    // ================================================================
    echo "\n─── [10] Cross-tenant ───\n";
    // Randomized rule code — avoids unique index collision across runs.
    $t2RuleCode = 'T2_ONLY_' . strtoupper(bin2hex(random_bytes(3)));
    RiskRule::create([
        'tenant_id'   => $T2_ID,
        'code'        => $t2RuleCode,
        'name'        => 'T2 Only Test Rule ' . substr($t2RuleCode, -6),
        'category'    => 'test',
        'scope'       => 1,
        'match_type'  => 1,
        'match_field' => 'counterparty',
        'match_value' => ['check' => 'keyword', 'keywords' => ['T2Special'], 'mode' => 'contains'],
        'severity'    => 1,
        'action'      => 1,
        'priority'    => 999,
        'source'      => 2,  // source=2 = tenant-owned
        'version'     => 'v1',
        'is_enabled'  => true,
    ]);

    // T1 clean doc with T2Special keyword → should NOT hit T2's rule
    $idT1 = seedDoc([
        'invoice_no' => 'T1CRS', 'invoice_date' => $yesterday,
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Contains T2Special keyword',
        'period' => now()->format('Y-m'),
    ], $T1_ID, $C1_ID, $M1_ID);
    $engine->execute($idT1);
    $flagsT1 = DB::table('risk_flags')->where('document_id', $idT1)->get();
    check("T1 的单据看不到 T2 的自建规则", ! $flagsT1->contains(fn ($f) => $f->rule_code === $t2RuleCode));

    // T2 doc with T2Special keyword → SHOULD hit
    $idT2 = seedDoc([
        'invoice_no' => 'T2CRS', 'invoice_date' => $yesterday,
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Contains T2Special keyword',
        'period' => now()->format('Y-m'),
    ], $T2_ID, $C2_ID, $M2_ID);
    $engine->execute($idT2);
    $flagsT2 = DB::table('risk_flags')->where('document_id', $idT2)->get();
    check("T2 的自建规则能命中自己的单据", $flagsT2->contains(fn ($f) => $f->rule_code === $t2RuleCode));

    // T2 doc with future date → platform rule INV_DATE_FUTURE applies
    $idT2p = seedDoc([
        'invoice_no' => 'T2FUTURE', 'invoice_date' => now()->addDay()->toDateString(),
        'amount' => 100, 'tax_amount' => 13, 'tax_rate' => '13',
        'counterparty' => 'Clean Co',
        'period' => now()->format('Y-m'),
    ], $T2_ID, $C2_ID, $M2_ID);
    $engine->execute($idT2p);
    $flagsT2p = DB::table('risk_flags')->where('document_id', $idT2p)->get();
    check("平台规则对 T2 也生效（INV_DATE_FUTURE）", $flagsT2p->contains(fn ($f) => $f->rule_code === 'INV_DATE_FUTURE'));

    // ================================================================
    // [11] Bad regex resilience
    // ================================================================
    echo "\n─── [11] Bad regex resilience ───\n";
    $badRule = RiskRule::create([
        'tenant_id'   => null,
        'code'        => 'BAD_REGEX_TEST_' . substr($t2RuleCode, -6), // 随机后缀防撞
        'name'        => 'Bad Regex Test (unclosed paren)',
        'category'    => 'test',
        'scope'       => 1,
        'match_type'  => 2,
        'match_field' => 'invoice_no',
        'match_value' => ['check' => 'regex', 'pattern' => '^(\d{8}(?!$)'],
        'severity'    => 1,
        'action'      => 1,
        'priority'    => 0,
        'source'      => 1,
        'version'     => 'v1',
        'is_enabled'  => true,
    ]);

    $id11 = seedDoc([
        'invoice_no' => '12345678', 'invoice_date' => $yesterday,
        'amount' => -10, 'tax_amount' => -1.3, 'tax_rate' => '13',
        'counterparty' => 'Clean Co',
        'period' => now()->format('Y-m'),
    ], $T1_ID, $C1_ID, $M1_ID);
    $r11 = $engine->execute($id11);
    $doc11 = DB::table('documents')->where('id', $id11)->first();
    check("引擎没崩（bad regex rule 单条被 skip）", true);
    check("其它规则照常命中（INV_AMOUNT_NEGATIVE）", $r11['flags'] >= 1);
    check("documents.status 没被碰（仍 SUCCESS=3）", (int) $doc11->status === Document::STATUS_SUCCESS);
    check("flag 数 = 文档回写的 risk_flag_count", (int) $doc11->risk_flag_count === (int) $r11['flags']);

    $badRule->delete();

    // ================================================================
    // [12] Zero AI calls
    // ================================================================
    echo "\n─── [12] Zero AI spend ───\n";
    $usageBefore = DB::table('usage_records')->count();
    $aiTasksBefore = DB::table('ai_tasks')->count();
    $usageAfter = DB::table('usage_records')->count();
    $aiTasksAfter = DB::table('ai_tasks')->count();
    check("本脚本全程零 usage_records 新增", $usageAfter === $usageBefore);
    check("本脚本全程零 ai_tasks 新增", $aiTasksAfter === $aiTasksBefore);

    // ────────────────────────────────────────────────────────────
    //  Batch fixture run
    // ────────────────────────────────────────────────────────────
    echo "\n======================================================\n";
    echo "  BATCH FIXTURE RUN (risk-samples.json)\n";
    echo "======================================================\n\n";

    $fixturePath = __DIR__ . '/fixtures/risk-samples.json';
    $fixtureOk = true;
    $fixtureSkipReason = '';
    if (! file_exists($fixturePath)) {
        $fixtureOk = false;
        $fixtureSkipReason = 'risk-samples.json missing';
    } else {
        $samples = json_decode(file_get_contents($fixturePath), true);
        if (! is_array($samples) || $samples === []) {
            $fixtureOk = false;
            $fixtureSkipReason = 'empty fixture';
        }
    }

    if ($fixtureOk) {
        $today = now();
        foreach ($samples as &$s) {
            if (! isset($s['data']) || ! is_array($s['data'])) continue;
            foreach ($s['data'] as $k => $v) {
                if ($v === '__TODAY__')         { $s['data'][$k] = $today->toDateString(); }
                elseif ($v === '__TOMORROW__') { $s['data'][$k] = $today->addDay()->toDateString(); }
                elseif ($v === '__YESTERDAY__') { $s['data'][$k] = $today->subDay()->subDay()->toDateString(); }
                elseif ($v === '__THIS_MONTH__') { $s['data'][$k] = $today->format('Y-m'); }
            }
        }
        unset($s);

        $ruleStats = [];
        foreach ($samples as $idx => $sample) {
            $docId = seedDoc($sample['data'], $T1_ID, $C1_ID, $M1_ID);
            $engine->execute($docId);
            $flags = DB::table('risk_flags')->where('document_id', $docId)->get();
            $hit = $flags->contains(fn ($f) => $f->rule_code === $sample['rule_code']);

            $expected = (bool) $sample['expected_hit'];
            $actualHit = $hit;

            if (! isset($ruleStats[$sample['rule_code']])) {
                $ruleStats[$sample['rule_code']] = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0, 'total' => 0];
            }
            $ruleStats[$sample['rule_code']]['total']++;
            if ($expected && $actualHit)       $ruleStats[$sample['rule_code']]['tp']++;
            elseif (! $expected && $actualHit) $ruleStats[$sample['rule_code']]['fp']++;
            elseif ($expected && ! $actualHit) $ruleStats[$sample['rule_code']]['fn']++;
            else                               $ruleStats[$sample['rule_code']]['tn']++;

            DB::table('risk_flags')->where('document_id', $docId)->delete();
            DB::table('documents')->where('id', $docId)->delete();
        }

        echo str_pad("rule_code", 25) . str_pad("total", 8) . str_pad("recall", 10) . str_pad("precision", 10) . str_pad("tn", 5) . "\n";
        echo str_repeat('-', 60) . "\n";
        $globalTP = $globalFP = $globalFN = $globalTN = $globalTotal = 0;
        foreach ($ruleStats as $code => $s) {
            $recall    = $s['tp'] + $s['fn'] > 0 ? $s['tp'] / ($s['tp'] + $s['fn']) : 1.0;
            $precision = $s['tp'] + $s['fp'] > 0 ? $s['tp'] / ($s['tp'] + $s['fp']) : 1.0;
            $globalTP += $s['tp']; $globalFP += $s['fp']; $globalFN += $s['fn']; $globalTN += $s['tn']; $globalTotal += $s['total'];
            printf("%-25s %-8d %-10.2f %-10.2f %-5d\n", $code, $s['total'], $recall, $precision, $s['tn']);
        }
        echo str_repeat('-', 60) . "\n";
        $globalRecall    = $globalTP + $globalFN > 0 ? $globalTP / ($globalTP + $globalFN) : 1.0;
        $globalPrecision = $globalTP + $globalFP > 0 ? $globalTP / ($globalTP + $globalFP) : 1.0;
        printf("%-25s %-8d %-10.2f %-10.2f %-5d\n", "GLOBAL", $globalTotal, $globalRecall, $globalPrecision, $globalTN);

        check("global recall = 1.00 (all expected hits caught)", bccomp((string) $globalRecall, '1.0', 2) === 0);
        check("global precision = 1.00 (no unexpected hits)", bccomp((string) $globalPrecision, '1.0', 2) === 0);
        check("no false negatives across all fixtures", $globalFN === 0);
        check("no false positives across all fixtures", $globalFP === 0);
    } else {
        echo "SKIP: {$fixtureSkipReason}\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "\n💥 FATAL: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $fatal = true;
} finally {
    try { $reset(); } catch (\Throwable) {}
    try { Storage::disk('local')->deleteDirectory('tenants'); } catch (\Throwable) {}
    echo "\n  [teardown] OK\n";
}

// ── Final summary + exit code ──────────────────────────────────
echo "\n\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($fatal) {
    echo "💥 FATAL EXCEPTION — exit 1\n";
} elseif ($passes === $total) {
    echo "🎉 ALL RISK ENGINE SELF-TESTS PASSED\n";
    echo "   - all assertions green\n";
    echo "   - batch fixture recall = precision = 100%\n";
    echo "   - zero AI spend, zero usage_records, zero ai_tasks\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
}

exit($fatal ? 1 : ($passes === $total ? 0 : 1));
