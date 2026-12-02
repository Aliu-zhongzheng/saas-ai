<?php
/**
 * Real sample regression — drives 4 real invoice fixtures through OFD/XML parsers.
 * 真实样本回归：用 4 份真实票据样本驱动 OFD/XML 解析器，固化为回归资产。
 *
 * Samples:
 *   A) ofdrw-reader-invoice.ofd — 2024 真数电票，票号 24112000000048542163
 *   B) ofdrw-seal-invoice.ofd   — 监制章，应返回 FAILED / XML_STRUCTURE_UNKNOWN (40008)
 *   C) ofdrw-conv-invoice.ofd  — 2020 旧版普票，票号 99999951
 *   D) nuonuo-real-invoice.xml — 真数电票 XML，票号 24912000000021731090
 *
 * Hardening (同其他 test-*.php):
 *   - 主体包 try/catch/finally：无论正常/断言失败/抛异常，teardown 必执行
 *   - 抛异常时 exit=1，不出现"崩溃但 exit 0"
 *   - 每个字段断言都是逐字比对真值，不做模糊匹配
 *   - 含真实企业名与税号，仅作本地 fixture，不得提交公开仓库
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
use App\Services\Actions\Document\ParseInvoiceOfdAction;
use App\Services\Actions\Document\ParseInvoiceXmlAction;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// ── Guard ───────────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

// ── Reset — 幂等 ──
$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('risk_flags')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::table('risk_rules')->whereNotNull('tenant_id')->delete(); // 只删租户自建，保留 8 条平台规则
    DB::select('SET FOREIGN_KEY_CHECKS=1');
    Storage::disk('local')->deleteDirectory('test-real-samples');
};
$reset();

// ── Seed 最小基础数据 ──
$seed = function () {
    DB::table('tenants')->insert([
        'code'             => 'TRS01',
        'name'             => 'RealSampleTest',
        'contact_name'     => 'TestOwner',
        'contact_phone'    => '13800009555',
        'plan_code'        => 'trial',
        'plan_started_at'  => '2024-01-01',
        'plan_expires_at'  => '2030-12-31',
        'status'           => 1,
        'created_at'       => now(),
        'updated_at'       => now(),
    ]);
    $tenantId = (int) DB::getPdo()->lastInsertId();

    DB::table('users')->insert([
        'phone'      => '13800009555',
        'name'       => 'TestOwner',
        'password'   => password_hash('Pwd12345', PASSWORD_DEFAULT),
        'status'     => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $userId = (int) DB::getPdo()->lastInsertId();

    DB::table('tenant_members')->insert([
        'tenant_id'  => $tenantId,
        'user_id'    => $userId,
        'role'       => 'owner',
        'is_default' => 1,
        'status'     => 1,
        'joined_at'  => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $memberId = (int) DB::getPdo()->lastInsertId();

    DB::table('clients')->insert([
        'tenant_id'           => $tenantId,
        'owner_member_id'     => $memberId,
        'name'                => 'RealSample Client',
        'taxpayer_type'       => 1,
        'accounting_standard' => 1,
        'industry'            => 'software',
        'service_start_date'  => '2024-01-01',
        'service_items'       => json_encode(['bookkeeping']),
        'monthly_fee'         => 0,
        'status'              => 1,
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);
    $clientId = (int) DB::getPdo()->lastInsertId();

    return compact('tenantId', 'userId', 'memberId', 'clientId');
};
$SEED = $seed();
extract($SEED); // 现在有 $tenantId, $memberId, $clientId 变量

// ── Helpers ───────────────────────────────────────────────────
$passes = 0;
$total  = 0;
$failures = [];

function check($label, $ok, $detail = '') {
    global $passes, $total, $failures;
    $total++;
    $passes += $ok ? 1 : 0;
    $mark = $ok ? '  ✅' : '  ❌';
    echo "{$mark} {$label}";
    if ($detail !== '') {
        echo "  ({$detail})";
    }
    echo "\n";
    if (! $ok) {
        $failures[] = $label;
    }
}

/**
 * 把 fixture 样本复制到 Storage → 插 documents 行 → 返回 document id。
 */
