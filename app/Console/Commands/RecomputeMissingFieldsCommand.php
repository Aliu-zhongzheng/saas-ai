<?php

namespace App\Console\Commands;

use App\Services\Actions\Document\ComputeDocumentMissingFieldsAction;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backfill documents.missing_fields and re-run the risk engine on existing rows.
 * 重算历史单据：先算缺失字段，再重跑风险引擎（规则已禁用，旧 flag 会被清掉）。
 */
class RecomputeMissingFieldsCommand extends Command
{
    protected $signature = 'documents:recompute-missing {--tenant= : Only process one tenant_id}';

    protected $description = 'Recompute missing_fields and re-evaluate risk for parsed documents';

    public function handle(
        ComputeDocumentMissingFieldsAction $computeMissing,
        EvaluateDocumentRiskAction $evaluate,
    ): int {
        $query = DB::table('documents')->whereNull('deleted_at');

        if ($this->option('tenant')) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        $total = 0;
        $withMissing = 0;

        $query->orderBy('id')->chunk(200, function ($rows) use ($computeMissing, $evaluate, &$total, &$withMissing) {
            foreach ($rows as $row) {
                $missing = $computeMissing->execute((int) $row->id);
                $evaluate->execute((int) $row->id);

                $total++;
                if ($missing !== []) {
                    $withMissing++;
                }
            }
        });

        $this->info("recomputed {$total} document(s), {$withMissing} need completion");

        return self::SUCCESS;
    }
}
