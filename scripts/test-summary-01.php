<?php
/**
 * Voucher summary generation self-test — 8 scenarios.
 * 凭证摘要自动生成回归脚本（幂等语义 2026-12-01 起更新）。
 *
 * 幂等语义 (DispatchSummaryTaskAction execute):
 *   a) 状态守卫：SUCCESS(3) 或 REVIEWED(5) 才派发
 *   b) 真幂等：QUEUED/RUNNING → return 已有任务；SUCCESS 且 summary 非空 → return（不重派）
 *   c) 可重派：FAILED/TIMEOUT/CANCELED 或 SUCCESS 但 summary 为空 → 新派发
 *   d) 重派时 idempotency_key 加 :r{n} 后缀（n = 已有 voucher_summary 任务数）
 *
 * 覆盖：OCR 成功自动触发、摘要写入、幂等、状态守卫、失败不影响主链路、超长截断、空 summary 落库 null、Job::failed 兜底。
 *
 * 依赖：ai.fake.payload 含 OCR 字段（invoice_no/amount/counterparty/item_name）
 * + voucher_summary 场景临时把 fake.payload 改成含 summary 字段。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use App\Models\Document;
use App\Models\Client;
use App\Models\TenantMember;
use App\Services\Actions\Document\DispatchParseTaskAction;
use App\Services\Actions\Ai\DispatchSummaryTaskAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

// ── Guard ───────────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

// ── Reset ───────────────────────────────────────────────────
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
    Storage::disk('local')->deleteDirectory('private/test/summary');
};
$reset();

$teardown = function () use ($reset) { $reset(); echo "\n  [teardown] OK\n"; };

function check($label, $ok) {
    global $passes, $total;
    $total++; $passes += $ok;
    echo ($ok ? '  ✅' : '  ❌') . " {$label}\n";
}

echo "========== VOUCHER SUMMARY GENERATION SELF-TEST ==========\n\n";
$passes = 0; $total = 0;

// ── Force test mode ────────────────────────────────────────────
config(['queue.default' => 'null']);   // dispatch 不自动执行，手动 run
config(['ai.force_fake' => true]);
config(['ai.fake.mode' => 'success']);

// ── Fixture: register via API ─────────────────────────────────
function mkJsonReq(string $method, string $url, array $body = []) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    return Illuminate\Http\Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatchFix($r) { global $app; return $app->handle($r); }

$PHONE = '13922229999';
$ro = dispatchFix(mkJsonReq('POST', '/api/v1/auth/register', [
    'name' => 'SummaryTester', 'phone' => $PHONE, 'password' => 'Pwd12345',
    'company_name' => 'Summary Test Co', 'device_id' => 'SUM-01-PC', 'device_type' => 'pc',
]));
if ($ro->getStatusCode() !== 201) { echo "   FATAL: register HTTP={$ro->getStatusCode()}\n"; exit(1); }
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->value('id');
$CLIENT_ID = Client::query()->create([
    'tenant_id' => $TENANT_ID, 'name' => 'ACME Corp', 'credit_code' => '91110000MA01TEST02',
    'tax_no' => '110100TEST02', 'taxpayer_type' => Client::TAXPAYER_GENERAL,
    'accounting_standard' => Client::STD_GENERAL,
    'contact_name' => 'Mr B', 'contact_phone' => '13911110000',
    'service_start_date' => now(), 'status' => Client::STATUS_ACTIVE,
    'owner_member_id' => $MEMBER_ID,
])->id;

$service = app(\App\Services\Orchestration\Ai\AiTaskService::class);
$dAction = app(DispatchParseTaskAction::class);
$sAction = app(DispatchSummaryTaskAction::class);

// ── Tiny JPG ─────────────────────────────────────────────────
$testDir = Storage::disk('local')->path('private/test/summary');
if (! is_dir($testDir)) @mkdir($testDir, 0755, true);
$img = imagecreatetruecolor(800, 600);
imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
ob_start(); imagejpeg($img, null, 90); $jpg = ob_get_clean(); imagedestroy($img);
$jpgRel = 'private/test/summary/invoice-01.jpg';
Storage::disk('local')->put($jpgRel, $jpg);

$docBase = function (string $name) use ($TENANT_ID, $MEMBER_ID, $CLIENT_ID, $jpgRel, $jpg): array {
    return [
        'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'uploaded_by' => $MEMBER_ID,
        'doc_type' => 'invoice', 'period' => '2026-11', 'source' => 'manual',
        'file_path' => $jpgRel, 'file_ext' => 'jpg', 'mime_type' => 'image/jpeg',
        'file_size' => strlen($jpg), 'file_hash' => md5($jpg . uniqid($name, true)),
    ];
};

// Fake payloads
$fakeOcr = [
    'invoice_no'   => '24100000123456789012',
    'invoice_date' => '2026-11-15',
    'amount'       => 13000,
    'tax_amount'   => 780,
    'tax_rate'     => '6%',
    'counterparty' => '北京智慧科技有限公司',
    'item_name'    => '服务器及配件',
    'confidence'   => 0.98,
];
$fakeSummary = ['summary' => '北京智慧科技有限公司 服务器及配件 13000'];

// ── 场景 1: OCR 成功后自动触发 voucher_summary 任务 + 摘要写入 ──
echo "─── S1: OCR SUCCESS → auto-dispatch summary → write summary ───\n";

config(['ai.fake.payload' => $fakeOcr]);

$doc1 = Document::query()->create($docBase('s1') + ['file_name' => 'invoice-01.jpg', 'status' => Document::STATUS_PENDING]);
$ocrTask1 = $dAction->execute($doc1);
check("dispatch OCR task", $ocrTask1 instanceof AiTask);

$service->run($ocrTask1->id);
$ocrTask1->refresh(); $doc1->refresh();

check("OCR task SUCCESS(3)", (int) $ocrTask1->status === AiTask::STATUS_SUCCESS);
check("doc1 SUCCESS(3)", (int) $doc1->status === Document::STATUS_SUCCESS);
check("OCR wrote counterparty", $doc1->counterparty === '北京智慧科技有限公司');
check("OCR wrote item_name", $doc1->item_name === '服务器及配件');

// 验证 summary task 已由 runOcrExtract 自动触发（queue=null → 任务在 QUEUED，等手动 run）
$summaryTask1 = DB::table('ai_tasks')
    ->where('document_id', $doc1->id)
    ->where('type', AiTask::TYPE_VOUCHER_SUMMARY)
    ->first();
check("summary task auto-created", $summaryTask1 !== null);
check("summary_task_id backfilled", (int) $doc1->summary_task_id === (int) $summaryTask1->id);
check("summary task QUEUED(1) (queue=null, not auto-run)", (int) $summaryTask1->status === AiTask::STATUS_QUEUED);

// 改成 summary fake payload，手动 run summary
config(['ai.fake.payload' => $fakeSummary]);
$service->run((int) $summaryTask1->id);

$summaryTask1 = DB::table('ai_tasks')->where('id', $summaryTask1->id)->first();
$doc1->refresh();

check("summary task SUCCESS(3)", (int) $summaryTask1->status === AiTask::STATUS_SUCCESS);
check("doc1.summary written correctly", $doc1->summary === '北京智慧科技有限公司 服务器及配件 13000');

// ── 场景 2: 幂等——同一单据 SUCCESS 且 summary 非空 → Case B 返回已有任务（非 null） ─
// 新幂等语义 (2026-12-01): SUCCESS + summary 非空 → 已有任务 return；
// 只有 FAILED/TIMEOUT/CANCELED / SUCCESS-但-summary-null 才重派。
echo "\n─── S2: idempotent — re-dispatch returns existing SUCCESS task ───\n";

$secondCall = $sAction->execute((int) $doc1->id);
// doc1.summary 已由场景 1 写入非空值，summaryTask1 为 SUCCESS → 走 Case B 返回原任务
check("re-dispatch returns the existing SUCCESS task",
      $secondCall instanceof AiTask && (int) $secondCall->id === (int) $summaryTask1->id);
$summaryCountNow = (int) DB::table('ai_tasks')->where('document_id', $doc1->id)->where('type', AiTask::TYPE_VOUCHER_SUMMARY)->count();
check("still exactly 1 summary task for doc1", $summaryCountNow === 1);

// ── 场景 3: 单据 status 非 [SUCCESS, REVIEWED] 时不派发 ─────────────────
// 新守卫 (2026-12-01): in_array(status, [SUCCESS, REVIEWED]) 才派发；
// REVIEWED 是允许状态（人工已复核但摘要仍有参考价值）。
echo "\n─── S3: non-SUCCESS-nor-REVIEWED doc → dispatch returns null ───\n";

$doc3a = Document::query()->create($docBase('s3a') + ['file_name' => 'invoice-3a.jpg', 'status' => Document::STATUS_PENDING]);
check("PENDING doc → null", $sAction->execute((int) $doc3a->id) === null);

$doc3b = Document::query()->create($docBase('s3b') + ['file_name' => 'invoice-3b.jpg', 'status' => Document::STATUS_FAILED]);
check("FAILED doc → null", $sAction->execute((int) $doc3b->id) === null);

$doc3c = Document::query()->create($docBase('s3c') + ['file_name' => 'invoice-3c.jpg', 'status' => Document::STATUS_REVIEWED]);
check("REVIEWED doc → dispatch allowed (guard relaxed)",
      $sAction->execute((int) $doc3c->id) instanceof AiTask);

// ── 场景 4: 摘要任务 FAILED 时 documents.status 仍为 SUCCESS ────
echo "\n─── S4: summary FAILED → doc status unchanged (key assertion) ───\n";

$doc4 = Document::query()->create($docBase('s4') + ['file_name' => 'invoice-4.jpg', 'status' => Document::STATUS_SUCCESS]);
DB::table('documents')->where('id', $doc4->id)->update([
    'counterparty' => '失败测试供应商', 'item_name' => '测试事项', 'amount' => 999,
]);
$doc4->refresh();
check("doc4 starts SUCCESS(3)", (int) $doc4->status === Document::STATUS_SUCCESS);

$summaryTask4 = $sAction->execute((int) $doc4->id);
check("summary task created", $summaryTask4 !== null);

config(['ai.fake.mode' => 'fail_fatal']);
try { $service->run((int) $summaryTask4->id); } catch (\Throwable $e) {}

$summaryTask4 = DB::table('ai_tasks')->where('id', $summaryTask4->id)->first();
$doc4->refresh();

check("summary task FAILED(4)", (int) $summaryTask4->status === AiTask::STATUS_FAILED);
check("doc4 still SUCCESS(3) — FAILED did NOT rollback document", (int) $doc4->status === Document::STATUS_SUCCESS);
check("doc4.summary still null", $doc4->summary === null);
check("doc4.summary_task_id retained", (int) $doc4->summary_task_id === (int) $summaryTask4->id);

config(['ai.fake.mode' => 'success']);

// ── 场景 5: summary 超 1000 字符被截断到 exactly 1000 ──────
echo "\n─── S5: summary > 1000 chars → truncated exactly to 1000 ───\n";

$doc5 = Document::query()->create($docBase('s5') + ['file_name' => 'invoice-5.jpg', 'status' => Document::STATUS_SUCCESS]);
$longSummary = str_repeat('凭证摘要测试内容ABCDEFGHIJ', 150); // 1500 chars

config(['ai.fake.payload' => ['summary' => $longSummary]]);
$summaryTask5 = $sAction->execute((int) $doc5->id);
check("summary task created", $summaryTask5 !== null);

$service->run((int) $summaryTask5->id);
$doc5->refresh();

check("doc5.summary written", $doc5->summary !== null);
check("doc5.summary length === 1000", mb_strlen((string) $doc5->summary) === 1000);
check("doc5.summary prefix preserved", str_starts_with((string) $doc5->summary, '凭证摘要测试内容ABCDEFGHIJ凭证摘要测试内容ABCDEFGHIJ'));

// ── 场景 6: AI 返回空字符串 summary → 落库为 null ──────────
echo "\n─── S6: empty string summary → doc.summary stays null ───\n";

$doc6 = Document::query()->create($docBase('s6') + ['file_name' => 'invoice-6.jpg', 'status' => Document::STATUS_SUCCESS]);

config(['ai.fake.payload' => ['summary' => '']]);
$summaryTask6 = $sAction->execute((int) $doc6->id);
check("summary task created", $summaryTask6 !== null);

$service->run((int) $summaryTask6->id);
$summaryTask6 = DB::table('ai_tasks')->where('id', $summaryTask6->id)->first();
$doc6->refresh();

check("summary task SUCCESS(3)", (int) $summaryTask6->status === AiTask::STATUS_SUCCESS);
check("doc6.summary stays null (empty string)", $doc6->summary === null);

// ── 场景 7: AI 返回 null summary → 落库为 null ──────────
echo "\n─── S7: null summary → doc.summary stays null ───\n";

$doc7 = Document::query()->create($docBase('s7') + ['file_name' => 'invoice-7.jpg', 'status' => Document::STATUS_SUCCESS]);

config(['ai.fake.payload' => ['summary' => null]]);
$summaryTask7 = $sAction->execute((int) $doc7->id);
$service->run((int) $summaryTask7->id);
$doc7->refresh();

check("doc7.summary stays null", $doc7->summary === null);

// ── 场景 8: RunAiTaskJob::failed() 兜底——summary FAILED 不碰 document ─
echo "\n─── S8: Job::failed() fallback doesn't rollback summary doc ───\n";

$doc8 = Document::query()->create($docBase('s8') + ['file_name' => 'invoice-8.jpg', 'status' => Document::STATUS_SUCCESS]);

// 造一个 RUNNING 的 summary task，模拟 Job::failed() 被调用
$summaryTask8 = AiTask::query()->create([
    'tenant_id'        => $TENANT_ID, 'client_id' => $CLIENT_ID,
    'document_id'      => $doc8->id,
    'type'             => AiTask::TYPE_VOUCHER_SUMMARY,
    'provider'         => 'deepseek', 'model' => 'deepseek-flash',
    'status'           => AiTask::STATUS_RUNNING,
    'prompt_version'   => 'v1',
    'input_snapshot'   => ['counterparty' => 'X', 'item_name' => '', 'amount' => null],
    'idempotency_key'  => 'summary-jobfailed-001',
    'requested_by'     => $MEMBER_ID,
    'queued_at'        => now(), 'started_at' => now(),
]);

// 模拟 Job::failed() 钩子（重试耗尽兜底）
(new \App\Jobs\RunAiTaskJob($summaryTask8->id))->failed(null);

$summaryTask8 = DB::table('ai_tasks')->where('id', $summaryTask8->id)->first();
$doc8->refresh();

check("Job::failed() → summary task FAILED(4)", (int) $summaryTask8->status === AiTask::STATUS_FAILED);
check("doc8 still SUCCESS(3) — Job::failed() DID NOT call syncDocument", (int) $doc8->status === Document::STATUS_SUCCESS);

// ── Final ──────────────────────────────────────────────────
echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) echo "ALL PASSED — voucher summary generation OK\n";
else echo ($total - $passes) . " FAILURES — review markers above\n";

$teardown();
exit($passes === $total ? 0 : 1);
