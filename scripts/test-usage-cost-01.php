<?php
/**
 * Unit 12 — usage_records 缓存/推理 token 采集 + 分档计价 自测。
 *
 * A. fake 路径等价：input=100/output=50/hit=0/miss=0 → cost=0.0006, unit_price_input=0.002,
 *    unit_price_output=0.008, total_tokens=150。硬约束 1：fake cost 必须与 v11 逐字节一致。
 *
 * B. 分档正确：hit=768/miss=232/output=1453（合计 input=1000）→ cost=0.0121，
 *    落库三列分别为 768 / 232 / 1388（reasoning）。
 *    算式：768/1000*0.00004 + 232/1000*0.002 + 1453/1000*0.008 = 0.0121187 → round=0.0121
 *
 * C. 旧算法对照：同 B 的 token 数若 hit/miss 都为 0 → cost=0.0136，
 *    证明分档只影响有缓存字段的调用。
 *    算式：1000/1000*0.002 + 1453/1000*0.008 = 0.013624 → round=0.0136
 *
 * D. 迁移默认值：对一条只写 input/output 的记录，三列读出均为 0，聚合 cost 不受影响。
 *
 * 纯 DB 操作 + 反射调私有方法（computeCost / writeUsage），零真实 API 调用。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use App\Models\UsageRecord;
use App\Services\Ai\Dto\AiResult;
use App\Services\Orchestration\Ai\AiTaskService;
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
function mkFixture(int &$tenantId, int &$memberId): void {
    global $app;
    $hashedPwd = password_hash('Pwd12345', PASSWORD_BCRYPT);
    DB::table('users')->insert([
        'name' => 'CostTester', 'phone' => '13999998888', 'password' => $hashedPwd,
        'email' => 'cost@t.local', 'email_verified_at' => now(), 'status' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $userId = (int) DB::table('users')->where('phone', '13999998888')->value('id');

    DB::table('tenants')->insert([
        'code' => 'T12CST'.date('md'), 'name' => 'T12 Cost Tenant',
        'contact_name' => 'CostTester', 'contact_phone' => '13999998888',
        'plan_code' => 'trial', 'plan_started_at' => now()->toDateString(),
        'plan_expires_at' => now()->addDays(14)->toDateString(),
        'quota_tokens_monthly' => 1000000,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $tenantId = (int) DB::table('tenants')->where('contact_phone', '13999998888')->value('id');

    DB::table('tenant_members')->insert([
        'tenant_id' => $tenantId, 'user_id' => $userId, 'role' => 'owner',
        'status' => 1, 'is_default' => 1, 'joined_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $memberId = (int) DB::table('tenant_members')->where('tenant_id', $tenantId)->where('user_id', $userId)->value('id');
}

/**
 * 通过反射调用 AiTaskService::computeCost（私有方法）。
 */
function reflectComputeCost(AiTaskService $svc, AiTask $task, AiResult $result): array {
    $ref = new ReflectionMethod($svc, 'computeCost');
    $ref->setAccessible(true);
    return $ref->invoke($svc, $task, $result);
}

/**
 * 通过反射调用 AiTaskService::writeUsage（私有方法）。
 */
function reflectWriteUsage(AiTaskService $svc, AiTask $task, AiResult $result, float $unitIn, float $unitOut, string $costAmount): bool {
    $ref = new ReflectionMethod($svc, 'writeUsage');
    $ref->setAccessible(true);
    return $ref->invoke($svc, $task, $result, $unitIn, $unitOut, $costAmount);
}

echo "\n========== UNIT 12 USAGE COST TIERING SELF-TEST ==========\n\n";
$passes = 0; $total = 0;
$fatal = false;

