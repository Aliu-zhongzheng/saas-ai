<?php

namespace Tests\Unit;

use App\Services\Ai\EvidenceGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * EvidenceGate — 只采集不判定。8 条覆盖字段级证据验证的核心分支。
 */
#[CoversClass(EvidenceGate::class)]
final class EvidenceGateTest extends TestCase
{
    private EvidenceGate $gate;

    protected function setUp(): void
    {
        $this->gate = new EvidenceGate();
    }

    // ────────────────────────────────────────────────────────────
    // Case 1: evidence=[], amount=50 → no_evidence、coverage=0
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function noEvidenceReturnsNoEvidenceStatus(): void
    {
        $result = $this->gate->evaluate(['amount' => 50, 'evidence' => []]);

        $this->assertSame('no_evidence', $result['status']);
        $this->assertSame(0.0, $result['coverage']);
        $this->assertSame('no_evidence', $result['amount_verdict']);
        $this->assertContains('amount', $result['missing_evidence']);
    }

    // ────────────────────────────────────────────────────────────
    // Case 2: evidence 有 key 但不是 tracked field → invalid_evidence
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function evidenceWithUntrackedKeysOnlyIsInvalid(): void
    {
        $result = $this->gate->evaluate([
            'amount'   => 50,
            'evidence' => ['foo' => 'bar'],
        ]);

        $this->assertSame('invalid_evidence', $result['status']);
        $this->assertSame([], $result['evidence_fields']);
    }

    // ────────────────────────────────────────────────────────────
    // Case 3: amount=50，片段 "价税合计(小写) ¥50.00" → hit
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function amountHitWithYenSymbolAndDecimal(): void
    {
        $result = $this->gate->evaluate([
            'amount'   => 50,
            'evidence' => ['amount' => '价税合计(小写) ¥50.00'],
        ]);

        $this->assertSame('hit', $result['amount_verdict']);
        $this->assertSame([], $result['mismatches']);
        $this->assertSame(1.0, $result['coverage']);
    }

    // ────────────────────────────────────────────────────────────
    // Case 4: amount=50，片段 "价税合计 ¥500.00" → miss（关键测试：str_contains 会把 50 匹配进 500）
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function amountMissedWhenSnippetContains500Not50(): void
    {
        $result = $this->gate->evaluate([
            'amount'   => 50,
            'evidence' => ['amount' => '价税合计 ¥500.00'],
        ]);

        $this->assertContains('amount', $result['mismatches']);
        $this->assertSame('miss', $result['amount_verdict']);
    }

    // ────────────────────────────────────────────────────────────
    // Case 5: total_with_tax=1234.56，片段 "￥1,234.56元" → 千分位逗号要处理掉
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function numericWithThousandsSeparatorStillMatches(): void
    {
        $result = $this->gate->evaluate([
            'total_with_tax' => 1234.56,
            'evidence'       => ['total_with_tax' => '￥1,234.56元'],
        ]);

        $this->assertSame([], $result['mismatches']);
        $this->assertSame(1.0, $result['coverage']);
    }

    // ────────────────────────────────────────────────────────────
    // Case 6: invoice_date=2026-12-09，片段 "开票日期：2026年12月09日" → 日期格式差异
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function chineseDateFormatMatchesYmd(): void
    {
        $result = $this->gate->evaluate([
            'invoice_date' => '2026-12-09',
            'evidence'     => ['invoice_date' => '开票日期：2026年12月09日'],
        ]);

        $this->assertSame([], $result['mismatches']);
        $this->assertSame(1.0, $result['coverage']);
    }

    // ────────────────────────────────────────────────────────────
    // Case 7: amount 片段 >40 字，overlong_fields 含 amount，但 amount_verdict 仍 hit
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function overlongSnippetIsFlaggedButStillVerdictHit(): void
    {
        // 构造一个长度 >40 字符的片段
        $overlongSnippet = '金额合计' . str_repeat('0', 40) . ' ¥50.00';
        $this->assertGreaterThan(40, mb_strlen($overlongSnippet), 'precondition: snippet must be >40 chars');

        $result = $this->gate->evaluate([
            'amount'   => 50,
            'evidence' => ['amount' => $overlongSnippet],
        ]);

        $this->assertContains('amount', $result['overlong_fields']);
        $this->assertSame('hit', $result['amount_verdict'], 'overlong 不影响 verdict，只要数值能对上');
    }

    // ────────────────────────────────────────────────────────────
    // Case 8: 只有 evidence=>[]，total=0，coverage=0.0，不除零报错
    // ────────────────────────────────────────────────────────────

    #[Test]
    public function emptyPayloadDoesNotDivideByZero(): void
    {
        $result = $this->gate->evaluate(['evidence' => []]);

        $this->assertSame(0, $result['total']);
        $this->assertSame(0.0, $result['coverage']);
        $this->assertSame('no_evidence', $result['status']);
        $this->assertSame('no_value', $result['amount_verdict']);
    }
}
