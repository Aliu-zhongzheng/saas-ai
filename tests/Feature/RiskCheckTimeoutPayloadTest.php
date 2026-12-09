<?php

namespace Tests\Feature;

use App\Models\AiTask;
use App\Services\Orchestration\Ai\AiTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase as BaseTestCase;

/**
 * risk_check 终态 payload 语义：timeout / retryable / fatal 三分支
 * 必须显式标记 model_risk + skip_reason，让消费方不再把"没记录"和"复核未完成"混在一起。
 *
 * 本测试覆盖：
 *   ① timeout 终态补 model_risk=failed + skip_reason=timeout（本次改动）
 *   ② 非 retryable FAILED 分支仍有 model_risk=failed + skip_reason=provider_error（回归）
 *
 * timeout 用 FakeProvider mode=timeout（throw AiProviderException timeout=true, retryable=true）。
 * fatal 用 FakeProvider mode=fail_fatal（throw AiProviderException retryable=false）。
 */
final class RiskCheckTimeoutPayloadTest extends BaseTestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $original = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = [
            'fake_mode' => config('ai.fake.mode'),
        ];
    }

    protected function tearDown(): void
    {
        config()->set('ai.fake.mode', $this->original['fake_mode']);
        parent::tearDown();
    }

    private function insertStandardTenant(): int
    {
        DB::table('tenants')->insert([
            'code'            => 'TRISK-' . uniqid(),
            'name'            => 'Risk Test Tenant',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'ai_channel'      => 'standard',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return (int) DB::getPdo()->lastInsertId();
    }

    private function insertQueuedRiskCheckTask(int $tenantId): int
    {
        DB::table('ai_tasks')->insert([
            'tenant_id'       => $tenantId,
            'type'            => AiTask::TYPE_RISK_CHECK,
            'provider'        => 'deepseek',
            'model'           => 'deepseek-flash',
            'status'          => AiTask::STATUS_QUEUED,
            'prompt_version'  => 'v1',
            'input_snapshot'  => json_encode(['invoice_no' => 'TEST-0001', 'amount' => 100], JSON_UNESCAPED_UNICODE),
            'retry_count'     => 0,
            'idempotency_key' => 'risk-test-' . uniqid('', true),
            'requested_by'    => 1,
            'queued_at'       => now(),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return (int) DB::getPdo()->lastInsertId();
    }

    // ────────────────────────────────────────────────────────────────
    // Case 1: timeout → STATUS_TIMEOUT + model_risk=failed + skip_reason=timeout
    // ────────────────────────────────────────────────────────────────

    public function testRiskCheckTimeoutHasModelRiskFailedAndTimeoutSkipReason(): void
    {
        $tenantId = $this->insertStandardTenant();
        $taskId   = $this->insertQueuedRiskCheckTask($tenantId);

        // 触发 FakeProvider timeout 模式
        config()->set('ai.fake.mode', 'timeout');

        $service = app(AiTaskService::class);
        $result  = $service->run($taskId);

        // run() 契约：true = 已处理（终态）
        $this->assertTrue($result, 'run() must return true for terminal state');

        $task = DB::table('ai_tasks')->where('id', $taskId)->first();

        // 终态 = STATUS_TIMEOUT
        $this->assertEquals(
            AiTask::STATUS_TIMEOUT,
            $task->status,
            'risk_check timeout must end as STATUS_TIMEOUT'
        );

        // error_code 仍是 AI_PROVIDER_ERROR（timeout 是 provider 层问题）
        $this->assertEquals(50001, $task->error_code);

        // output_payload：三个关键字段
        $payload = json_decode((string) $task->output_payload, true);
        $this->assertIsArray($payload, 'output_payload must be a JSON object');

        $this->assertArrayHasKey('flags', $payload);
        $this->assertEquals([], $payload['flags']);

        $this->assertArrayHasKey('model_risk', $payload);
        $this->assertEquals('failed', $payload['model_risk']);

        $this->assertArrayHasKey('skip_reason', $payload);
        $this->assertEquals('timeout', $payload['skip_reason']);

        // cost_amount / tokens 保持 null 或 0——timeout 没有 AiResult，
        // 不伪造 0 值（改动前就是无此语义字段）
        $this->assertTrue(
            $task->cost_amount === null || (float) $task->cost_amount === 0.0,
            "cost_amount must be null or 0 on timeout (got " . var_export($task->cost_amount, true) . ")"
        );
    }

    // ────────────────────────────────────────────────────────────────
    // Case 2: 非 retryable FAILED → model_risk=failed + skip_reason=provider_error（回归）
    // ────────────────────────────────────────────────────────────────

    public function testRiskCheckFatalStillHasModelRiskFailedAndProviderErrorSkipReason(): void
    {
        $tenantId = $this->insertStandardTenant();
        $taskId   = $this->insertQueuedRiskCheckTask($tenantId);

        // 非 retryable fatal
        config()->set('ai.fake.mode', 'fail_fatal');

        $service = app(AiTaskService::class);
        $result  = $service->run($taskId);

        $this->assertTrue($result);

        $task = DB::table('ai_tasks')->where('id', $taskId)->first();

        $this->assertEquals(AiTask::STATUS_FAILED, $task->status);

        $payload = json_decode((string) $task->output_payload, true);
        $this->assertIsArray($payload);

        $this->assertEquals([], $payload['flags']);
        $this->assertEquals('failed', $payload['model_risk']);
        $this->assertEquals('provider_error', $payload['skip_reason'],
            "非 retryable FAILED 的 skip_reason 仍应为 provider_error，不能被这次 timeout 改动影响"
        );
    }

    // ────────────────────────────────────────────────────────────────
    // Case 3: retryable → RUNNING 重新回到 QUEUED（runRiskCheck 里 catch + rethrow）
    // 这条也是回归——retryable 分支本来就不写 output_payload，
    // 确保 timeout 改动没把 retryable 误判成终态。
    // ────────────────────────────────────────────────────────────────

    public function testRiskCheckRetryableReThrowsAndDoesNotSettleTerminal(): void
    {
        $tenantId = $this->insertStandardTenant();
        $taskId   = $this->insertQueuedRiskCheckTask($tenantId);

        config()->set('ai.fake.mode', 'fail_retryable');

        $service = app(AiTaskService::class);

        // runRiskCheck 里 catch 到 retryable→update QUEUED 后 rethrow；
        // run() 会吞掉这个异常，返回 true（handler-level catch）。
        try {
            $result = $service->run($taskId);
        } catch (\Throwable $e) {
            $result = 'threw';
        }

        $task = DB::table('ai_tasks')->where('id', $taskId)->first();

        // 关键断言：retryable 失败后状态应回落到 QUEUED（等待重入队）
        // 不应该被 STATUS_TIMEOUT 或 STATUS_FAILED 提前收尾。
        $this->assertEquals(
            AiTask::STATUS_QUEUED,
            $task->status,
            'retryable failure must revert task to QUEUED, not terminal'
        );
    }
}
