<?php

namespace Tests\Feature;

use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use App\Services\Actions\Document\RecomputeDocumentRiskAction;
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

        $count = DB::table('risk_flags')
            ->where('document_id', $docId)
            ->where('rule_code', 'INV_LOW_CONFIDENCE')
            ->count();

        $this->assertEquals(1, $count, '重跑 evaluate 不应产生重复 flag');
    }

    // ────────────────────────────────────────────────────────────
    // Case 7: risk_level 应排除 confidence 类 flag —— 只有一条 INV_LOW_CONFIDENCE(sev=2)
    // ────────────────────────────────────────────────────────────

    public function testConfidenceFlagAloneDoesNotRaiseRiskLevel(): void
    {
        $docId = $this->makeDocument(0.85, 'conf-only');

        // 手动插一条 INV_LOW_CONFIDENCE flag（category='confidence', severity=2, source=1, status=1）
        DB::table('risk_flags')->insert([
            'tenant_id'       => $this->tenantId,
            'document_id'     => $docId,
            'client_id'       => $this->clientId,
            'rule_id'         => $this->ruleId,
            'rule_code'       => 'INV_LOW_CONFIDENCE',
            'severity'        => 2,
            'source'          => 1,
            'matched_field'   => 'ocr_confidence',
            'matched_content' => '0.85 < 0.90',
            'status'          => 1,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        app(RecomputeDocumentRiskAction::class)->execute($docId);

        $doc = DB::table('documents')->where('id', $docId)->first();
        $this->assertEquals(0, (int) $doc->risk_level,
            '仅 confidence flag 不应抬升 risk_level（是模型没看清，不是票有问题）');
        $this->assertEquals(1, (int) $doc->risk_flag_count,
            'risk_flag_count 仍应计入 confidence flag');
    }

    // ────────────────────────────────────────────────────────────
    // Case 8: confidence + amount 并存 —— risk_level 只取票据类最大值
    // ────────────────────────────────────────────────────────────

    public function testConfidencePlusAmountFlagTakesOnlyAmountSeverity(): void
    {
        $docId = $this->makeDocument(0.85, 'conf-plus-amount');

        // 先种 INV_AMOUNT_NEGATIVE 规则（若 RiskRuleSeeder 已种则这条 insert 会失败，保险起见）
        $amountRule = DB::table('risk_rules')->where('code', 'INV_AMOUNT_NEGATIVE')->first();
        if (! $amountRule) {
            $amountRuleId = DB::table('risk_rules')->insertGetId([
                'tenant_id'     => null,
                'code'          => 'INV_AMOUNT_NEGATIVE',
                'name'          => '金额为负',
                'category'      => 'amount',
                'scope'         => 1,
                'match_type'    => 4,
                'match_value'   => json_encode(['op' => '<', 'value' => 0]),
                'severity'      => 3,
                'action'        => 1,
                'is_enabled'    => true,
                'priority'      => 10,
                'source'        => 1,
                'version'       => 'v1',
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        } else {
            $amountRuleId = (int) $amountRule->id;
        }

        DB::table('risk_flags')->insert([
            [
                'tenant_id'       => $this->tenantId,
                'document_id'     => $docId,
                'client_id'       => $this->clientId,
                'rule_id'         => $this->ruleId,  // INV_LOW_CONFIDENCE
                'rule_code'       => 'INV_LOW_CONFIDENCE',
                'severity'        => 2,
                'source'          => 1,
                'matched_field'   => 'ocr_confidence',
                'matched_content' => '0.85 < 0.90',
                'status'          => 1,
                'created_at'      => now(),
                'updated_at'      => now(),
            ],
            [
                'tenant_id'       => $this->tenantId,
                'document_id'     => $docId,
                'client_id'       => $this->clientId,
                'rule_id'         => $amountRuleId,
                'rule_code'       => 'INV_AMOUNT_NEGATIVE',
                'severity'        => 3,
                'source'          => 1,
                'matched_field'   => 'amount',
                'matched_content' => '-100.00',
                'status'          => 1,
                'created_at'      => now(),
                'updated_at'      => now(),
            ],
        ]);

        app(RecomputeDocumentRiskAction::class)->execute($docId);

        $doc = DB::table('documents')->where('id', $docId)->first();
        $this->assertEquals(3, (int) $doc->risk_level,
            'confidence(2) + amount(3) 并存时 risk_level 应取票据类最大 3');
        $this->assertEquals(2, (int) $doc->risk_flag_count,
            'risk_flag_count 应统计全部未忽略 flag');
    }

    // ────────────────────────────────────────────────────────────
    // Case 9: confidence flag 被忽略（status=3） —— 两条口径都不计入
    // ────────────────────────────────────────────────────────────

    public function testIgnoredConfidenceFlagCountsNothing(): void
    {
        $docId = $this->makeDocument(0.85, 'conf-ignored');

        DB::table('risk_flags')->insert([
            'tenant_id'       => $this->tenantId,
            'document_id'     => $docId,
            'client_id'       => $this->clientId,
            'rule_id'         => $this->ruleId,
            'rule_code'       => 'INV_LOW_CONFIDENCE',
            'severity'        => 2,
            'source'          => 1,
            'matched_field'   => 'ocr_confidence',
            'matched_content' => '0.85 < 0.90',
            'status'          => 3,  // STATUS_IGNORED
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        app(RecomputeDocumentRiskAction::class)->execute($docId);

        $doc = DB::table('documents')->where('id', $docId)->first();
        $this->assertEquals(0, (int) $doc->risk_level);
        $this->assertEquals(0, (int) $doc->risk_flag_count,
            'status=3（忽略）的 flag 不应计入 count');
    }

    // ────────────────────────────────────────────────────────────
    // Case 10: 历史 flag —— rule_code 在 risk_rules 里查不到（规则退役）
    //          子查询应保守处理：查不到 category 就按票据类算，不能被误排除
    // ────────────────────────────────────────────────────────────

    public function testHistoricalFlagWithMissingRuleIsConservativelyIncluded(): void
    {
        $docId = $this->makeDocument(0.95, 'historical-flag');

        // 插入一个 rule_code='OLD_RETIRED_RULE'（risk_rules 里根本没这条）的 flag
        DB::table('risk_flags')->insert([
            'tenant_id'       => $this->tenantId,
            'document_id'     => $docId,
            'client_id'       => $this->clientId,
            'rule_id'         => null,
            'rule_code'       => 'OLD_RETIRED_RULE',
            'severity'        => 3,
            'source'          => 1,
            'matched_field'   => 'counterparty',
            'matched_content' => '历史命中',
            'status'          => 1,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        app(RecomputeDocumentRiskAction::class)->execute($docId);

        $doc = DB::table('documents')->where('id', $docId)->first();
        $this->assertEquals(3, (int) $doc->risk_level,
            '规则已退役但 flag 仍在时，risk_level 应保守取其 severity=3，不能被 confidence 子查询误排除');
        $this->assertEquals(1, (int) $doc->risk_flag_count);
    }
}
