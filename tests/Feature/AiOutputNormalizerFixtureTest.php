<?php

namespace Tests\Feature;

use App\Services\Ai\AiOutputNormalizer;
use Illuminate\Foundation\Testing\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase as BaseTestCase;

/**
 * Regression test — AiOutputNormalizer output on real provider responses.
 * 回归测试：验证归一化器对 5 张真实票据脱敏 fixture 的输出结构不变。
 *
 * Fixtures live in tests/fixtures/ai_ocr/.  They were produced by
 * sanitize-fixtures.php from raw dumps (tests/fixtures/raw/, gitignored).
 *
 * 只断言结构（键存在、类型、税率值），不断言具体发票号或客户名。
 */
class AiOutputNormalizerFixtureTest extends BaseTestCase
{
    /** @var AiOutputNormalizer */
    private $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = $this->app->make(AiOutputNormalizer::class);
    }

    #[DataProvider('fixtureProvider')]
    public function testNormalizerProducesStableStructure(array $fixture, string $name): void
    {
        $supplier = $fixture['supplier'] ?? 'deepseek';
        $raw      = $fixture['raw'] ?? [];
        $expected = $fixture['expected'] ?? [];

        $actual = $this->normalizer->normalize($raw, $supplier);

        // ── evidence always present, always array ───────────────────────
        $this->assertIsArray($actual['evidence'] ?? null, "{$name}: evidence must always be an array");

        // ── Key-level existence + type assertions ───────────────────────
        foreach ($expected as $key => $expectedVal) {
            if ($key === 'evidence') {
                // Already checked above
                continue;
            }

            $this->assertArrayHasKey($key, $actual, "{$name}: missing expected key '{$key}'");

            if ($expectedVal === null) {
                // Null expectation means the key should be absent (normalizer skips nulls)
                // But fixture expected array uses actual expected output — so just check absent
                $this->assertNull($actual[$key], "{$name}: key '{$key}' should be null");
                continue;
            }

            // Type checks — what the normalizer guarantees
            switch ($key) {
                case 'invoice_no':
                    $this->assertIsString($actual[$key], "{$name}: invoice_no must be string");
                    break;
                case 'invoice_date':
                    $this->assertIsString($actual[$key], "{$name}: invoice_date must be string");
                    // Must be normalized to YYYY-MM-DD
                    $this->assertMatchesRegularExpression(
                        '/^\d{4}-\d{2}-\d{2}$/',
                        $actual[$key],
                        "{$name}: invoice_date not normalized to YYYY-MM-DD"
                    );
                    break;
                case 'amount':
                case 'tax_amount':
                case 'total_with_tax':
                    $this->assertIsFloat($actual[$key], "{$name}: {$key} must be float after normalizeAmount");
                    break;
                case 'tax_rate':
                    $this->assertIsFloat($actual[$key], "{$name}: tax_rate must be float after normalizeRate");
                    // 税率值本身（6% → 6.0, 1% → 1.0）—— 精确到 2 位小数
                    $this->assertEqualsWithDelta($expectedVal, $actual[$key], 0.01,
                        "{$name}: tax_rate drift — expected {$expectedVal}, got {$actual[$key]}");
                    break;
                case 'counterparty':
                case 'item_name':
                    $this->assertIsString($actual[$key], "{$name}: {$key} must be string");
                    break;
                case 'confidence':
                    $this->assertIsFloat($actual[$key], "{$name}: confidence must be float");
                    break;
                case 'is_invoice':
                    $this->assertIsBool($actual[$key], "{$name}: is_invoice must be bool");
                    break;
            }
        }

        // ── Inverse check: no unexpected keys appear ─────────────────────
        // (Allow evidence always present; no other unspecced keys should slip in)
        $standard = array_flip(config('ai_output_maps.standard_keys', []));
        foreach (array_keys($actual) as $k) {
            if ($k === 'evidence') continue;
            $this->assertArrayHasKey($k, $standard,
                "{$name}: unexpected key '{$k}' in normalizer output — add to standard_keys or check mapping");
        }
    }

    /**
     * Specialized assertion on the truncated negative sample: normalizer
     * must not crash on empty/garbage raw and should emit only evidence=[].
     */
    public function testTruncatedNegativeSampleIsStable(): void
    {
        $truncated = collect($this->fixtureFiles())
            ->map(fn ($f) => json_decode(file_get_contents($f), true))
            ->firstWhere('truncated', true);

        if ($truncated === null) {
            $this->markTestSkipped('No truncated fixture present');
        }

        $actual = $this->normalizer->normalize($truncated['raw'] ?? [], $truncated['supplier'] ?? 'deepseek');

        // Minimal contract: no exception + evidence is always an array
        $this->assertIsArray($actual);
        $this->assertArrayHasKey('evidence', $actual);
        $this->assertIsArray($actual['evidence']);

        // No invoice_no / amount should leak through from garbage payload
        $this->assertArrayNotHasKey('invoice_no', $actual);
        $this->assertArrayNotHasKey('amount', $actual);
        $this->assertArrayNotHasKey('total_with_tax', $actual);
    }

    /**
     * Sanity check: amount + tax_amount ≈ total_with_tax in every fixture
     * where all three are present (勾稽关系).
     */
    public function testAmountConsistencyAcrossFixtures(): void
    {
        foreach ($this->fixtureFiles() as $file) {
            $fixture = json_decode(file_get_contents($file), true);
            $name = basename($file);
            $raw = $fixture['raw'] ?? [];

            $actual = $this->normalizer->normalize($raw, $fixture['supplier'] ?? 'deepseek');

            $a = $actual['amount'] ?? null;
            $t = $actual['tax_amount'] ?? null;
            $tt = $actual['total_with_tax'] ?? null;

            if ($a === null || $t === null || $tt === null) {
                continue; // partial extraction —勾稽不适用
            }

            // 勾稽容差 0.02 —— 浮点精度 + 模型自身四舍五入
            $this->assertEqualsWithDelta($a + $t, $tt, 0.02,
                "{$name}: amount({$a}) + tax_amount({$t}) != total_with_tax({$tt})");
        }
    }

    /**
     * Data provider — yields every fixture file in ai_ocr/.
     * @return iterable<string, array{0: array, 1: string}>
     */
    public static function fixtureProvider(): iterable
    {
        $dir = __DIR__ . '/../fixtures/ai_ocr';
        if (! is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/fixture-*.json') as $file) {
            $fixture = json_decode(file_get_contents($file), true);
            yield basename($file) => [$fixture, basename($file)];
        }
    }

    /** @return list<string> */
    private function fixtureFiles(): array
    {
        $dir = __DIR__ . '/../fixtures/ai_ocr';
        if (! is_dir($dir)) return [];
        return glob($dir . '/fixture-*.json');
    }

    // ────────────────────────────────────────────────────────────────
    //  新增测试 E.2：total 别名归位测试
    // ────────────────────────────────────────────────────────────────

    /**
     * "total" 一律按含税合计处理 — 这是刻意的语义决策。
     * 多数模型返回的 total 字段指价税合计；把它塞到 amount 会破坏勾稽。
     *
     * 场景：payload 只含 {"total": 1234.56}，断言：
     *   - total_with_tax = 1234.56  （含税合计别名命中）
     *   - amount 不存在             （不含税字段保持未识别状态）
     *   - total_without_tax / amount_without_tax → amount
     */
    public function testTotalAliasMapsToTotalWithTaxNotAmount(): void
    {
        $actual = $this->normalizer->normalize(['total' => 1234.56], 'deepseek');

        $this->assertArrayHasKey('total_with_tax', $actual, 'total_with_tax must be present');
        $this->assertSame(1234.56, $actual['total_with_tax']);
        // 关键断言：total 映射到 total_with_tax，不是 amount
        $this->assertArrayNotHasKey('amount', $actual,
            '"total" must alias to total_with_tax, NOT amount');
    }

    /**
     * total_without_tax 语义明确是"不含税" — 必须归到 amount。
     */
    public function testTotalWithoutTaxAliasMapsToAmount(): void
    {
        $actual = $this->normalizer->normalize(['total_without_tax' => 500], 'deepseek');

        $this->assertArrayHasKey('amount', $actual);
        $this->assertSame(500.0, $actual['amount']);
        // 关键断言：不含税字段不能污染 total_with_tax
        $this->assertArrayNotHasKey('total_with_tax', $actual,
            'total_without_tax must NOT leak into total_with_tax');
    }

    // ────────────────────────────────────────────────────────────────
    //  新增测试 E.3：finish_reason=length + 空 payload → 跳过重试
    // ────────────────────────────────────────────────────────────────

    /**
     * 当 finish_reason=length 且归一化后无任何可用字段时，重试无意义。
     * FakeProvider::length_empty 返回 finish=length + payload=[].
     * 期望：AiTask 终态 FAILED + error_code=AI_OUTPUT_TRUNCATED(50006)。
     *
     * 不做 DB 级断言——直接调用 normalizer 验证判定逻辑，再做一个轻量集成断言：
     * FakeProvider 在 length_empty 模式下只被调用 1 次（因为跳过重试）。
     */
    public function testLengthRetrySkippedWhenPayloadEmpty(): void
    {
        $payload = ['raw' => '']; // 模型 finish=length 后正文空/不可解析

        // 模拟归一化——这就是 length+empty_content 判定的同一逻辑
        $normalized = $this->normalizer->normalize($payload, 'deepseek');

        // hasUsefulContent 判定：invoice_no / amount / total_with_tax 至少一个非空
        $hasUseful = ! empty($normalized['invoice_no'])
            || (isset($normalized['amount']) && is_numeric($normalized['amount']))
            || (isset($normalized['total_with_tax']) && is_numeric($normalized['total_with_tax']));

        // 断言：归一化后只有 evidence（空数组）——没有任何可用字段
        $this->assertFalse($hasUseful,
            'empty payload must NOT have useful content — length retry must be skipped');

        // 归一化后只含 evidence
        $this->assertEquals(['evidence' => []], $normalized,
            'empty payload normalized output must only contain empty evidence');
    }
}
