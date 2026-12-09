<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Document\DocumentController;
use App\Models\AiTask;
use App\Models\TenantMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase as BaseTestCase;

/**
 * riskFlags 接口 summary 扩展测试。
 * 覆盖：model_risk 六状态 + skip_reason + flags_by_category 分组。
 */
final class RiskFlagsSummaryTest extends BaseTestCase
{
    use RefreshDatabase;

    private int $tenantId;
    private int $clientId;
    private int $memberId;
    private int $documentId;

    /** @var array<string, int> rule code => id */
    private array $ruleIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        // users
        DB::table('users')->insert([
            'name'       => 'RiskFlags Test User',
            'phone'      => '139' . substr(uniqid(), -8),
            'email'      => 'rf-' . uniqid() . '@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userId = (int) DB::getPdo()->lastInsertId();

        // tenants
        $this->tenantId = DB::table('tenants')->insertGetId([
            'code'            => 'RF-' . uniqid(),
            'name'            => 'RiskFlags Test Tenant',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // tenant_members (owner — role 非 accountant，scopeOwnerId=null)
        $this->memberId = (int) DB::table('tenant_members')->insertGetId([
            'tenant_id'  => $this->tenantId,
            'user_id'    => $userId,
            'role'       => 'owner',
            'joined_at'  => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // clients
        $this->clientId = DB::table('clients')->insertGetId([
            'tenant_id'           => $this->tenantId,
            'name'                => 'RF Test Client',
            'credit_code'         => substr('91510100RF' . substr(uniqid(), -6), 0, 18),
            'taxpayer_type'       => 1,
            'accounting_standard' => 1,
            'service_start_date'  => now()->toDateString(),
            'owner_member_id'     => $this->memberId,
            'service_items'       => json_encode(['bookkeeping'], JSON_UNESCAPED_UNICODE),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        // risk_rules: 两条不同 category 的
        $this->ruleIds['INV_AMOUNT_NEGATIVE'] = DB::table('risk_rules')->insertGetId([
            'code'         => 'INV_AMOUNT_NEGATIVE',
            'name'         => '金额为负',
            'category'     => 'amount',
            'scope'        => 1,
            'match_type'   => 4,
            'match_value'  => json_encode(['op' => '<', 'value' => 0]),
            'severity'     => 2,
            'action'       => 1,
            'is_enabled'   => true,
            'priority'     => 10,
            'source'       => 1,
            'version'      => 'v1',
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
        $this->ruleIds['INV_LOW_CONFIDENCE'] = DB::table('risk_rules')->insertGetId([
            'code'         => 'INV_LOW_CONFIDENCE',
            'name'         => '识别置信度偏低',
            'category'     => 'confidence',
            'scope'        => 1,
            'match_type'   => 4,
            'match_value'  => json_encode(['op' => '<', 'value' => 0.9]),
            'severity'     => 1,
            'action'       => 1,
            'is_enabled'   => true,
            'priority'     => 20,
            'source'       => 1,
            'version'      => 'v1',
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        // documents
        $fileHash = hash('sha256', 'rf-test-' . uniqid('', true));
        $this->documentId = DB::table('documents')->insertGetId([
            'tenant_id'       => $this->tenantId,
            'client_id'       => $this->clientId,
            'uploaded_by'     => 1,
            'doc_type'        => 'invoice',
            'period'          => '2026-12',
            'file_name'       => 'rf-test.pdf',
            'file_path'       => 'tmp/rf-test.pdf',
            'file_ext'        => 'pdf',
            'mime_type'       => 'application/pdf',
            'file_size'       => 1024,
            'file_hash'       => $fileHash,
            'source'          => 'pc',
            'status'          => 3,
            'ocr_confidence'  => 0.85,
            'amount'          => 100.00,
            'tax_amount'      => 6.00,
            'tax_rate'        => 6.00,
            'invoice_no'      => 'RF' . substr($fileHash, 0, 8),
            'invoice_date'    => '2026-12-01',
            'counterparty'    => 'RF Test Co',
            'risk_level'      => 0,
            'risk_flag_count' => 0,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    /**
     * Build a Request with tenant_id + current_member attributes set,
     * matching what the auth/tenant middleware would produce.
     */
    private function makeRequest(): Request
    {
        $member = TenantMember::findOrFail($this->memberId);

        $request = Request::create('/api/v1/documents/' . $this->documentId . '/risk-flags', 'GET');
        $request->attributes->set('tenant_id', $this->tenantId);
        $request->attributes->set('current_member', $member);

        return $request;
    }

    private function callRiskFlags(): array
    {
        $request  = $this->makeRequest();
        $response = app(DocumentController::class)->riskFlags($request, $this->documentId);

        return $response->getData(true);
    }

    private function insertRiskCheckTask(int $status, ?array $payload = null): int
    {
        DB::table('ai_tasks')->insert([
            'tenant_id'       => $this->tenantId,
            'document_id'     => $this->documentId,
            'type'            => AiTask::TYPE_RISK_CHECK,
            'provider'        => 'deepseek',
            'model'           => 'deepseek-flash',
            'status'          => $status,
            'prompt_version'  => 'v1',
            'output_payload'  => $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'retry_count'     => 0,
            'idempotency_key' => 'rf-test-' . uniqid('', true),
            'requested_by'    => $this->memberId,
            'queued_at'       => now(),
            'started_at'      => in_array($status, [AiTask::STATUS_RUNNING, AiTask::STATUS_SUCCESS, AiTask::STATUS_FAILED, AiTask::STATUS_TIMEOUT], true) ? now() : null,
            'finished_at'     => in_array($status, [AiTask::STATUS_SUCCESS, AiTask::STATUS_FAILED, AiTask::STATUS_TIMEOUT, AiTask::STATUS_CANCELED], true) ? now() : null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return (int) DB::getPdo()->lastInsertId();
    }

    private function insertRiskFlag(string $ruleCode): int
    {
        $ruleId = $this->ruleIds[$ruleCode];

        return DB::table('risk_flags')->insertGetId([
            'tenant_id'       => $this->tenantId,
            'document_id'     => $this->documentId,
            'client_id'       => $this->clientId,
            'rule_id'         => $ruleId,
            'rule_code'       => $ruleCode,
            'severity'        => 2,
            'source'          => 1,
            'matched_field'   => 'amount',
            'matched_content' => 'test',
            'status'          => 1,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 1: 没有任何 risk_check 任务 → not_run
    // ────────────────────────────────────────────────────────────────

    public function testNoRiskCheckTaskReturnsNotRun(): void
    {
        $resp = $this->callRiskFlags();

        $summary = $resp['data']['summary'];
        $this->assertSame('not_run', $summary['model_risk']);
        $this->assertNull($summary['skip_reason']);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 2: 任务 status=QUEUED → pending
    // ────────────────────────────────────────────────────────────────

    public function testQueuedTaskReturnsPending(): void
    {
        $this->insertRiskCheckTask(AiTask::STATUS_QUEUED);

        $resp = $this->callRiskFlags();

        $this->assertSame('pending', $resp['data']['summary']['model_risk']);
        $this->assertNull($resp['data']['summary']['skip_reason']);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 3: 任务 SUCCESS + payload {model_risk:'ran'} → ran
    // ────────────────────────────────────────────────────────────────

    public function testSuccessTaskWithRanPayloadReturnsRan(): void
    {
        $this->insertRiskCheckTask(AiTask::STATUS_SUCCESS, [
            'model_risk'  => 'ran',
            'skip_reason' => null,
        ]);

        $resp = $this->callRiskFlags();

        $this->assertSame('ran', $resp['data']['summary']['model_risk']);
        $this->assertNull($resp['data']['summary']['skip_reason']);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 4: 任务 FAILED + payload {model_risk:'failed',skip_reason:'provider_error'} → failed + provider_error
    // ────────────────────────────────────────────────────────────────

    public function testFailedTaskWithProviderErrorPayloadReturnsFailed(): void
    {
        $this->insertRiskCheckTask(AiTask::STATUS_FAILED, [
            'model_risk'  => 'failed',
            'skip_reason' => 'provider_error',
        ]);

        $resp = $this->callRiskFlags();

        $this->assertSame('failed', $resp['data']['summary']['model_risk']);
        $this->assertSame('provider_error', $resp['data']['summary']['skip_reason']);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 5: 任务 TIMEOUT + payload {model_risk:'failed',skip_reason:'timeout'} → failed + timeout
    // ────────────────────────────────────────────────────────────────

    public function testTimeoutTaskWithTimeoutPayloadReturnsFailed(): void
    {
        $this->insertRiskCheckTask(AiTask::STATUS_TIMEOUT, [
            'model_risk'  => 'failed',
            'skip_reason' => 'timeout',
        ]);

        $resp = $this->callRiskFlags();

        $this->assertSame('failed', $resp['data']['summary']['model_risk']);
        $this->assertSame('timeout', $resp['data']['summary']['skip_reason']);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 6: 任务 SUCCESS 但 payload 无 model_risk 键 → unrecorded
    // （防历史数据被当成 ran）
    // ────────────────────────────────────────────────────────────────

    public function testSuccessTaskWithoutModelRiskKeyReturnsUnrecorded(): void
    {
        $this->insertRiskCheckTask(AiTask::STATUS_SUCCESS, [
            'flags' => [],
        ]);

        $resp = $this->callRiskFlags();

        $this->assertSame('unrecorded', $resp['data']['summary']['model_risk']);
        $this->assertNull($resp['data']['summary']['skip_reason']);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 7: 一条 confidence + 一条 amount 的 flag → flags_by_category
    // ────────────────────────────────────────────────────────────────

    public function testFlagsByCategoryGroupsCorrectlyAndFlagsCarryCategory(): void
    {
        $this->insertRiskFlag('INV_LOW_CONFIDENCE');
        $this->insertRiskFlag('INV_AMOUNT_NEGATIVE');

        $resp = $this->callRiskFlags();

        $summary = $resp['data']['summary'];
        $this->assertSame(1, $summary['flags_by_category']['confidence'] ?? 0, 'confidence category should have 1');
        $this->assertSame(1, $summary['flags_by_category']['amount'] ?? 0, 'amount category should have 1');
        $this->assertArrayNotHasKey('unknown', $summary['flags_by_category'],
            'both flags joined successfully — no orphan unknown category');

        // 每个 flag 都带 category 字段
        $flags = $resp['data']['flags'];
        $this->assertCount(2, $flags);

        $flagCodes = array_column($flags, 'rule_code');
        $flagCats  = [];
        foreach ($flags as $f) {
            $flagCats[$f['rule_code']] = $f['category'];
        }

        $this->assertSame('confidence', $flagCats['INV_LOW_CONFIDENCE']);
        $this->assertSame('amount', $flagCats['INV_AMOUNT_NEGATIVE']);
    }
}
