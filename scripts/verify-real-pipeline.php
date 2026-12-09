<?php
/**
 * Step 3 — Full pipeline verification on doc 146942 (pub-quota-hn-50.jpg).
 * 完整链路验证：先备份，再触发重解析（create + enqueue + run），再确认结果。
 */

require __DIR__ . '/../vendor/autoload.php';
$a = require __DIR__ . '/../bootstrap/app.php';
$a->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/guard.php';

// 真实模型调用会产生费用；无 --confirm 直接拒绝执行。
if (! in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "This script makes real AI calls and incurs cost.\n");
    fwrite(STDERR, "Re-run with --confirm to proceed: php scripts/" . basename(__FILE__) . " --confirm\n");
    exit(1);
}

use App\Models\AiTask;
use App\Services\Orchestration\Ai\AiTaskService;

if (config('ai.force_fake')) {
    fwrite(STDERR, "ABORT: AI_FORCE_FAKE is true — full pipeline requires real model.\n");
    exit(2);
}

$docId = 146942;
$tenantId = 1412;

// ── 1. Backup current state ──
$doc = DB::table('documents')->where('id', $docId)->first();
if (! $doc) {
    fwrite(STDERR, "ERROR: doc $docId not found\n");
    exit(1);
}
$backupPath = __DIR__ . '/backup-document-146942.json';
file_put_contents($backupPath, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "✓ backed up to $backupPath\n";
echo "BEFORE: status={$doc->status} invoice_no=" . var_export($doc->invoice_no, true)
    . " amount=" . var_export($doc->amount, true)
    . " missing_fields=" . var_export($doc->missing_fields, true)
    . " risk_level={$doc->risk_level} ocr_confidence={$doc->ocr_confidence}\n";

// ── 2. Reset the doc to PENDING so we can re-parse ──
DB::table('documents')->where('id', $docId)->update([
    'status'         => 1, // PENDING
    'extracted_data' => null,
    'invoice_no'     => null,
    'invoice_date'   => null,
    'amount'         => null,
    'tax_amount'     => null,
    'tax_rate'       => null,
    'counterparty'   => null,
    'item_name'      => null,
    'summary'        => null,
    'summary_task_id'=> null,
    'risk_level'     => 0,
    'risk_flag_count'=> 0,
    'missing_fields' => null,
    'ocr_confidence' => null,
    'error_message'  => null,
    'parse_task_id'  => null,
]);
echo "✓ doc reset to PENDING\n";

// ── 3. Create + run OCR task ──
$svc = app(AiTaskService::class);
$task = $svc->create($tenantId, [
    'type'        => 'ocr_extract',
    'snapshot'    => ['image_paths' => [storage_path('app/private/' . ltrim($doc->file_path, '/'))]],
    'document_id' => $docId,
], 2113);

echo "✓ created ai_task #{$task->id}  provider={$task->provider}  model={$task->model}  status={$task->status}\n";

app()->instance('current_tenant_id', $tenantId);
$t0 = microtime(true);
$ok = $svc->run($task->id);
$elapsed = (int) round((microtime(true) - $t0) * 1000);
app()->forgetInstance('current_tenant_id');

$taskAfter = AiTask::query()->find($task->id);
echo "✓ run returned " . ($ok ? 'true' : 'false') . "  elapsed={$elapsed}ms\n";
echo "  task status={$taskAfter->status} input_tokens={$taskAfter->input_tokens} output_tokens={$taskAfter->output_tokens}\n";
echo "  cost_amount=" . var_export($taskAfter->cost_amount, true) . "\n";
echo "  error_code=" . var_export($taskAfter->error_code, true) . "  error_message=" . var_export($taskAfter->error_message, true) . "\n";
echo "  output_payload=" . json_encode($taskAfter->output_payload, JSON_UNESCAPED_UNICODE) . "\n";

// ── 4. Re-read document ──
$docAfter = DB::table('documents')->where('id', $docId)->first();
echo "\nAFTER:  status={$docAfter->status} invoice_no=" . var_export($docAfter->invoice_no, true)
    . " amount=" . var_export($docAfter->amount, true)
    . " tax_rate=" . var_export($docAfter->tax_rate, true)
    . " missing_fields=" . var_export($docAfter->missing_fields, true)
    . " risk_level={$docAfter->risk_level} risk_flag_count={$docAfter->risk_flag_count} ocr_confidence={$docAfter->ocr_confidence}\n";
echo "  extracted_data=" . substr(json_encode($docAfter->extracted_data, JSON_UNESCAPED_UNICODE), 0, 300) . "\n";

// ── 5. Check risk_check task (should have been dispatched after OCR success) ──
$rcTask = DB::table('ai_tasks')->where('type', 'risk_check')->where('document_id', $docId)->orderByDesc('id')->first();
if ($rcTask) {
    echo "\n✓ risk_check task found: #{$rcTask->id} status={$rcTask->status}\n";
    $rcPl = json_decode($rcTask->output_payload, true) ?: [];
    echo "  output_payload=" . json_encode($rcPl, JSON_UNESCAPED_UNICODE) . "\n";
    echo "  cost_amount=" . var_export($rcTask->cost_amount, true) . "\n";
} else {
    echo "\n  (no risk_check task dispatched — check logs)\n";
}

echo "\nBackup file preserved at: $backupPath\n";
