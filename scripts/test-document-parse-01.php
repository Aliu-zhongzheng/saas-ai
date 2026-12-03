<?php
/**
 * Document parse end-to-end test (JPG path, no PDF).
 * 单据解析回写链路测试——JPG 路径，覆盖 9 类场景。
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\AiTask;
use App\Models\Document;
use App\Services\Actions\Document\DispatchParseTaskAction;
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
    Storage::disk('local')->deleteDirectory('private/test/parse');
};
$reset();

$teardown = function () use ($reset) { $reset(); echo "\n  [teardown] OK\n"; };

function check($label, $ok) {
    global $passes, $total;
    $total++; $passes += $ok;
    echo ($ok ? '  ✅' : '  ❌') . " {$label}\n";
}

echo "========== DOCUMENT PARSE E2E TEST (JPG path) ==========\n\n";
$passes = 0; $total = 0;

// ── Fixture: register via API (matches test-ai-01 pattern) ────
function mkJsonReq(string $method, string $url, array $body = []) {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    return Illuminate\Http\Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatchFix($r) { global $app; return $app->handle($r); }

$PHONE = '13911119999';
$ro = dispatchFix(mkJsonReq('POST', '/api/v1/auth/register', [
    'name' => 'ParseTester', 'phone' => $PHONE, 'password' => 'Pwd12345',
    'company_name' => 'Parse Test Co', 'device_id' => 'PARSE-01-PC', 'device_type' => 'pc',
]));
if ($ro->getStatusCode() !== 201) { echo "   FATAL: register HTTP={$ro->getStatusCode()}\n"; exit(1); }
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->value('id');
$CLIENT_ID = \App\Models\Client::query()->create([
    'tenant_id' => $TENANT_ID, 'name' => 'ACME Corp', 'credit_code' => '91110000MA01TEST01',
    'tax_no' => '110100TEST01', 'taxpayer_type' => \App\Models\Client::TAXPAYER_GENERAL,
    'accounting_standard' => \App\Models\Client::STD_GENERAL,
    'contact_name' => 'Mr A', 'contact_phone' => '13900000000',
    'service_start_date' => now(), 'status' => \App\Models\Client::STATUS_ACTIVE,
    'owner_member_id' => $MEMBER_ID,
])->id;
check("fixture: tenant={$TENANT_ID} member={$MEMBER_ID}", $TENANT_ID > 0 && $MEMBER_ID > 0);

// ── Generate a tiny JPG ────────────────────────────────────────
$testDir = Storage::disk('local')->path('private/test/parse');
if (! is_dir($testDir)) @mkdir($testDir, 0755, true);
$img = imagecreatetruecolor(800, 600);
imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
ob_start(); imagejpeg($img, null, 90); $jpg = ob_get_clean(); imagedestroy($img);
$jpgRel = 'private/test/parse/invoice-01.jpg';
Storage::disk('local')->put($jpgRel, $jpg);
check("test JPG generated (" . strlen($jpg) . " bytes)", strlen($jpg) > 0);

$docBase = function (string $name) use ($TENANT_ID, $MEMBER_ID, $CLIENT_ID, $jpgRel, $jpg): array {
    return [
        'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'uploaded_by' => $MEMBER_ID,
        'doc_type' => 'invoice', 'period' => '2024-10', 'source' => 'manual',
        'file_path' => $jpgRel, 'file_ext' => 'jpg', 'mime_type' => 'image/jpeg',
        'file_size' => strlen($jpg), 'file_hash' => md5($jpg . uniqid($name, true)),
    ];
};

$service = app(\App\Services\Orchestration\Ai\AiTaskService::class);
$dAction = app(DispatchParseTaskAction::class);

// ── Scenario 1: PENDING + fake success → SUCCESS + 解析列 ────
echo "\n─── S1: PENDING → dispatch → run → SUCCESS ───\n";
$doc1 = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-01.jpg', 'status' => Document::STATUS_PENDING]);
$fakePayload = ['invoice_no'=>'24100000123456789012','invoice_date'=>'2024-10-15','amount'=>13000,'tax_amount'=>780,'tax_rate'=>'6%','counterparty'=>'北京智慧科技有限公司','item_name'=>'服务器及配件','confidence'=>0.98];
config(['ai.force_fake' => true, 'ai.fake.payload' => $fakePayload]);

$task1 = $dAction->execute($doc1);
check("dispatch PENDING → AiTask", $task1 instanceof AiTask);
check("task1 QUEUED(1)", (int) $task1->status === AiTask::STATUS_QUEUED);

$service->run($task1->id);
$doc1->refresh(); $task1->refresh();
check("doc1 SUCCESS(3)", (int) $doc1->status === Document::STATUS_SUCCESS);
check("doc1 parse_task_id = task1.id", (int) $doc1->parse_task_id === $task1->id);
check("doc1 invoice_no = 24100000123456789012", $doc1->invoice_no === '24100000123456789012');
check("doc1 invoice_date 写入 = 2024-10-15", $doc1->invoice_date && \Illuminate\Support\Carbon::parse($doc1->invoice_date)->format('Y-m-d') === '2024-10-15');
check("doc1 amount = 13000", (int) $doc1->amount === 13000);
check("doc1 tax_amount = 780", (int) $doc1->tax_amount === 780);
check("doc1 counterparty", $doc1->counterparty === '北京智慧科技有限公司');
check("doc1 item_name = 服务器及配件", $doc1->item_name === '服务器及配件');
check("doc1 extracted_data has ok=true or payload", is_array($doc1->extracted_data) && isset($doc1->extracted_data['invoice_no']));
check("doc1 ocr_confidence = 0.98", (float) $doc1->ocr_confidence === 0.98);
check("task1 SUCCESS(3) + document_id = doc1", (int) $task1->status === AiTask::STATUS_SUCCESS && (int) $task1->document_id === $doc1->id);

// parse.invoice_date 格式回归：Resource 层输出必须是纯 Y-m-d，不含时间/时区。
// 防止 Document 模型 cast(date) 把字符串转成 Carbon 后被 JSON 序列化出中文日期。
$res = (new \App\Http\Resources\DocumentDetailResource($doc1))->resolve();
$parseInvoiceDate = $res['parse']['invoice_date'] ?? null;
$dbInvoiceDate = DB::table('documents')->where('id', $doc1->id)->value('invoice_date');
check("parse.invoice_date 正则 ^\\d{4}-\\d{2}-\\d{2}$", is_string($parseInvoiceDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $parseInvoiceDate) === 1);
check("parse.invoice_date 与数据库原值相等", is_string($parseInvoiceDate) && $parseInvoiceDate === $dbInvoiceDate);

// ── S1b: item_name 超长 → 截断到 255 字符（防 strict SQL 22001） ───
echo "\n─── S1b: item_name overflow → truncate to 255 ───\n";
$longItem = str_repeat('货物明细项', 100); // 500 中文字符，远超 255 上限
$doc1b = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-1b.jpg', 'status' => Document::STATUS_PENDING]);
$fakePayloadLong = array_merge($fakePayload, ['item_name' => $longItem]);
config(['ai.fake.payload' => $fakePayloadLong]);
$task1b = $dAction->execute($doc1b);
$service->run($task1b->id);
$doc1b->refresh(); $task1b->refresh();
check("doc1b SUCCESS(3) — not FAILED by SQLSTATE 22001", (int) $doc1b->status === Document::STATUS_SUCCESS);
check("doc1b item_name length <= 255", mb_strlen((string) $doc1b->item_name) <= 255);
check("doc1b item_name starts with original prefix", str_starts_with((string) $doc1b->item_name, '货物明细项货物明细项'));
check("doc1b item_name truncated to exactly 255", mb_strlen((string) $doc1b->item_name) === 255);

// ── Scenario 2: raw fallback → FAILED ───────────────────────
echo "\n─── S2: raw fallback → FAILED ───\n";
$doc2 = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-02.jpg', 'status' => Document::STATUS_PENDING]);
config(['ai.fake.payload' => ['raw' => 'garbage text']]);
$task2 = $dAction->execute($doc2);
$service->run($task2->id);
$doc2->refresh(); $task2->refresh();
check("doc2 FAILED(4)", (int) $doc2->status === Document::STATUS_FAILED);
check("doc2 error_message 非空且为对外文案", ! empty($doc2->error_message) && $doc2->error_message === \App\Support\ParseFailureText::UNRECOGNIZED);
check("task2 error_message 保留原始��误", str_contains((string) $task2->error_message, 'usable'));
check("task2 FAILED(4)", (int) $task2->status === AiTask::STATUS_FAILED);

// ── Scenario 3: REVIEWED → dispatch null ────────────────────
echo "\n─── S3: REVIEWED → dispatch null ───\n";
$doc3 = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-03.jpg', 'status' => Document::STATUS_REVIEWED]);
check("REVIEWED → dispatch returns null", $dAction->execute($doc3) === null);

// ── Scenario 4: FAILED reparse → new task ──────────────────
echo "\n─── S4: FAILED → reparse ───\n";
$doc4 = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-04.jpg', 'status' => Document::STATUS_FAILED]);
config(['ai.fake.payload' => $fakePayload]);
$svc = app(\App\Services\Orchestration\Document\DocumentService::class);
$task4 = $svc->reparse($doc4->id, \App\Models\TenantMember::query()->find($MEMBER_ID));
check("FAILED reparse → new AiTask", $task4 instanceof AiTask);

// ── Scenario 5: 3 failures → reparse rejected ───────────────
echo "\n─── S5: 3 failures → reparse rejected ───\n";
for ($i = 0; $i < 3; $i++) {
    AiTask::query()->create([
        'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'document_id' => $doc4->id,
        'type' => AiTask::TYPE_OCR_EXTRACT, 'provider' => 'deepseek', 'model' => 'deepseek-flash',
        'status' => AiTask::STATUS_FAILED, 'prompt_version' => 'v1',
        'input_snapshot' => [], 'error_message' => "fail {$i}",
        'idempotency_key' => "limit-test-{$i}", 'retry_count' => 3,
        'requested_by' => $MEMBER_ID, 'queued_at' => now(), 'finished_at' => now(),
    ]);
}
DB::table('documents')->where('id', $doc4->id)->update(['status' => Document::STATUS_FAILED, 'updated_at' => now()]);
$caught = null;
try {
    $svc->reparse($doc4->id, \App\Models\TenantMember::query()->find($MEMBER_ID));
} catch (\Illuminate\Http\Exceptions\HttpResponseException $e) { $caught = $e; }
check("3 failures → HttpResponseException", $caught !== null);
check("response code = 409", $caught && $caught->getResponse()->getStatusCode() === 409);

// ── Scenario 6: reap stale RUNNING → doc FAILED ─────────────
echo "\n─── S6: reap stale RUNNING → doc FAILED ───\n";
$doc6 = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-06.jpg', 'status' => Document::STATUS_PENDING]);
// 先手动置 PARSING（模拟 run() 内同步）
DB::table('documents')->where('id', $doc6->id)->update(['status' => Document::STATUS_PARSING]);
$task6 = AiTask::query()->create([
    'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'document_id' => $doc6->id,
    'type' => AiTask::TYPE_OCR_EXTRACT, 'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'status' => AiTask::STATUS_RUNNING, 'prompt_version' => 'v1',
    'input_snapshot' => ['image_paths' => ['/tmp/fake.jpg']],
    'idempotency_key' => 'reap-test-key', 'requested_by' => $MEMBER_ID,
    'queued_at' => now()->subMinutes(30), 'started_at' => now()->subMinutes(20),
]);
\Illuminate\Support\Facades\Artisan::call('ai:tasks:reap', ['--minutes' => 10]);
$task6->refresh(); $doc6->refresh();
check("task6 TIMEOUT(5) after reap", (int) $task6->status === AiTask::STATUS_TIMEOUT);
check("doc6 FAILED(4) after reap", (int) $doc6->status === Document::STATUS_FAILED);
check("doc6 error_message contains 超时", str_contains((string) $doc6->error_message, '超时'));

// ── Scenario 7: run() CAS success → doc PARSING 链路 ─────────
echo "\n─── S7: run() CAS success → PARSING(2) ───\n";
$doc7 = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-07.jpg', 'status' => Document::STATUS_PENDING]);
config(['ai.fake.payload' => $fakePayload]);
$task7 = $dAction->execute($doc7);
$service->run($task7->id);
$doc7->refresh();
check("doc7 最终 SUCCESS(3)", (int) $doc7->status === Document::STATUS_SUCCESS);

// ── Scenario 8: doc 5 REVIEWED 不被 FAILED 覆盖 ────────────
echo "\n─── S8: REVIEWED 不被 FAILED 覆盖 ───\n";
$doc8 = Document::query()->create($docBase("scenario") + ['file_name' => 'invoice-08.jpg', 'status' => Document::STATUS_FAILED]);
DB::table('documents')->where('id', $doc8->id)->update([
    'status' => Document::STATUS_REVIEWED, 'reviewed_by' => $MEMBER_ID, 'reviewed_at' => now(),
]);
$doc8->refresh();
check("doc8 REVIEWED(5)", (int) $doc8->status === Document::STATUS_REVIEWED);
$result8 = app(\App\Services\Actions\Ai\SyncDocumentFromTaskAction::class)
    ->execute($doc8->id, Document::STATUS_FAILED, [], 'should not overwrite');
$doc8->refresh();
check("sync FAILED to REVIEWED → false", $result8 === false);
check("doc8 still REVIEWED(5)", (int) $doc8->status === Document::STATUS_REVIEWED);

// ── Scenario 9: FAILED task 无 document_id → 不崩 ──────────
echo "\n─── S9: no-document task FAILED 不崩 ───\n";
$task9 = AiTask::query()->create([
    'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID,
    'type' => AiTask::TYPE_OCR_EXTRACT, 'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'status' => AiTask::STATUS_QUEUED, 'prompt_version' => 'v1',
    'input_snapshot' => [], 'idempotency_key' => 'nodoc-test',
    'requested_by' => $MEMBER_ID, 'queued_at' => now(),
]);
config(['ai.fake.mode' => 'fail_fatal']);
try { $service->run($task9->id); } catch (\Throwable) {}
$task9->refresh();
check("no-document FAILED task not crashed", (int) $task9->status === AiTask::STATUS_FAILED);

// ── S10: 单字段 error 对象 → 被空结果拦截 ────────────────
echo "\n─── S10: payload=['error'] → FAILED ───\n";
$doc10 = Document::query()->create($docBase('s10') + ['file_name' => 'invoice-10.jpg', 'status' => Document::STATUS_PENDING]);
config(['ai.fake.mode' => 'success', 'ai.fake.payload' => ['error' => '无法识别']]);
$task10 = $dAction->execute($doc10);
$service->run($task10->id);
$doc10->refresh(); $task10->refresh();
check("单字段 error → task FAILED(4)", (int) $task10->status === AiTask::STATUS_FAILED);
check("单字段 error → doc FAILED(4)", (int) $doc10->status === Document::STATUS_FAILED);
check("doc10 error_message 是对外未识别文案（脱敏后）", $doc10->error_message === \App\Support\ParseFailureText::UNRECOGNIZED);
check("doc10 error_message 不含内部标记 'no usable fields'", ! str_contains((string) $doc10->error_message, 'no usable fields'));
check("task10 仍保留原始错误（排查入口）", str_contains((string) $task10->error_message, 'no usable fields'));

// ── S11: payload JSON 但全 null → run FAILED ────────────────
echo "\n─── S11: JSON all-null payload → FAILED ───\n";
$doc11 = Document::query()->create($docBase('s11') + ['file_name' => 'invoice-11.jpg', 'status' => Document::STATUS_PENDING]);
config(['ai.fake.mode' => 'success', 'ai.fake.payload' => ['invoice_no'=>null,'amount'=>null,'confidence'=>0.3]]);
$task11 = $dAction->execute($doc11);
$service->run($task11->id);
$doc11->refresh(); $task11->refresh();
check("all-null payload → task FAILED(4)", (int) $task11->status === AiTask::STATUS_FAILED);
check("all-null payload → doc FAILED(4)", (int) $doc11->status === Document::STATUS_FAILED);
check("doc11 error_message 是对外未识别文案（脱敏后）", $doc11->error_message === \App\Support\ParseFailureText::UNRECOGNIZED);

// ── S12: extracted_data DB 原始值（绕过 Eloquent cast）───────
echo "\n─── S12: extracted_data raw DB value ───\n";
// 先造一次 SUCCESS（S1 已过 teardown，但当前运行中数据还在？）
// 重新造一个 SUCCESS 文档来查原始 extracted_data
config(['ai.fake.mode' => 'success', 'ai.fake.payload' => $fakePayload]);
$doc12 = Document::query()->create($docBase('s12') + ['file_name' => 'invoice-12.jpg', 'status' => Document::STATUS_PENDING]);
$task12 = $dAction->execute($doc12);
$service->run($task12->id);
$raw = DB::table('documents')->where('id', $doc12->id)->value('extracted_data');
$decoded = is_string($raw) ? json_decode($raw, true) : $raw;
check("extracted_data raw DB → decodable array", is_array($decoded));
check("extracted_data has invoice_no key", is_array($decoded) && array_key_exists('invoice_no', $decoded));

// ── 环境守卫 ──────────────────────────────────────────────────
$hasPdftoppm = file_exists((string) config('ai.pdf.pdftoppm', ''));
$skipPdf = ! $hasPdftoppm;
$pdfSkips = 0;

// ── S13: PDF 单页链路 ────────────────────────────────────────
echo "\n─── S13: PDF single-page ───\n";
if ($skipPdf) {
    echo "  SKIP: poppler pdftoppm missing\n";
    $pdfSkips += 3;
} else {
    $fixturePdf = base_path('scripts/fixtures/dummy.pdf');
    $pdfRel = 'private/test/parse/dummy.pdf';
    Storage::disk('local')->put($pdfRel, file_get_contents($fixturePdf));
    $pdfAbs = Storage::disk('local')->path($pdfRel);
    $doc13 = Document::query()->create([
        'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'uploaded_by' => $MEMBER_ID,
        'doc_type' => 'invoice', 'period' => '2024-10', 'source' => 'upload',
        'file_path' => $pdfRel, 'file_ext' => 'pdf', 'mime_type' => 'application/pdf',
        'file_size' => filesize($fixturePdf),
        'file_hash' => md5_file($fixturePdf),
        'file_name' => 'dummy.pdf', 'status' => Document::STATUS_PENDING,
    ]);
    config(['ai.fake.mode' => 'success', 'ai.fake.payload' => $fakePayload]);
    $task13 = $dAction->execute($doc13);
    check("PDF single-page → dispatch returns AiTask", $task13 instanceof AiTask);
    $service->run($task13->id);
    $doc13->refresh(); $task13->refresh();
    check("PDF single-page → doc SUCCESS(3)", (int) $doc13->status === Document::STATUS_SUCCESS);
    check("PDF single-page → page_count = 1", (int) $doc13->page_count === 1);
}

// ── S14: PDF 多页（只解析首页，page_count 写入真实页数） ──────
echo "\n─── S14: PDF multi-page ───\n";
if ($skipPdf) {
    echo "  SKIP: poppler pdftoppm missing\n";
    $pdfSkips += 1;
} else {
    $fixture2p = base_path('scripts/fixtures/dummy-2p.pdf');
    $pdfRel2 = 'private/test/parse/dummy-2p.pdf';
    Storage::disk('local')->put($pdfRel2, file_get_contents($fixture2p));
    $doc14 = Document::query()->create([
        'tenant_id' => $TENANT_ID, 'client_id' => $CLIENT_ID, 'uploaded_by' => $MEMBER_ID,
        'doc_type' => 'invoice', 'period' => '2024-10', 'source' => 'upload',
        'file_path' => $pdfRel2, 'file_ext' => 'pdf', 'mime_type' => 'application/pdf',
        'file_size' => filesize($fixture2p),
        'file_hash' => md5_file($fixture2p) . '-2p',
        'file_name' => 'dummy-2p.pdf', 'status' => Document::STATUS_PENDING,
    ]);
    $task14 = $dAction->execute($doc14);
    $service->run($task14->id);
    $doc14->refresh();
    check("PDF multi-page → page_count = 2", (int) $doc14->page_count === 2);
}

// ── S15: PdfToImageConverter 直调 ────────────────────────────
echo "\n─── S15: PdfToImageConverter direct ───\n";
if ($skipPdf) {
    echo "  SKIP: poppler pdftoppm missing\n";
    $pdfSkips += 1;
} else {
    $conv = \App\Support\PdfToImageConverter::toJpegBase64(Storage::disk('local')->path($pdfRel));
    check("converter → mime = image/jpeg", $conv['mime'] === 'image/jpeg');
    check("converter → base64 > 10000 chars", strlen($conv['data']) > 10000);
}

// ── S16: ParseFailureText 脱敏映射（RISK-008）───────────────
echo "\n─── S16: ParseFailureText sanitises provider exceptions ───\n";
$net = \App\Support\ParseFailureText::from('connection failed: cURL error 56: OpenSSL SSL_read ... for https://api.deepseek.com/chat/completions');
check("cURL detail → 服务不可用文案", $net === \App\Support\ParseFailureText::NETWORK);
check("文案不含 curl / 端点", ! str_contains($net, 'curl') && ! str_contains($net, 'deepseek') && ! str_contains($net, 'http'));
$noFields = \App\Support\ParseFailureText::from('model returned no usable fields');
check("no usable fields → 未识别文案", $noFields === \App\Support\ParseFailureText::UNRECOGNIZED);
$gate = \App\Support\ParseFailureText::missingInvoiceNo('');
check("票号缺失 → 闸门文案带 (空) 占位", str_contains($gate, 'OCR 读到：(空)'));
check("票号缺失 → 保留「请确认票据类型」", str_contains($gate, '请确认票据类型'));
check("票号缺失 → 给出三种常见原因", str_contains($gate, '遮挡') && str_contains($gate, '多张发票') && str_contains($gate, '不是发票'));
check("票号缺失 → 给出可操作动作（一图一张票）", str_contains($gate, '一张图一张发票'));
$gateNo = \App\Support\ParseFailureText::missingInvoiceNo('1234');
check("票号缺失 → 回显 OCR 读到的非空票号", str_contains($gateNo, 'OCR 读到：1234'));
$cnGate = \App\Support\ParseFailureText::from($gate);
check("闸门文案走中文分支原样返回", $cnGate === $gate);
check("闸门文案不含内部实现细节", ! str_contains($cnGate, 'status=') && ! str_contains($cnGate, 'App\\'));
$classy = \App\Support\ParseFailureText::from('App\Services\Ai\Dto\AiResult::__construct(): Argument #2 must be array');
check("类名异常 → 兜底文案且不含类名", $classy === \App\Support\ParseFailureText::FALLBACK && ! str_contains($classy, 'App\\'));

// ── Final ────────────────────────────────────────────────────
echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) echo "ALL PASSED — document parse e2e OK\n";

$teardown();
exit($passes === $total ? 0 : 1);
