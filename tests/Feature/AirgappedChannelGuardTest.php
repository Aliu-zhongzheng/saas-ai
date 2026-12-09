<?php

namespace Tests\Feature;

use App\Services\Ai\ChannelGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase as BaseTestCase;

/**
 * ChannelGuard 核心逻辑 + SetTenantAiChannelCommand 集成测试。
 *
 * 场景覆盖：
 *   ① standard 通道 + 公网 base_url → checkAirgapped 返回 null（不受影响）
 *   ② 临时 airgapped 租户 + 公网 base_url → checkAirgapped 返回非空
 *   ③ 同上 base_url 改 http://127.0.0.1:8080 → 通过
 *   ④ 同上 base_url 用内网域名且未加白名单 → 判为公网（失败）
 *   ⑤ 同上且该域名在 config('ai.private_hosts') → 通过（**走 config 不走 env**）
 *   ⑥ 直接把租户置 airgapped 后跑 ai:channel:set → 命令拒绝 + DB 未变
 *   ⑦ checkForTenant 直调：airgapped + 配置缺失 → 非空（配置缺失也是失败）
 *   ⑧ checkForTenant 直调：airgapped + 内网域名在 config 白名单内 → null
 *   ⑨ checkForTenant 直调：standard + 配置缺失 → null（不误伤非 airgapped 通道）
 *
 * 约束：用 config()->set() 覆盖，跑完 restore，不改 .env，禁止 putenv。
 */
final class AirgappedChannelGuardTest extends BaseTestCase
{
    use RefreshDatabase;

