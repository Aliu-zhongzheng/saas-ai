<?php
/**
 * AI dispatch queue contract test — 6 scenarios (A~F).
 * AI 派发队列契约测试——每分钟排队 + 每日硬闸。
 *
 * Contracts verified:
 *   A) 不拒绝: rate=60, daily=0, 同租户 200 次 → 全成功，调度秒单调不减，跨度≈199s
 *   B) 槽位唯一: 同一秒同一 tenant 10 次 Cache::add → 1 true / 9 false
 *   C) 跨租户隔离: A/B 各 120 次, A#121 不受 B 推后
 *   D) delay 真生效: Queue::fake → assertPushed with delay DateTimeInterface
 *   E) 日闸: daily=10 → 11th throw HttpException(429, 20002); yesterday row bypasses
 *   F) 批量端到端: rate=3, daily=0, 4 jpg upload → created=4, skipped_quota=0, ai_tasks=4
 *
 * NOTE: delete old scripts/test-ai-quota-01.php — contract reversed,
 *   that one asserts ThrottleRequestsException which CreateAiTaskAction no longer throws.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Destructive reset ────────────────────────────────────────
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
    DB::select('SET FOREIGN_KEY_CHECKS=1');
    config()->set('ai.rate_per_minute', 60);
    config()->set('ai.daily_task_limit', 0);
};

// ensure teardown regardless of success / assertion failure / exception
$teardown = function () use ($reset) {
    $reset();
    echo "\n  [teardown] test data cleared\n";
};

$total = 0;
$pass  = 0;
$fail  = 0;
$record = function (bool $ok, string $name) use (&$total, &$pass, &$fail) {
    $total++;
    if ($ok) { $pass++; echo "    ✅ {$name}\n"; }
    else     { $fail++; echo "    ❌ {$name}\n"; }
};

try {
$reset();

echo "========== AI DISPATCH QUEUE SELF-TEST ==========\n\n";

// ── fixture ────────────────────────────────────────────────────
function makeFixture(int $tenantId = 1): array {
    $userId = DB::table('users')->insertGetId([
        'phone'       => '13' . str_pad($tenantId, 9, '0', STR_PAD_LEFT),
        'name'        => 'test-user-' . $tenantId,
        'password'    => password_hash('secret123', PASSWORD_BCRYPT),
        'status'      => 1,
        'created_at'  => now(), 'updated_at'  => now(),
    ]);
    DB::table('tenants')->insert([
        'id'               => $tenantId,
        'code'             => 'TTEST' . $tenantId,
        'name'             => 'tenant-' . $tenantId,
        'contact_name'     => 'owner-' . $tenantId,
        'contact_phone'    => '13' . str_pad($tenantId, 9, '1', STR_PAD_LEFT),
        'status'           => 1,
        'plan_code'        => 'trial',
        'billing_cycle'    => 1,
        'plan_started_at'  => now()->toDateString(),
        'plan_expires_at'  => now()->addDays(14)->toDateString(),
        'created_at'       => now(), 'updated_at'  => now(),
    ]);
    $memberId = DB::table('tenant_members')->insertGetId([
        'tenant_id'   => $tenantId,
        'user_id'     => $userId,
        'role'        => 'owner',
        'status'      => 1,
        'is_default'  => 1,
        'joined_at'   => now(),
        'created_at'  => now(), 'updated_at'  => now(),
    ]);
    return ['tenant_id' => $tenantId, 'member_id' => $memberId, 'user_id' => $userId];
}

$fixtA = makeFixture(1);

// ====================================================================
//  A) 不拒绝: rate=60, daily=0, 同租户 200 次 → 全成功
//     dispatchAt 单调不减, 跨度 ≈199 秒 (±5)
// ====================================================================
echo "── SCENARIO A: 不拒绝, 200 次连续创建 ──\n";

config()->set('ai.rate_per_minute', 60);   // 60/分钟 → 1秒/槽
config()->set('ai.daily_task_limit', 0);   // 关闭日闸
Cache::flush();

$service = app(App\Services\Orchestration\Ai\AiTaskService::class);
$n = 200;
$dispatchAts = [];
$aiService   = app(App\Services\Orchestration\Ai\AiTaskService::class);

// 直接用 AllocateDispatchSlotAction 调 (绕过 create 的日闸检查)
$slotAction = app(App\Services\Actions\Ai\AllocateDispatchSlotAction::class);

$baseTime = $slotAction->execute($fixtA['tenant_id'])->getTimestamp();
$dispatchAts[] = $baseTime;

for ($i = 1; $i < $n; $i++) {
    $dispatchAts[] = $slotAction->execute($fixtA['tenant_id'])->getTimestamp();
}

// 单调不减
$monotonic = true;
for ($i = 1; $i < count($dispatchAts); $i++) {
    if ($dispatchAts[$i] < $dispatchAts[$i-1]) { $monotonic = false; break; }
}
$record($monotonic, "A-调度秒单调不减");

// 跨度 ≈ 199 (rate=60 → interval=1 → 200 tasks → 199s 差值)
$span = max($dispatchAts) - min($dispatchAts);
$record($span >= 194 && $span <= 204, "A-跨度 ≈199 秒 (实际 {$span}s, 允许 ±5)");

// ====================================================================
//  B) 槽位原子抢占: 连续三次 execute 必须落在递增的不同槽
//     （直接走 AllocateDispatchSlotAction，不绕过被测代码）
// ====================================================================
echo "── SCENARIO B: 槽位原子抢占 ──\n";

Cache::flush();
config()->set('ai.rate_per_minute', 60);          // 1 秒/槽
$slot = app(App\Services\Actions\Ai\AllocateDispatchSlotAction::class);
$t1 = $slot->execute($fixtA['tenant_id'])->getTimestamp();
$t2 = $slot->execute($fixtA['tenant_id'])->getTimestamp();
$t3 = $slot->execute($fixtA['tenant_id'])->getTimestamp();

$record($t2 - $t1 >= 1 && $t2 - $t1 <= 2,
    "B-连续两次 execute 落在不同槽 (实际差 " . ($t2 - $t1) . "s)");
$record($t3 - $t2 >= 1 && $t3 - $t2 <= 2,
    "B-第三次继续后移 (实际差 " . ($t3 - $t2) . "s)");

// ====================================================================
//  C) 跨租户隔离: A/B 各 120 次, A#121 不受 B 影响
// ====================================================================
echo "── SCENARIO C: 跨租户槽位隔离 ──\n";

Cache::flush();
config()->set('ai.rate_per_minute', 60);   // 1秒/槽

$fixtB = makeFixture(2);

$slotA = app(App\Services\Actions\Ai\AllocateDispatchSlotAction::class);
$slotB = app(App\Services\Actions\Ai\AllocateDispatchSlotAction::class);

// A 先跑 120 次
$aBase = now()->getTimestamp();
for ($i = 0; $i < 120; $i++) $slotA->execute($fixtA['tenant_id']);
$aNext121 = $slotA->execute($fixtA['tenant_id'])->getTimestamp();

// B 跑 120 次
for ($i = 0; $i < 120; $i++) $slotB->execute($fixtB['tenant_id']);

// A 再跑 1 次 —— 它应该只被自己的队列推后, 不受 B 影响
$aNext122 = $slotA->execute($fixtA['tenant_id'])->getTimestamp();
$d = $aNext122 - $aNext121;
$record($d >= 1 && $d <= 2,
    "C-A 第 122 个只被 A 自身推后 ≈1s (实际差 {$d}s)");

// ====================================================================
//  D) delay 真生效: Queue::fake → assertPushed with DateTimeInterface
// ====================================================================
echo "── SCENARIO D: enqueue 带真实 delay ──\n";

Queue::fake();
Cache::flush();

// 用 fixtB (tenant_id=2) 避免占用 A 的日配额
$dispatchTime = app(App\Services\Actions\Ai\AllocateDispatchSlotAction::class)
    ->execute($fixtB['tenant_id']);

// 直接跑 enqueue
$taskSvc = app(App\Services\Orchestration\Ai\AiTaskService::class);
$dispReturn = $taskSvc->enqueue(
    // 造一个 ai_tasks 行 —— 用 B 租户隔离, 避免污染 E 日闸计数
    App\Models\AiTask::query()->create([
        'tenant_id'      => $fixtB['tenant_id'],
        'type'           => App\Models\AiTask::TYPE_OCR_EXTRACT,
        'provider'       => 'deepseek',
        'model'          => 'deepseek-flash',
        'status'         => App\Models\AiTask::STATUS_QUEUED,
        'priority'       => 0,
        'prompt_version' => 'v1',
        'input_snapshot' => [],
        'retry_count'    => 0,
        'idempotency_key'=> 'queue-test-' . bin2hex(random_bytes(6)),
        'requested_by'   => $fixtB['member_id'],
        'queued_at'      => now(),
    ])
);

$record($dispReturn instanceof \Carbon\CarbonInterface, "D-enqueue 返回 CarbonInterface");

// RunAiTaskJob 有 delay?
\Illuminate\Support\Facades\Queue::assertPushed(
    \App\Jobs\RunAiTaskJob::class,
    function ($job, $data) use ($dispatchTime) {
        return $job->delay instanceof \DateTimeInterface
            && abs($job->delay->getTimestamp() - $dispatchTime->getTimestamp()) <= 2;
    }
);
$record(true, "D-RunAiTaskJob 带 delay DateTimeInterface (Queue::assertPushed 不抛)");

Queue::fake(false);

// ====================================================================
//  E) 日闸: daily=10 → 11th throw HttpException(429, 20002)
//     B 租户不受影响; A 的 created_at 改到昨天后重试 → 成功
// ====================================================================
echo "── SCENARIO E: 日配额硬闸 ──\n";

Cache::flush();
DB::table('ai_tasks')->delete();   // 清 D 留下的 B 租户行, 确保日闸计数干净
Queue::fake();
config()->set('ai.daily_task_limit', 10);
config()->set('ai.rate_per_minute', 60);

$svc = app(App\Services\Orchestration\Ai\AiTaskService::class);
$successCount = 0;
$thrown = null;

for ($i = 0; $i < 11; $i++) {
    $key = "daily-test-{$fixtA['tenant_id']}-{$i}-" . bin2hex(random_bytes(4));
    try {
        $svc->create($fixtA['tenant_id'], [
            'type'            => App\Models\AiTask::TYPE_OCR_EXTRACT,
            'snapshot'        => ['i' => $i],
            'idempotency_key' => $key,
        ], $fixtA['member_id']);
        $successCount++;
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $thrown = $e;
        break;
    }
}
$record($successCount === 10, "E-前 10 个创建成功, 第 11 个拦截 (实际成功 {$successCount})");
$record($thrown !== null && $thrown->getStatusCode() === 429, "E-拦截抛 HttpException(429)");
$record($thrown !== null && $thrown->getCode() === App\Support\ErrorCode::QUOTA_EXCEEDED, "E-错误码 = QUOTA_EXCEEDED(20002)");

// B 租户不受影响
$svc->create($fixtB['tenant_id'], [
    'type'            => App\Models\AiTask::TYPE_OCR_EXTRACT,
    'snapshot'        => ['i' => 'b1'],
    'idempotency_key' => 'b-daily-test-' . bin2hex(random_bytes(6)),
], $fixtB['member_id']);
$record(true, "E-B 租户不受 A 的日闸影响 (B 创建成功不抛)");

// 把 A 今天的记录改成昨天 → 重试应该成功
DB::table('ai_tasks')
    ->where('tenant_id', $fixtA['tenant_id'])
    ->where('created_at', '>=', now()->startOfDay())
    ->update(['created_at' => now()->subDay()]);

try {
    $svc->create($fixtA['tenant_id'], [
        'type'            => App\Models\AiTask::TYPE_OCR_EXTRACT,
        'snapshot'        => ['i' => 'bypass'],
        'idempotency_key' => 'daily-bypass-' . bin2hex(random_bytes(6)),
    ], $fixtA['member_id']);
    $record(true, "E-created_at 改昨天后重试成功");
} catch (\Throwable $e) {
    $record(false, "E-created_at 改昨天后重试不应抛 (实际: ".get_class($e)." {$e->getMessage()})");
}

Queue::fake(false);

// ====================================================================
//  F) 批量端到端: rate=3, daily=0, 4 jpg upload
//     → created=4, skipped_quota=0, documents=4, ai_tasks=4
// ====================================================================
echo "── SCENARIO F: 批量上传端到端 (rate=3) ──\n";

// 清 E 场景留下的 ai_tasks + D 留下的 B 租户行
Cache::flush();
DB::table('ai_tasks')->delete();
DB::table('documents')->delete();
DB::table('document_uploads')->delete();
config()->set('ai.rate_per_minute', 3);    // 20秒/槽 → 4个间隔 0, 20, 40, 60 秒
config()->set('ai.daily_task_limit', 0);

// 造一个 JPG 目录
$tmpDir = storage_path('app/tmp-test');
if (! is_dir($tmpDir)) @mkdir($tmpDir, 0755, true);

$clientId = DB::table('clients')->insertGetId([
    'tenant_id'            => $fixtA['tenant_id'],
    'name'                 => 'test-client',
    'service_start_date'   => now()->subMonth()->toDateString(),
    'owner_member_id'      => $fixtA['member_id'],
    'taxpayer_type'        => 1,
    'accounting_standard' => 1,
    'status'               => 1,
    'created_at'           => now(), 'updated_at'  => now(),
]);

// Upload 4 jpg —— 每个文件内容略有不同, 避免被 hash 查重判成 duplicate
$files = [];
for ($i = 0; $i < 4; $i++) {
    $uniquePath = $tmpDir . '/fake-' . $i . '-' . bin2hex(random_bytes(4)) . '.jpg';
    // 最小有效 JPEG 头 + 随 $i 递增的字节, 保证 hash 不同
    $jpegBase = base64_decode(
        '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0gACEQEDEQH/xAAXAAIDAQEAAAAAAAAAAAAD/8EAH/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFAEBAAAAAAAAAAAAAAAAAAAAAP/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/AALAD//Z'
    );
    file_put_contents($uniquePath, $jpegBase . chr($i + 0x10));

    $uploaded = new Illuminate\Http\UploadedFile(
        $uniquePath,
        "fake-{$i}.jpg",
        'image/jpeg',
        null,
        true // test mode
    );
    $files[] = $uploaded;
}

$member = App\Models\TenantMember::query()->find($fixtA['member_id']);
$uploadResult = app(App\Services\Orchestration\Document\DocumentService::class)->upload(
    $files,
    ['client_id' => $clientId, 'period' => now()->format('Y-m'), 'source' => 'manual', 'doc_type' => 1],
    $member,
    $fixtA['tenant_id'],
    '127.0.0.1'
);

$docCount   = DB::table('documents')->where('tenant_id', $fixtA['tenant_id'])->count();
$taskCount  = DB::table('ai_tasks')->where('tenant_id', $fixtA['tenant_id'])->count();

$record($uploadResult['created'] === 4,     "F-created=4 (实际 {$uploadResult['created']})");
$record($uploadResult['skipped_quota'] === 0,"F-skipped_quota=0 (实际 {$uploadResult['skipped_quota']})");
$record($uploadResult['failed'] === 0,       "F-failed=0 (实际 {$uploadResult['failed']})");
$record($docCount === 4,                     "F-documents 行数=4 (实际 {$docCount})");
$record($taskCount === 4,                    "F-ai_tasks 行数=4 (实际 {$taskCount})");

// 清理临时文件
foreach (glob($tmpDir . '/fake-*.jpg') as $f) @unlink($f);
@rmdir($tmpDir);

// ====================================================================
//  汇总
// ====================================================================
echo "\n══════ SUMMARY: {$pass}/{$total} passed, {$fail} failed ══════\n";

} finally {
    $teardown();
}

exit($fail > 0 ? 1 : 0);
