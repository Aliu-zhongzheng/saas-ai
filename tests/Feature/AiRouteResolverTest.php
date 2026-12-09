<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\Ai\AiRouteResolver;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Support\ErrorCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase as BaseTestCase;

/**
 * AiRouteResolver 单元测试。
 * 全项目唯一 provider/model 解析出口——覆盖 3 种通道 × 异常场景。
 */
final class AiRouteResolverTest extends BaseTestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> 备份原始 config——tearDown 恢复。 */
    private array $original = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = [
            'domestic_routes' => config('ai.channels.domestic.routes'),
        ];
    }

    protected function tearDown(): void
    {
        config()->set('ai.channels.domestic.routes', $this->original['domestic_routes']);

        parent::tearDown();
    }

    private function insertTenantWithChannel(string $channel): int
    {
        DB::table('tenants')->insert([
            'code'            => 'TROUTE-AIR-' . uniqid(),
            'name'            => 'AiRouteResolver Test Tenant',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'ai_channel'      => $channel,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return (int) DB::getPdo()->lastInsertId();
    }

    private function resolver(): AiRouteResolver
    {
        return app(AiRouteResolver::class);
    }

    // ────────────────────────────────────────────────────────────────
    //  a. domestic + ocr_extract → aliyun / qwen3.5-ocr（routes 命中）
    // ────────────────────────────────────────────────────────────────

    public function testDomesticOcrExtractRoutesToAliyun(): void
    {
        $tenantId = $this->insertTenantWithChannel('domestic');

        $result = $this->resolver()->resolve($tenantId, 'ocr_extract');

        $this->assertSame('aliyun', $result['provider']);
        $this->assertSame('qwen3.5-ocr', $result['model']);
    }

    // ────────────────────────────────────────────────────────────────
    //  b. domestic + voucher_summary → deepseek / deepseek-flash（回落）
    // ────────────────────────────────────────────────────────────────

    public function testDomesticVoucherSummaryFallsBackToDeepseek(): void
    {
        $tenantId = $this->insertTenantWithChannel('domestic');

        $result = $this->resolver()->resolve($tenantId, 'voucher_summary');

        // provider 回落 channel 默认值（deepseek），model 回落 task_map（deepseek-flash）
        $this->assertSame('deepseek', $result['provider']);
        $this->assertSame('deepseek-flash', $result['model']);
    }

    // ────────────────────────────────────────────────────────────────
    //  c. standard + ocr_extract → deepseek / deepseek-flash（无 routes）
    // ────────────────────────────────────────────────────────────────

    public function testStandardOcrExtractFallsBackToDeepseek(): void
    {
        $tenantId = $this->insertTenantWithChannel('standard');

        $result = $this->resolver()->resolve($tenantId, 'ocr_extract');

        $this->assertSame('deepseek', $result['provider']);
        $this->assertSame('deepseek-flash', $result['model']);
    }

    // ────────────────────────────────────────────────────────────────
    //  d. airgapped + ocr_extract → deepseek / deepseek-flash，
    //     且 allow_model_risk 仍为 false（路由解析不影响通道策略）
    // ────────────────────────────────────────────────────────────────

    public function testAirgappedOcrExtractAndAllowModelRiskStillFalse(): void
    {
        $tenantId = $this->insertTenantWithChannel('airgapped');

        $result = $this->resolver()->resolve($tenantId, 'ocr_extract');

        $this->assertSame('deepseek', $result['provider']);
        $this->assertSame('deepseek-flash', $result['model']);

        // 额外验证通道策略——TenantChannelResolver 应该让 allow_model_risk=false
        $channelCfg = app(\App\Services\Ai\TenantChannelResolver::class)->resolve($tenantId);
        $this->assertFalse((bool) $channelCfg['allow_model_risk'], 'airgapped 的 allow_model_risk 必须保持 false');
        $this->assertSame('airgapped', $channelCfg['channel']);
    }

    // ────────────────────────────────────────────────────────────────
    //  e. routes 只给 provider 不给 model → 抛 AI_CONFIG_MISSING
    // ────────────────────────────────────────────────────────────────

    public function testPartialRouteEntryThrowsAiConfigMissing(): void
    {
        $tenantId = $this->insertTenantWithChannel('domestic');

        // 临时把 routes 改成残缺条目（只给 provider，不给 model）
        config()->set('ai.channels.domestic.routes', [
            'ocr_extract' => ['provider' => 'aliyun'], // 缺 model
        ]);

        $this->expectException(AiProviderException::class);
        $this->expectExceptionCode(ErrorCode::AI_CONFIG_MISSING);

        $this->resolver()->resolve($tenantId, 'ocr_extract');
    }

    // ────────────────────────────────────────────────────────────────
    //  f. type 不存在于 task_map → 抛 AI_CONFIG_MISSING
    // ────────────────────────────────────────────────────────────────

    public function testUnknownTypeThrowsAiConfigMissing(): void
    {
        $tenantId = $this->insertTenantWithChannel('standard');

        $this->expectException(AiProviderException::class);
        $this->expectExceptionCode(ErrorCode::AI_CONFIG_MISSING);

        $this->resolver()->resolve($tenantId, 'nonexistent_type_xyz');
    }
}