function makeDocFromFixture(string $fixturePath, string $fileName, string $fileExt): int {
    global $tenantId, $memberId, $clientId;

    $relPath = "test-real-samples/{$fileName}";
    $absPath = Storage::disk('local')->path($relPath);

    $dir = dirname($absPath);
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    copy($fixturePath, $absPath);

    $size = filesize($absPath);
    $hash = hash_file('sha256', $absPath);

    $mime = $fileExt === 'xml' ? 'application/xml' : 'application/zip';

    DB::table('documents')->insert([
        'tenant_id'  => $tenantId,
        'client_id'  => $clientId,
        'uploaded_by' => $memberId,
        'doc_type'   => 'invoice',
        'period'     => '2024-12',
        'file_name'  => $fileName,
        'file_path'  => $relPath,
        'file_ext'   => $fileExt,
        'mime_type'  => $mime,
        'file_size'  => $size,
        'file_hash'  => $hash,
        'source'     => 'api',
        'status'     => Document::STATUS_PENDING,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return (int) DB::getPdo()->lastInsertId();
}

// ── Fixture 目录 ──
$fixtureDir = __DIR__ . '/fixtures/samples/real';

// Real invoices carry customer tax IDs, so they are not committed: D) reads it
// from SAMPLE_DIR (default fixtures/samples) and skips when absent instead of
// failing — a fresh clone simply has no real sample.
// 真实票含客户税号，不进仓库：从 SAMPLE_DIR 读；缺失则跳过，不让干净克隆报错。
function realSamplePath(string $name): ?string
{
    $root = getenv('SAMPLE_DIR') ?: (__DIR__ . '/fixtures/samples');
    foreach ([$root . '/real/' . $name, __DIR__ . '/fixtures/samples/real/' . $name] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    return null;
}

echo "========== Real Samples Regression ==========\n\n";

try {

// ──────────────────────────────────────────────────────────────
// A) ofdrw-reader-invoice.ofd — 2024 真数电票
//    票号 24112000000048542163，金额 4197.17，税额 251.83
//    销售方税号 91110108690017781B（这是税号，不应被解析为 counterparty）
// ──────────────────────────────────────────────────────────────
$fixtureA = $fixtureDir . '/ofdrw-reader-invoice.ofd';
$idA = makeDocFromFixture($fixtureA, 'A-real-reader.ofd', 'ofd');
$resultA = app(ParseInvoiceOfdAction::class)->execute($idA);
$rowA = DB::table('documents')->where('id', $idA)->first();

echo "--- A) ofdrw-reader-invoice.ofd (2024 真数电票) ---\n";
check('A status = SUCCESS (3)', (int) $rowA->status === Document::STATUS_SUCCESS, "got={$rowA->status}");
check('A code = SUCCESS (0)', $resultA['code'] === ErrorCode::SUCCESS, "got={$resultA['code']}");
check('A invoice_no = 24112000000048542163', (string) $rowA->invoice_no === '24112000000048542163', "got={$rowA->invoice_no}");
check('A invoice_date = 2024-05-28', (string) $rowA->invoice_date === '2024-05-28', "got={$rowA->invoice_date}");
check('A amount = 4197.17', abs((float) $rowA->amount - 4197.17) < 1e-9, "got={$rowA->amount}");
check('A tax_amount = 251.83', abs((float) $rowA->tax_amount - 251.83) < 1e-9, "got={$rowA->tax_amount}");
// counterparty 应该是 NULL（不是税号字符串 91110108690017781B）
// OFD 解析器本批次不保证能拿到销售方名称（版式限制），但绝不能把税号当作名称
check('A counterparty 为 NULL（不是税号 91110108690017781B）',
    $rowA->counterparty === null || $rowA->counterparty === '',
    "got=" . ($rowA->counterparty ?? 'NULL'));


// ──────────────────────────────────────────────────────────────
// B) ofdrw-seal-invoice.ofd — 监制章
//    应该返回 FAILED / XML_STRUCTURE_UNKNOWN (40008)
// ──────────────────────────────────────────────────────────────
$fixtureB = $fixtureDir . '/ofdrw-seal-invoice.ofd';
$idB = makeDocFromFixture($fixtureB, 'B-seal.ofd', 'ofd');
$resultB = app(ParseInvoiceOfdAction::class)->execute($idB);
$rowB = DB::table('documents')->where('id', $idB)->first();

echo "\n--- B) ofdrw-seal-invoice.ofd (监制章) ---\n";
check('B status = FAILED (4)', (int) $rowB->status === Document::STATUS_FAILED, "got={$rowB->status}");
check('B code = XML_STRUCTURE_UNKNOWN (40008)',
    $resultB['code'] === ErrorCode::XML_STRUCTURE_UNKNOWN,
    "got code={$resultB['code']}");


// ──────────────────────────────────────────────────────────────
// C) ofdrw-conv-invoice.ofd — 2020 旧版普票
//    票号 99999951，金额 300.00，税额 18.00，价税合计 318.00
//    销售方 杭州融易算企业管理咨询有限公司
// ──────────────────────────────────────────────────────────────
$fixtureC = $fixtureDir . '/ofdrw-conv-invoice.ofd';
$idC = makeDocFromFixture($fixtureC, 'C-conv-old.ofd', 'ofd');
$resultC = app(ParseInvoiceOfdAction::class)->execute($idC);
$rowC = DB::table('documents')->where('id', $idC)->first();

echo "\n--- C) ofdrw-conv-invoice.ofd (2020 旧版普票) ---\n";
check('C status = SUCCESS (3)', (int) $rowC->status === Document::STATUS_SUCCESS, "got={$rowC->status}");
check('C code = SUCCESS (0)', $resultC['code'] === ErrorCode::SUCCESS, "got={$resultC['code']}");
check('C invoice_no = 99999951', (string) $rowC->invoice_no === '99999951', "got={$rowC->invoice_no}");
check('C invoice_date = 2020-10-10', (string) $rowC->invoice_date === '2020-10-10', "got={$rowC->invoice_date}");
check('C amount = 300.00', abs((float) $rowC->amount - 300.0) < 1e-9, "got={$rowC->amount}");
check('C tax_amount = 18.00', abs((float) $rowC->tax_amount - 18.0) < 1e-9, "got={$rowC->tax_amount}");
// counterparty 应该等于真实的销售方公司名，不是税号或其他附属信息
check('C counterparty = 杭州融易算企业管理咨询有限公司',
    (string) $rowC->counterparty === '杭州融易算企业管理咨询有限公司',
    "got=" . ($rowC->counterparty ?? 'NULL'));


// ──────────────────────────────────────────────────────────────
// D) nuonuo-real-invoice.xml — 真数电票 XML
//    票号 24912000000021731090，日期 2024-09-11
//    金额 1500.00，税额 0.00
//    销售方 大连好利来食品有限公司
//    项目 *预付卡销售*预付卡
// ──────────────────────────────────────────────────────────────
$fixtureD = realSamplePath('nuonuo-real-invoice.xml');

if ($fixtureD === null) {
    echo "\n--- D) nuonuo-real-invoice.xml — [SKIP] 样本缺失（设置 SAMPLE_DIR 后重跑） ---\n";
} else {
$idD = makeDocFromFixture($fixtureD, 'D-nuonuo-real.xml', 'xml');
$resultD = app(ParseInvoiceXmlAction::class)->execute($idD);
$rowD = DB::table('documents')->where('id', $idD)->first();

echo "\n--- D) nuonuo-real-invoice.xml (真数电票 XML) ---\n";
check('D status = SUCCESS (3)', (int) $rowD->status === Document::STATUS_SUCCESS, "got={$rowD->status}");
check('D code = SUCCESS (0)', $resultD['code'] === ErrorCode::SUCCESS, "got={$resultD['code']}");
check('D invoice_no = 24912000000021731090', (string) $rowD->invoice_no === '24912000000021731090', "got={$rowD->invoice_no}");
check('D invoice_date = 2024-09-11', (string) $rowD->invoice_date === '2024-09-11', "got={$rowD->invoice_date}");
check('D amount = 1500.00', abs((float) $rowD->amount - 1500.0) < 1e-9, "got={$rowD->amount}");
check('D tax_amount = 0.00', abs((float) $rowD->tax_amount - 0.0) < 1e-9, "got={$rowD->tax_amount}");
check('D counterparty = 大连好利来食品有限公司',
    (string) $rowD->counterparty === '大连好利来食品有限公司',
    "got=" . ($rowD->counterparty ?? 'NULL'));
// item_name 精确匹配：绝不能包含容器节点的整段明细文本
check('D item_name = *预付卡销售*预付卡（精确匹配，不含多余明细）',
    (string) $rowD->item_name === '*预付卡销售*预付卡',
    "got=" . ($rowD->item_name ?? 'NULL'));
}



} catch (\Throwable $e) {
    fwrite(STDERR, "\n[EXCEPTION] " . get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    Storage::disk('local')->deleteDirectory('test-real-samples');
    DB::table('risk_flags')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
}

// ── Summary ───────────────────────────────────────────────────
echo "\n========== RESULT ==========\n";
echo "  PASSED: {$passes} / {$total}\n";
if ($failures !== []) {
    echo "  FAILED: " . implode(', ', $failures) . "\n";
}

exit($passes === $total ? 0 : 1);