    /** @var array<array-key, mixed> 备份原始配置——tearDown 恢复。 */
    private array $original = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = [
            'deepseek_base_url' => config('ai.providers.deepseek.base_url'),
            'private_hosts'     => config('ai.private_hosts'),
        ];
    }

    protected function tearDown(): void
    {
        config()->set('ai.providers.deepseek.base_url', $this->original['deepseek_base_url']);
        config()->set('ai.private_hosts', $this->original['private_hosts']);

        parent::tearDown();
    }

    // ────────────────────────────────────────────────────────────────
    //  Fixtures / helpers
    // ────────────────────────────────────────────────────────────────

    private function insertTenantWithChannel(string $channel): int
    {
        DB::table('tenants')->insert([
            'code'             => 'TGUARD-' . uniqid(),
            'name'             => 'Guard Test Tenant',
            'contact_name'     => 'Tester',
            'contact_phone'    => '13800000000',
            'plan_started_at'  => now()->toDateString(),
            'plan_expires_at'  => now()->addYear()->toDateString(),
            'ai_channel'       => $channel,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return (int) DB::getPdo()->lastInsertId();
    }

    // ────────────────────────────────────────────────────────────────
    //  Cases 1–5: checkAirgapped() + base_url 判定
    // ────────────────────────────────────────────────────────────────

    /**
     * Case 1: 只有 standard 通道租户 + 公网 base_url → checkAirgapped 返回 null（不受影响）。
     */
    public function testStandardTenantsAreUnaffectedByPublicBaseUrl(): void
    {
        $guard = new ChannelGuard();
        $this->assertNull(
            $guard->checkAirgapped(),
            'No airgapped tenant -> checkAirgapped must return null regardless of base_url'
        );
    }

    /**
     * Case 2: 有一个 airgapped 租户 + 公网 base_url → checkAirgapped 返回非空。
     */
    public function testAirgappedTenantWithPublicBaseUrlIsRejected(): void
    {
        $tenantId = $this->insertTenantWithChannel('airgapped');

        config()->set('ai.providers.deepseek.base_url', 'https://api.deepseek.com');

        $guard = new ChannelGuard();
        $reason = $guard->checkAirgapped();

        $this->assertNotNull($reason, 'checkAirgapped must fail when airgapped tenant resolves to public host');
        $this->assertStringContainsString('api.deepseek.com', $reason, 'failure text must mention the public host');
        $this->assertStringContainsString((string) $tenantId, $reason, 'failure text must mention the offending tenant id');
    }

    /**
     * Case 3: airgapped 租户 + base_url = http://127.0.0.1:8080 → 通过。
     */
    public function testAirgappedTenantWith127LocalhostIsAllowed(): void
    {
        $this->insertTenantWithChannel('airgapped');
        config()->set('ai.providers.deepseek.base_url', 'http://127.0.0.1:8080');

        $guard = new ChannelGuard();
        $this->assertNull($guard->checkAirgapped(), '127.0.0.1 base_url must pass');
    }

    #[DataProvider('privateIpProvider')]
    public function testAirgappedTenantWithAnyPrivateIpIsAllowed(string $url): void
    {
        $this->insertTenantWithChannel('airgapped');
        config()->set('ai.providers.deepseek.base_url', $url);

        $guard = new ChannelGuard();
        $this->assertNull($guard->checkAirgapped(), "{$url} must be recognized as private");
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function privateIpProvider(): iterable
    {
        yield 'loopback subnet'  => ['http://127.0.0.5:9999'];
        yield 'private A 10'     => ['http://10.0.0.1:8080'];
        yield 'private B 172.16' => ['http://172.16.5.4:8080'];
        yield 'private B 172.31' => ['http://172.31.255.255:8080'];
        yield 'private C 192.168' => ['http://192.168.1.1:8080'];
        yield 'localhost hostname' => ['http://localhost:8080'];
        yield 'IPv6 loopback'    => ['http://[::1]:8080'];
    }

    /**
     * Case 4: airgapped 租户 + base_url 是内网域名但未加白名单 → 判为公网（失败）。
     */
    public function testInternalDomainWithoutWhitelistIsTreatedAsPublic(): void
    {
        $this->insertTenantWithChannel('airgapped');
        config()->set('ai.providers.deepseek.base_url', 'http://llm.corp.local:8080');
        config()->set('ai.private_hosts', ''); // 显式清空，保证不受 .env 干扰

        $guard = new ChannelGuard();
        $reason = $guard->checkAirgapped();

        $this->assertNotNull($reason, 'Unwhitelisted internal domain must fail — DNS guessing is forbidden');
        $this->assertStringContainsString('llm.corp.local', $reason);
    }

    /**
     * Case 5: 同上 + 该域名在 config('ai.private_hosts') 白名单里 → 通过。
     */
    public function testWhitelistedInternalDomainIsAllowed(): void
    {
        $this->insertTenantWithChannel('airgapped');
        config()->set('ai.providers.deepseek.base_url', 'http://llm.corp.local:8080');
        config()->set('ai.private_hosts', 'llm.corp.local,other.internal');

        $guard = new ChannelGuard();
        $this->assertNull($guard->checkAirgapped(), 'Whitelisted internal domain must pass via config()');
    }

    /**
     * Case 5b: 白名单空格/重复/多域名格式容错——config 字符串解析逻辑。
     */
    public function testPrivateHostWhitelistParsingIsRobust(): void
    {
        $this->insertTenantWithChannel('airgapped');
        config()->set('ai.providers.deepseek.base_url', 'http://only-this-one.internal:8080');
        config()->set('ai.private_hosts', 'only-this-one.internal, only-this-one.internal ,  , ,another.local');

        $guard = new ChannelGuard();
        $this->assertNull($guard->checkAirgapped(), 'Whitelist parser must tolerate whitespace and duplicates');
    }

    // ────────────────────────────────────────────────────────────────
    //  checkForTenant 直调用例（ Cases 7–9：新增）
    // ────────────────────────────────────────────────────────────────

    /**
     * Case 7: airgapped + base_url 配置缺失 → checkForTenant 返回非空。
     * 这是 fail-open bug 的回归测试——配置缺失必须判为失败，不能放行。
     */
    public function testCheckForTenantFailsOnMissingBaseUrlConfig(): void
    {
        config()->set('ai.providers.deepseek.base_url', '');

        $guard = new ChannelGuard();
        $reason = $guard->checkForTenant(1499, 'airgapped');

        $this->assertNotNull($reason, 'checkForTenant must fail (not silently pass) when base_url is misconfigured');
        $this->assertStringContainsString('misconfigured', $reason);
    }

    /**
     * Case 8: airgapped + 内网域名在 config('ai.private_hosts') 白名单内 → checkForTenant 返回 null。
     * 硬证白名单走 config() 而不是 env()。
     */
    public function testCheckForTenantPassesWhitelistedInternalDomainViaConfig(): void
    {
        config()->set('ai.providers.deepseek.base_url', 'http://llm.corp.local:8080');
        config()->set('ai.private_hosts', 'llm.corp.local');

        $guard = new ChannelGuard();
        $this->assertNull(
            $guard->checkForTenant(1500, 'airgapped'),
            'Whitelisted internal domain must pass — config() must be consulted not env()'
        );
    }

    /**
     * Case 9: standard 通道 + base_url 配置缺失 → checkForTenant 返回 null。
     * 证明 guard 只拦 airgapped，不误伤其他通道。
     */
    public function testCheckForTenantDoesNotBlockStandardChannelEvenWithMissingConfig(): void
    {
        config()->set('ai.providers.deepseek.base_url', '');

        $guard = new ChannelGuard();

        // standard 通道——即使配置缺失也不拦，因为 guard 只管 airgapped
        $this->assertNull(
            $guard->checkForTenant(1501, 'standard'),
            'standard channel must never be blocked by the airgapped guard'
        );

        $this->assertNull(
            $guard->checkForTenant(1502, 'domestic'),
            'domestic channel must never be blocked by the airgapped guard'
        );
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 6: SetTenantAiChannelCommand 集成测试
    // ────────────────────────────────────────────────────────────────

    public function testAiChannelSetCommandRefusesAirgappedWhenBaseUrlIsPublic(): void
    {
        config()->set('ai.providers.deepseek.base_url', 'https://api.deepseek.com');

        DB::table('tenants')->insert([
            'id'              => 1412,
            'code'            => 'TGUARD-1412',
            'name'            => 'Guard Test Tenant #1412',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'ai_channel'      => 'standard',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $exitCode = $this->artisan('ai:channel:set', [
            'tenant'  => 1412,
            'channel' => 'airgapped',
        ])->assertFailed();

        $this->assertNotEquals(0, $exitCode);

        $dbChannel = DB::table('tenants')->where('id', 1412)->value('ai_channel');
        $this->assertEquals('standard', $dbChannel, 'tenants.ai_channel must NOT have been modified');

        $eventCount = DB::table('tenant_channel_events')->where('tenant_id', 1412)->count();
        $this->assertEquals(0, $eventCount, 'tenant_channel_events must be empty — no write occurred');
    }

    public function testAiChannelSetCommandAllowsAirgappedWhenBaseUrlIsPrivate(): void
    {
        config()->set('ai.providers.deepseek.base_url', 'http://192.168.1.100:8080');

        DB::table('tenants')->insert([
            'id'              => 1413,
            'code'            => 'TGUARD-1413',
            'name'            => 'Guard Test Tenant #1413',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'ai_channel'      => 'standard',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $this->artisan('ai:channel:set', [
            'tenant'  => 1413,
            'channel' => 'airgapped',
        ])->assertSuccessful();

        $dbChannel = DB::table('tenants')->where('id', 1413)->value('ai_channel');
        $this->assertEquals('airgapped', $dbChannel);

        $eventCount = DB::table('tenant_channel_events')->where('tenant_id', 1413)->count();
        $this->assertEquals(1, $eventCount);
    }
}
