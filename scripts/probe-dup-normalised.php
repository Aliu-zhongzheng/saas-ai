<?php
/**
 * Probe: does the new format gate actually protect duplicate detection
 * when the same invoice number arrives in two different string shapes?
 *
 * The gate normalises (strips whitespace, folds full-width digits) before
 * deciding "this number is reliable enough to compare". But the duplicate
 * query still uses the RAW string. So a valid 20-digit number typed with
 * spaces will pass the gate and then fail to match its unspaced twin.
 *
 * Expectation if the hole exists: D_B does NOT get INV_DUP_INVOICE.
 *
 * Usage: php scripts/probe-dup-normalised.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Client;
use App\Models\Document;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use Illuminate\Support\Facades\DB;

function seedTenantMemberClient(): array {
    $tenantId = (int) DB::table('tenants')->insertGetId([
        'code'            => 'TPRB' . substr(strtoupper(bin2hex(random_bytes(4))), 0, 6),
        'name'            => 'Dup Probe Tenant',
        'contact_name'    => 'Probe',
        'contact_phone'   => '13800000001',
        'status'          => 1,
        'plan_code'       => 'trial',
        'plan_started_at' => now()->toDateString(),
        'plan_expires_at' => now()->addDays(14)->toDateString(),
        'created_at'      => now(),
        'updated_at'      => now(),
    ]);
    $userId = (int) DB::table('users')->insertGetId([
        'phone'      => '138' . str_pad(random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'password'   => bcrypt('testpass123'),
        'name'       => 'Probe Owner',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $memberId = (int) DB::table('tenant_members')->insertGetId([
        'tenant_id'  => $tenantId,
        'user_id'    => $userId,
        'role'       => 'owner',
        'status'     => 1,
        'joined_at'  => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $clientId = (int) Client::query()->create([
        'tenant_id'           => $tenantId,
        'name'                => 'Probe Client',
        'credit_code'         => null,
        'tax_no'              => 'TAX' . substr(strtoupper(bin2hex(random_bytes(4))), 0, 8),
        'taxpayer_type'       => Client::TAXPAYER_GENERAL,
        'accounting_standard' => Client::STD_GENERAL,
        'contact_name'        => 'C',
        'contact_phone'       => '13900000101',
        'service_start_date'  => now(),
        'status'              => Client::STATUS_ACTIVE,
        'owner_member_id'     => $memberId,
    ])->id;

    return compact('tenantId', 'userId', 'memberId', 'clientId');
}

function seedDoc(array $overrides, int $tenantId, int $clientId, int $memberId): int {
    $base = [
        'tenant_id'        => $tenantId,
        'client_id'        => $clientId,
        'uploaded_by'      => $memberId,
        'doc_type'         => 'invoice',
        'period'           => '2026-11',
        'file_name'        => 'probe.pdf',
        'file_path'        => 'private/test/probe/' . bin2hex(random_bytes(8)) . '.pdf',
        'file_ext'         => 'pdf',
        'mime_type'        => 'application/pdf',
        'file_size'        => 1000,
        'file_hash'        => 'probe-' . bin2hex(random_bytes(16)),
        'source'           => 'manual',
        'status'           => Document::STATUS_SUCCESS,
        'risk_level'       => 0,
        'risk_flag_count'  => 0,
        'created_at'       => now(),
        'updated_at'       => now(),
    ];
    return (int) DB::table('documents')->insertGetId(array_merge($base, $overrides));
}

$ids = seedTenantMemberClient();
$action = app(EvaluateDocumentRiskAction::class);

// The same 20-digit number, three shapes.
$plain = '26320000000012345678';                                  // canonical
$spaced = '2632 0000 0000 1234 5678';                            // half-width spaces
$wide  = '２６３２００００００００１２３４５６７８';                // full-width digits

$dA = seedDoc(['invoice_no' => $plain],  $ids['tenantId'], $ids['clientId'], $ids['memberId']);
$dB = seedDoc(['invoice_no' => $spaced], $ids['tenantId'], $ids['clientId'], $ids['memberId']);
$dC = seedDoc(['invoice_no' => $wide],   $ids['tenantId'], $ids['clientId'], $ids['memberId']);

foreach ([$dA, $dB, $dC] as $d) {
    $action->execute($d);
}

$flagsA = DB::table('risk_flags')->where('document_id', $dA)->pluck('rule_code')->all();
$flagsB = DB::table('risk_flags')->where('document_id', $dB)->pluck('rule_code')->all();
$flagsC = DB::table('risk_flags')->where('document_id', $dC)->pluck('rule_code')->all();

echo "canonical  {$plain}\n  flags = " . json_encode($flagsA) . "\n\n";
echo "spaced     {$spaced}\n  flags = " . json_encode($flagsB) . "\n\n";
echo "full-width {$wide}\n  flags = " . json_encode($flagsC) . "\n\n";

echo "─ verdict ─\n";
printf("  spaced twin detected as duplicate?     %s\n", in_array('INV_DUP_INVOICE', $flagsB, true) ? 'YES' : 'NO  ← leak');
printf("  full-width twin detected as duplicate? %s\n", in_array('INV_DUP_INVOICE', $flagsC, true) ? 'YES' : 'NO  ← leak');
printf("  spaced twin flagged as bad format?     %s\n", in_array('INV_NO_FORMAT', $flagsB, true) ? 'YES' : 'NO');
printf("  full-width twin flagged as bad format? %s\n", in_array('INV_NO_FORMAT', $flagsC, true) ? 'YES' : 'NO');

// cleanup — tenant-owned rows only
DB::select('SET FOREIGN_KEY_CHECKS=0');
DB::table('risk_flags')->delete();
DB::table('documents')->delete();
DB::table('clients')->delete();
DB::table('tenant_members')->delete();
DB::table('tenants')->delete();
DB::table('users')->delete();
DB::select('SET FOREIGN_KEY_CHECKS=1');
echo "\n[cleanup] done\n";
