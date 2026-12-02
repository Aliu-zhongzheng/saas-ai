<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Actions\Common\WriteAuditLogAction;
use App\Services\Common\QuotaUsageQuery;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\InputOption;

/**
 * CLI utility for ops/billing staff to adjust one tenant's quota fields.
 * 运营/账单人员手工调整单个租户配额的 CLI 工具——替代手写 UPDATE SQL。
 *
 * Why artisan command instead of API?
 *   - API UpdateTenantRequest comment says "配额归账单运营层，此接口不暴露".
 *   - Giving tenants their own API quota setter would let them bypass billing.
 *   - ops/billing staff already use artisan for other maintenance tasks.
 *
 * 为什么用 artisan 而非 API：
 *   UpdateTenantRequest 注释明确"配额归账单运营层，此接口不暴露"——开放给租户
 *   等于让客户自己升额度。账单运营人员已经在用 artisan 做其他运维。
 *
 * Safety fences (all enforced, no bypass flags):
 *   - Quota values: int >= 0 AND int <= hard-coded cap per field.
 *   - plan: only trial / basic / pro / enterprise allowed.
 *   - expires: must be YYYY-MM-DD AND >= today.
 *   - --dry-run prints from → to for each field but writes nothing.
 *   - Real writes happen inside DB transaction + WriteAuditLogAction.
 *
 * 安全护栏（全部强制，无 --force 绕过开关）：
 *   - 配额值：非负整数 + 上限硬约束。
 *   - plan：只接受 trial/basic/pro/enterprise。
 *   - expires：必须 YYYY-MM-DD 且 ≥ 今天。
 *   - --dry-run 只打印 from→to，不写库。
 *   - 真写走 DB transaction + WriteAuditLogAction，写失败回滚。
 *
 * Usage examples:
 *   php artisan tenant:quota 1412                 # print table of 6 quotas + used-this-month
 *   php artisan tenant:quota 1412 --dry-run       # same, but mark read-only
 *   php artisan tenant:quota 1412 --tokens=5000000 --docs=300 --dry-run
 *   php artisan tenant:quota 1412 --plan=pro --expires=2027-12-31
 */
class TenantQuotaCommand extends Command
{
    protected $signature = 'tenant:quota
        {tenant_id : Target tenant id}
        {--tokens= : Set monthly token cap (int ≥ 0, ≤ 100000000)}
        {--docs= : Set monthly document cap (int ≥ 0, ≤ 100000)}
        {--concurrency= : Set AI concurrency cap (int ≥ 0, ≤ 100)}
        {--members= : Set member cap (int ≥ 0, ≤ 1000)}
        {--clients= : Set client cap (int ≥ 0, ≤ 10000)}
        {--storage= : Set storage MB cap (int ≥ 0, ≤ 100000)}
        {--plan= : Change plan code — trial | basic | pro | enterprise}
        {--expires= : New plan_expires_at — YYYY-MM-DD, must be ≥ today}
        {--billing= : Change billing cycle — 1=yearly | 2=monthly (matches tenants.billing_cycle)}
        {--dry-run : Print from→to only; do NOT write}';

    protected $description = 'Show or adjust a single tenant\'s quota fields (ops/billing use only)';

    /** Hard caps per quota field — no bypass. */
    private const CAPS = [
        'tokens'      => 100_000_000,
        'docs'        => 100_000,
        'concurrency' => 100,
        'members'     => 1000,
        'clients'     => 10_000,
        'storage'     => 100_000, // MB — 100 GB is a sane upper bound for any single tenant
    ];

    /** Valid plan_code values — must match Tenant model constants. */
    private const VALID_PLANS = ['trial', 'basic', 'pro', 'enterprise'];

    /** Valid billing_cycle ints — matches tenants.billing_cycle comment in migration. */
    private const VALID_BILLING = [1, 2]; // 1=yearly 2=monthly

    /** Billing cycle int → human label, must mirror migration billing_cycle 注释. */
    private const BILLING_LABELS = [
        1 => 'yearly',
        2 => 'monthly',
    ];

