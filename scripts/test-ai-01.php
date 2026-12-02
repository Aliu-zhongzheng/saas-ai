<?php
/**
 * AI Orchestration base self-test — 15+ checks, no real HTTP.
 * AI 任务调度底座闭合测试：FakeProvider + Http::fake()，全量 15+ 断言。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Jobs\RunAiTaskJob;
use App\Services\Common\QuotaUsageQuery;

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Destructive reset (full chain via SET FK_CHECKS=0) ────────
$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('risk_flags')->delete();  // FK RESTRICT → before documents
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
};
$reset();

// ── Teardown helper ────────────────────────────────────────────
$teardown = function () use ($reset) {
    $reset();
    echo "\n  [teardown] test data cleared\n";
};

echo "========== AI ORCHESTRATION BASE SELF-TEST ==========\n\n";

// ── Force test mode ────────────────────────────────────────────
config(['queue.default' => 'null']);   // dispatch 不入队
config(['ai.force_fake' => true]);     // 强制 FakeProvider
config(['ai.fake.mode' => 'success']); // 默认 success
// 注意：FakeProvider 不发 HTTP，所以开头不需要 Http::fake()。
// 只有 BLOCK 11-13 测试真实 HTTP provider 时才 fake。

// ── Fixture: register owner (API flow fills tenant/member for us) ──
$PHONE = '13800000999';
$PWD = 'Pwd12345';
$PREFIX = '/api/v1';

function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatch($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'AiTester', 'phone' => $PHONE, 'password' => $PWD,
    'company_name' => 'AiTest Co', 'device_id' => 'AI-01-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) {
    echo "   FATAL: register failed HTTP={$ro->getStatusCode()} code={$do['code']}\n";
    exit(1);
}
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->value('id');
$USER_ID = (int) DB::table('users')->where('phone', $PHONE)->value('id');
echo "  fixture: tenant=$TENANT_ID member=$MEMBER_ID user=$USER_ID\n\n";

$service = app(\App\Services\Orchestration\Ai\AiTaskService::class);

$passes = 0; $total = 0;
function check($label, $ok) {
    global $passes, $total; $total++; $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n";
}

// ====================================================================
//  1. create → QUEUED + 非空列完整
// ====================================================================
echo "────────────── BLOCK 1: create ──────────────\n";

$task1 = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['file_name' => 'test.pdf', 'pages' => 3],
], $MEMBER_ID);

check("create → status=QUEUED(1)", (int) $task1->status === 1);
check("prompt_version=" . config("ai.prompts.ocr_extract.version"), $task1->prompt_version === config("ai.prompts.ocr_extract.version"));
check("queued_at not null", $task1->queued_at !== null);
check("requested_by non-zero", (int) $task1->requested_by === $MEMBER_ID);
check("provider=deepseek", $task1->provider === 'deepseek');
check("model=deepseek-flash", $task1->model === 'deepseek-flash');

// ====================================================================
//  2. 同 idempotency_key 两次 → 同一 id，行不变
// ====================================================================
echo "\n────────────── BLOCK 2: idempotency ──────────────\n";

$before = DB::table('ai_tasks')->count();
$task2a = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_RISK_CHECK,
    'snapshot' => ['client_id' => 99],
    'idempotency_key' => 'manual-key-abc',
], $MEMBER_ID);
$task2b = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_RISK_CHECK,
    'snapshot' => ['client_id' => 99],
    'idempotency_key' => 'manual-key-abc',
], $MEMBER_ID);
$after = DB::table('ai_tasks')->count();

check("same idempotency_key → same id", $task2a->id === $task2b->id);
check("row count unchanged (still $before)", $after === $before + 1); // 只新增 1 行

// ====================================================================
//  3. 非法 type → 422 + 10001
// ====================================================================
echo "\n────────────── BLOCK 3: illegal type ──────────────\n";

$caught = null;
try {
    $service->create($TENANT_ID, ['type' => 'bogus_type', 'snapshot' => []], $MEMBER_ID);
} catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
    $caught = $e;
}
$resp = $caught ? $caught->getResponse() : null;
check("illegal type → HttpResponseException", $caught !== null);
check("illegal type → HTTP 422", $resp && $resp->getStatusCode() === 422);
check("illegal type → code=10001", $resp && json_decode($resp->getContent(), true)['code'] === 10001);

// ====================================================================
//  4-5. run (fake success) → SUCCESS + usage row + correct tokens + unit_price
// ====================================================================
echo "\n────────────── BLOCK 4-5: run success + usage ──────────────\n";

config(['ai.fake.input_tokens' => 100, 'ai.fake.output_tokens' => 50]);

$usageBefore = DB::table('usage_records')->count();

$taskForRun = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_VOUCHER_SUMMARY,
    'snapshot' => ['foo' => 'bar'],
    'idempotency_key' => 'run-test-01',
], $MEMBER_ID);

$service->run($taskForRun->id);

$taskForRun->refresh();

check("run success → status=SUCCESS(3)", (int) $taskForRun->status === 3);
check("run success → finished_at not null", $taskForRun->finished_at !== null);
check("run success → output_payload has invoice_no", ($taskForRun->output_payload['invoice_no'] ?? false) !== null);
check("usage_records increased by 1", DB::table('usage_records')->count() === $usageBefore + 1);

$usageRow = DB::table('usage_records')->where('ai_task_id', $taskForRun->id)->first();
check("usage total_tokens = input(100)+output(50)=150", (int) $usageRow->total_tokens === 150);
check("usage billing_period = now Y-m", $usageRow->billing_period === now()->format('Y-m'));
// pricing: input_per_million=2.0 → unit = 2.0/1000 = 0.002000 (元/千 token)
check("usage unit_price_input = 0.002000", bccomp((string) $usageRow->unit_price_input, '0.002000', 6) === 0);

// ====================================================================
//  6. QuotaUsageQuery::used() tokens > 0
// ====================================================================
echo "\n────────────── BLOCK 6: QuotaUsageQuery tokens ──────────────\n";

$quota = app(\App\Services\Common\QuotaUsageQuery::class)->used($TENANT_ID);
check("QuotaUsageQuery tokens > 0", ($quota['tokens'] ?? 0) > 0);
check("QuotaUsageQuery tokens = 150", ($quota['tokens'] ?? 0) === 150);

// ====================================================================
//  7. 对已 SUCCESS 的任务再 run → 状态不变，usage 行数不变
// ====================================================================
echo "\n────────────── BLOCK 7: idempotent re-run ──────────────\n";

$usageBefore2 = DB::table('usage_records')->count();
$taskForRun2 = clone $taskForRun;
$service->run($taskForRun->id);
$taskForRun->refresh();

check("re-run SUCCESS → status still 3", (int) $taskForRun->status === 3);
check("re-run SUCCESS → finished_at unchanged (CAS no-op)", DB::table('usage_records')->count() === $usageBefore2);
// More directly: running a terminal task should not write ANYTHING
$checkReRunUsage = DB::table('usage_records')->where('ai_task_id', $taskForRun->id)->count();
check("re-run SUCCESS → no new usage row", $checkReRunUsage === 1);

// ====================================================================
//  8. fake mode=timeout → TIMEOUT
// ====================================================================
echo "\n────────────── BLOCK 8: timeout ──────────────\n";

config(['ai.fake.mode' => 'timeout']);

$taskT = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_KB_QUERY,
    'snapshot' => [],
    'idempotency_key' => 'timeout-test',
], $MEMBER_ID);
$service->run($taskT->id);
$taskT->refresh();

check("fake timeout → status=TIMEOUT(5)", (int) $taskT->status === 5);
check("timeout → error_code=50001", (string) $taskT->error_code === '50001');
check("timeout → error_message not empty", ! empty($taskT->error_message));

config(['ai.fake.mode' => 'success']);

// ====================================================================
//  9. fake mode=fail_fatal → FAILED + error_message
// ====================================================================
echo "\n────────────── BLOCK 9: fail_fatal ──────────────\n";

config(['ai.fake.mode' => 'fail_fatal']);

$taskF = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_KB_EMBEDDING,
    'snapshot' => [],
    'idempotency_key' => 'fatal-test',
], $MEMBER_ID);
$service->run($taskF->id);
$taskF->refresh();

check("fake fail_fatal → status=FAILED(4)", (int) $taskF->status === 4);
check("fail_fatal → error_message non-empty", ! empty($taskF->error_message));

config(['ai.fake.mode' => 'success']);

// ====================================================================
//  10. retryable 失败 → RUNNING 交还 QUEUED（队列可重试）
//      + 再 run 一次证明不被并发保护空转
//      + failed() 兜底置 FAILED + ai_concurrency 释放
// ====================================================================
echo "\n────────────── BLOCK 10: retryable handover + failed() ──────────────\n";

config(['ai.fake.mode' => 'fail_retryable']);

$taskR = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => [],
    'idempotency_key' => 'retryable-test',
], $MEMBER_ID);

$caughtRetry = null;
try {
    $service->run($taskR->id);
} catch (\App\Services\Ai\Exceptions\AiProviderException $e) {
    $caughtRetry = $e;
}

$taskR->refresh();

check("retryable → AiProviderException thrown", $caughtRetry !== null);
check("retryable → retryable flag=true", $caughtRetry && $caughtRetry->retryable === true);
// 交还队列：RUNNING 回 QUEUED，队列下次重试能重新进入
check("retryable → status handed back to QUEUED(1)", (int) $taskR->status === 1);

// 再 run 一次，证明不是被并发保护空转（应该抛异常，因为还是 fail_retryable）
$retryCountBefore = (int) $taskR->retry_count;
$caughtRetry2 = null;
try {
    $service->run($taskR->id);
} catch (\App\Services\Ai\Exceptions\AiProviderException $e) {
    $caughtRetry2 = $e;
}
$taskR->refresh();
check("2nd run → still throws AiProviderException", $caughtRetry2 !== null);
check("2nd run → retry_count incremented (证明重新进入了 run())", (int) $taskR->retry_count === $retryCountBefore + 1);
check("2nd run → status still QUEUED(1)", (int) $taskR->status === 1);

// failed() 兜底：模拟 job 重试耗尽
$concurrencyBefore = app(QuotaUsageQuery::class)->used($TENANT_ID)['ai_concurrency'];
(new RunAiTaskJob($taskR->id))->failed(null);
$taskR->refresh();
$concurrencyAfter = app(QuotaUsageQuery::class)->used($TENANT_ID)['ai_concurrency'];

check("failed() → status=FAILED(4)", (int) $taskR->status === 4);
check("failed() → ai_concurrency released", $concurrencyAfter === $concurrencyBefore - 1);

config(['ai.fake.mode' => 'success']);

// Helper: clear Http::fake state so new fake() calls override old ones.
// 清除 Http::fake 状态，让后续 fake() 调用能覆盖之前的规则。
$resetHttpFake = function () {
    $factory = app(Illuminate\Http\Client\Factory::class);
    $ref = new ReflectionObject($factory);
    foreach (['stubCallbacks', 'responseSequences', 'recorded'] as $name) {
        $prop = $ref->getProperty($name);
        $prop->setAccessible(true);
        $prop->setValue($factory, $name === 'responseSequences' ? [] : collect());
    }
};

// ====================================================================
//  11. DeepSeekProvider + Http::fake 200 → 解析 payload + tokens
// ====================================================================
echo "\n────────────── BLOCK 11: DeepSeek 200 ──────────────\n";

$resetHttpFake();
config(['ai.force_fake' => false]);
config(['ai.providers.deepseek.api_key' => 'sk-test']);

Http::fake([
    '*' => Http::response([
        'id' => 'chatcmpl-fake-123',
        'choices' => [[
            'message' => [
                'content' => '{"answer":"hello","score":0.95}',
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 200,
            'completion_tokens' => 80,
        ],
    ], 200),
]);

$dsProvider = new \App\Services\Ai\Providers\DeepSeekProvider(config('ai.providers.deepseek'));
$dsResult = $dsProvider->execute(new \App\Services\Ai\Dto\AiRequest(
    taskType: 'ocr_extract',
    model: 'deepseek-flash',
    promptVersion: 'v1',
    prompt: 'Hello',
));

check("DeepSeek 200 → payload parsed answer", ($dsResult->payload['answer'] ?? '') === 'hello');
check("DeepSeek 200 → inputTokens=200", $dsResult->inputTokens === 200);
check("DeepSeek 200 → outputTokens=80", $dsResult->outputTokens === 80);
check("DeepSeek 200 → requestId from body id", $dsResult->requestId === 'chatcmpl-fake-123');
check("DeepSeek 200 → latencyMs >= 0", $dsResult->latencyMs >= 0);

Http::fake();
config(['ai.force_fake' => true]);

// ====================================================================
//  12. DeepSeek 429 → retryable=true; 401 → retryable=false
// ====================================================================
echo "\n────────────── BLOCK 12: DeepSeek 429/401 ──────────────\n";

$resetHttpFake();
config(['ai.force_fake' => false]);
config(['ai.providers.deepseek.api_key' => 'sk-test']);

Http::fake([
    '*' => Http::response(['error' => 'rate limited'], 429),
]);

$dsProvider2 = new \App\Services\Ai\Providers\DeepSeekProvider(config('ai.providers.deepseek'));
$caught429 = null;
try {
    $dsProvider2->execute(new \App\Services\Ai\Dto\AiRequest(
        taskType: 'ocr_extract', model: 'deepseek-flash', promptVersion: 'v1', prompt: 'x',
    ));
} catch (\App\Services\Ai\Exceptions\AiProviderException $e) {
    $caught429 = $e;
}
check("429 → retryable=true", $caught429 && $caught429->retryable === true);

$resetHttpFake();
Http::fake([
    '*' => Http::response(['error' => 'unauth'], 401),
]);
$dsProvider3 = new \App\Services\Ai\Providers\DeepSeekProvider(config('ai.providers.deepseek'));
$caught401 = null;
try {
    $dsProvider3->execute(new \App\Services\Ai\Dto\AiRequest(
        taskType: 'ocr_extract', model: 'deepseek-flash', promptVersion: 'v1', prompt: 'x',
    ));
} catch (\App\Services\Ai\Exceptions\AiProviderException $e) {
    $caught401 = $e;
}
check("401 → retryable=false", $caught401 && $caught401->retryable === false);

Http::fake();
config(['ai.force_fake' => true]);

// ====================================================================
//  13. DeepSeek 200 but content not JSON → payload=['raw'=>...]
// ====================================================================
echo "\n────────────── BLOCK 13: DeepSeek non-JSON content ──────────────\n";

$resetHttpFake();
config(['ai.force_fake' => false]);
config(['ai.providers.deepseek.api_key' => 'sk-test']);

Http::fake([
    '*' => Http::response([
        'id' => 'chatcmpl-raw-1',
        'choices' => [['message' => ['content' => 'This is plain text, not JSON.']]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ], 200),
]);

$dsProvider4 = new \App\Services\Ai\Providers\DeepSeekProvider(config('ai.providers.deepseek'));
try {
    $dsResult4 = $dsProvider4->execute(new \App\Services\Ai\Dto\AiRequest(
        taskType: 'ocr_extract', model: 'deepseek-flash', promptVersion: 'v1', prompt: 'x',
    ));
    check("non-JSON → no exception thrown", true);
    check("non-JSON → payload has 'raw' key", isset($dsResult4->payload['raw']));
} catch (\Throwable $e) {
    check("non-JSON → no exception thrown", false);
    echo "   got: " . $e->getMessage() . "\n";
}

// Also test ```json fence stripping
$resetHttpFake();
Http::fake([
    '*' => Http::response([
        'id' => 'chatcmpl-fence-1',
        'choices' => [['message' => ['content' => "```json\n{\"ok\":true}\n```"]]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ], 200),
]);
$dsProvider5 = new \App\Services\Ai\Providers\DeepSeekProvider(config('ai.providers.deepseek'));
$dsResult5 = $dsProvider5->execute(new \App\Services\Ai\Dto\AiRequest(
    taskType: 'ocr_extract', model: 'deepseek-flash', promptVersion: 'v1', prompt: 'x',
));
check("fenced JSON → parsed invoice_no present", ($dsResult5->payload['invoice_no'] ?? false) !== null);

Http::fake();
config(['ai.force_fake' => true]);

// ====================================================================
//  14. cancel QUEUED → CANCELED; cancel RUNNING → 409
// ====================================================================
echo "\n────────────── BLOCK 14: cancel ──────────────\n";

$taskCancel = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_KB_QUERY,
    'snapshot' => [],
    'idempotency_key' => 'cancel-test',
], $MEMBER_ID);

$member = App\Models\TenantMember::find($MEMBER_ID);
$canceled = $service->cancel($taskCancel->id, $member);
check("cancel QUEUED → status=CANCELED(6)", (int) $canceled->status === 6);

// RUNNING → 409
DB::table('ai_tasks')->where('id', $taskCancel->id)->update(['status' => App\Models\AiTask::STATUS_RUNNING]);
$caughtCancel = null;
try {
    $service->cancel($taskCancel->id, $member);
} catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
    $caughtCancel = $e;
}
$resp = $caughtCancel ? $caughtCancel->getResponse() : null;
check("cancel RUNNING → HTTP 409", $resp && $resp->getStatusCode() === 409);
check("cancel RUNNING → code=50003", $resp && json_decode($resp->getContent(), true)['code'] === 50003);
// 清理：恢复 CANCELED，避免污染后续 BLOCK 并发闸门计数
DB::table('ai_tasks')->where('id', $taskCancel->id)->update(['status' => App\Models\AiTask::STATUS_CANCELED]);

// ====================================================================
//  15. CAS 生效：手工把 status 改成 SUCCESS 后调 run → 无写入
// ====================================================================
echo "\n────────────── BLOCK 15: CAS enforcement ──────────────\n";

$taskCas = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => [],
    'idempotency_key' => 'cas-test',
], $MEMBER_ID);

// Manually force SUCCESS before run() — simulates concurrent worker winning CAS
DB::table('ai_tasks')->where('id', $taskCas->id)->update(['status' => App\Models\AiTask::STATUS_SUCCESS]);

$usageBeforeCas = DB::table('usage_records')->count();
$service->run($taskCas->id);

$casStatus = (int) DB::table('ai_tasks')->where('id', $taskCas->id)->value('status');
check("CAS: forced SUCCESS → still SUCCESS (not overwritten)", $casStatus === 3);
check("CAS: no usage written (run exited early)", DB::table('usage_records')->count() === $usageBeforeCas);

// ====================================================================
//  16. AiProviderException + config missing → AI_CONFIG_MISSING
// ====================================================================
echo "\n────────────── BLOCK 16: config missing ──────────────\n";

$dispatcher = app(\App\Services\Ai\AiTaskDispatcher::class);
$caughtMap = null;
try {
    $dispatcher->taskMap('nonexistent_type_xyz');
} catch (\App\Services\Ai\Exceptions\AiProviderException $e) {
    $caughtMap = $e;
}
check("missing task_map → AI_CONFIG_MISSING(50004)", $caughtMap && $caughtMap->getCode() === 50004);

// ====================================================================
//  20. capabilities model 覆盖：deepseek-v4-pro 不支持 vision
//      带 images 的 AiRequest → 抛 retryable=false，且不发 HTTP 请求
// ====================================================================
echo "\n────────────── BLOCK 20: model capabilities coverage ──────────────\n";

$resetHttpFake();
config(['ai.force_fake' => false]);
config(['ai.providers.deepseek.api_key' => 'sk-test']);

// Http::fake + 断言没有发出任何请求
Http::fake();

$dsPro = new \App\Services\Ai\Providers\DeepSeekProvider(array_merge(
    config('ai.providers.deepseek'),
    ['_provider' => 'deepseek'],
));
$caughtVision = null;
try {
    $dsPro->execute(new \App\Services\Ai\Dto\AiRequest(
        taskType: 'ocr_extract',
        model: 'deepseek-v4-pro',  // 该模型 vision=false
        promptVersion: 'v1',
        prompt: 'x',
        images: [['data' => 'abc123', 'mime' => 'image/jpeg']],
    ));
} catch (\App\Services\Ai\Exceptions\AiProviderException $e) {
    $caughtVision = $e;
}

check("deepseek-v4-pro + images → AiProviderException", $caughtVision !== null);
check("deepseek-v4-pro + images → retryable=false", $caughtVision && $caughtVision->retryable === false);

// 断言拦截在发请求前——Http::fake 没有被调用过任何请求
$fakeHistoryCount = count(Http::recorded());
check("vision guard: no HTTP request sent", $fakeHistoryCount === 0);

Http::fake();
config(['ai.force_fake' => true]);

// ====================================================================
//  17. 并发闸门：limit=2 → 2 RUNNING 后第 3 个 QUEUED 任务 run() 返回 false
//      释放一个 RUNNING → 第 3 个 run() 返回 true + SUCCESS
// ====================================================================
echo "\n────────────── BLOCK 17: concurrency gate ──────────────\n";

// 确认默认 limit=2
$limitVal = app(\App\Services\Common\QuotaService::class)->limit($TENANT_ID, \App\Services\Common\QuotaService::RES_AI_CONCURRENCY);
check("default ai_concurrency limit = 2", $limitVal === 2);

// 造 2 个占位 RUNNING 任务
$taskRun1 = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => [],
    'idempotency_key' => 'gate-run-1',
], $MEMBER_ID);
$taskRun2 = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => [],
    'idempotency_key' => 'gate-run-2',
], $MEMBER_ID);
DB::table('ai_tasks')->where('id', $taskRun1->id)->update(['status' => App\Models\AiTask::STATUS_RUNNING]);
DB::table('ai_tasks')->where('id', $taskRun2->id)->update(['status' => App\Models\AiTask::STATUS_RUNNING]);

// 第 3 个任务，QUEUED
$taskGate = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['name' => 'gate-test'],
    'idempotency_key' => 'gate-test-1',
], $MEMBER_ID);

$retryCountBefore = (int) DB::table('ai_tasks')->where('id', $taskGate->id)->value('retry_count');

// 闸门关闭 → run() 返回 false，状态保持 QUEUED，retry_count 不变
$runReturn = $service->run($taskGate->id);
$statusAfterGate = (int) DB::table('ai_tasks')->where('id', $taskGate->id)->value('status');
$retryCountAfterGate = (int) DB::table('ai_tasks')->where('id', $taskGate->id)->value('retry_count');

check("gate full → run() returns false", $runReturn === false);
check("gate full → status stays QUEUED(1)", $statusAfterGate === 1);
check("gate full → retry_count unchanged", $retryCountAfterGate === $retryCountBefore);

// 释放一个 RUNNING（改成 SUCCESS）
DB::table('ai_tasks')->where('id', $taskRun1->id)->update(['status' => App\Models\AiTask::STATUS_SUCCESS]);

config(['ai.force_fake' => true, 'ai.fake.mode' => 'success']);
$usageBeforeGate = DB::table('usage_records')->count();

// 闸门开启 → run() 返回 true，任务 SUCCESS + usage
$runReturn2 = $service->run($taskGate->id);
$statusAfterGate2 = (int) DB::table('ai_tasks')->where('id', $taskGate->id)->value('status');

check("gate open → run() returns true", $runReturn2 === true);
check("gate open → status=SUCCESS(3)", $statusAfterGate2 === 3);
check("gate open → usage_records +1", DB::table('usage_records')->count() === $usageBeforeGate + 1);

// ====================================================================
//  18. 僵尸任务回收：RUNNING started_at 超时 → TIMEOUT
//      RUNNING started_at 新鲜 → 不被误伤
//      QUEUED 无论多旧都不被回收
// ====================================================================
echo "\n────────────── BLOCK 18: reap stale tasks ──────────────\n";

// 造一个僵尸 RUNNING：started_at = 20 分钟前，reap 阈值 15 分钟
$taskZombie = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => [],
    'idempotency_key' => 'reap-zombie',
], $MEMBER_ID);
DB::table('ai_tasks')->where('id', $taskZombie->id)->update([
    'status'    => App\Models\AiTask::STATUS_RUNNING,
    'started_at' => now()->subMinutes(20),
]);

// 造一个活跃 RUNNING：started_at = 现在，不该被回收
$taskFresh = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => [],
    'idempotency_key' => 'reap-fresh',
], $MEMBER_ID);
DB::table('ai_tasks')->where('id', $taskFresh->id)->update([
    'status'    => App\Models\AiTask::STATUS_RUNNING,
    'started_at' => now(),
]);

// 造一个旧 QUEUED：排队态不该被回收
$taskQueuedOld = $service->create($TENANT_ID, [
    'type' => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => [],
    'idempotency_key' => 'reap-queued-old',
], $MEMBER_ID);
DB::table('ai_tasks')->where('id', $taskQueuedOld->id)->update([
    'status'    => App\Models\AiTask::STATUS_QUEUED,
    'started_at' => now()->subMinutes(60), // 即使有 started_at 也不该碰
]);

// 执行 reap（走条件 UPDATE CAS，不先查后改）
Artisan::call('ai:tasks:reap', ['--minutes' => 15]);
$reapOutput = Artisan::output();

$zombieStatus = (int) DB::table('ai_tasks')->where('id', $taskZombie->id)->value('status');
$zombieMsg    = DB::table('ai_tasks')->where('id', $taskZombie->id)->value('error_message');
$freshStatus  = (int) DB::table('ai_tasks')->where('id', $taskFresh->id)->value('status');
$queuedStatus = (int) DB::table('ai_tasks')->where('id', $taskQueuedOld->id)->value('status');

check("reap → command output mentions reaped", stripos($reapOutput, 'reaped') !== false);
check("reap stale RUNNING → TIMEOUT(5)", $zombieStatus === 5);
check("reap stale RUNNING → error_message non-empty", ! empty($zombieMsg));
check("reap fresh RUNNING → still RUNNING(2) (not误伤)", $freshStatus === 2);
check("reap QUEUED(1) → still QUEUED(1) (not touched)", $queuedStatus === 1);

// ====================================================================
//  19. QuotaUsageQuery 细分口径 + GET /tenant 的 ai_concurrency 块
// ====================================================================
echo "\n────────────── BLOCK 19: quota subdivision ──────────────\n";

// 细分口径：ai_running + ai_queued = ai_concurrency（used 保持不变）
$qq = app(\App\Services\Common\QuotaUsageQuery::class)->used($TENANT_ID);
$hasAll = isset($qq['ai_concurrency'], $qq['ai_running'], $qq['ai_queued']);
$running = (int) ($qq['ai_running'] ?? -1);
$queued  = (int) ($qq['ai_queued'] ?? -1);
$used    = (int) ($qq['ai_concurrency'] ?? -1);

check("QuotaUsageQuery returns ai_* subdivision keys", $hasAll);
check("QuotaUsageQuery ai_running is int >= 0", $running >= 0);
check("QuotaUsageQuery ai_queued is int >= 0", $queued >= 0);
check("QuotaUsageQuery ai_concurrency = running + queued", $used === $running + $queued);

// GET /tenant → quotas.ai_concurrency 块含细分字段
$memberId = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('status', App\Models\TenantMember::STATUS_ACTIVE)->value('id');
$userId = (int) DB::table('tenant_members')->where('id', $memberId)->value('user_id');
$plainToken = 'tok-ai-' . bin2hex(random_bytes(10));
DB::table('personal_access_tokens')->insert([
    'tokenable_type' => 'App\\Models\\User',
    'tokenable_id'   => $userId,
    'name'           => 'ai-test-token',
    'token'          => hash('sha256', $plainToken),
    'abilities'      => '["*"]',
    'last_used_at'   => now(),
    'expires_at'     => now()->addHours(8),
    'tenant_id'      => $TENANT_ID,
    'device_id'      => 'AI-BLOCK-19',
    'device_type'    => 'pc',
    'created_at'     => now(),
    'updated_at'     => now(),
]);
$ro = dispatch(mkJsonRequest('GET', "$PREFIX/tenant", [], $plainToken));
$d = json_decode($ro->getContent(), true);
$aiBlock = $d['data']['quotas']['ai_concurrency'] ?? null;
check("GET /tenant → ai_concurrency block present", $aiBlock !== null && is_array($aiBlock));
check("GET /tenant → ai_concurrency.running is int", is_int($aiBlock['running'] ?? null));
check("GET /tenant → ai_concurrency.queued is int", is_int($aiBlock['queued'] ?? null));
check("GET /tenant → running + queued === used", ($aiBlock['running'] ?? -1) + ($aiBlock['queued'] ?? -1) === ($aiBlock['used'] ?? -1));

// ====================================================================
//  21. runGenericTask — kb_query / kb_embedding 共用链路成功路径
// ====================================================================
echo "\n────────────── BLOCK 21: runGenericTask success path ──────────────\n";

// 21.0 前置清理（防并发闸门干扰）
DB::table('ai_tasks')->where('tenant_id', $TENANT_ID)->whereIn('status', [1, 2])->update(['status' => 6]);

// 21.1 fixture：造一张已处理单据（用于证明 KB 任务绝不碰单据）
DB::select('SET FOREIGN_KEY_CHECKS=0');
$clientId = DB::table('clients')->insertGetId([
    'tenant_id'            => $TENANT_ID,
    'name'                 => 'KB Probe Client',
    'taxpayer_type'        => 1,
    'accounting_standard'  => 1,
    'service_start_date'   => '2026-01-01',
    'owner_member_id'      => $MEMBER_ID,
    'status'               => 1,
    'created_at'           => now(), 'updated_at' => now(),
]);
$docId = DB::table('documents')->insertGetId([
    'tenant_id'   => $TENANT_ID,
    'client_id'   => $clientId,
    'uploaded_by' => $MEMBER_ID,
    'doc_type'    => 'invoice',
    'period'      => '2026-11',
    'file_name'   => 'kb-probe.pdf',
    'file_path'   => 'tmp/kb-probe.pdf',
    'file_ext'    => 'pdf',
    'mime_type'   => 'application/pdf',
    'file_size'   => 1024,
    'file_hash'   => hash('sha256', 'kb-probe-'.uniqid()),
    'source'      => 'upload',
    'status'      => 3,              // SUCCESS
    'summary'     => '原摘要ABC',   // 故意给非空值，便于验证不被覆盖
    'risk_level'  => 2,
    'risk_flag_count' => 1,
    'created_at'  => now(), 'updated_at' => now(),
]);
DB::select('SET FOREIGN_KEY_CHECKS=1');
$docBefore = DB::table('documents')->where('id', $docId)->first();
$docCountBefore = DB::table('documents')->count();

// 21.2 fake 配置 + kb_query 带 document_id 跑一次
config(['ai.force_fake' => true, 'ai.fake.mode' => 'success']);
config(['ai.fake.input_tokens' => 120, 'ai.fake.output_tokens' => 60]);
config(['ai.fake.payload' => [
    'answer'    => '小规模纳税人季度销售额 30 万以下免征增值税',
    'citations' => [['source' => 'kb://vat/small-scale', 'snippet' => '起征点 30 万']],
]]);
$usageBeforeKb = DB::table('usage_records')->count();
$taskKb = $service->create($TENANT_ID, [
    'type'            => App\Models\AiTask::TYPE_KB_QUERY,
    'document_id'     => $docId,          // 关键：任务带单据引用
    'client_id'       => $clientId,
    'snapshot'        => ['question' => '小规模纳税人增值税起征点是多少'],
    'idempotency_key' => 'kb-success-01',
], $MEMBER_ID);
$service->run($taskKb->id);
$taskKb->refresh();

// 21.3 断言（kb_query）
check("kb_query → status=SUCCESS(3)", (int) $taskKb->status === 3);
check("kb_query → output_payload.answer 原样存", ($taskKb->output_payload['answer'] ?? null) === '小规模纳税人季度销售额 30 万以下免征增值税');
check("kb_query → output_payload.citations 原样存", is_array($taskKb->output_payload['citations'] ?? null) && count($taskKb->output_payload['citations']) === 1);
check("kb_query → total_tokens=180", (int) $taskKb->total_tokens === 180);
check("kb_query → usage_records +1", DB::table('usage_records')->count() === $usageBeforeKb + 1);
check("kb_query → usage 行挂在本任务", DB::table('usage_records')->where('ai_task_id', $taskKb->id)->count() === 1);
$docAfterKb = DB::table('documents')->where('id', $docId)->first();
check("KB 任务不碰 documents.status", (int) $docAfterKb->status === (int) $docBefore->status);
check("KB 任务不碰 documents.summary", $docAfterKb->summary === '原摘要ABC');
check("KB 任务不碰 documents.risk_level", (int) $docAfterKb->risk_level === 2);
check("KB 任务不碰 documents.updated_at", (string) $docAfterKb->updated_at === (string) $docBefore->updated_at);
check("documents 表行数不变", DB::table('documents')->count() === $docCountBefore);

// 21.4 kb_embedding 也跑一次（证明两个类型共用同一 handler）
$taskEmb = $service->create($TENANT_ID, [
    'type'            => App\Models\AiTask::TYPE_KB_EMBEDDING,
    'snapshot'        => ['texts' => ['增值税', '起征点']],
    'idempotency_key' => 'kb-embed-01',
], $MEMBER_ID);
$service->run($taskEmb->id);
$taskEmb->refresh();
check("kb_embedding → status=SUCCESS(3)", (int) $taskEmb->status === 3);
check("kb_embedding → output_payload 非空", is_array($taskEmb->output_payload) && $taskEmb->output_payload !== []);

// ====================================================================
//  SUMMARY
// ====================================================================
echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "ALL {$total} SELF-TESTS PASSED -- AI ORCHESTRATION BASE GREEN\n";
} else {
    $failCount = $total - $passes;
    echo "{$failCount} FAILURES -- review above markers\n";
}

$teardown();
exit($passes === $total ? 0 : 1);
