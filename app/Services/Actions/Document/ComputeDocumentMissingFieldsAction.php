<?php

namespace App\Services\Actions\Document;

use Illuminate\Support\Facades\DB;

/**
 * Computes documents.missing_fields — fields the parser could not read.
 * 计算单据的缺失字段清单，写 documents.missing_fields。
 *
 * Design rules:
 *   - missing != risky. This Action never touches risk_flags / risk_level.
 *   - tax_rate is skipped when tax_amount is exactly 0: a tax-exempt invoice
 *     simply has no rate on its face, and counting it as "missing" is the very
 *     false positive this refactor removes.
 *   - Pure read + one write. No AI calls, no usage_records.
 */
final class ComputeDocumentMissingFieldsAction
{
    /** Required for bookkeeping — always treated as blocking when absent. */
    private const REQUIRED_FIELDS = ['amount', 'invoice_date'];

    /**
     * @return list<string> machine keys written to documents.missing_fields
     */
    public function execute(int $documentId): array
    {
        $doc = DB::table('documents')->where('id', $documentId)->first();

        if (! $doc) {
            return [];
        }

        $missing = [];

        foreach (self::REQUIRED_FIELDS as $field) {
            if ($this->isBlank($doc->{$field} ?? null)) {
                $missing[] = $field;
            }
        }

        // Tax rate: absent on tax-exempt invoices by design, so only report it
        // when the invoice actually carries a non-zero tax amount.
        $taxAmount = $doc->tax_amount ?? null;
        $rateIsBlank = $this->isBlank($doc->tax_rate ?? null);
        $isTaxExempt = ! $this->isBlank($taxAmount) && (float) $taxAmount === 0.0;

        if ($rateIsBlank && ! $isTaxExempt) {
            $missing[] = 'tax_rate';
        }

        DB::table('documents')
            ->where('id', $documentId)
            ->update([
                'missing_fields' => $missing === [] ? null : json_encode($missing, JSON_UNESCAPED_UNICODE),
                'updated_at'     => now(),
            ]);

        return $missing;
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
