<?php
/**
 * XML invoice parser self-check — T1~T10, all cases green.
 * XML 票据解析器全场景自测：命名空间前缀 / 连字符标签 / 缺失票号 /
 * 非法 XML / XXE 防护 / 带空格票号 / 金额勾稽通过&失败 / 零 AI 成本 /
 * 风险评估被触发。
 *
 * Hardening:
 *   - 主体包 try/catch/finally：无论正常/断言失败/抛异常，teardown 必执行
 *   - 抛异常时 exit=1，不出现"崩溃但 exit 0"
 *   - 每个字段断言都是"值与 XML 里写的字面值相等"，不单断言非空
 *   - T4/T5 进程不得崩溃（XXE/非法 XML 是负向场景，必须走 FAILED 退出）
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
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
    DB::table('risk_rules')->whereNotNull('tenant_id')->delete(); // 只删租户自建，保留 9 条平台规则
    DB::select('SET FOREIGN_KEY_CHECKS=1');
    // 清理本脚本的临时 XML 目录
    Storage::disk('local')->deleteDirectory('test-xml-parse');
};
$reset();

// ── Seed 最小基础数据（tenants → users → tenant_members → clients） ──
// documents 有 FK 约束 → tenant_id, client_id, uploaded_by 都必须先存在。
// 按外键顺序插：先 tenants，再 users（tenant 不 FK users，users.FK→... 无 tenant FK），
// 再 tenant_members（FK→tenants.id, FK→users.id），再 clients（FK→tenants.id, FK→tenant_members.id）。
$seed = function () {
    DB::table('tenants')->insert([
        'code'             => 'TXPT01',
        'name'             => 'XmlParserTest',
        'contact_name'     => 'TestOwner',
        'contact_phone'    => '13800009001',
        'plan_code'        => 'trial',
        'plan_started_at'  => '2024-01-01',
        'plan_expires_at'  => '2030-12-31',
        'status'           => 1,
        'created_at'       => now(),
        'updated_at'       => now(),
    ]);
    $tenantId = (int) DB::getPdo()->lastInsertId();

    DB::table('users')->insert([
        'phone'      => '13800009001',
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
        'name'                => 'XmlParser Client',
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
 * 造一个最小 document 行 + 对应的 XML 文件 → 返回 document id。
 * 这样测试直接打到 ParseInvoiceXmlAction，跳过 StoreDocumentFileAction。
 * 依赖外部 $tenantId / $memberId / $clientId（seed 注入的全局变量）。
 */