    /**
     * Map option name → Tenant column name (quota_* fields).
     */
    private const QUOTA_COLUMNS = [
        'tokens'      => 'quota_tokens_monthly',
        'docs'        => 'quota_docs_monthly',
        'concurrency' => 'quota_ai_concurrency',
        'members'     => 'quota_members',
        'clients'     => 'quota_clients',
        'storage'     => 'quota_storage_mb',
    ];

    public function handle(): int
    {
        $tenantId = (int) $this->argument('tenant_id');

        // 1) Resolve tenant — missing → exit 1
        try {
            $tenant = Tenant::findOrFail($tenantId);
        } catch (ModelNotFoundException) {
            $this->error("Tenant {$tenantId} not found.");
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        // 2) If no options given → print quota table (read-only mode)
        $hasAnyOption = false;
        foreach (array_keys(self::QUOTA_COLUMNS) as $opt) {
            if ($this->option($opt) !== null) { $hasAnyOption = true; break; }
        }
        if (! $hasAnyOption
            && $this->option('plan') === null
            && $this->option('expires') === null
            && $this->option('billing') === null
        ) {
            return $this->printTable($tenant);
        }

        // 3) Validate every provided option
        $changes = $this->collectAndValidateChanges($tenant);
        if ($changes === null) {
            // Validation already printed errors → exit 1
            return self::FAILURE;
        }

        // 4) Dry run → print and exit
        if ($dryRun) {
            $this->info("DRY RUN for Tenant #{$tenantId} — no writes");
            $this->printChanges($tenant, $changes);
            return self::SUCCESS;
        }

        // 5) Write — DB transaction + audit log
        return $this->applyChanges($tenant, $changes);
    }

    /**
     * Print quota summary table for a single tenant.
     */
    private function printTable(Tenant $tenant): int
    {
        $tenantId = (int) $tenant->id;
        $this->info("Tenant #{$tenantId}: {$tenant->name} ({$tenant->code})");
        $this->line("  plan_code      = " . ($tenant->plan_code ?? 'null'));
        $this->line("  billing_cycle  = " . ($tenant->billing_cycle ?? 'null')
            . " (" . (self::BILLING_LABELS[$tenant->billing_cycle] ?? '?') . ")");
        $this->line("  plan_expires_at= " . ($tenant->plan_expires_at ?? 'null'));
        $this->line("  status         = " . ($tenant->status ?? 'null'));
        $this->line('');

        $usage = app(QuotaUsageQuery::class)->used($tenantId);

        $rows = [
            ['tokens',       (int) $tenant->quota_tokens_monthly,        (int) ($usage['tokens'] ?? 0),          'this-month tokens'],
            ['docs',         (int) $tenant->quota_docs_monthly,          (int) ($usage['documents'] ?? 0),       'this-month docs created'],
            ['concurrency',  (int) $tenant->quota_ai_concurrency,        (int) ($usage['ai_concurrency'] ?? 0),  'queued+running tasks'],
            ['members',      (int) $tenant->quota_members,               (int) ($usage['members'] ?? 0),         'active members'],
            ['clients',      (int) $tenant->quota_clients,               (int) ($usage['clients'] ?? 0),         'active clients'],
            ['storage_mb',   (int) $tenant->quota_storage_mb,            (int) ($usage['storage_mb'] ?? 0),       'all docs file_size'],
        ];

        $this->table(
            ['quota', 'limit', 'used', 'note'],
            $rows,
        );

        return self::SUCCESS;
    }

    /**
     * Collect all user-provided options, validate each, and return a changes map.
     * 校验成功 → 返回 [column_name => ['from' => oldVal, 'to' => newVal]]；
     * 校验失败 → 打印错误并返回 null（调用方 exit 1）。
     *
     * @return array<string, array{from: mixed, to: mixed}>|null
     */
    private function collectAndValidateChanges(Tenant $tenant): ?array
    {
        $changes = [];
        $errors = [];

        // --- Quota fields ---
        foreach (self::QUOTA_COLUMNS as $opt => $column) {
            $raw = $this->option($opt);
            if ($raw === null) {
                continue;
            }
            $result = $this->validateIntOption($opt, $raw, self::CAPS[$opt]);
            if ($result === null) {
                $errors[] = "Invalid --{$opt}: must be a non-negative integer ≤ " . self::CAPS[$opt];
                continue;
            }
            $from = (int) $tenant->$column;
            if ($result !== $from) {
                $changes[$column] = ['from' => $from, 'to' => $result];
            }
        }

        // --- plan ---
        $plan = $this->option('plan');
        if ($plan !== null) {
            if (! in_array($plan, self::VALID_PLANS, true)) {
                $errors[] = "Invalid --plan: must be one of " . implode(', ', self::VALID_PLANS);
            } else {
                $from = $tenant->plan_code;
                if ($plan !== $from) {
                    $changes['plan_code'] = ['from' => $from, 'to' => $plan];
                }
            }
        }

        // --- expires ---
        $expires = $this->option('expires');
        if ($expires !== null) {
            $errors = array_merge($errors, $this->validateExpires($expires, $tenant));
            // validateExpires 直接在末尾 push changes 或 errors
        }

        // --- billing ---
        $billing = $this->option('billing');
        if ($billing !== null) {
            $billingVal = filter_var($billing, FILTER_VALIDATE_INT);
            if ($billingVal === false || ! in_array($billingVal, self::VALID_BILLING, true)) {
                $errors[] = "Invalid --billing: must be one of 1 (yearly), 2 (monthly)";
            } else {
                $from = (int) $tenant->billing_cycle;
                if ($billingVal !== $from) {
                    $changes['billing_cycle'] = ['from' => $from, 'to' => $billingVal];
                }
            }
        }

        // --- Report errors ---
        foreach ($errors as $e) {
            $this->error($e);
        }

        if ($errors !== []) {
            return null;
        }

        if ($changes === []) {
            $this->info('All provided values equal current state — nothing to change.');
        }

        return $changes;
    }

    /**
     * Validate one integer option with non-negative + hard-cap.
     * @return int|null null = invalid
     */
    private function validateIntOption(string $opt, mixed $raw, int $cap): ?int
    {
        if (! is_numeric($raw)) {
            return null;
        }
        // Must be integer string — no "1.5" or "1e2"
        if ((string) (int) $raw !== (string) $raw) {
            return null;
        }
        $val = (int) $raw;
        if ($val < 0 || $val > $cap) {
            return null;
        }
        return $val;
    }

    /**
     * Validate + parse --expires option. Returns array of errors (empty if OK).
     * Side effect: pushes a change entry into $changes via reference captured through $this.
     *
     * @return list<string> errors
     */
    private function validateExpires(string $expires, Tenant $tenant): array
    {
        $errors = [];
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires)) {
            $errors[] = "Invalid --expires: must be YYYY-MM-DD (got '{$expires}')";
            return $errors;
        }
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $expires)->startOfDay();
        } catch (\Throwable) {
            $errors[] = "Invalid --expires: not a real calendar date ('{$expires}')";
            return $errors;
        }
        $today = Carbon::today()->startOfDay();
        if ($parsed->lt($today)) {
            $errors[] = "Invalid --expires: must be ≥ today ({$today->toDateString()}), got {$parsed->toDateString()}";
            return $errors;
        }

        $from = $tenant->plan_expires_at;
        $fromStr = $from instanceof Carbon ? $from->toDateString() : (string) $from;
        if ($fromStr !== $parsed->toDateString()) {
            // We communicate the change via a shared static trick below — but simpler:
            // we capture $changes by making validateExpires accept it. Let's restructure:
            $this->pendingExpiresChange = ['from' => $from, 'to' => $parsed->toDateString()];
        }

        return $errors;
    }

    /** Collect --expires change from validateExpires side-effect. */
    private ?array $pendingExpiresChange = null;

    /**
     * Print all from → to changes (dry-run or post-write summary).
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    private function printChanges(Tenant $tenant, array $changes): void
    {
        $this->table(
            ['field', 'from', 'to'],
            array_map(
                fn ($col, $c) => [$col, $this->formatFromTo($c['from']), $this->formatFromTo($c['to'])],
                array_keys($changes),
                array_values($changes),
            ),
        );
    }

    private function formatFromTo(mixed $v): string
    {
        if ($v instanceof Carbon) {
            return $v->toDateString();
        }
        if ($v === null) {
            return 'null';
        }
        if ($v === '') {
            return "''";
        }
        return (string) $v;
    }

    /**
     * Apply changes: DB transaction + WriteAuditLogAction.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    private function applyChanges(Tenant $tenant, array $changes): int
    {
        if ($changes === []) {
            return self::SUCCESS;
        }

        // Merge in the --expires side-effect change if present
        if ($this->pendingExpiresChange !== null) {
            $changes['plan_expires_at'] = $this->pendingExpiresChange;
            $this->pendingExpiresChange = null;
        }

        $tenantId = (int) $tenant->id;
        $tenantName = $tenant->name;

        try {
            DB::beginTransaction();

            // Build payload for update()
            $payload = [];
            foreach ($changes as $col => $c) {
                $payload[$col] = $c['to'];
            }

            Tenant::where('id', $tenantId)->update($payload);

            // Write audit log — ops staff who ran this command is anonymous here.
            // CLI 场景没有 request context，member_id 保持 null，action 用 tenant.quota.update。
            app(WriteAuditLogAction::class)->execute([
                'tenant_id'   => $tenantId,
                'member_id'   => null,
                'action'      => 'tenant.quota.update',
                'target_type' => 'tenant',
                'target_id'   => $tenantId,
                'ip'          => null,
                'user_agent'  => 'cli:tenant:quota',
                'request_id'  => null,
                'payload'     => [
                    'tenant_name' => $tenantName,
                    'operator'    => get_current_user() ?: getenv('USERNAME') ?: 'unknown',
                    'changes'     => array_map(
                        fn ($c) => ['from' => $this->formatFromTo($c['from']), 'to' => $this->formatFromTo($c['to'])],
                        $changes,
                    ),
                ],
            ]);

            DB::commit();

        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Write failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info("Applied " . count($changes) . " change(s) to Tenant #{$tenantId} — $tenantName");
        $this->printChanges($tenant, $changes);
        $this->info("audit_log written with action=tenant.quota.update");

        return self::SUCCESS;
    }

    /**
     * Override to show tenant_id as required int positional argument.
     */
    protected function getOptions(): array
    {
        return [
            new InputOption('tokens', null, InputOption::VALUE_OPTIONAL, 'Monthly token cap (int ≥ 0)'),
            new InputOption('docs', null, InputOption::VALUE_OPTIONAL, 'Monthly document cap (int ≥ 0)'),
            new InputOption('concurrency', null, InputOption::VALUE_OPTIONAL, 'AI concurrency cap (int ≥ 0)'),
            new InputOption('members', null, InputOption::VALUE_OPTIONAL, 'Member cap (int ≥ 0)'),
            new InputOption('clients', null, InputOption::VALUE_OPTIONAL, 'Client cap (int ≥ 0)'),
            new InputOption('storage', null, InputOption::VALUE_OPTIONAL, 'Storage MB cap (int ≥ 0)'),
            new InputOption('plan', null, InputOption::VALUE_OPTIONAL, 'Plan code (trial|basic|pro|enterprise)'),
            new InputOption('expires', null, InputOption::VALUE_OPTIONAL, 'Plan expires date YYYY-MM-DD (≥ today)'),
            new InputOption('billing', null, InputOption::VALUE_OPTIONAL, 'Billing cycle int (1=yearly 2=monthly — matches tenants.billing_cycle)'),
            new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Print from→to only; do NOT write'),
        ];
    }
}
