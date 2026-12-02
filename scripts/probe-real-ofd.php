<?php
/**
 * Probe: run ParseInvoiceOfdAction against three REAL OFD files
 * (downloaded from ofdrw open-source test resources), print field recall vs ground truth.
 *
 * This is a read-only diagnostic: creates its own throwaway tenant rows,
 * parses, prints, then deletes them. Does NOT touch risk_rules.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
use App\Services\Actions\Document\ParseInvoiceOfdAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

$realDir = __DIR__ . '/fixtures/samples/real';

$cases = [
    [
        'label'  => 'A 数电票 2024（真实已开具）',
        'file'   => 'ofdrw-reader-invoice.ofd',
        'period' => '2024-05',
        'truth'  => [
            'invoice_no'   => '24112000000048542163',
            'invoice_date' => '2024-05-28',
            'amount'       => 4197.17,
            'tax_amount'   => 251.83,
            'counterparty' => '北京互联三六五科技有限公司',
        ],
    ],
    [
        'label'  => 'B 发票监制章 2020（非发票正文）',
        'file'   => 'ofdrw-seal-invoice.ofd',
        'period' => '2024-12',
        'truth'  => [],
    ],
    [
        'label'  => 'C 重庆增值税电子普票 2020（旧版版式）',
        'file'   => 'ofdrw-conv-invoice.ofd',
        'period' => '2020-10',
        'truth'  => [
            'invoice_no'   => '99999951',
            'invoice_date' => '2020-10-10',
            'amount'       => 300.00,
            'tax_amount'   => 18.00,
            'counterparty' => '杭州融易算企业管理咨询有限公司',
        ],
    ],
];

// ── throwaway seed ─────────────────────────────────────────
$tenantId = DB::table('tenants')->insertGetId([
    'code' => 'PROBE' . substr(uniqid(), -6),
    'name' => 'ProbeTenant',
    'contact_name' => 'Probe',
    'contact_phone' => '13800009999',
    'plan_code' => 'trial',
    'plan_started_at' => '2024-01-01',
    'plan_expires_at' => '2030-12-31',
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);
$userId = DB::table('users')->insertGetId([
    'phone' => '13800009999',
    'name' => 'ProbeUser',
    'password' => password_hash('Pwd12345', PASSWORD_DEFAULT),
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);
$memberId = DB::table('tenant_members')->insertGetId([
    'tenant_id' => $tenantId,
    'user_id' => $userId,
    'role' => 'owner',
    'is_default' => 1,
    'status' => 1,
    'joined_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);
$clientId = DB::table('clients')->insertGetId([
    'tenant_id' => $tenantId,
    'owner_member_id' => $memberId,
    'name' => 'ProbeClient',
    'taxpayer_type' => 1,
    'accounting_standard' => 1,
    'industry' => 'software',
    'service_start_date' => '2024-01-01',
    'service_items' => json_encode(['bookkeeping']),
    'monthly_fee' => 0,
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);

$createdDocIds = [];

echo "========== REAL OFD PARSE PROBE ==========\n";

try {
    foreach ($cases as $c) {
        echo "\n──────────────────────────────────────────────\n";
        echo "▶ {$c['label']}  [{$c['file']}]\n";

        $rel = 'probe-real/' . $c['file'];
        $abs = Storage::disk('local')->path($rel);
        if (! is_dir(dirname($abs))) {
            mkdir(dirname($abs), 0755, true);
        }
        copy($realDir . '/' . $c['file'], $abs);

        $docId = DB::table('documents')->insertGetId([
            'tenant_id' => $tenantId,
            'client_id' => $clientId,
            'uploaded_by' => $memberId,
            'doc_type' => 'invoice',
            'period' => $c['period'],
            'file_name' => $c['file'],
            'file_path' => $rel,
            'file_ext' => 'ofd',
            'mime_type' => 'application/zip',
            'file_size' => filesize($abs),
            'file_hash' => hash_file('sha256', $abs),
            'source' => 'api',
            'status' => Document::STATUS_PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $createdDocIds[] = $docId;

        $t0 = microtime(true);
        $result = app(ParseInvoiceOfdAction::class)->execute($docId);
        $ms = round((microtime(true) - $t0) * 1000, 1);

        $row = DB::table('documents')->where('id', $docId)->first();
        $ext = json_decode((string) $row->extracted_data, true);

        printf("  status=%s  code=%s  %sms\n", $row->status, $result['code'] ?? '-', $ms);

        $fields = [
            'invoice_no', 'invoice_date', 'amount', 'tax_amount',
            'counterparty', 'item_name', 'tax_rate',
        ];
        foreach ($fields as $f) {
            $got = $row->{$f};
            $want = $c['truth'][$f] ?? null;
            if ($want === null) {
                printf("  %-13s = %s\n", $f, var_export($got, true));
            } else {
                $ok = $f === 'amount' || $f === 'tax_amount'
                    ? (is_numeric($got) && abs((float) $got - (float) $want) < 0.011)
                    : ((string) $got === (string) $want);
                printf("  %-13s = %s   [truth=%s] %s\n", $f, var_export($got, true), $want, $ok ? '✅' : '❌');
            }
        }
        printf("  risk_level=%s  risk_flags=%s\n", $row->risk_level, $row->risk_flag_count);

        $keys = is_array($ext) ? array_keys($ext) : [];
        printf("  extracted_data keys = %s\n", implode(', ', $keys));
        if (isset($ext['_via'])) {
            printf("  _via = %s\n", $ext['_via']);
        }
        if (isset($ext['_amount_derived'])) {
            printf("  _amount_derived = true\n");
        }
        if (isset($ext['_error'])) {
            printf("  _error = %s\n", (string) $ext['_error']);
        }
    }
} finally {
    foreach ($createdDocIds as $id) {
        DB::table('risk_flags')->where('document_id', $id)->delete();
        DB::table('documents')->where('id', $id)->delete();
    }
    DB::table('clients')->where('id', $clientId)->delete();
    DB::table('tenant_members')->where('id', $memberId)->delete();
    DB::table('users')->where('id', $userId)->delete();
    DB::table('tenants')->where('id', $tenantId)->delete();
    Storage::disk('local')->deleteDirectory('probe-real');
    echo "\n(cleanup done)\n";
}

echo "\n========== DONE ==========\n";
