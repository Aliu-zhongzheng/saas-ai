<?php
/**
 * Probe: run the real OCR path against hand-captured NON-Chinese receipts
 * (Zenodo hand-captured receipt dataset, 198 photos).
 * Source: https://zenodo.org/records/13688441 (public dataset, original release 200 photos).
 *
 * Purpose: check whether the pipeline rejects a non-invoice image cleanly,
 * or hallucinates a Chinese invoice out of it.
 *
 * Usage: php scripts/probe-photo-noncn.php [n]
 *   n = number of photos to run (default 5). Each photo costs a real API call.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/guard.php';

// 真实模型调用会产生费用；无 --confirm 直接拒绝执行。
if (! in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "This script makes real AI calls and incurs cost.\n");
    fwrite(STDERR, "Re-run with --confirm to proceed: php scripts/" . basename(__FILE__) . " --confirm\n");
    exit(1);
}

use App\Models\AiTask;
use App\Models\Document;
use App\Services\Actions\Ai\SyncDocumentFromTaskAction;
use App\Services\Orchestration\Ai\AiTaskService;
use App\Support\InvoiceNoFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$N = max(1, (int) ($argv[1] ?? 5));

$apiKey = (string) env('DEEPSEEK_API_KEY', '');
config([
    'queue.default' => 'null',
    'ai.force_fake' => false,
    'ai.providers.deepseek.api_key' => $apiKey,
]);
set_time_limit(1200);

$dir = __DIR__ . '/fixtures/samples/photo/hand-captured/Dataset';
$imgs = glob($dir . '/*.jpg');
sort($imgs);
if ($imgs === []) {
    fwrite(STDERR, "FATAL: no jpg found in {$dir}\n");
    exit(1);
}
$pick = array_slice($imgs, 0, $N);

$tenantId = DB::table('tenants')->insertGetId([
    'code' => 'PHOTOX' . substr(uniqid(), -6),
    'name' => 'ProbePhotoTenant',
    'contact_name' => 'Probe',
    'contact_phone' => '13800009999',
    'plan_code' => 'trial',
    'plan_started_at' => '2024-01-01',
    'plan_expires_at' => '2030-12-31',
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);
$userId = DB::table('users')->insertGetId([
    'phone' => '13800009999',
    'name' => 'ProbePhotoUser',
    'password' => password_hash('Pwd12345', PASSWORD_DEFAULT),
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);
$memberId = DB::table('tenant_members')->insertGetId([
    'tenant_id' => $tenantId,
    'user_id' => $userId,
    'role' => 'owner',
    'is_default' => 1,
    'status' => 1,
    'joined_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);
$clientId = DB::table('clients')->insertGetId([
    'tenant_id' => $tenantId,
    'owner_member_id' => $memberId,
    'name' => 'ProbePhotoClient',
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
    'industry' => 'software',
    'service_start_date' => '2024-01-01',
    'service_items' => json_encode(['bookkeeping']),
    'monthly_fee' => 0,
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);

$docIds = [];
$costSum = 0.0;
$stat = ['hallucinated' => 0, 'rejected' => 0, 'half' => 0, 'error' => 0];

echo "========== NON-CHINESE PHOTO PROBE (n={$N}) ==========\n";
echo "tenant={$tenantId}  force_fake=false  db=" . DB::connection()->getDatabaseName() . "\n\n";

try {
    foreach ($pick as $i => $img) {
        $name = basename($img);
        $rel = 'probe-photo/' . $name;
        $abs = Storage::disk('local')->path($rel);
        if (! is_dir(dirname($abs))) {
            mkdir(dirname($abs), 0755, true);
        }
        copy($img, $abs);

        $docId = DB::table('documents')->insertGetId([
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
            'uploaded_by' => $memberId,
            'doc_type' => 'invoice',
            'period' => '2026-12',
            'file_name' => $name,
            'file_path' => $rel,
            'file_ext' => 'jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => filesize($abs),
            'file_hash' => hash_file('sha256', $abs),
            'source' => 'api',
            'status' => Document::STATUS_PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $docIds[] = $docId;

        $snap = [
            'type' => AiTask::TYPE_OCR_EXTRACT,
            'snapshot' => ['image_paths' => [$abs]],
            'idempotency_key' => (string) Str::uuid(),
        ];

        $svc = app(AiTaskService::class);
        $task = $svc->create($tenantId, $snap, $memberId);
        $exc = '';
        $t0 = microtime(true);
        try {
            $svc->run($task->id);
        } catch (\Throwable $e) {
            $exc = get_class($e) . ': ' . $e->getMessage();
        }
        $wall = round((microtime(true) - $t0) * 1000);

        $task->refresh();
        $usage = DB::table('usage_records')->where('ai_task_id', $task->id)->first();
        $cost = $usage ? (float) $usage->cost_amount : 0.0;
        $costSum += $cost;

        $p = is_array($task->output_payload) ? $task->output_payload : [];
        $no = trim((string) ($p['invoice_no'] ?? ''));
        $noOk = $no !== '' && InvoiceNoFormat::isCanonical($no);

        printf("[%d/%d] %s  %dx%d  %dKB\n", $i + 1, $N, $name, 0, 0, (int) round(filesize($abs) / 1024));
        printf("       task.status=%d  wall=%dms  latency=%sms  cost=%.5f\n",
            $task->status, $wall, $task->latency_ms ?? '-', $cost);
        if ($exc !== '') {
            echo "       EXCEPTION: {$exc}\n";
        }
        if ((int) $task->status !== AiTask::STATUS_SUCCESS) {
            echo "       error_code={$task->error_code}  error_message=" . mb_substr((string) $task->error_message, 0, 160) . "\n";
        }
        echo "       payload=" . mb_substr(json_encode($p, JSON_UNESCAPED_UNICODE), 0, 420) . "\n";
        printf("       invoice_no=%s  canonical=%s  amount=%s  counterparty=%s\n",
            $no === '' ? '(empty)' : $no,
            $noOk ? 'yes' : 'no',
            var_export($p['amount'] ?? null, true),
            mb_substr((string) ($p['counterparty'] ?? ''), 0, 30));

        // 走生产同款同步：成功→SUCCESS，失败→FAILED
        $sync = app(SyncDocumentFromTaskAction::class);
        $ret = null;
        if ((int) $task->status === AiTask::STATUS_SUCCESS) {
            $ret = $sync->execute($docId, Document::STATUS_SUCCESS, $p, '', $task->id);
        } else {
            $ret = $sync->execute($docId, Document::STATUS_FAILED, [], (string) $task->error_message, $task->id);
        }

        $doc = DB::table('documents')->where('id', $docId)->first();
        printf("       sync=%s  doc.status=%s  doc.invoice_no=%s  doc.error=%s\n",
            var_export($ret, true),
            $doc->status,
            $doc->invoice_no === null ? '(null)' : $doc->invoice_no,
            mb_substr((string) $doc->error_message, 0, 90));

        if ((int) $doc->status === Document::STATUS_SUCCESS) {
            if ($noOk) {
                printf("       >>> 判定：SUCCESS 且票号合法 —— 需人工确认是否把非发票当真票\n");
                $stat['half']++;
            } else {
                printf("       >>> 判定：SUCCESS 但票号为非法/空 —— 假成功（幻觉风险）\n");
                $stat['hallucinated']++;
            }
        } elseif ((int) $doc->status === Document::STATUS_FAILED) {
            printf("       >>> 判定：FAILED —— 干净拒绝\n");
            $stat['rejected']++;
        } else {
            printf("       >>> 判定：其他状态 %s\n", $doc->status);
            $stat['error']++;
        }
        echo "\n";
    }
} finally {
    echo "========== SUMMARY ==========\n";
    printf("n=%d  cost_total=%.5f CNY\n", $N, $costSum);
    printf("rejected=%d  success_but_bad_no=%d  success_and_legal_no=%d  other=%d\n",
        $stat['rejected'], $stat['hallucinated'], $stat['half'], $stat['error']);

    // FK 顺序：usage_records(ai_task_id) → ai_tasks → risk_flags → documents
    DB::table('usage_records')->where('tenant_id', $tenantId)->delete();
    DB::table('ai_tasks')->where('tenant_id', $tenantId)->delete();
    foreach ($docIds as $id) {
        DB::table('risk_flags')->where('document_id', $id)->delete();
        DB::table('documents')->where('id', $id)->delete();
    }
    DB::table('clients')->where('id', $clientId)->delete();
    DB::table('tenant_members')->where('id', $memberId)->delete();
    DB::table('users')->where('id', $userId)->delete();
    DB::table('tenants')->where('id', $tenantId)->delete();
    Storage::disk('local')->deleteDirectory('probe-photo');
    echo "(cleanup done)\n";
}
