<?php

namespace Tests\Feature;

use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase as BaseTestCase;

/**
 * INV_LOW_CONFIDENCE —— OCR 置信度 < 0.9 自动挂风险标记。
 * 规则由 RiskRuleSeeder 注入，引擎走 checkThreshold 分支，不改业务代码。
 */
final class LowConfidenceRiskRuleTest extends BaseTestCase
{
    use RefreshDatabase;

    private int $tenantId;
    private int $clientId;
    private int $ruleId;

    protected function setUp(): void
    {
        parent::setUp();

        // 1) Seed risk rules（RefreshDatabase 后 RAM 库是空的，规则得手动种）
        $this->artisan('db:seed', ['--class' => \Database\Seeders\RiskRuleSeeder::class])
            ->assertExitCode(0);

        // 2) users —— tenant_members 有 FK 到 users；phone/name/password 必填，phone 唯一
        DB::table('users')->insert([
            'name'       => 'Conf Test User',
            'phone'      => '139' . substr(uniqid(), -8),
            'email'      => 'conf-' . uniqid() . '@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userId = (int) DB::getPdo()->lastInsertId();

        // 3) tenants
        $this->tenantId = DB::table('tenants')->insertGetId([
            'code'            => 'CONF-' . uniqid(),
            'name'            => 'Conf Test Tenant',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // 4) tenant_members —— clients.owner_member_id 的 FK 目标
        $memberId = DB::table('tenant_members')->insertGetId([
            'tenant_id'  => $this->tenantId,
            'user_id'    => $userId,
            'role'       => 'owner',
            'joined_at'  => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 5) clients —— 补齐所有必填字段
        $this->clientId = DB::table('clients')->insertGetId([
            'tenant_id'           => $this->tenantId,
            'name'                => 'Conf Test Client',
            'credit_code'         => substr('91510100CONF' . substr(uniqid(), -6), 0, 18),
            'taxpayer_type'       => 1,
            'accounting_standard' => 1,
            'service_start_date'  => now()->toDateString(),
            'owner_member_id'     => $memberId,
            'service_items'       => json_encode(['bookkeeping'], JSON_UNESCAPED_UNICODE),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        $this->ruleId = (int) DB::table('risk_rules')
            ->where('code', 'INV_LOW_CONFIDENCE')
            ->value('id');
    }

    /**
     * 构造一个最小可用的 document 行。
     * documents 表有 FK(tenant,client) + unique(tenant,file_hash)，
     * doc_type / file_* / source / status 必填。
     */
    private function makeDocument(float|int|null $ocrConfidence, string $suffix = ''): int
    {
        $fileHash = hash('sha256', 'conf-test-' . uniqid('', true) . $suffix);

        return DB::table('documents')->insertGetId([
            'tenant_id'      => $this->tenantId,
            'client_id'      => $this->clientId,
            'uploaded_by'    => 1,
            'doc_type'       => 'invoice',
            'period'         => '2026-12',
            'file_name'      => "conf-test-{$suffix}.pdf",
            'file_path'      => "tmp/conf-test-{$suffix}.pdf",
            'file_ext'       => 'pdf',
            'mime_type'      => 'application/pdf',
            'file_size'      => 1024,
            'file_hash'      => $fileHash,
            'source'         => 'pc',
            'status'         => 3, // STATUS_SUCCESS
            'ocr_confidence' => $ocrConfidence,
            'amount'         => 100.00,
            'tax_amount'     => 6.00,
            'tax_rate'       => 6.00,
            'invoice_no'     => 'CONF' . substr($fileHash, 0, 8),
            'invoice_date'   => '2026-12-01',
            'counterparty'   => 'Conf Test Co',
            'risk_level'     => 0,
            'risk_flag_count' => 0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    private function evaluate(int $documentId): array
    {
        return app(EvaluateDocumentRiskAction::class)->execute($documentId);
    }

    // ────────────────────────────────────────────────────────────
    // Case 1: ocr_confidence = 0.1 → 命中 INV_LOW_CONFIDENCE
    // ────────────────────────────────────────────────────────────

    public function testLowConfidence01HitsInvLowConfidenceRule(): void
    {
        $docId = $this->makeDocument(0.1, 'low-01');
        $this->evaluate($docId);

        $flag = DB::table('risk_flags')
            ->where('document_id', $docId)
            ->where('rule_code', 'INV_LOW_CONFIDENCE')
            ->first();

        $this->assertNotNull($flag, 'ocr_confidence=0.1 应命中 INV_LOW_CONFIDENCE');
        $this->assertEquals(2, $flag->severity, 'INV_LOW_CONFIDENCE severity 应为 2');
        $this->assertEquals($this->ruleId, $flag->rule_id);
        $this->assertEquals(1, $flag->source, 'source 必须是规则引擎(1)');

        $doc = DB::table('documents')->where('id', $docId)->first();
        $this->assertGreaterThanOrEqual(2, (int) $doc->risk_level,
            '命中 severity=2 的规则后 risk_level 应 >= 2');
    }

    // ────────────────────────────────────────────────────────────
    // Case 2: ocr_confidence = 0.92 → 不命中
    // ────────────────────────────────────────────────────────────

    public function testHighConfidence092DoesNotHit(): void
    {
        $docId = $this->makeDocument(0.92, 'high-092');
        $this->evaluate($docId);

        $count = DB::table('risk_flags')
            ->where('document_id', $docId)
            ->where('rule_code', 'INV_LOW_CONFIDENCE')
            ->count();

        $this->assertEquals(0, $count, 'ocr_confidence=0.92 (>= 0.90) 不应命中');
    }

    // ────────────────────────────────────────────────────────────
    // Case 3: ocr_confidence = null → 不命中（缺失不误判）
    // ────────────────────────────────────────────────────────────

    public function testNullConfidenceDoesNotHit(): void
    {
        $docId = $this->makeDocument(null, 'null-conf');
        $this->evaluate($docId);

        $count = DB::table('risk_flags')
            ->where('document_id', $docId)
            ->where('rule_code', 'INV_LOW_CONFIDENCE')
            ->count();

        $this->assertEquals(0, $count, 'ocr_confidence=null 不应误判命中 INV_LOW_CONFIDENCE');
    }

    // ────────────────────────────────────────────────────────────
    // Case 4: 边界值 0.90 → 不命中（op='<' 严格小于）
    // ────────────────────────────────────────────────────────────

    public function testBoundary090DoesNotHit(): void
    {
        $docId = $this->makeDocument(0.90, 'boundary-090');
        $this->evaluate($docId);

        $count = DB::table('risk_flags')
            ->where('document_id', $docId)
            ->where('rule_code', 'INV_LOW_CONFIDENCE')
            ->count();

        $this->assertEquals(0, $count, 'ocr_confidence=0.90 (等于阈值) 不应命中');
    }

    // ────────────────────────────────────────────────────────────
    // Case 5: 边界值 0.89 → 命中（刚好低于阈值）
    // ────────────────────────────────────────────────────────────

    public function testBoundary089Hits(): void
    {
        $docId = $this->makeDocument(0.89, 'boundary-089');
        $this->evaluate($docId);

        $flag = DB::table('risk_flags')
            ->where('document_id', $docId)
            ->where('rule_code', 'INV_LOW_CONFIDENCE')
            ->first();

        $this->assertNotNull($flag, 'ocr_confidence=0.89 应命中（< 0.90）');
    }

    // ────────────────────────────────────────────────────────────
    // Case 6: Idempotent —— 重跑 evaluate 不会重复插入 flag
    // ────────────────────────────────────────────────────────────

    public function testReEvaluateDoesNotDuplicateFlags(): void
    {
        $docId = $this->makeDocument(0.5, 'idem');
        $this->evaluate($docId);
        $this->evaluate($docId);

        $count = DB::table('risk_flags')
            ->where('document_id', $docId)
            ->where('rule_code', 'INV_LOW_CONFIDENCE')
            ->count();

        $this->assertEquals(1, $count, '重跑 evaluate 不应产生重复 flag');
    }
}
