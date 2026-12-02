<?php
/**
 * Gate integration test — simulate various OCR payloads through
 * SyncDocumentFromTaskAction and verify gate + soft-marker behavior.
 *
 * 模拟模型返回各种 payload，直接测闸门三分支（invalid 拦截 / near_miss 软标记 / 正常通过）
 * + NON_CN_COUNTERPARTY 软标记。
 *
 * Usage: php scripts/test-invoice-gate-02.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
use App\Services\Actions\Ai\SyncDocumentFromTaskAction;
use Illuminate\Support\Facades\DB;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

// ── 找可用 tenant ──
$tenant = DB::table('tenants')->where('status', 1)->first();
$tenantId = (int) ($tenant->id ?? 0);
if ($tenantId === 0) {
    fwrite(STDERR, "FATAL: no active tenant found\n");
    exit(1);
}

// ── 找可用 client（FK checks=0 简化插入）──
$client = DB::table('clients')->where('tenant_id', $tenantId)->first();
if ($client) {
    $clientId = (int) $client->id;
    $teardownClient = null;
} else {
    // 临时关闭 FK checks 创建最小 client
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    $clientId = (int) DB::table('clients')->insertGetId([
        'tenant_id'             => $tenantId,
        'name'                  => 'Gate Test Client',
        'credit_code'           => null,
        'taxpayer_type'         => 2,
        'accounting_standard'   => 2,
        'service_start_date'    => '2024-01-01',
        'owner_member_id'       => 0,
        'status'                => 1,
        'created_at'            => now(),
        'updated_at'            => now(),
    ]);
    DB::select('SET FOREIGN_KEY_CHECKS=1');
    $teardownClient = $clientId;
}

echo "\n=== Invoice Gate Integration Test (tenant={$tenantId}, client={$clientId}) ===\n\n";

$pass = 0;
$fail = 0;

function check(string $label, mixed $actual, mixed $expected): void {
    global $pass, $fail;
    $ok = $actual === $expected;
    if ($ok) {
        $pass++;
        echo "  ✅ {$label}\n";
    } else {
        $fail++;
        echo "  ❌ {$label}: got=" . var_export($actual, true) . ", expected=" . var_export($expected, true) . "\n";
    }
}

function checkContains(string $label, string $haystack, string $needle): void {
    global $pass, $fail;
    $ok = str_contains($haystack, $needle);
    if ($ok) {
        $pass++;
        echo "  ✅ {$label}\n";
    } else {
        $fail++;
        echo "  ❌ {$label}: '{$haystack}' does not contain '{$needle}'\n";
    }
}

function newDoc(int $tenantId, int $clientId): int {
    return (int) DB::table('documents')->insertGetId([
        'tenant_id'   => $tenantId,
        'client_id'   => $clientId,
        'uploaded_by' => 0,
        'doc_type'    => 'invoice',
        'period'      => '2024-10',
        'file_path'   => 'tmp/test.jpg',
        'file_name'   => 'test.jpg',
        'file_ext'    => 'jpg',
        'source'      => 'pc',
        'mime_type'   => 'image/jpeg',
        'file_size'   => 1024,
        'file_hash'   => 'gate-test-' . bin2hex(random_bytes(8)),
        'status'      => Document::STATUS_PENDING,
        'risk_level'     => 0,
        'risk_flag_count' => 0,
        'created_at'  => now(),
        'updated_at'  => now(),
    ]);
}

$sync = app(SyncDocumentFromTaskAction::class);

// ── Teardown registry ──
$teardownDocs = [];

// ═══════════════════════════════════════════════════════════
//  Test Group A: INVALID gate triggers FAILED + keeps extracted_data
// ═══════════════════════════════════════════════════════════
echo "── Group A: invalid gate (5-digit order number like 69923) ──\n\n";

$docIdA = newDoc($tenantId, $clientId);
$teardownDocs[] = $docIdA;

$invalidPayload = [
    'invoice_no'    => '69923',           // 5 位订单号，classify → invalid
    'invoice_date'  => '2024-01-15',
    'amount'        => 56.58,
    'tax_amount'    => 0,
    'tax_rate'      => null,
    'counterparty'  => 'GREEN FIELD',     // 无中文
    'item_name'     => 'Food & Beverage',
    'confidence'    => 0.92,
];

$ret = $sync->execute($docIdA, Document::STATUS_SUCCESS, $invalidPayload);
$docA = DB::table('documents')->where('id', $docIdA)->first();

check('A1. returns true (CAS update succeeded)', $ret, true);
check('A2. doc status = FAILED(4)', (int) $docA->status, Document::STATUS_FAILED);
checkContains('A3. error_message contains invoice_no value', (string) $docA->error_message, '69923');
checkContains('A4. error_message contains 请确认票据类型', (string) $docA->error_message, '请确认票据类型');
check('A5. invoice_no value PRESERVED (gate exception)', $docA->invoice_no, '69923');
check('A6. extracted_data PRESERVED (gate exception)',
    is_string($docA->extracted_data) && str_contains($docA->extracted_data, '69923'), true);
check('A7. risk_flag_count = 0 (invalid path does not add flags)', (int) $docA->risk_flag_count, 0);

// ═══════════════════════════════════════════════════════════
//  Test Group B: NEAR_MISS → SUCCESS + INVOICE_NO_SUSPECT flag
// ═══════════════════════════════════════════════════════════
echo "\n── Group B: near_miss gate (19-digit like missing one digit) ──\n\n";

$docIdB = newDoc($tenantId, $clientId);
$teardownDocs[] = $docIdB;

$nearMissPayload = [
    'invoice_no'    => '2410000012345678901',  // 19 位 → near_miss
    'invoice_date'  => '2024-10-15',
    'amount'        => 13000,
    'tax_amount'    => 780,
    'tax_rate'      => '6%',
    'counterparty'  => '北京智慧科技有限公司',
    'item_name'     => '服务器及配件',
    'confidence'    => 0.95,
];

$ret = $sync->execute($docIdB, Document::STATUS_SUCCESS, $nearMissPayload);
$docB = DB::table('documents')->where('id', $docIdB)->first();

check('B1. returns true', $ret, true);
check('B2. doc status = SUCCESS(3)', (int) $docB->status, Document::STATUS_SUCCESS);
check('B3. invoice_no written', $docB->invoice_no, '2410000012345678901');
check('B4. risk_flag_count = 1 (INVOICE_NO_SUSPECT)', (int) $docB->risk_flag_count, 1);

$flagB = DB::table('risk_flags')->where('document_id', $docIdB)->first();
check('B5. flag exists', ! empty($flagB), true);
check('B6. rule_code = INVOICE_NO_SUSPECT', $flagB->rule_code ?? null, 'INVOICE_NO_SUSPECT');
check('B7. severity = 2', (int) ($flagB->severity ?? 0), 2);
check('B8. source = 2 (protected from rule engine)', (int) ($flagB->source ?? 0), 2);

// ═══════════════════════════════════════════════════════════
//  Test Group C: Normal SUCCESS + NON_CN_COUNTERPARTY soft marker
// ═══════════════════════════════════════════════════════════
echo "\n── Group C: normal canonical invoice_no + non-Chinese counterparty ──\n\n";

$docIdC = newDoc($tenantId, $clientId);
$teardownDocs[] = $docIdC;

$cnPayload = [
    'invoice_no'    => '24100000123456789012',  // 20 位 → canonical
    'invoice_date'  => '2024-10-15',
    'amount'        => 13000,
    'tax_amount'    => 780,
    'tax_rate'      => '6%',
    'counterparty'  => 'Acme International Ltd.',  // 英文，无中文
    'item_name'     => 'Cloud Services',
    'confidence'    => 0.98,
];

$ret = $sync->execute($docIdC, Document::STATUS_SUCCESS, $cnPayload);
$docC = DB::table('documents')->where('id', $docIdC)->first();

check('C1. returns true', $ret, true);
check('C2. doc status = SUCCESS(3)', (int) $docC->status, Document::STATUS_SUCCESS);
check('C3. risk_flag_count = 1 (NON_CN_COUNTERPARTY)', (int) $docC->risk_flag_count, 1);

$flagC = DB::table('risk_flags')->where('document_id', $docIdC)->first();
check('C4. flag exists', ! empty($flagC), true);
check('C5. rule_code = NON_CN_COUNTERPARTY', $flagC->rule_code ?? null, 'NON_CN_COUNTERPARTY');
check('C6. severity = 1', (int) ($flagC->severity ?? 0), 1);

// ═══════════════════════════════════════════════════════════
//  Test Group D: Normal SUCCESS + Chinese counterparty → NO soft marker
// ═══════════════════════════════════════════════════════════
echo "\n── Group D: normal canonical + Chinese counterparty → no flags ──\n\n";

$docIdD = newDoc($tenantId, $clientId);
$teardownDocs[] = $docIdD;

$zhPayload = [
    'invoice_no'    => '24100000123456789012',
    'invoice_date'  => '2024-10-15',
    'amount'        => 13000,
    'tax_amount'    => 780,
    'tax_rate'      => '6%',
    'counterparty'  => '北京智慧科技有限公司',
    'item_name'     => '服务器及配件',
    'confidence'    => 0.98,
];

$ret = $sync->execute($docIdD, Document::STATUS_SUCCESS, $zhPayload);
$docD = DB::table('documents')->where('id', $docIdD)->first();

check('D1. returns true', $ret, true);
check('D2. doc status = SUCCESS(3)', (int) $docD->status, Document::STATUS_SUCCESS);
check('D3. risk_flag_count = 0', (int) $docD->risk_flag_count, 0);

// ═══════════════════════════════════════════════════════════
//  Test Group E: near_miss + non_cn → 2 flags combined
// ═══════════════════════════════════════════════════════════
echo "\n── Group E: near_miss + non_cn counterparty → 2 flags ──\n\n";

$docIdE = newDoc($tenantId, $clientId);
$teardownDocs[] = $docIdE;

$comboPayload = [
    'invoice_no'    => '2410000012345678901',  // 19 位 → near_miss
    'invoice_date'  => '2024-10-15',
    'amount'        => 13000,
    'tax_amount'    => 780,
    'tax_rate'      => '6%',
    'counterparty'  => 'Global Trading Co.',  // 无中文
    'item_name'     => 'Goods',
    'confidence'    => 0.88,
];

$ret = $sync->execute($docIdE, Document::STATUS_SUCCESS, $comboPayload);
$docE = DB::table('documents')->where('id', $docIdE)->first();

check('E1. returns true', $ret, true);
check('E2. doc status = SUCCESS(3)', (int) $docE->status, Document::STATUS_SUCCESS);
check('E3. risk_flag_count = 2', (int) $docE->risk_flag_count, 2);

$flagsE = DB::table('risk_flags')->where('document_id', $docIdE)->pluck('rule_code')->toArray();
sort($flagsE);
check('E4. both flags present', $flagsE, ['INVOICE_NO_SUSPECT', 'NON_CN_COUNTERPARTY']);

// ═══════════════════════════════════════════════════════════
//  Test Group F: normalised (full-width) → canonical path, no gate trigger
// ═══════════════════════════════════════════════════════════
echo "\n── Group F: normalised (full-width digits) → SUCCESS, no flags ──\n\n";

$docIdF = newDoc($tenantId, $clientId);
$teardownDocs[] = $docIdF;

$fullwidthPayload = [
    'invoice_no'    => '２４１０００００１２３４５６７８９０１２',  // 全角 20 位
    'invoice_date'  => '2024-10-15',
    'amount'        => 13000,
    'tax_amount'    => 780,
    'tax_rate'      => '6%',
    'counterparty'  => '北京智慧科技有限公司',
    'item_name'     => '服务器及配件',
    'confidence'    => 0.98,
];

$ret = $sync->execute($docIdF, Document::STATUS_SUCCESS, $fullwidthPayload);
$docF = DB::table('documents')->where('id', $docIdF)->first();

check('F1. returns true', $ret, true);
check('F2. doc status = SUCCESS(3)', (int) $docF->status, Document::STATUS_SUCCESS);
check('F3. risk_flag_count = 0 (normalised path, no counterparty flag)', (int) $docF->risk_flag_count, 0);

// ── Teardown ──
echo "\n── teardown ──\n";
DB::select('SET FOREIGN_KEY_CHECKS=0');
foreach ($teardownDocs as $did) {
    DB::table('risk_flags')->where('document_id', $did)->delete();
    DB::table('documents')->where('id', $did)->delete();
    echo "  cleaned document #{$did}\n";
}
if ($teardownClient) {
    DB::table('clients')->where('id', $teardownClient)->delete();
    echo "  cleaned client #{$teardownClient}\n";
}
DB::select('SET FOREIGN_KEY_CHECKS=1');

echo "\n=== RESULT: PASS={$pass}, FAIL={$fail} ===\n\n";
exit($fail === 0 ? 0 : 1);