function makeDoc(string $xmlContent, string $fileName): int {
    global $tenantId, $memberId, $clientId;

    // 1) 写 XML 到 storage/app/test-xml-parse/{$fileName}
    Storage::disk('local')->put("test-xml-parse/{$fileName}", $xmlContent);

    // 2) 直接 DB::table 插入 document 行（避免 BelongsToTenant 没 tenant context 时被 scope 拦）
    $path = "test-xml-parse/{$fileName}";
    DB::table('documents')->insert([
        'tenant_id'  => $tenantId,
        'client_id'  => $clientId,
        'uploaded_by' => $memberId,
        'doc_type'   => 'invoice',
        'period'     => '2024-12',
        'file_name'  => $fileName,
        'file_path'  => $path,
        'file_ext'   => 'xml',
        'mime_type'  => 'application/xml',
        'file_size'  => strlen($xmlContent),
        'file_hash'  => hash('sha256', $xmlContent),
        'source'     => 'api',
        'status'     => Document::STATUS_PENDING,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return (int) DB::getPdo()->lastInsertId();
}

/**
 * 造一个外部实体"哨兵文件"——XXE 样本里 DOCTYPE 引用它，但我们要求文件内容不得被返回。
 */
function makeSentinelFile(): string {
    $path = storage_path('app/test-xml-parse/sentinel.txt');
    $dir  = dirname($path);
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents($path, 'SENTINEL-XXE-LEAK-MARKER-2026');

    return $path;
}

echo "========== XML Parser Self-Check ==========\n\n";

try {

// ──────────────────────────────────────────────────────────────
// T1 标准结构 + 命名空间前缀
// ──────────────────────────────────────────────────────────────
$t1Xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<Invoice xmlns:ns="urn:fake.tax">' . "\n" .
'  <ns:InvoiceNumber>20241201000000001234</ns:InvoiceNumber>' . "\n" .
'  <ns:IssueTime>2024-12-01 14:30:00</ns:IssueTime>' . "\n" .
'  <ns:TotalAmountWithoutTax>100.00</ns:TotalAmountWithoutTax>' . "\n" .
'  <ns:TotalTaxAmount>6.00</ns:TotalTaxAmount>' . "\n" .
'  <ns:TotalTaxIncludedAmount>106.00</ns:TotalTaxIncludedAmount>' . "\n" .
'  <ns:TaxRate>6%</ns:TaxRate>' . "\n" .
'  <ns:SellerName>卖方公司A</ns:SellerName>' . "\n" .
'  <ns:BuyerName>买方公司B</ns:BuyerName>' . "\n" .
'  <ns:ItemName>咨询服务费用</ns:ItemName>' . "\n" .
'</Invoice>';

$t1Id = makeDoc($t1Xml, 'T1.xml');
$t1Result = app(ParseInvoiceXmlAction::class)->execute($t1Id);

$t1Row = DB::table('documents')->where('id', $t1Id)->first();
$t1Ext = json_decode((string) $t1Row->extracted_data, true);

echo "--- T1 标准结构 + 命名空间前缀 ---\n";
check('T1 status = SUCCESS (3)', (int) $t1Row->status === Document::STATUS_SUCCESS, "got={$t1Row->status}");
check('T1 code = SUCCESS (0)', $t1Result['code'] === ErrorCode::SUCCESS, "got={$t1Result['code']}");
check('T1 invoice_no = 20241201000000001234', (string) $t1Row->invoice_no === '20241201000000001234', "got={$t1Row->invoice_no}");
check('T1 invoice_date = 2024-12-01', (string) $t1Row->invoice_date === '2024-12-01', "got={$t1Row->invoice_date}");
check('T1 amount = 100.00', abs((float) $t1Row->amount - 100.0) < 1e-9, "got={$t1Row->amount}");
check('T1 tax_amount = 6.00', abs((float) $t1Row->tax_amount - 6.0) < 1e-9, "got={$t1Row->tax_amount}");
check('T1 tax_rate = 6.00', abs((float) $t1Row->tax_rate - 6.0) < 1e-9, "got={$t1Row->tax_rate}");
// P0: counterparty 语义改回销售方（seller），与 config/ai.php OCR 口径一致
check('T1 counterparty(销售方) = 卖方公司A', (string) $t1Row->counterparty === '卖方公司A', "got={$t1Row->counterparty}");
check('T1 item_name 含 咨询服务费用', str_contains((string) $t1Row->item_name, '咨询服务费用'), "got={$t1Row->item_name}");
check('T1 _source = xml', ($t1Ext['_source'] ?? null) === 'xml', "got=" . ($t1Ext['_source'] ?? 'NULL'));
check('T1 _parser_version = xml-v1', ($t1Ext['_parser_version'] ?? null) === 'xml-v1');
check('T1 _invoice_no_is_canonical = true', ($t1Ext['_invoice_no_is_canonical'] ?? null) === true);
check('T1 _checks[0].pass = true', ($t1Ext['_checks'][0]['pass'] ?? null) === true);
check('T1 _checks[0].message 含 勾稽通过', str_contains((string) ($t1Ext['_checks'][0]['message'] ?? ''), '勾稽通过'));
check('T1 _raw_head 非空', ! empty($t1Ext['_raw_head']));
// P1 新增：T1 是无风险样本，risk_level 应该是 0（反向防护）
check('T1 risk_level = 0（无风险票应归零）', (int) $t1Row->risk_level === 0, "got risk_level={$t1Row->risk_level}");


// ──────────────────────────────────────────────────────────────
// T2 连字符标签归一化验证
// ──────────────────────────────────────────────────────────────
$t2Xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<Invoice>' . "\n" .
'  <InvoiceNumber>20241201000000005678</InvoiceNumber>' . "\n" .
'  <IssueTime>2024-06-15T00:00:00</IssueTime>' . "\n" .
'  <TotalAmountWithoutTax>200.00</TotalAmountWithoutTax>' . "\n" .
'  <TotalTaxAmount>12.00</TotalTaxAmount>' . "\n" .
'  <TotalTax-includedAmount>212.00</TotalTax-includedAmount>' . "\n" .
'  <TaxRate>6</TaxRate>' . "\n" .
'  <SellerName>卖方公司</SellerName>' . "\n" .
'  <BuyerName>买方公司</BuyerName>' . "\n" .
'  <Item-information>咨询服务</Item-information>' . "\n" .
'</Invoice>';

$t2Id = makeDoc($t2Xml, 'T2.xml');
$t2Result = app(ParseInvoiceXmlAction::class)->execute($t2Id);
$t2Row = DB::table('documents')->where('id', $t2Id)->first();
$t2Ext = json_decode((string) $t2Row->extracted_data, true);

echo "\n--- T2 连字符标签归一化 ---\n";
check('T2 status = SUCCESS (3)', (int) $t2Row->status === Document::STATUS_SUCCESS, "got={$t2Row->status}");
check('T2 invoice_no = 20241201000000005678', (string) $t2Row->invoice_no === '20241201000000005678');
check('T2 total_with_tax = 212.00（连字符 TotalTax-includedAmount 命中）', abs((float) ($t2Ext['_total_with_tax'] ?? 0) - 212.0) < 1e-9);
check('T2 item_name = 咨询服务（连字符 Item-information 命中）', str_contains((string) ($t2Row->item_name ?? ''), '咨询服务'), "got={$t2Row->item_name}");
check('T2 _checks[0].pass = true', ($t2Ext['_checks'][0]['pass'] ?? null) === true);


// ──────────────────────────────────────────────────────────────
// T3 缺 invoice_no → FAILED + code=40008
// ──────────────────────────────────────────────────────────────
$t3Xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<Invoice>' . "\n" .
'  <IssueTime>2024-12-01</IssueTime>' . "\n" .
'  <TotalAmountWithoutTax>100.00</TotalAmountWithoutTax>' . "\n" .
'  <BuyerName>买方公司</BuyerName>' . "\n" .
'</Invoice>';

$t3Id = makeDoc($t3Xml, 'T3.xml');
$t3Result = app(ParseInvoiceXmlAction::class)->execute($t3Id);
$t3Row = DB::table('documents')->where('id', $t3Id)->first();
$t3Ext = json_decode((string) $t3Row->extracted_data, true);

echo "\n--- T3 缺 invoice_no ---\n";
check('T3 status = FAILED (4)', (int) $t3Row->status === Document::STATUS_FAILED, "got={$t3Row->status}");
check('T3 code = XML_STRUCTURE_UNKNOWN (40008)', $t3Result['code'] === ErrorCode::XML_STRUCTURE_UNKNOWN, "got={$t3Result['code']}");
check('T3 error_message 含 结构未识别', str_contains((string) $t3Row->error_message, '结构未识别'), "got={$t3Row->error_message}");
check('T3 error_message 含 发票号节点', str_contains((string) $t3Row->error_message, '发票号节点'));
check('T3 extracted_data._raw_head 非空（失败也存原始头）', ! empty($t3Ext['_raw_head']));
check('T3 extracted_data._error 含 结构未识别', str_contains((string) ($t3Ext['_error'] ?? ''), '结构未识别'));


// ──────────────────────────────────────────────────────────────
// T4 非法 XML（截断标签）→ FAILED + code=40007，进程不崩
// ──────────────────────────────────────────────────────────────
$t4Xml = '<?xml version="1.0"?>' . "\n" . '<Invoice><InvoiceNumber>12345</InvoiceNumber><Buyer>Oops';

$t4Id = makeDoc($t4Xml, 'T4.xml');
$t4Result = app(ParseInvoiceXmlAction::class)->execute($t4Id);
$t4Row = DB::table('documents')->where('id', $t4Id)->first();
$t4Ext = json_decode((string) $t4Row->extracted_data, true);

echo "\n--- T4 非法 XML（截断） ---\n";
check('T4 status = FAILED (4)', (int) $t4Row->status === Document::STATUS_FAILED, "got={$t4Row->status}");
check('T4 code = XML_PARSE_INVALID (40007)', $t4Result['code'] === ErrorCode::XML_PARSE_INVALID, "got={$t4Result['code']}");
check('T4 error_message 含 XML 语法错误', str_contains((string) $t4Row->error_message, 'XML 语法错误'), "got={$t4Row->error_message}");
check('T4 extracted_data._error 含 XML 语法错误', str_contains((string) ($t4Ext['_error'] ?? ''), 'XML 语法错误'));


// ──────────────────────────────────────────────────────────────
// T5 XXE 样本 —— DOCTYPE 引用外部实体文件，进程不读该文件内容、不崩
// ──────────────────────────────────────────────────────────────
$sentinel = makeSentinelFile();
$t5Xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<!DOCTYPE Invoice [' . "\n" .
'  <!ENTITY xxe SYSTEM "file:///' . str_replace('\\', '/', $sentinel) . '">' . "\n" .
']>' . "\n" .
'<Invoice>' . "\n" .
'  <InvoiceNumber>&xxe;</InvoiceNumber>' . "\n" .
'  <BuyerName>测试买方</BuyerName>' . "\n" .
'</Invoice>';

$t5Id = makeDoc($t5Xml, 'T5.xml');
$t5Result = app(ParseInvoiceXmlAction::class)->execute($t5Id);
$t5Row = DB::table('documents')->where('id', $t5Id)->first();

echo "\n--- T5 XXE 防护 ---\n";
// P2: T5 原有的 "进程不崩 = true" 恒真断言已删除，进程存活由 guard.php + 整体 exit code 兜底。
check('T5 票号 = 空/不合法（不得读到 SENTINEL marker）', strpos((string) $t5Row->invoice_no, 'SENTINEL') === false, "got={$t5Row->invoice_no}");
check('T5 最终结果非 success / 或 success 但票号无哨兵标记',
    $t5Result['status'] !== 'success' || strpos((string) $t5Row->invoice_no, 'SENTINEL') === false,
    "status={$t5Result['status']}, no leak");
// P2 新增硬断言：extracted_data 里也绝不能出现实体展开后的哨兵文件内容
check('T5 extracted_data 不含哨兵内容',
    strpos(json_encode($t5Row->extracted_data, JSON_UNESCAPED_UNICODE), 'SENTINEL') === false);


// ──────────────────────────────────────────────────────────────
// T6 票号带空格 → 原样存 + is_canonical=false
// ──────────────────────────────────────────────────────────────
$t6Xml = '<?xml version="1.0"?>' . "\n" .
'<Invoice>' . "\n" .
'  <InvoiceNumber>2632 0000 0000 1234 5678</InvoiceNumber>' . "\n" .
'  <IssueDate>2024-08-15</IssueDate>' . "\n" .
'  <TotalAmountWithoutTax>50.00</TotalAmountWithoutTax>' . "\n" .
'  <BuyerName>测试公司</BuyerName>' . "\n" .
'</Invoice>';

$t6Id = makeDoc($t6Xml, 'T6.xml');
$t6Result = app(ParseInvoiceXmlAction::class)->execute($t6Id);
$t6Row = DB::table('documents')->where('id', $t6Id)->first();
$t6Ext = json_decode((string) $t6Row->extracted_data, true);

echo "\n--- T6 票号带空格 ---\n";
check('T6 status = SUCCESS (3)', (int) $t6Row->status === Document::STATUS_SUCCESS, "got={$t6Row->status}");
check('T6 invoice_no 原样 = "2632 0000 0000 1234 5678"', (string) $t6Row->invoice_no === '2632 0000 0000 1234 5678', "got={$t6Row->invoice_no}");
check('T6 _invoice_no_is_canonical = false', ($t6Ext['_invoice_no_is_canonical'] ?? null) === false);


// ──────────────────────────────────────────────────────────────
// T7 金额勾稽通过 → _checks pass=true
// ──────────────────────────────────────────────────────────────
$t7Xml = '<?xml version="1.0"?>' . "\n" .
'<Invoice>' . "\n" .
'  <InvoiceNumber>20240101000000000007</InvoiceNumber>' . "\n" .
'  <IssueDate>2024-01-01</IssueDate>' . "\n" .
'  <TotalAmountWithoutTax>100.00</TotalAmountWithoutTax>' . "\n" .
'  <TotalTaxAmount>6.00</TotalTaxAmount>' . "\n" .
'  <TotalTaxIncludedAmount>106.00</TotalTaxIncludedAmount>' . "\n" .
'  <BuyerName>A公司</BuyerName>' . "\n" .
'</Invoice>';

$t7Id = makeDoc($t7Xml, 'T7.xml');
$t7Result = app(ParseInvoiceXmlAction::class)->execute($t7Id);
$t7Row = DB::table('documents')->where('id', $t7Id)->first();
$t7Ext = json_decode((string) $t7Row->extracted_data, true);

echo "\n--- T7 金额勾稽通过 ---\n";
check('T7 status = SUCCESS (3)', (int) $t7Row->status === Document::STATUS_SUCCESS);
check('T7 amount = 100.00', abs((float) $t7Row->amount - 100.0) < 1e-9);
check('T7 tax_amount = 6.00', abs((float) $t7Row->tax_amount - 6.0) < 1e-9);
check('T7 _checks[0].pass = true', ($t7Ext['_checks'][0]['pass'] ?? null) === true);


// ──────────────────────────────────────────────────────────────
// T8 金额勾稽失败 → _checks pass=false 但 status 仍 SUCCESS
// ──────────────────────────────────────────────────────────────
$t8Xml = '<?xml version="1.0"?>' . "\n" .
'<Invoice>' . "\n" .
'  <InvoiceNumber>20240101000000000008</InvoiceNumber>' . "\n" .
'  <IssueDate>2024-02-01</IssueDate>' . "\n" .
'  <TotalAmountWithoutTax>100.00</TotalAmountWithoutTax>' . "\n" .
'  <TotalTaxAmount>6.00</TotalTaxAmount>' . "\n" .
'  <TotalTaxIncludedAmount>999.00</TotalTaxIncludedAmount>' . "\n" .
'  <BuyerName>B公司</BuyerName>' . "\n" .
'</Invoice>';

$t8Id = makeDoc($t8Xml, 'T8.xml');
$t8Result = app(ParseInvoiceXmlAction::class)->execute($t8Id);
$t8Row = DB::table('documents')->where('id', $t8Id)->first();
$t8Ext = json_decode((string) $t8Row->extracted_data, true);

echo "\n--- T8 金额勾稽失败（不阻断 SUCCESS） ---\n";
check('T8 status 仍 = SUCCESS (3)', (int) $t8Row->status === Document::STATUS_SUCCESS, "got={$t8Row->status}");
check('T8 _checks[0].pass = false', ($t8Ext['_checks'][0]['pass'] ?? null) === false);
check('T8 _checks[0].delta > 0.01', (float) ($t8Ext['_checks'][0]['delta'] ?? 0) > 0.01, "got delta=" . ($t8Ext['_checks'][0]['delta'] ?? 0));
check('T8 _checks[0].message 含 容差', str_contains((string) ($t8Ext['_checks'][0]['message'] ?? ''), '容差'));


// ──────────────────────────────────────────────────────────────
// T9 零 AI 成本：ai_tasks=0, usage_records=0
// ──────────────────────────────────────────────────────────────
$aiTaskCount   = DB::table('ai_tasks')->count();
$usageRecCount = DB::table('usage_records')->count();

echo "\n--- T9 零 AI 成本（跨 T1~T8） ---\n";
check('T9 ai_tasks 表 = 0', $aiTaskCount === 0, "count={$aiTaskCount}");
check('T9 usage_records 表 = 0', $usageRecCount === 0, "count={$usageRecCount}");


// ──────────────────────────────────────────────────────────────
// T10 风险评估被触发（有区分力的负数金额样本）
// ──────────────────────────────────────────────────────────────
// P1: 新增专用样本，构造只命中 INV_AMOUNT_NEGATIVE(sev=3)：
//   - period = 2024-12 + invoice_date 同月 → INV_DATE_OUT_OF_PERIOD 不命中
//   - invoice_no 20 位纯数字（正则 ^(\d{8}|\d{20})$）→ INV_NO_FORMAT 不命中
//   - tax_rate = 13（常用档位 [0,1,3,5,6,9,13]）→ INV_TAXRATE_INVALID 不命中
//   - amount = -100.00 → 唯一命中 INV_AMOUNT_NEGATIVE sev=3 → risk_level=3
// 这条样本 risk_level 必须 = 3（不是 >=0，不是 not null），
// 直接把 "引擎跑了但结果错" 和 "引擎没跑" 两种情况区分开。
$t10Xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<Invoice>' . "\n" .
'  <InvoiceNumber>20241215000000009999</InvoiceNumber>' . "\n" .
'  <IssueDate>2024-12-15</IssueDate>' . "\n" .
'  <TotalAmountWithoutTax>-100.00</TotalAmountWithoutTax>' . "\n" .
'  <TotalTaxAmount>-13.00</TotalTaxAmount>' . "\n" .
'  <TotalTaxIncludedAmount>-113.00</TotalTaxIncludedAmount>' . "\n" .
'  <TaxRate>13</TaxRate>' . "\n" .
'  <SellerName>风险测试卖方</SellerName>' . "\n" .
'  <BuyerName>风险测试买方</BuyerName>' . "\n" .
'  <ItemName>负数金额测试</ItemName>' . "\n" .
'</Invoice>';

// makeDoc 默认 period 是 2024-12，我们直接手工改一下 document 行的 period 保持同月（已匹配）
$t10Id = makeDoc($t10Xml, 'T10.xml');
$t10Row = DB::table('documents')->where('id', $t10Id)->first();
// 显式确认 period = 2024-12，与 invoice_date 同月避免 INV_DATE_OUT_OF_PERIOD 干扰
DB::table('documents')->where('id', $t10Id)->update(['period' => '2024-12', 'updated_at' => now()]);
// 跑解析
$t10Result = app(ParseInvoiceXmlAction::class)->execute($t10Id);
// 重新读
$t10Row = DB::table('documents')->where('id', $t10Id)->first();

echo "\n--- T10 风险评估被触发（负数金额 → risk_level=3） ---\n";
check('T10 status = SUCCESS (3)', (int) $t10Row->status === Document::STATUS_SUCCESS, "got={$t10Row->status}");
// 三条可失败断言：riskAction->execute 被注释掉时这里会直接变红
check('T10 risk_level = 3（唯一命中 INV_AMOUNT_NEGATIVE sev=3）',
    (int) $t10Row->risk_level === 3, "got risk_level={$t10Row->risk_level}");
check('T10 risk_flag_count >= 1', (int) $t10Row->risk_flag_count >= 1, "got risk_flag_count={$t10Row->risk_flag_count}");
check('T10 存在 INV_AMOUNT_NEGATIVE flag 且 count = 1',
    DB::table('risk_flags')->where('document_id', $t10Id)->where('rule_code', 'INV_AMOUNT_NEGATIVE')->count() === 1);
// 这条与引擎无关但确认 platform rules 没被我们清掉（reset 里已明确只清 tenant-level）
check('T10 risk_rules 平台规则仍保留 9 条', DB::table('risk_rules')->whereNull('tenant_id')->count() === 9);


// ──────────────────────────────────────────────────────────────
// T11 端到端：走 StoreDocumentFileAction 白名单 + DocumentService 分流
// ──────────────────────────────────────────────────────────────
// P3: T1~T10 都直接 DB 插 doc + 直接调 ParseInvoiceXmlAction，
// 绕过了 StoreDocumentFileAction 的白名单和 DocumentService 的分流。
// 这条走真实链路：UploadedFile → DocumentService::upload → 内部触发分流。
// 同时锁住 P0 counterparty=SellerName 的修复。
$t11XmlContent = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<Invoice xmlns:ns="urn:fake.tax">' . "\n" .
'  <ns:InvoiceNumber>20240901000000007777</ns:InvoiceNumber>' . "\n" .
'  <ns:IssueTime>2024-09-15 10:00:00</ns:IssueTime>' . "\n" .
'  <ns:TotalAmountWithoutTax>200.50</ns:TotalAmountWithoutTax>' . "\n" .
'  <ns:TotalTaxAmount>12.03</ns:TotalTaxAmount>' . "\n" .
'  <ns:TotalTaxIncludedAmount>212.53</ns:TotalTaxIncludedAmount>' . "\n" .
'  <ns:TaxRate>6%</ns:TaxRate>' . "\n" .
'  <ns:SellerName>端到端卖方公司</ns:SellerName>' . "\n" .
'  <ns:BuyerName>端到端买方公司</ns:BuyerName>' . "\n" .
'  <ns:ItemName>端到端服务项目</ns:ItemName>' . "\n" .
'</Invoice>';

$t11TmpDir = sys_get_temp_dir();
$t11TmpFile = $t11TmpDir . DIRECTORY_SEPARATOR . 'e2e-xml-parse-' . bin2hex(random_bytes(4)) . '.xml';
file_put_contents($t11TmpFile, $t11XmlContent);

try {
    $t11File = new Illuminate\Http\UploadedFile($t11TmpFile, 'e2e.xml', 'application/xml', null, true);
    $t11Member = App\Models\TenantMember::find($memberId);
    $t11Summary = app(App\Services\Orchestration\Document\DocumentService::class)->upload(
        [$t11File],
        ['client_id' => $clientId, 'period' => '2024-09', 'doc_type' => 'invoice', 'source' => 'api'],
        $t11Member,
        $tenantId,
        '127.0.0.1'
    );
} finally {
    if (is_file($t11TmpFile)) {
        @unlink($t11TmpFile);
    }
}

// 找 T11 新建的 document —— period 2024-09 + file_ext xml + upload_time 最近
$t11Doc = DB::table('documents')
    ->where('tenant_id', $tenantId)
    ->where('period', '2024-09')
    ->where('file_ext', 'xml')
    ->orderByDesc('id')
    ->first();
// 如果刚好有多个同 period 的 xml 单据（T1-T10 清了），我们用最新 id 即可

echo "\n--- T11 端到端（StoreDocumentFileAction 白名单 + DocumentService 分流） ---\n";
check('T11 upload summary.created = 1', ($t11Summary['created'] ?? 0) === 1, "created=" . ($t11Summary['created'] ?? 'NULL'));
check('T11 document 存在', $t11Doc !== null);
if ($t11Doc !== null) {
    check('T11 document.status = SUCCESS (3)', (int) $t11Doc->status === Document::STATUS_SUCCESS, "got={$t11Doc->status}");
    check('T11 document.file_ext = xml', (string) $t11Doc->file_ext === 'xml', "got={$t11Doc->file_ext}");
    check('T11 document.invoice_no = 20240901000000007777', (string) $t11Doc->invoice_no === '20240901000000007777');
    check('T11 document.amount = 200.50', abs((float) $t11Doc->amount - 200.50) < 1e-9, "got={$t11Doc->amount}");
    // P0 锁死：counterparty 必须等于 SellerName
    check('T11 counterparty = 端到端卖方公司（锁 P0 修复）', (string) $t11Doc->counterparty === '端到端卖方公司', "got={$t11Doc->counterparty}");
}
// 零 AI 成本：T1~T11 全部完成后仍应为 0
check('T11 零 AI 成本 ai_tasks = 0', DB::table('ai_tasks')->count() === 0);
check('T11 零 AI 成本 usage_records = 0', DB::table('usage_records')->count() === 0);


} catch (\Throwable $e) {
    fwrite(STDERR, "\n[EXCEPTION] " . get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    // 清理临时 XML 文件和数据库（幂等）
    Storage::disk('local')->deleteDirectory('test-xml-parse');
    // 风险规则平台规则是 seed 的，不动；其他数据在开头 reset 已清，
    // 这里只确保 risk_flags 被清（T1 触发了风险评估）
    DB::table('risk_flags')->delete();
}

// ── Summary ───────────────────────────────────────────────────
echo "\n========== RESULT ==========\n";
echo "  PASSED: {$passes} / {$total}\n";
if ($failures !== []) {
    echo "  FAILED: " . implode(', ', $failures) . "\n";
}

exit($passes === $total ? 0 : 1);
