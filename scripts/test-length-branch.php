<?php
/**
 * 验证 finish_reason=length 截断场景的空结果分支完整链路。
 *
 * 用 FakeProvider length_empty mode 模拟：
 *   - finishReason = 'length'、content = ''、payload = []
 *   - inputTokens = 1500、outputTokens = 2048（确保 costAmount > 0）
 *
 * 预期：
 *   1. task.status         = 4 (FAILED)
 *   2. task.error_code     = 50006 (AI_OUTPUT_TRUNCATED)
 *   3. input_tokens / output_tokens / latency_ms / cost_amount 均非 NULL
 *   4. usage_records       = 2 条（首次 length + 重试仍 length，两次都计费）
 *   5. output_payload._diagnosis.finish_reason === 'length'
 *   6. output_payload._diagnosis.total_attempts === 2
 *
 * Usage: php scripts/test-length-branch.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use App\Models\Document;
use App\Services\Orchestration\Ai\AiTaskService;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (($app->environment('testing') || app()->runningUnitTests()) && DB::connection()->getDatabaseName() === 'saas_ai_test') {
    // OK
} else {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── 强制 FakeProvider length_empty mode ──
config([
    'queue.default' => 'null',
    'ai.force_fake' => true,
    'ai.fake.mode'  => 'length_empty',
]);

// ── fixture: 复用已有 client 的租户 ──
$PHONE = '13900001111';
Cache::flush();
$tenant = DB::table('tenants')->where('contact_phone', $PHONE)->first();
if (! $tenant) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    $body = json_encode([
        'name' => 'LengthTester', 'phone' => $PHONE, 'password' => 'Pwd12345',
        'company_name' => 'Length Retry Co', 'device_id' => 'LENGTH-01-PC', 'device_type' => 'pc',
    ]);
    $req = Illuminate\Http\Request::create('/api/v1/auth/register', 'POST', [], [], [], $s, $body);
    $res = $app->handle($req);
    if ($res->getStatusCode() !== 201) {
        fwrite(STDERR, "FATAL: register HTTP={$res->getStatusCode()}\n");
        exit(1);
    }
    $tenant = DB::table('tenants')->where('contact_phone', $PHONE)->first();
}
$TENANT_ID = (int) $tenant->id;
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->orderBy('id')->value('id');

echo "========== LENGTH-BRANCH TEST  ==========\n";
echo "  tenant={$TENANT_ID} member={$MEMBER_ID}\n\n";

$service = app(AiTaskService::class);
$passed = 0;
$total  = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $total;
    $total++;
    if ($ok) { $passed++; printf("  PASS  %s\n", $label); }
    else      { printf("  FAIL  %s  %s\n", $label, $detail); }
}

// ── 1. 复用现有 client 或用完整字段新建 ──
$existingClient = DB::table('clients')->where('tenant_id', $TENANT_ID)->first();
if ($existingClient) {
    $clientId = (int) $existingClient->id;
    echo "  client_id = {$clientId} (reuse)\n";
} else {
    $clientId = DB::table('clients')->insertGetId([
        'tenant_id'            => $TENANT_ID,
        'owner_member_id'      => $MEMBER_ID,
        'name'                 => 'Length Test Co',
        'credit_code'          => null,
        'tax_no'               => null,
        'taxpayer_type'        => 1,
        'industry'             => 'software',
        'accounting_standard'  => 1,
        'legal_person'         => null,
        'contact_name'         => null,
        'contact_phone'        => null,
        'service_start_date'   => '2026-01-01',
        'service_items'        => json_encode(['bookkeeping']),
        'monthly_fee'          => 0,
        'status'               => 1,
        'created_at'           => now(),
        'updated_at'           => now(),
    ]);
    echo "  client_id = {$clientId} (new)\n";
}

// ── 2. 创建一个 PENDING 单据 ──
$docId = DB::table('documents')->insertGetId([
    'tenant_id'    => $TENANT_ID,
    'client_id'    => $clientId,
    'uploaded_by'  => $MEMBER_ID,
    'doc_type'     => 'invoice',
    'period'       => '2026-01',
    'file_name'    => 'length-test.pdf',
    'file_path'    => 'length-test.pdf',
    'file_ext'     => 'pdf',
    'file_hash'    => substr(hash('sha256', uniqid('', true)), 0, 64),
    'file_size'    => 1024,
    'mime_type'    => 'application/pdf',
    'source'       => 'upload',
    'status'       => Document::STATUS_PENDING,
    'created_at'   => now(),
    'updated_at'   => now(),
]);
echo "  document_id = {$docId} (status=PENDING)\n";

// ── 2. 创建 OCR 任务并 run ──
$task = $service->create($TENANT_ID, [
    'type'     => AiTask::TYPE_OCR_EXTRACT,
    'snapshot' => ['image_paths' => [storage_path('app/private/length-test.png')]],
    'document_id' => $docId,
    'idempotency_key' => 'length-test-' . Str::uuid(),
], $MEMBER_ID);

try {
    $service->run($task->id);
} catch (\Throwable $e) {
    echo "  EXCEPTION: " . $e->getMessage() . "\n";
}
$task->refresh();

// ── 3. 断言 ──
echo "\n──────── assertions ────────\n";

check('task.status = FAILED (4)', (int) $task->status === 4, "got " . var_export($task->status, true));
check('task.error_code = AI_OUTPUT_TRUNCATED (50006)', (int) $task->error_code === ErrorCode::AI_OUTPUT_TRUNCATED, "got " . var_export($task->error_code, true));
check('error_message contains "finish_reason=length"', strpos((string) $task->error_message, 'finish_reason=length') !== false);

check('input_tokens IS NOT NULL', $task->input_tokens !== null, "got " . var_export($task->input_tokens, true));
check('output_tokens IS NOT NULL', $task->output_tokens !== null, "got " . var_export($task->output_tokens, true));
check('total_tokens IS NOT NULL', $task->total_tokens !== null);
check('latency_ms IS NOT NULL', $task->latency_ms !== null);
check('cost_amount IS NOT NULL / > 0', $task->cost_amount !== null && (float) $task->cost_amount > 0, "got " . var_export($task->cost_amount, true));

$usageCount = DB::table('usage_records')->where('ai_task_id', $task->id)->count();
check('usage_records count = 2 (length + retry)', $usageCount === 2, "got {$usageCount}");

$firstUsage = DB::table('usage_records')->where('ai_task_id', $task->id)->first();
$secondUsage = DB::table('usage_records')->where('ai_task_id', $task->id)->orderByDesc('id')->first();
if ($firstUsage && $secondUsage && $usageCount === 2) {
    check('两条 usage_records request_id 不同', $firstUsage->request_id !== $secondUsage->request_id);
    check('两条 usage_records cost_amount 都 > 0', (float) $firstUsage->cost_amount > 0 && (float) $secondUsage->cost_amount > 0);
}

$p = is_array($task->output_payload) ? $task->output_payload : json_decode((string) $task->output_payload, true);
check('output_payload is array', is_array($p));
check('_diagnosis key exists', isset($p['_diagnosis']));
check('_diagnosis.finish_reason = length', ($p['_diagnosis']['finish_reason'] ?? null) === 'length');
check('_diagnosis.total_attempts = 2', (int) ($p['_diagnosis']['total_attempts'] ?? 0) === 2, "got " . var_export($p['_diagnosis']['total_attempts'] ?? null, true));
check('_diagnosis.content is string', is_string($p['_diagnosis']['content'] ?? null));
check('_diagnosis.payload_keys is array', is_array($p['_diagnosis']['payload_keys'] ?? null));

// ── 4. 最终汇总 ──
echo "\n========== RESULT: {$passed} / {$total} CHECKS PASSED ==========\n";
if ($passed === $total) {
    echo "🎉 ALL {$total} LENGTH-BRANCH SELF-TESTS PASSED — 截断+重试+计费+诊断闭环 green\n";
} else {
    echo "💥 SOME CHECKS FAILED — see above\n";
}

// ── 5. teardown ──
$affected = DB::table('usage_records')->where('ai_task_id', $task->id)->delete();
DB::table('ai_tasks')->where('id', $task->id)->delete();
DB::table('documents')->where('id', $docId)->delete();
DB::table('clients')->where('id', $clientId)->delete();
echo "\n  [teardown] cleaned {$affected} usage records, ai_task #{$task->id}, document #{$docId}, client #{$clientId}\n";

exit($passed === $total ? 0 : 1);