try {
    $tenantId = 0; $memberId = 0;
    mkFixture($tenantId, $memberId);
    echo "fixture: tenant={$tenantId} member={$memberId}\n";

    // 创建一条 AiTask 供 computeCost/writeUsage 使用
    DB::table('ai_tasks')->insert([
        'tenant_id' => $tenantId, 'type' => 'ocr_extract', 'status' => AiTask::STATUS_SUCCESS,
        'provider' => 'deepseek', 'model' => 'deepseek-flash', 'priority' => 0,
        'prompt_version' => 'v12-test', 'input_tokens' => 0, 'output_tokens' => 0,
        'total_tokens' => 0, 'cost_amount' => 0, 'latency_ms' => 0, 'retry_count' => 0,
        'idempotency_key' => \Illuminate\Support\Str::uuid()->toString(),
        'requested_by' => $memberId,
        'queued_at' => now(), 'started_at' => now(), 'finished_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $taskId = (int) DB::getPdo()->lastInsertId();
    $task = AiTask::query()->findOrFail($taskId);
    echo "fixture: ai_task={$taskId}\n";

    $svc = app(AiTaskService::class);

    // ──────── 断言 A：fake 路径等价 ──────────────────────────────
    echo "\n─── A: fake path equivalence (hit=miss=0) ───\n";
    // FakeProvider 默认字段：input=100, output=50, 缓存字段默认 0
    // 用构造 AiResult 模拟 FakeProvider 的输出
    $resultA = new AiResult(
        content: '{"invoice_no":"X"}',
        payload: ['invoice_no' => 'X', 'amount' => 1],
        inputTokens: 100,
        outputTokens: 50,
        requestId: 'fake-A-' . uniqid(),
        latencyMs: 100,
        finishReason: 'stop',
        // 新字段默认 0——与 FakeProvider 直写 AiResult 的行为一致
    );

    [$unitInA, $unitOutA, $costA] = reflectComputeCost($svc, $task, $resultA);
    echo "    unitIn={$unitInA} unitOut={$unitOutA} cost={$costA}\n";
    check("A cost=0.0006 (got {$costA})", $costA === '0.0006');
    check("A unit_price_input=0.002000 (got {$unitInA})", abs($unitInA - 0.002) < 0.0000005);
    check("A unit_price_output=0.008000 (got {$unitOutA})", abs($unitOutA - 0.008) < 0.0000005);
    check("A total_tokens=150", $resultA->totalTokens() === 150);
    // 缓存字段全 0
    check("A cacheHitTokens=0", $resultA->cacheHitTokens === 0);
    check("A cacheMissTokens=0", $resultA->cacheMissTokens === 0);

    // writeUsage 落库验证——三列也应为 0
    DB::table('usage_records')->delete();
    reflectWriteUsage($svc, $task, $resultA, $unitInA, $unitOutA, $costA);
    $rowA = DB::table('usage_records')->first();
    check("A 落库成功", $rowA !== null);
    check("A 落库 cost_amount=0.0006", (string) $rowA->cost_amount === '0.0006');
    check("A 落库 input_tokens=100", (int) $rowA->input_tokens === 100);
    check("A 落库 output_tokens=50", (int) $rowA->output_tokens === 50);
    check("A 落库 input_cache_hit_tokens=0", (int) $rowA->input_cache_hit_tokens === 0);
    check("A 落库 input_cache_miss_tokens=0", (int) $rowA->input_cache_miss_tokens === 0);
    check("A 落库 reasoning_tokens=0", (int) $rowA->reasoning_tokens === 0);

    // ──────── 断言 B：分档正确 ──────────────────────────────────
    echo "\n─── B: tiered pricing correct (hit=768 miss=232 output=1453) ───\n";
    $resultB = new AiResult(
        content: '{"invoice_no":"B"}',
        payload: ['invoice_no' => 'B', 'amount' => 999],
        inputTokens: 1000,  // = 768 + 232
        outputTokens: 1453,
        requestId: 'real-B-' . uniqid(),
        latencyMs: 1800,
        finishReason: 'stop',
        // v12 新增缓存/推理字段——模拟 DeepSeek 真实返回
        cacheHitTokens: 768,
        cacheMissTokens: 232,
        reasoningTokens: 1388,
    );

    [$unitInB, $unitOutB, $costB] = reflectComputeCost($svc, $task, $resultB);
    echo "    unitIn={$unitInB} unitOut={$unitOutB} cost={$costB}\n";
    // 预期算式：768/1000*0.00004 + 232/1000*0.002 + 1453/1000*0.008
    //          = 0.00003072 + 0.000464 + 0.011624 = 0.01211872 → round=0.0121
    check("B cost=0.0121 (got {$costB})", $costB === '0.0121');
    check("B unitIn 仍是 0.002（缓存未命中价）", abs($unitInB - 0.002) < 0.0000005);
    check("B unitOut 仍是 0.008", abs($unitOutB - 0.008) < 0.0000005);

    // writeUsage 落库——验证三列正确
    DB::table('usage_records')->delete();
    reflectWriteUsage($svc, $task, $resultB, $unitInB, $unitOutB, $costB);
    $rowB = DB::table('usage_records')->first();
    check("B 落库成功", $rowB !== null);
    check("B 落库 input_cache_hit_tokens=768", (int) $rowB->input_cache_hit_tokens === 768);
    check("B 落库 input_cache_miss_tokens=232", (int) $rowB->input_cache_miss_tokens === 232);
    check("B 落库 reasoning_tokens=1388", (int) $rowB->reasoning_tokens === 1388);
    check("B 落库 input_tokens=1000 (hit+miss)", (int) $rowB->input_tokens === 1000);
    check("B 落库 output_tokens=1453", (int) $rowB->output_tokens === 1453);

    // 自检：unit_price_input 仍写缓存未命中价，不新增列存命中价
    check("B unit_price_input 仍是全价 0.002（got {$rowB->unit_price_input}）",
        abs((float) $rowB->unit_price_input - 0.002) < 0.0000005);

    // ──────── 断言 C：旧算法对照（同 B 的 token 数，hit/miss 都 0） ──
    echo "\n─── C: old algorithm fallback (same tokens as B, hit/miss=0) ───\n";
    $resultC = new AiResult(
        content: '{"invoice_no":"C"}',
        payload: ['invoice_no' => 'C', 'amount' => 999],
        inputTokens: 1000,
        outputTokens: 1453,
        requestId: 'real-C-' . uniqid(),
        latencyMs: 1800,
        finishReason: 'stop',
        // 缓存字段全 0 → 走旧算法
        cacheHitTokens: 0,
        cacheMissTokens: 0,
        reasoningTokens: 0,
    );
    [$unitInC, $unitOutC, $costC] = reflectComputeCost($svc, $task, $resultC);
    echo "    unitIn={$unitInC} unitOut={$unitOutC} cost={$costC}\n";
    // 旧算法算式：1000/1000*0.002 + 1453/1000*0.008 = 0.002 + 0.011624 = 0.013624 → round=0.0136
    check("C cost=0.0136 (got {$costC})", $costC === '0.0136');
    // 分档比旧算法便宜——证明分档只影响有缓存字段的调用
    check("B cost (0.0121) < C cost (0.0136) — 分档确实优惠", (float) $costB < (float) $costC);

    // ──────── 断言 D：迁移默认值 + 聚合 cost 不受影响 ────────────
    echo "\n─── D: migration defaults + aggregation unaffected ───\n";
    // 直接 insert 一条不带新字段的 usage_records（模拟历史记录回填）
    // Eloquent 会自动走 fillable，没填的新列有 DB default 0
    DB::table('usage_records')->delete();
    $tidD = \Illuminate\Support\Str::uuid()->toString();
    DB::table('usage_records')->insert([
        'tenant_id' => $tenantId, 'ai_task_id' => $taskId, 'tenant_member_id' => $memberId,
        'provider' => 'deepseek', 'model' => 'deepseek-flash', 'task_type' => 'ocr_extract',
        'input_tokens' => 500, 'output_tokens' => 200, 'total_tokens' => 700,
        'unit_price_input' => 0.002, 'unit_price_output' => 0.008, 'cost_amount' => 0.0260,
        'request_id' => 'legacy-D', 'is_billable' => true,
        'billing_period' => now()->format('Y-m'), 'occurred_at' => now(), 'created_at' => now(),
        // 注意：不提供三新列——让 migration default 值生效
    ]);
    $rowD = DB::table('usage_records')->where('request_id', 'legacy-D')->first();
    check("D 记录插入成功", $rowD !== null);
    check("D input_cache_hit_tokens 默认 0", (int) $rowD->input_cache_hit_tokens === 0);
    check("D input_cache_miss_tokens 默认 0", (int) $rowD->input_cache_miss_tokens === 0);
    check("D reasoning_tokens 默认 0", (int) $rowD->reasoning_tokens === 0);
    check("D cost_amount 仍 0.0260（聚合不受影响）", (string) $rowD->cost_amount === '0.0260');

    // 聚合 sanity：summary 接口不改新列，只累加 cost_amount——加一条新记录后 cost 应叠加
    DB::table('usage_records')->insert([
        'tenant_id' => $tenantId, 'ai_task_id' => $taskId, 'tenant_member_id' => $memberId,
        'provider' => 'deepseek', 'model' => 'deepseek-flash', 'task_type' => 'ocr_extract',
        'input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150,
        'unit_price_input' => 0.002, 'unit_price_output' => 0.008, 'cost_amount' => 0.0006,
        'request_id' => 'new-D', 'is_billable' => true,
        'billing_period' => now()->format('Y-m'), 'occurred_at' => now(), 'created_at' => now(),
        // 新列显式填 0
        'input_cache_hit_tokens' => 0, 'input_cache_miss_tokens' => 0, 'reasoning_tokens' => 0,
    ]);
    $sumCost = DB::table('usage_records')
        ->where('tenant_id', $tenantId)
        ->where('is_billable', true)
        ->sum('cost_amount');
    $expectedSum = '0.0266'; // 0.0260 + 0.0006
    check("D 聚合 cost 叠加正确 ({$sumCost} vs {$expectedSum})", bccomp((string)$sumCost, $expectedSum, 4) === 0);

    // 顺带验证 UsageRecord 模型 fillable——用 Eloquent::create 再插一条
    // 注意：UsageRecord Eloquent 直接 create 不会自动算 total_tokens（那是 RecordUsageAction 里做的），
    // 所以这里必须显式填 total_tokens，否则 DB NOT NULL + 无 default 会报错。
    $uRec = UsageRecord::create([
        'tenant_id' => $tenantId, 'ai_task_id' => $taskId, 'tenant_member_id' => $memberId,
        'provider' => 'deepseek', 'model' => 'deepseek-flash', 'task_type' => 'ocr_extract',
        'input_tokens' => 200, 'output_tokens' => 80,
        'total_tokens' => 280,  // Eloquent 直写不会自动算——必须显式填
        'request_id' => 'eloquent-D-' . uniqid(),
        'occurred_at' => now(), 'billing_period' => now()->format('Y-m'),
        'unit_price_input' => 0.002, 'unit_price_output' => 0.008, 'cost_amount' => 0.0064,
        'is_billable' => true,
        'input_cache_hit_tokens' => 50,  // 显式带缓存字段
        'input_cache_miss_tokens' => 150,
        'reasoning_tokens' => 76,
    ]);
    check("D Eloquent::create 成功", $uRec->exists);
    check("D Eloquent 缓存字段落库正确 hit=50", (int) $uRec->input_cache_hit_tokens === 50);
    check("D Eloquent 缓存字段落库正确 miss=150", (int) $uRec->input_cache_miss_tokens === 150);
    check("D Eloquent 推理字段落库正确 reasoning=76", (int) $uRec->reasoning_tokens === 76);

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
    echo "🎉 ALL UNIT 12 USAGE COST TIERING SELF-TESTS PASSED\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
}

exit($fatal ? 1 : ($passes === $total ? 0 : 1));
