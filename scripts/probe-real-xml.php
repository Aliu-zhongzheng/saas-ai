<?php
/**
 * Probe: run ParseInvoiceXmlAction against a REAL digital invoice XML
 * (downloaded from nuonuo public storage link).
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
use App\Services\Actions\Document\ParseInvoiceXmlAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Real invoice XML carries customer tax IDs and is not committed — read it from
// SAMPLE_DIR (default fixtures/samples) and exit cleanly when absent.
// 真实票 XML 含客户税号，不进仓库；缺失时直接跳过，不算失败。
$candidates = array_filter([
    (getenv('SAMPLE_DIR') ?: null) ? rtrim(getenv('SAMPLE_DIR'), '/\\') . '/real/nuonuo-real-invoice.xml' : null,
    __DIR__ . '/fixtures/samples/real/nuonuo-real-invoice.xml',
]);
$src = null;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) { $src = $candidate; break; }
}
if ($src === null) {
    echo "[SKIP] nuonuo-real-invoice.xml 缺失：设置 SAMPLE_DIR 指向本地样本目录后重跑\n";
    exit(0);
}

$truth = [
    'invoice_no'   => '24912000000021731090',
    'invoice_date' => '2024-09-11',
    'amount'       => 1500.00,
    'tax_amount'   => 0.00,
    'counterparty' => '大连好利来食品有限公司',
    'item_name'    => '*预付卡销售*预付卡',
];

$tenantId = DB::table('tenants')->insertGetId([
    'code' => 'PROBEX' . substr(uniqid(), -6),
    'name' => 'ProbeXmlTenant',
    'contact_name' => 'Probe',
    'contact_phone' => '13800008888',
    'plan_code' => 'trial',
    'plan_started_at' => '2024-01-01',
    'plan_expires_at' => '2030-12-31',
    'status' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);
$userId = DB::table('users')->insertGetId([
    'phone' => '13800008888',
    'name' => 'ProbeXmlUser',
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
    'name' => 'ProbeXmlClient',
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

$docId = null;
echo "========== REAL XML PARSE PROBE ==========\n";

try {
    $rel = 'probe-real/nuonuo-real-invoice.xml';
    $abs = Storage::disk('local')->path($rel);
    if (! is_dir(dirname($abs))) {
        mkdir(dirname($abs), 0755, true);
    }
    copy($src, $abs);

    $docId = DB::table('documents')->insertGetId([
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
        'uploaded_by' => $memberId,
        'doc_type' => 'invoice',
        'period' => '2024-09',
        'file_name' => 'nuonuo-real-invoice.xml',
        'file_path' => $rel,
        'file_ext' => 'xml',
        'mime_type' => 'text/xml',
        'file_size' => filesize($abs),
        'file_hash' => hash_file('sha256', $abs),
        'source' => 'api',
        'status' => Document::STATUS_PENDING,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $t0 = microtime(true);
    $result = app(ParseInvoiceXmlAction::class)->execute($docId);
    $ms = round((microtime(true) - $t0) * 1000, 1);

    $row = DB::table('documents')->where('id', $docId)->first();
    $ext = json_decode((string) $row->extracted_data, true);

    printf("status=%s  code=%s  %sms\n", $row->status, $result['code'] ?? '-', $ms);

    foreach ($truth as $f => $want) {
        $got = $row->{$f};
        $ok = ($f === 'amount' || $f === 'tax_amount')
            ? (is_numeric($got) && abs((float) $got - (float) $want) < 0.011)
            : ((string) $got === (string) $want);
        printf("  %-13s = %-38s [truth=%s] %s\n", $f, var_export($got, true), $want, $ok ? '✅' : '❌');
    }
    printf("  tax_rate      = %s\n", var_export($row->tax_rate, true));
    printf("  risk_level=%s  risk_flags=%s\n", $row->risk_level, $row->risk_flag_count);

    $keys = is_array($ext) ? array_keys($ext) : [];
    printf("  extracted_data keys = %s\n", implode(', ', $keys));
    printf("  _source = %s\n", $ext['_source'] ?? '-');
    if (isset($ext['_checks'])) {
        printf("  _checks = %s\n", json_encode($ext['_checks'], JSON_UNESCAPED_UNICODE));
    }
} finally {
    if ($docId) {
        DB::table('risk_flags')->where('document_id', $docId)->delete();
        DB::table('documents')->where('id', $docId)->delete();
    }
    DB::table('clients')->where('id', $clientId)->delete();
    DB::table('tenant_members')->where('id', $memberId)->delete();
    DB::table('users')->where('id', $userId)->delete();
    DB::table('tenants')->where('id', $tenantId)->delete();
    Storage::disk('local')->deleteDirectory('probe-real');
    echo "(cleanup done)\n";
}

echo "========== DONE ==========\n";
