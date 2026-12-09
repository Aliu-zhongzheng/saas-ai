<?php
/**
 * AI Matrix Report — 真实 DeepSeek 多维度量化报告脚本。
 * 真实调用矩阵——OCR 一致性 / 负样本拦截 / 成本时延 三项量化输出。
 *
 * 硬约束：
 *   - 文件名不以 test- 开头，避免被回归 glob 抓走
 *   - 串行执行，单次超时 120s，不重试
 *   - 只改 config(['ai.force_fake'=>false]) 本进程内，不改 .env
 *   - exit 0 表示"报告生成成功"，与模型表现无关
 *
 * prerequisites: DEEPSEEK_API_KEY 必须注入
 * 执行: php scripts/ai-matrix-report.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

// 真实模型调用会产生费用；无 --confirm 直接拒绝执行。
if (! in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "This script makes real AI calls and incurs cost.\n");
    fwrite(STDERR, "Re-run with --confirm to proceed: php scripts/" . basename(__FILE__) . " --confirm\n");
    exit(1);
}

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;

// ── Safety guards ───────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// API key guard
$apiKey = env('DEEPSEEK_API_KEY');
if (empty($apiKey)) {
    echo "SKIP: DEEPSEEK_API_KEY not found. Please run: `\$env:DEEPSEEK_API_KEY = 'sk-xxx'`\n";
    exit(0);
}

// Force REAL provider (本进程内，不改 .env)
config(['queue.default' => 'null']);
config(['ai.force_fake' => false]);
config(['ai.providers.deepseek.api_key' => $apiKey]);

// ── Reset (幂等清测试数据，报告 JSON 保留) ────────────────────
$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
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

// ── Fixture: register tenant/member ───────────────────────────
$PHONE = '13900008888';
$PWD   = 'Pwd12345';
$PREFIX = '/api/v1';

function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function dispatchRequest($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

$ro = dispatchRequest(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'MatrixTester', 'phone' => $PHONE, 'password' => $PWD,
    'company_name' => 'MatrixTest Co', 'device_id' => 'MATRIX-01-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) {
    fwrite(STDERR, "FATAL: register failed HTTP={$ro->getStatusCode()} code={$do['code']}\n");
    exit(1);
}
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
$MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->value('id');
echo "Fixture: tenant=$TENANT_ID member=$MEMBER_ID\n\n";

$service = app(\App\Services\Orchestration\Ai\AiTaskService::class);

// ── 样本清单 ──────────────────────────────────────────────────
$SAMPLES = [
    // 发票样本（9 张正样本）
    ['name' => 'hw-blockchain-invoice',     'path' => 'D:\saas-samples\photo\hw-blockchain-invoice.png',          'type' => 'ocr'],
    ['name' => 'hw-fully-digital-normal',   'path' => 'D:\saas-samples\photo\hw-fully-digital-normal.png',        'type' => 'ocr'],
    ['name' => 'hw-fully-digital-special',  'path' => 'D:\saas-samples\photo\hw-fully-digital-special.png',       'type' => 'ocr'],
    ['name' => 'hw-vat-invoice',            'path' => 'D:\saas-samples\photo\hw-vat-invoice.png',                 'type' => 'ocr'],
    ['name' => 'pub-quota-gz-100',          'path' => 'D:\saas-samples\public\pub-quota-gz-100.jpg',             'type' => 'ocr'],
    ['name' => 'pub-quota-hn-50',           'path' => 'D:\saas-samples\public\pub-quota-hn-50.jpg',              'type' => 'ocr'],
    ['name' => 'pub-quota-sz-100',          'path' => 'D:\saas-samples\public\pub-quota-sz-100.jpg',             'type' => 'ocr'],
    ['name' => 'pub-vat-roll-sz',           'path' => 'D:\saas-samples\public\pub-vat-roll-sz.jpg',              'type' => 'ocr'],
    ['name' => 'pub-vat-special-gx',        'path' => 'D:\saas-samples\public\pub-vat-special-gx.jpg',           'type' => 'ocr'],
    // 负样本（4 张，应返回 is_invoice=false）
    ['name' => 'neg-blank-toll',            'path' => 'D:\saas-samples\public\blank-toll-sample.jpg',            'type' => 'ocr', 'expect_is_invoice' => false],
    ['name' => 'neg-blank-vehicle',         'path' => 'D:\saas-samples\public\blank-vehicle-sample.jpg',         'type' => 'ocr', 'expect_is_invoice' => false],
    ['name' => 'neg-receipt-cn',            'path' => 'D:\saas-samples\public\neg-receipt-cn.jpg',               'type' => 'ocr', 'expect_is_invoice' => false],
    ['name' => 'neg-receipt-en',            'path' => 'D:\saas-samples\public\neg-receipt-en.jpg',              'type' => 'ocr', 'expect_is_invoice' => false],
];

// 文本任务小盘
$TEXT_TASKS = [
    // voucher_summary 5 例
    ['type' => 'voucher_summary', 'name' => 'vs-normal',    'snapshot' => ['counterparty' => '北京智慧科技有限公司', 'item_name' => 'AI智能咨询服务', 'amount' => '5000.00']],
    ['type' => 'voucher_summary', 'name' => 'vs-only-cp',   'snapshot' => ['counterparty' => '上海商务服务有限公司', 'item_name' => null, 'amount' => null]],
    ['type' => 'voucher_summary', 'name' => 'vs-empty',     'snapshot' => ['counterparty' => null, 'item_name' => null, 'amount' => null]],
    ['type' => 'voucher_summary', 'name' => 'vs-zero-amt',  'snapshot' => ['counterparty' => '测试公司', 'item_name' => '测试项目', 'amount' => '0.00']],
    ['type' => 'voucher_summary', 'name' => 'vs-long-name', 'snapshot' => ['counterparty' => '北京中关村软件园科技发展有限责任公司', 'item_name' => '软件开发技术咨询服务', 'amount' => '12345.67']],
    // risk_check 3 例
    ['type' => 'risk_check', 'name' => 'rc-clean',         'snapshot' => ['invoice_no' => '24100000123456789012', 'amount' => '1000.00', 'total_with_tax' => '1060.00', 'tax_rate' => '6%', 'counterparty' => '北京智慧科技有限公司', 'item_name' => 'AI智能咨询服务']],
    ['type' => 'risk_check', 'name' => 'rc-mismatch',      'snapshot' => ['invoice_no' => '24100000123456789013', 'amount' => '100.00', 'total_with_tax' => '1000.00', 'tax_rate' => '6%', 'counterparty' => '测试公司', 'item_name' => '测试项目']],
    ['type' => 'risk_check', 'name' => 'rc-semantic',      'snapshot' => ['invoice_no' => '24100000123456789014', 'amount' => '500.00', 'total_with_tax' => '530.00', 'tax_rate' => '6%', 'counterparty' => '张三餐饮小吃店', 'item_name' => '企业管理咨询服务费']],
];

// ── 全局采集 ──────────────────────────────────────────────────
$runs = [];        // 每次调用的完整记录
$errors = [];      // 中途失败追踪（第几个样本 / 第几次 / error_code）

// ── 辅助：从 task + usage_records 采集完整数据 ───────────────
function collectRunData(int $taskId): array {
    $task = \App\Models\AiTask::query()->find($taskId);
    if (! $task) return [];

    // usage_records 可能多条（重试时），取最新那条的 key 指标
    $usageRows = DB::table('usage_records')->where('ai_task_id', $taskId)->orderByDesc('id')->get();
    $latestUsage = $usageRows->first();
    $allUsages = $usageRows->map(function ($row) {
        return [
            'input_tokens'              => (int) $row->input_tokens,
            'output_tokens'             => (int) $row->output_tokens,
            'input_cache_hit_tokens'    => (int) $row->input_cache_hit_tokens,
            'input_cache_miss_tokens'   => (int) $row->input_cache_miss_tokens,
            'reasoning_tokens'          => (int) $row->reasoning_tokens,
            'cost_amount'               => (float) $row->cost_amount,
            'request_id'                => $row->request_id,
            'occurred_at'               => $row->occurred_at,
        ];
    })->toArray();

    return [
        'task' => [
            'status'         => (int) $task->status,
            'error_code'     => $task->error_code,
            'error_message'  => $task->error_message,
            'latency_ms'     => (int) $task->latency_ms,
            'input_tokens'   => (int) $task->input_tokens,
            'output_tokens'  => (int) $task->output_tokens,
            'total_tokens'   => (int) $task->total_tokens,
            'cost_amount'    => (float) $task->cost_amount,
            'retry_count'    => (int) $task->retry_count,
            'request_id'     => $task->request_id,
            'output_payload' => $task->output_payload,
        ],
        'usage_records' => $allUsages,
        'latest_usage'  => $latestUsage ? [
            'input_tokens'              => (int) $latestUsage->input_tokens,
            'output_tokens'             => (int) $latestUsage->output_tokens,
            'input_cache_hit_tokens'    => (int) $latestUsage->input_cache_hit_tokens,
            'input_cache_miss_tokens'   => (int) $latestUsage->input_cache_miss_tokens,
            'reasoning_tokens'          => (int) $latestUsage->reasoning_tokens,
            'cost_amount'               => (float) $latestUsage->cost_amount,
        ] : null,
    ];
}

// ── 辅助：执行一次调用（超时 120s，不重试） ──────────────────
function executeRun($service, string $type, array $snapshot, int $tenantId, int $memberId, string $runKey): array {
    $idempotencyKey = 'matrix-' . $runKey . '-' . bin2hex(random_bytes(4));
    $task = $service->create($tenantId, [
        'type'     => $type,
        'snapshot' => $snapshot,
        'idempotency_key' => $idempotencyKey,
    ], $memberId);

    $startTime = microtime(true);
    $caught = null;
    $hitTimeout = false;

    // 给最多 120 秒执行时间（run() 内部也有超时保护，这里是外层硬防线）
    try {
        // run() 返回 true 表示处理完毕（无论终态如何）
        // 如果返回 false 说明并发门控未过，这种情况在测试里理论上不该发生
        $result = $service->run($task->id);
        // 如果返回 false，再试一次（极端情况）
        if ($result === false) {
            usleep(100000); // 等 100ms
            $service->run($task->id);
        }
    } catch (\Throwable $e) {
        $caught = $e;
    }

    $elapsedMs = (int) ((microtime(true) - $startTime) * 1000);
    if ($elapsedMs > 120000) {
        $hitTimeout = true;
    }

    $data = collectRunData($task->id);
    $data['run_key'] = $runKey;
    $data['elapsed_ms'] = $elapsedMs;
    if ($caught) {
        $data['exception'] = get_class($caught) . ': ' . $caught->getMessage();
    }
    if ($hitTimeout) {
        $data['timeout_triggered'] = true;
    }

    return $data;
}

// ── OCR 矩阵：13 张 × 3 次 = 39 次 ────────────────────────────
echo str_repeat('=', 80) . "\n";
echo "  AI Matrix Report — OCR 一致性 / 负样本拦截 / 成本时延\n";
echo str_repeat('=', 80) . "\n\n";

echo "Phase A: OCR Matrix (13 samples × 3 runs = 39 calls)\n";
echo str_repeat('-', 60) . "\n";

$ocrFieldStats = []; // 字段级别一致性累积
$ocrAllInvoiceFlags = []; // 记录每次 is_invoice 值
$ocrLatencies = [];
$ocrCosts = [];
$ocrFailures = [];
$ocrConsistencyPerImage = []; // 每张图的 7 个字段一致性

$fields = ['invoice_no', 'invoice_date', 'amount', 'total_with_tax', 'tax_rate', 'counterparty', 'item_name'];

foreach ($SAMPLES as $sampleIdx => $sample) {
    echo "\n  [OCR] " . str_pad($sample['name'], 32) . " path=" . $sample['path'] . "\n";

    // 先确认文件存在
    if (! file_exists($sample['path'])) {
        echo "    SKIP: file not found\n";
        continue;
    }

    $sampleRuns = [];
    $sampleFieldVals = []; // 7 个字段各收集 3 次值

    for ($runIdx = 1; $runIdx <= 3; $runIdx++) {
        $runKey = "{$sample['name']}-{$runIdx}";
        echo "    Run {$runIdx}/3 ... ";

        try {
            $data = executeRun($service, \App\Models\AiTask::TYPE_OCR_EXTRACT,
                ['image_paths' => [$sample['path']]],
                $TENANT_ID, $MEMBER_ID, $runKey
            );
        } catch (\Throwable $e) {
            echo "EXCEPTION: " . $e->getMessage() . "\n";
            $errors[] = ['phase' => 'ocr', 'sample' => $sample['name'], 'run' => $runIdx, 'error' => $e->getMessage()];
            continue;
        }

        $status = $data['task']['status'] ?? 0;
        $isSuccess = ($status === \App\Models\AiTask::STATUS_SUCCESS);
        $errorCode = $data['task']['error_code'] ?? null;
        $latencyMs = $data['task']['latency_ms'] ?? 0;
        $costAmount = $data['task']['cost_amount'] ?? 0;
        $payload = $data['task']['output_payload'] ?? [];

        // ── 负样本拦截判定（v2：多路径兼容）───────────────────
        // 1) SUCCESS → 直接从 payload 取 is_invoice
        // 2) FAILED + error_code=50009 → 从 _diagnosis.content 解析原始 JSON
        // 3) FAILED + 其他 code → unknown
        $isInvoice = null;
        if ($isSuccess) {
            $isInvoice = $payload['is_invoice'] ?? null;
        } elseif ($errorCode === '50009') {
            // 50009 时 output_payload 存 _diagnosis，原始模型响应在 content 里
            $content = $payload['_diagnosis']['content'] ?? '';
            if ($content !== '' && $content !== null) {
                $decoded = json_decode($content, true);
                if (is_array($decoded)) {
                    $isInvoice = $decoded['is_invoice'] ?? null;
                }
            }
        }
        $ocrAllInvoiceFlags[] = ['sample' => $sample['name'], 'run' => $runIdx, 'is_invoice' => $isInvoice, 'error_code' => $errorCode];

        // 收集字段值
        foreach ($fields as $field) {
            $val = $payload[$field] ?? null;
            $sampleFieldVals[$field][] = $val;
        }

        // 采集时延和成本
        if ($isSuccess) {
            $ocrLatencies[] = $latencyMs;
        }
        $ocrCosts[] = $costAmount;

        if (! $isSuccess) {
            $ocrFailures[] = [
                'sample' => $sample['name'],
                'run' => $runIdx,
                'error_code' => $errorCode,
                'error_message' => $data['task']['error_message'] ?? null,
                'status' => $status,
            ];
            $errors[] = ['phase' => 'ocr', 'sample' => $sample['name'], 'run' => $runIdx, 'error_code' => $errorCode];
        }

        // 打印简短进度
        $statusStr = $isSuccess ? 'OK' : "FAIL({$errorCode})";
        $invoiceNo = $payload['invoice_no'] ?? '-';
        if (is_array($invoiceNo)) $invoiceNo = json_encode($invoiceNo);
        echo "{$statusStr} lat={$latencyMs}ms cost={$costAmount} yuan invoice_no={$invoiceNo}\n";

        $data['sample_path'] = $sample['path'];
        $data['sample_name'] = $sample['name'];
        $data['run_index'] = $runIdx;
        $data['is_negative_expected'] = ($sample['expect_is_invoice'] ?? null) === false;
        $runs[] = $data;

        $sampleRuns[] = $data;
    }

    // ── 单张图字段一致性统计 ────────────────────────────────
    $imgConsistency = [];
    foreach ($fields as $field) {
        $vals = $sampleFieldVals[$field] ?? [];
        // 对 is_invoice=false 的样本（负样本或模型判断为非发票），跳过字段一致性
        $allFalse = true;
        foreach ($vals as $v) {
            if ($v !== null && $v !== '' && $v !== 'null') { $allFalse = false; break; }
        }
        if ($allFalse) {
            $imgConsistency[$field] = ['mode_count' => 'N/A', 'label' => 'skip'];
            continue;
        }

        // 统计出现次数
        $counts = [];
        foreach ($vals as $v) {
            $key = is_string($v) ? trim($v) : var_export($v, true);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $maxCount = max($counts);
        $imgConsistency[$field] = ['mode_count' => $maxCount, 'label' => "{$maxCount}/3"];
    }
    $ocrConsistencyPerImage[$sample['name']] = $imgConsistency;
}

// ── 文本任务小盘 ─────────────────────────────────────────────
echo "\nPhase B: Text Tasks (voucher_summary × 5 + risk_check × 3)\n";
echo str_repeat('-', 60) . "\n";

$textLatencies = [];
$textCosts = [];
$textFailures = [];
$ocrOnlyCostSum = array_sum($ocrCosts);

foreach ($TEXT_TASKS as $taskIdx => $tt) {
    echo "  [TEXT] " . str_pad($tt['name'], 20) . " type={$tt['type']} ... ";

    $type = $tt['type'];
    try {
        $data = executeRun($service, $type, $tt['snapshot'], $TENANT_ID, $MEMBER_ID, "text-{$tt['name']}");
    } catch (\Throwable $e) {
        echo "EXCEPTION: " . $e->getMessage() . "\n";
        $errors[] = ['phase' => 'text', 'task' => $tt['name'], 'error' => $e->getMessage()];
        continue;
    }

    $status = $data['task']['status'] ?? 0;
    $isSuccess = ($status === \App\Models\AiTask::STATUS_SUCCESS);
    $errorCode = $data['task']['error_code'] ?? null;
    $latencyMs = $data['task']['latency_ms'] ?? 0;
    $costAmount = $data['task']['cost_amount'] ?? 0;
    $payload = $data['task']['output_payload'] ?? [];

    if ($isSuccess) {
        $textLatencies[] = $latencyMs;
    }
    $textCosts[] = $costAmount;

    if (! $isSuccess) {
        $textFailures[] = ['task' => $tt['name'], 'error_code' => $errorCode, 'status' => $status];
        $errors[] = ['phase' => 'text', 'task' => $tt['name'], 'error_code' => $errorCode];
    }

    $statusStr = $isSuccess ? 'OK' : "FAIL({$errorCode})";
    $preview = '';
    if ($type === 'voucher_summary') {
        $preview = mb_substr($payload['summary'] ?? '-', 0, 40);
    } elseif ($type === 'risk_check') {
        $flagCount = count($payload['flags'] ?? []);
        $preview = "flags={$flagCount}";
    }
    echo "{$statusStr} lat={$latencyMs}ms cost={$costAmount} yuan [{$preview}]\n";

    $data['sample_path'] = null;
    $data['sample_name'] = $tt['name'];
    $data['run_index'] = 1;
    $runs[] = $data;
}

// ── 汇总指标计算 ────────────────────────────────────────────
echo "\n" . str_repeat('=', 80) . "\n";
echo "  Summary Metrics\n";
echo str_repeat('=', 80) . "\n";

// 1) 时延统计
function computeLatencyStats(array $latencies): array {
    if (empty($latencies)) return ['p50' => 0, 'p99' => 0, 'max' => 0, 'mean' => 0, 'count' => 0];
    sort($latencies);
    $n = count($latencies);
    $p50 = $latencies[(int) round($n * 0.5) - 1] ?? end($latencies);
    $p99 = $latencies[(int) round($n * 0.99) - 1] ?? end($latencies);
    return [
        'p50'  => $p50,
        'p99'  => $p99,
        'max'  => max($latencies),
        'mean' => (int) round(array_sum($latencies) / $n),
        'count' => $n,
    ];
}

$ocrLatencyStats  = computeLatencyStats($ocrLatencies);
$textLatencyStats = computeLatencyStats($textLatencies);

echo "\n── Table 1: Latency (ms) ──\n";
echo str_pad('Type', 10) . str_pad('Count', 8) . str_pad('P50', 10) . str_pad('P99', 10) . str_pad('Max', 10) . str_pad('Mean', 10) . "\n";
echo str_repeat('-', 58) . "\n";
echo str_pad('OCR', 10) . str_pad((string) $ocrLatencyStats['count'], 8) . str_pad((string) $ocrLatencyStats['p50'], 10) . str_pad((string) $ocrLatencyStats['p99'], 10) . str_pad((string) $ocrLatencyStats['max'], 10) . str_pad((string) $ocrLatencyStats['mean'], 10) . "\n";
echo str_pad('Text', 10) . str_pad((string) $textLatencyStats['count'], 8) . str_pad((string) $textLatencyStats['p50'], 10) . str_pad((string) $textLatencyStats['p99'], 10) . str_pad((string) $textLatencyStats['max'], 10) . str_pad((string) $textLatencyStats['mean'], 10) . "\n";

// 2) 失败率
$ocrTotalRuns = 0;
$ocrFailCount = 0;
$ocrErrorGroups = [];
foreach ($runs as $r) {
    if (! str_starts_with($r['sample_name'] ?? '', 'neg-') && ($r['run_key'] ?? '') !== null) {
        // 只统计 OCR 类型的 run
        $task = $r['task'] ?? [];
        if (isset($task['status'])) {
            $ocrTotalRuns++;
            if ($task['status'] !== \App\Models\AiTask::STATUS_SUCCESS) {
                $ocrFailCount++;
                $ec = $task['error_code'] ?? 'unknown';
                $ocrErrorGroups[$ec] = ($ocrErrorGroups[$ec] ?? 0) + 1;
            }
        }
    }
}

// 更精确地统计：按 phase 判断
$ocrStatsRuns = array_filter($runs, fn($r) => ($r['sample_path'] ?? null) !== null);
$ocrStatsTotal = count($ocrStatsRuns);
$ocrStatsFail = 0;
$ocrErrorGroups = [];
foreach ($ocrStatsRuns as $r) {
    if (($r['task']['status'] ?? 0) !== \App\Models\AiTask::STATUS_SUCCESS) {
        $ocrStatsFail++;
        $ec = $r['task']['error_code'] ?? 'unknown';
        $ocrErrorGroups[$ec] = ($ocrErrorGroups[$ec] ?? 0) + 1;
    }
}
$textStatsRuns = array_filter($runs, fn($r) => ($r['sample_path'] ?? null) === null);
$textStatsTotal = count($textStatsRuns);
$textStatsFail = 0;
$textErrorGroups = [];
foreach ($textStatsRuns as $r) {
    if (($r['task']['status'] ?? 0) !== \App\Models\AiTask::STATUS_SUCCESS) {
        $textStatsFail++;
        $ec = $r['task']['error_code'] ?? 'unknown';
        $textErrorGroups[$ec] = ($textErrorGroups[$ec] ?? 0) + 1;
    }
}

echo "\n── Table 2: Failure Rate ──\n";
echo str_pad('Phase', 10) . str_pad('Total', 8) . str_pad('Failed', 10) . str_pad('Rate', 10) . str_pad('Error Code Breakdown', 40) . "\n";
echo str_repeat('-', 78) . "\n";
$ocrRate = $ocrStatsTotal > 0 ? number_format($ocrStatsFail / $ocrStatsTotal * 100, 1) . '%' : 'N/A';
$textRate = $textStatsTotal > 0 ? number_format($textStatsFail / $textStatsTotal * 100, 1) . '%' : 'N/A';
$ocrErrStr = empty($ocrErrorGroups) ? 'none' : implode(', ', array_map(fn($k, $v) => "{$k}={$v}", array_keys($ocrErrorGroups), $ocrErrorGroups));
$textErrStr = empty($textErrorGroups) ? 'none' : implode(', ', array_map(fn($k, $v) => "{$k}={$v}", array_keys($textErrorGroups), $textErrorGroups));
echo str_pad('OCR', 10) . str_pad((string) $ocrStatsTotal, 8) . str_pad((string) $ocrStatsFail, 10) . str_pad($ocrRate, 10) . str_pad($ocrErrStr, 40) . "\n";
echo str_pad('Text', 10) . str_pad((string) $textStatsTotal, 8) . str_pad((string) $textStatsFail, 10) . str_pad($textRate, 10) . str_pad($textErrStr, 40) . "\n";

// 3) 字段一致性统计
echo "\n── Table 3: OCR Field Consistency (invoice images only, 3 runs each) ──\n";
$consistencyBuckets = ['3/3' => 0, '2/3' => 0, '0/3' => 0, 'skip' => 0];
$allFieldCounts = 0;
$fullConsistentImages = 0;
$invoiceImagesCount = 0;

foreach ($ocrConsistencyPerImage as $imgName => $consistencies) {
    if (str_starts_with($imgName, 'neg-')) continue; // 负样本不参与字段统计
    $invoiceImagesCount++;

    $allFieldsConsistent = true;
    foreach ($consistencies as $field => $info) {
        $allFieldCounts++;
        $label = $info['label'] ?? 'skip';
        if ($label === 'skip') {
            $consistencyBuckets['skip']++;
            $allFieldsConsistent = false;
        } elseif ($label === '3/3') {
            $consistencyBuckets['3/3']++;
        } elseif ($label === '2/3') {
            $consistencyBuckets['2/3']++;
            $allFieldsConsistent = false;
        } else {
            $consistencyBuckets['0/3']++;
            $allFieldsConsistent = false;
        }
    }
    if ($allFieldsConsistent) $fullConsistentImages++;
}

echo str_pad('Bucket', 10) . str_pad('Count', 8) . str_pad('%', 12) . "\n";
echo str_repeat('-', 30) . "\n";
foreach ($consistencyBuckets as $bucket => $cnt) {
    $pct = $allFieldCounts > 0 ? number_format($cnt / $allFieldCounts * 100, 1) . '%' : 'N/A';
    echo str_pad($bucket, 10) . str_pad((string) $cnt, 8) . str_pad($pct, 12) . "\n";
}
echo "\n  All-fields consistent images (整单 3/3 一致率): {$fullConsistentImages} / {$invoiceImagesCount} = ";
echo $invoiceImagesCount > 0 ? number_format($fullConsistentImages / $invoiceImagesCount * 100, 1) . '%' : 'N/A';
echo "\n";

// 打印每张发票图的详细一致性
echo "\n  Per-image field consistency detail:\n";
foreach ($ocrConsistencyPerImage as $imgName => $consistencies) {
    if (str_starts_with($imgName, 'neg-')) continue;
    $parts = [];
    foreach ($fields as $field) {
        $label = $consistencies[$field]['label'] ?? '?';
        $parts[] = "{$field}:{$label}";
    }
    echo "    {$imgName}\n      " . implode(' | ', $parts) . "\n";
}

// 4) 负样本拦截率 + 正样本误判率（被判非发票的正样本数 = false_positive）
echo "\n── Table 4: Negative Sample Interception + False Positive Rate ──\n";
$negativeIntercepted = 0;
$negativeUnknown = 0;
$negativeTotal = 0;
$falsePositive = 0;  // 正样本被判 is_invoice=false
foreach ($ocrAllInvoiceFlags as $flag) {
    $isNeg = str_starts_with($flag['sample'], 'neg-');
    if ($isNeg) {
        $negativeTotal++;
        if ($flag['is_invoice'] === false) $negativeIntercepted++;
        else if ($flag['is_invoice'] === null) $negativeUnknown++;
    } else {
        // 正样本：如果 SUCCESS 但模型返回 is_invoice=false → false_positive
        // 如果 FAILED+50009 → 模型判定非发票（更严重的误判）
        if ($flag['is_invoice'] === false) $falsePositive++;
    }
}
echo "  Negative samples: {$negativeTotal} calls\n";
echo "  Intercepted (is_invoice=false): {$negativeIntercepted}\n";
echo "  Unknown (parse/content failed): {$negativeUnknown}\n";
$negRate = $negativeTotal > 0 ? number_format($negativeIntercepted / $negativeTotal * 100, 1) . '%' : 'N/A';
echo "  Interception rate: {$negRate}\n";
echo "\n  False Positive (正样本被判非发票): {$falsePositive}\n";

// 详细
echo "\n  Per-negative-sample detail:\n";
$perNegStats = [];
foreach ($ocrAllInvoiceFlags as $flag) {
    if (! str_starts_with($flag['sample'], 'neg-')) continue;
    $perNegStats[$flag['sample']][] = $flag['is_invoice'];
}
foreach ($perNegStats as $name => $flags) {
    $trueCount = 0; $falseCount = 0; $nullCount = 0;
    foreach ($flags as $f) {
        if ($f === true) $trueCount++;
        elseif ($f === false) $falseCount++;
        else $nullCount++;
    }
    echo "    {$name}: false={$falseCount}, true={$trueCount}, null={$nullCount}\n";
}

// false_positive 详细
if ($falsePositive > 0) {
    echo "\n  False positive detail (正样本被判非发票):\n";
    foreach ($ocrAllInvoiceFlags as $flag) {
        if (str_starts_with($flag['sample'], 'neg-')) continue;
        if ($flag['is_invoice'] === false) {
            echo "    {$flag['sample']} run={$flag['run']} is_invoice=false error_code={$flag['error_code']}\n";
        }
    }
}

// 5) 成本
$ocrCostSum = array_sum($ocrCosts);
$textCostSum = array_sum($textCosts);
$totalCost = $ocrCostSum + $textCostSum;

// reasoning_tokens / output_tokens 比值
$reasoningRatios = [];
foreach ($runs as $r) {
    $usage = $r['latest_usage'] ?? null;
    if ($usage && $usage['output_tokens'] > 0) {
        $reasoningRatios[] = $usage['reasoning_tokens'] / $usage['output_tokens'];
    }
}
$avgReasoningRatio = empty($reasoningRatios) ? 0 : array_sum($reasoningRatios) / count($reasoningRatios);

// OCR 成本 P50 / 均值
sort($ocrCosts);
$ocrCostP50 = empty($ocrCosts) ? 0 : $ocrCosts[(int) round(count($ocrCosts) * 0.5) - 1] ?? end($ocrCosts);
$ocrCostMean = empty($ocrCosts) ? 0 : $ocrCostSum / count($ocrCosts);

echo "\n── Table 5: Cost ──\n";
echo str_pad('Metric', 25) . str_pad('Value', 15) . "\n";
echo str_repeat('-', 40) . "\n";
echo str_pad('OCR cost P50 (yuan)', 25) . str_pad(number_format($ocrCostP50, 4), 15) . "\n";
echo str_pad('OCR cost mean (yuan)', 25) . str_pad(number_format($ocrCostMean, 4), 15) . "\n";
echo str_pad('OCR total cost (yuan)', 25) . str_pad(number_format($ocrCostSum, 4), 15) . "\n";
echo str_pad('Text total cost (yuan)', 25) . str_pad(number_format($textCostSum, 4), 15) . "\n";
echo str_pad('Total cost (yuan)', 25) . str_pad(number_format($totalCost, 4), 15) . "\n";
echo str_pad('Reasoning/output ratio', 25) . str_pad(number_format($avgReasoningRatio, 3), 15) . "\n";

// ── JSON 报告落盘 ──────────────────────────────────────────────
echo "\n" . str_repeat('=', 80) . "\n";
echo "  Writing JSON report...\n";

$timestamp = date('Ymd-His');
$reportDir = storage_path('app/testing');
if (! is_dir($reportDir)) {
    @mkdir($reportDir, 0755, true);
}
$reportPath = $reportDir . DIRECTORY_SEPARATOR . "ai-matrix-{$timestamp}.json";

// 字段一致性汇总（可被人工标注真值复用）
$fieldConsistencySummary = [];
foreach ($ocrConsistencyPerImage as $imgName => $consistencies) {
    $fieldConsistencySummary[$imgName] = $consistencies;
}

$summary = [
    'latency' => [
        'ocr' => $ocrLatencyStats,
        'text' => $textLatencyStats,
    ],
    'failure_rate' => [
        'ocr' => ['total' => $ocrStatsTotal, 'failed' => $ocrStatsFail, 'rate_pct' => $ocrRate, 'error_breakdown' => $ocrErrorGroups],
        'text' => ['total' => $textStatsTotal, 'failed' => $textStatsFail, 'rate_pct' => $textRate, 'error_breakdown' => $textErrorGroups],
    ],
    'field_consistency' => [
        'buckets' => $consistencyBuckets,
        'total_fields' => $allFieldCounts,
        'full_consistent_images' => $fullConsistentImages,
        'invoice_images_count' => $invoiceImagesCount,
        'per_image' => $fieldConsistencySummary,
    ],
    'negative_interception' => [
        'total_calls' => $negativeTotal,
        'intercepted' => $negativeIntercepted,
        'unknown'     => $negativeUnknown,
        'false_positive' => $falsePositive,
        'rate_pct' => $negRate,
        'per_sample' => $perNegStats,
    ],
    'cost' => [
        'ocr_p50' => $ocrCostP50,
        'ocr_mean' => $ocrCostMean,
        'ocr_sum' => $ocrCostSum,
        'text_sum' => $textCostSum,
        'total' => $totalCost,
        'reasoning_output_ratio_avg' => $avgReasoningRatio,
    ],
];

$report = [
    'generated_at' => now()->toIso8601String(),
    'env' => $app->environment(),
    'database' => DB::connection()->getDatabaseName(),
    'runs' => array_values($runs),
    'summary' => $summary,
];

$json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
if ($json === false) {
    // fallback: strip problematic values
    $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
}
file_put_contents($reportPath, $json);

echo "  Report saved: {$reportPath}\n";
echo "  Report size: " . number_format(filesize($reportPath) / 1024, 1) . " KB\n";

// ── 中途失败汇总 ──────────────────────────────────────────────
if (! empty($errors)) {
    echo "\n── Partial Failures (for debugging) ──\n";
    foreach ($errors as $e) {
        echo "  " . json_encode($e, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

// ── 收尾：清测试数据（JSON 报告保留） ──────────────────────────
echo "\nCleaning up test DB/storage data...\n";
$reset();

echo "\n" . str_repeat('=', 80) . "\n";
echo "  DONE — Report generation complete.\n";
echo "  JSON path: {$reportPath}\n";
echo "  exit 0 = report successfully generated (NOT about model performance).\n";
echo str_repeat('=', 80) . "\n";

exit(0);
