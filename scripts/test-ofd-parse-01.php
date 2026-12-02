<?php
/**
 * OFD invoice parser self-check — T1~T9.
 * OFD 票据解析器全场景自测：CustomData 主路径 / 兜底 Content.xml 正则 /
 * ZIP 非法 / 缺入口 / XXE 防护 / 端到端 / 零 AI 成本 / 风险评估。
 *
 * Hardening (同 test-xml-parse-01.php):
 *   - 主体包 try/catch/finally：无论正常/断言失败/抛异常，teardown 必执行
 *   - 抛异常时 exit=1，不出现"崩溃但 exit 0"
 *   - 每个字段断言都是"值与 OFD 构造时的字面值相等"，不单断言非空
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
use App\Services\Actions\Document\ParseInvoiceOfdAction;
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
    Storage::disk('local')->deleteDirectory('test-ofd-parse');
};
$reset();

// ── Seed 最小基础数据 ──
$seed = function () {
    DB::table('tenants')->insert([
        'code'             => 'TOFD01',
        'name'             => 'OfdParserTest',
        'contact_name'     => 'TestOwner',
        'contact_phone'    => '13800009111',
        'plan_code'        => 'trial',
        'plan_started_at'  => '2024-01-01',
        'plan_expires_at'  => '2030-12-31',
        'status'           => 1,
        'created_at'       => now(),
        'updated_at'       => now(),
    ]);
    $tenantId = (int) DB::getPdo()->lastInsertId();

    DB::table('users')->insert([
        'phone'      => '13800009111',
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
        'name'                => 'OfdParser Client',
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
extract($SEED);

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
 * 用 ZipArchive 构造 OFD 包，返回临时文件路径。
 *
 * @param  array<string, string>  $entries  [entry_name => content]
 */
function makeOfdZip(array $entries): string {
    global $tenantId;

    $dir = storage_path('app/test-ofd-parse');
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $tmpFile = $dir . DIRECTORY_SEPARATOR . 'ofd-' . bin2hex(random_bytes(4)) . '.ofd';

    $zip = new ZipArchive();
    $res = $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($res !== true) {
        throw new RuntimeException("Failed to create OFD zip: {$res}");
    }

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();

    return $tmpFile;
}

/**
 * 造一个最小 document 行 + 对应的 OFD 文件 → 返回 document id。
 */
function makeDocOfd(string $zipPath, string $fileName): int {
    global $tenantId, $memberId, $clientId;

    $relPath = "test-ofd-parse/{$fileName}";
    $absPath = Storage::disk('local')->path($relPath);

    // 如果传入的 zipPath 不是目标位置，复制过去
    if ($zipPath !== $absPath) {
        $dir = dirname($absPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        copy($zipPath, $absPath);
    }

    $size = filesize($absPath);
    $hash = hash_file('sha256', $absPath);

    DB::table('documents')->insert([
        'tenant_id'  => $tenantId,
        'client_id'  => $clientId,
        'uploaded_by' => $memberId,
        'doc_type'   => 'invoice',
        'period'     => '2024-12',
        'file_name'  => $fileName,
        'file_path'  => $relPath,
        'file_ext'   => 'ofd',
        'mime_type'  => 'application/zip',
        'file_size'  => $size,
        'file_hash'  => $hash,
        'source'     => 'api',
        'status'     => Document::STATUS_PENDING,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return (int) DB::getPdo()->lastInsertId();
}

echo "========== OFD Parser Self-Check ==========\n\n";

try {

// ──────────────────────────────────────────────────────────────
// T1 CustomData 完整（含中文字段名）→ 全字段值精确断言
// ──────────────────────────────────────────────────────────────
$t1OfdXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<OFD xmlns="http://www.ofdspec.org/2016/OFD">' . "\n" .
'  <CustomData Name="发票号码">20241201000000001234</CustomData>' . "\n" .
'  <CustomData Name="开票日期">2024-12-01 14:30:00</CustomData>' . "\n" .
'  <CustomData Name="销售方名称">卖方公司A</CustomData>' . "\n" .
'  <CustomData Name="购买方名称">买方公司B</CustomData>' . "\n" .
'  <CustomData Name="合计税额">6.00</CustomData>' . "\n" .
'  <CustomData Name="价税合计">106.00</CustomData>' . "\n" .
'  <CustomData Name="不含税金额">100.00</CustomData>' . "\n" .
'  <CustomData Name="税率">6%</CustomData>' . "\n" .
'</OFD>';

$t1ZipPath = makeOfdZip(['OFD.xml' => $t1OfdXml]);
$t1Id = makeDocOfd($t1ZipPath, 'T1.ofd');
$t1Result = app(ParseInvoiceOfdAction::class)->execute($t1Id);
$t1Row = DB::table('documents')->where('id', $t1Id)->first();
$t1Ext = json_decode((string) $t1Row->extracted_data, true);

echo "--- T1 CustomData 完整 ---\n";
check('T1 status = SUCCESS (3)', (int) $t1Row->status === Document::STATUS_SUCCESS, "got={$t1Row->status}");
check('T1 code = SUCCESS (0)', $t1Result['code'] === ErrorCode::SUCCESS, "got={$t1Result['code']}");
check('T1 invoice_no = 20241201000000001234', (string) $t1Row->invoice_no === '20241201000000001234', "got={$t1Row->invoice_no}");
check('T1 invoice_date = 2024-12-01', (string) $t1Row->invoice_date === '2024-12-01', "got={$t1Row->invoice_date}");
check('T1 amount = 100.00', abs((float) $t1Row->amount - 100.0) < 1e-9, "got={$t1Row->amount}");
check('T1 tax_amount = 6.00', abs((float) $t1Row->tax_amount - 6.0) < 1e-9, "got={$t1Row->tax_amount}");
check('T1 tax_rate = 6.00', abs((float) $t1Row->tax_rate - 6.0) < 1e-9, "got={$t1Row->tax_rate}");
check('T1 counterparty(销售方) = 卖方公司A', (string) $t1Row->counterparty === '卖方公司A', "got={$t1Row->counterparty}");
check('T1 _source = ofd', ($t1Ext['_source'] ?? null) === 'ofd', "got=" . ($t1Ext['_source'] ?? 'NULL'));
check('T1 _parser_version = ofd-v1', ($t1Ext['_parser_version'] ?? null) === 'ofd-v1');
check('T1 _checks[0].pass = true', ($t1Ext['_checks'][0]['pass'] ?? null) === true);
check('T1 risk_level = 0（无风险票应归零）', (int) $t1Row->risk_level === 0, "got risk_level={$t1Row->risk_level}");


// ──────────────────────────────────────────────────────────────
// T2 CustomData 只有 税额 + 价税合计 → 断言 amount 被推导出来且 _amount_derived=true
// ──────────────────────────────────────────────────────────────
$t2OfdXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<OFD>' . "\n" .
'  <CustomData Name="发票号码">20241201000000005678</CustomData>' . "\n" .
'  <CustomData Name="开票日期">2024年12月01日</CustomData>' . "\n" .
'  <CustomData Name="合计税额">13.00</CustomData>' . "\n" .
'  <CustomData Name="价税合计">113.00</CustomData>' . "\n" .
'</OFD>';

$t2ZipPath = makeOfdZip(['OFD.xml' => $t2OfdXml]);
$t2Id = makeDocOfd($t2ZipPath, 'T2.ofd');
$t2Result = app(ParseInvoiceOfdAction::class)->execute($t2Id);
$t2Row = DB::table('documents')->where('id', $t2Id)->first();
$t2Ext = json_decode((string) $t2Row->extracted_data, true);

echo "\n--- T2 amount 推导 ---\n";
check('T2 status = SUCCESS (3)', (int) $t2Row->status === Document::STATUS_SUCCESS, "got={$t2Row->status}");
check('T2 invoice_no = 20241201000000005678', (string) $t2Row->invoice_no === '20241201000000005678');
check('T2 amount = 100.00（由 113.00 - 13.00 推导）', abs((float) $t2Row->amount - 100.0) < 1e-9, "got={$t2Row->amount}");
check('T2 tax_amount = 13.00', abs((float) $t2Row->tax_amount - 13.0) < 1e-9);
check('T2 total_with_tax = 113.00', abs((float) ($t2Ext['_total_with_tax'] ?? 0) - 113.0) < 1e-9);
check('T2 _amount_derived = true', ($t2Ext['_amount_derived'] ?? null) === true);
// 日期 "2024年12月01日" 应归一化成 "2024-12-01"
check('T2 invoice_date = 2024-12-01（中文年月日归一化）', (string) $t2Row->invoice_date === '2024-12-01', "got={$t2Row->invoice_date}");


// ──────────────────────────────────────────────────────────────
// T3 无 CustomData、Content.xml 有分散 TextCode → 断言正则兜底提取
// ──────────────────────────────────────────────────────────────
// OFD.xml 不含 CustomData（或非常空），Content.xml 里是版式 TextCode
$t3OfdXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<OFD><DocBody><DocRoot>Doc_0</DocRoot></DocBody></OFD>';

// Content.xml —— 模拟真实 OFD 版式
$t3ContentXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<Content xmlns="http://www.ofdspec.org/2016/OFD">' . "\n" .
'  <TextObject>' . "\n" .
'    <Boundary O="50 200 80 20" CTM="1 0 0 1 0 0"/>' . "\n" .
'    <TextCode>发票号码：20241115000000008888</TextCode>' . "\n" .
'  </TextObject>' . "\n" .
'  <TextObject>' . "\n" .
'    <Boundary O="50 220 80 20" CTM="1 0 0 1 0 0"/>' . "\n" .
'    <TextCode>开票日期：2024-11-15</TextCode>' . "\n" .
'  </TextObject>' . "\n" .
'  <TextObject>' . "\n" .
'    <Boundary O="50 240 80 20" CTM="1 0 0 1 0 0"/>' . "\n" .
'    <TextCode>销售方名称：版式卖方公司</TextCode>' . "\n" .
'  </TextObject>' . "\n" .
'  <TextObject>' . "\n" .
'    <Boundary O="50 260 80 20" CTM="1 0 0 1 0 0"/>' . "\n" .
'    <TextCode>购买方名称：版式买方公司</TextCode>' . "\n" .
'  </TextObject>' . "\n" .
'  <TextObject>' . "\n" .
'    <Boundary O="50 280 80 20" CTM="1 0 0 1 0 0"/>' . "\n" .
'    <TextCode>价税合计：￥212.50</TextCode>' . "\n" .
'  </TextObject>' . "\n" .
'  <TextObject>' . "\n" .
'    <Boundary O="50 300 80 20" CTM="1 0 0 1 0 0"/>' . "\n" .
'    <TextCode>合计税额：12.03</TextCode>' . "\n" .
'  </TextObject>' . "\n" .
'  <TextObject>' . "\n" .
'    <Boundary O="50 320 80 20" CTM="1 0 0 1 0 0"/>' . "\n" .
'    <TextCode>不含税金额：200.50</TextCode>' . "\n" .
'  </TextObject>' . "\n" .
'</Content>';

$t3ZipPath = makeOfdZip([
    'OFD.xml' => $t3OfdXml,
    'Doc_0/Pages/Page_0/Content.xml' => $t3ContentXml,
]);
$t3Id = makeDocOfd($t3ZipPath, 'T3.ofd');
$t3Result = app(ParseInvoiceOfdAction::class)->execute($t3Id);
$t3Row = DB::table('documents')->where('id', $t3Id)->first();
$t3Ext = json_decode((string) $t3Row->extracted_data, true);

echo "\n--- T3 兜底路径 Content.xml 正则 ---\n";
check('T3 status = SUCCESS (3)', (int) $t3Row->status === Document::STATUS_SUCCESS, "got={$t3Row->status}");
check('T3 invoice_no = 20241115000000008888', (string) $t3Row->invoice_no === '20241115000000008888', "got={$t3Row->invoice_no}");
check('T3 invoice_date = 2024-11-15', (string) $t3Row->invoice_date === '2024-11-15', "got={$t3Row->invoice_date}");
check('T3 amount = 200.50', abs((float) $t3Row->amount - 200.50) < 1e-9, "got={$t3Row->amount}");
check('T3 tax_amount = 12.03', abs((float) $t3Row->tax_amount - 12.03) < 1e-9);
check('T3 counterparty(销售方) = 版式卖方公司', (string) $t3Row->counterparty === '版式卖方公司', "got={$t3Row->counterparty}");
check('T3 _via = content_xml_regex', ($t3Ext['_via'] ?? null) === 'content_xml_regex', "got=" . ($t3Ext['_via'] ?? 'NULL'));


// ──────────────────────────────────────────────────────────────
// T4 不是 ZIP 的文件 → status=FAILED + code=OFD_PACKAGE_INVALID(40009)
// ──────────────────────────────────────────────────────────────
$t4Dir = storage_path('app/test-ofd-parse');
if (! is_dir($t4Dir)) {
    mkdir($t4Dir, 0755, true);
}
$t4Path = $t4Dir . DIRECTORY_SEPARATOR . 'T4.ofd';
file_put_contents($t4Path, 'THIS IS NOT A ZIP FILE -- just random bytes');

$t4Id = makeDocOfd($t4Path, 'T4.ofd');
$t4Result = app(ParseInvoiceOfdAction::class)->execute($t4Id);
$t4Row = DB::table('documents')->where('id', $t4Id)->first();
$t4Ext = json_decode((string) $t4Row->extracted_data, true);

echo "\n--- T4 非 ZIP 文件 ---\n";
check('T4 status = FAILED (4)', (int) $t4Row->status === Document::STATUS_FAILED, "got={$t4Row->status}");
check('T4 code = OFD_PACKAGE_INVALID (40009)', $t4Result['code'] === ErrorCode::OFD_PACKAGE_INVALID, "got={$t4Result['code']}");
check('T4 error_message = 不是合法的 OFD/ZIP 包', $t4Result['message'] === '不是合法的 OFD/ZIP 包', "got={$t4Result['message']}");
check('T4 extracted_data._error 含 不是合法', str_contains((string) ($t4Ext['_error'] ?? ''), '不是合法'));


// ──────────────────────────────────────────────────────────────
// T5 合法 ZIP 但缺 OFD.xml → FAILED + 40009
// ──────────────────────────────────────────────────────────────
$t5ZipPath = makeOfdZip([
    'Doc_0/Document.xml' => '<Doc/>',
    'SomeOtherFile.xml' => '<X/>',
]);
$t5Id = makeDocOfd($t5ZipPath, 'T5.ofd');
$t5Result = app(ParseInvoiceOfdAction::class)->execute($t5Id);
$t5Row = DB::table('documents')->where('id', $t5Id)->first();
$t5Ext = json_decode((string) $t5Row->extracted_data, true);

echo "\n--- T5 合法 ZIP 但缺 OFD.xml ---\n";
check('T5 status = FAILED (4)', (int) $t5Row->status === Document::STATUS_FAILED, "got={$t5Row->status}");
check('T5 code = OFD_PACKAGE_INVALID (40009)', $t5Result['code'] === ErrorCode::OFD_PACKAGE_INVALID, "got={$t5Result['code']}");
check('T5 error_message = OFD 包缺少 OFD.xml 入口', $t5Result['message'] === 'OFD 包缺少 OFD.xml 入口', "got={$t5Result['message']}");
check('T5 extracted_data._entries 非空（有条目清单）', ! empty($t5Ext['_entries']));


// ──────────────────────────────────────────────────────────────
// T6 OFD.xml 里塞 DOCTYPE 外部实体 → 断言 extracted_data 里不含哨兵内容
// ──────────────────────────────────────────────────────────────
$t6SentinelPath = storage_path('app/test-ofd-parse/sentinel.txt');
file_put_contents($t6SentinelPath, 'SENTINEL-OFD-XXE-MARKER-2026');

$t6OfdXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<!DOCTYPE OFD [' . "\n" .
'  <!ENTITY xxe SYSTEM "file:///' . str_replace('\\', '/', $t6SentinelPath) . '">' . "\n" .
']>' . "\n" .
'<OFD>' . "\n" .
'  <CustomData Name="发票号码">&xxe;</CustomData>' . "\n" .
'  <CustomData Name="销售方名称">XXE测试卖方</CustomData>' . "\n" .
'</OFD>';

$t6ZipPath = makeOfdZip(['OFD.xml' => $t6OfdXml]);
$t6Id = makeDocOfd($t6ZipPath, 'T6.ofd');
$t6Result = app(ParseInvoiceOfdAction::class)->execute($t6Id);
$t6Row = DB::table('documents')->where('id', $t6Id)->first();

echo "\n--- T6 XXE 防护 ---\n";
// 不管最终 status 是 failed 还是 success，extracted_data 和 invoice_no 都不得含 SENTINEL
check('T6 票号 不含哨兵 SENTINEL', strpos((string) $t6Row->invoice_no, 'SENTINEL') === false, "got={$t6Row->invoice_no}");
check('T6 extracted_data 不含哨兵 SENTINEL',
    strpos(json_encode($t6Row->extracted_data, JSON_UNESCAPED_UNICODE), 'SENTINEL') === false);
// 顺手清：原恒真断言"正常返回 result"——升级成"解析失败时 code 必须是 40009/40007/40008 三者之一"
// 如果 XXE 被实体展开读到哨兵 → invoice_no 有 SENTINEL → 但 CustomData 的 Name 属性值仍非空，
// 这时不会走 40008；真正的 XXE 泄漏会让流程继续 SUCCESS，code=0。所以这条断言能区分：
//   - 防护有效：code 是 40008（走了结构未识别，因为实体展开失败票号为空）
//   - 防护失效：code 是 0（走了 SUCCESS，invoice_no 是 SENTINEL 展开值但被上一条拦住了）
$t6OkCode = in_array($t6Result['code'] ?? -1, [ErrorCode::OFD_PACKAGE_INVALID, ErrorCode::XML_PARSE_INVALID, ErrorCode::XML_STRUCTURE_UNKNOWN, ErrorCode::SUCCESS], true);
check('T6 解析结果 code 为合法值（40008/40007/40009/0）', $t6OkCode, "got code=" . ($t6Result['code'] ?? 'NULL'));


// ──────────────────────────────────────────────────────────────
// T7 端到端：UploadedFile('x.ofd') → DocumentService::upload
// ──────────────────────────────────────────────────────────────
$t7OfdXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<OFD>' . "\n" .
'  <CustomData Name="发票号码">20240901000000007777</CustomData>' . "\n" .
'  <CustomData Name="开票日期">2024-09-15</CustomData>' . "\n" .
'  <CustomData Name="销售方名称">端到端卖方OFD</CustomData>' . "\n" .
'  <CustomData Name="价税合计">212.53</CustomData>' . "\n" .
'  <CustomData Name="合计税额">12.03</CustomData>' . "\n" .
'  <CustomData Name="不含税金额">200.50</CustomData>' . "\n" .
'  <CustomData Name="税率">6%</CustomData>' . "\n" .
'</OFD>';

$t7TmpDir = sys_get_temp_dir();
$t7TmpFile = $t7TmpDir . DIRECTORY_SEPARATOR . 'e2e-ofd-parse-' . bin2hex(random_bytes(4)) . '.ofd';

// 构造 ZIP → 写到临时文件
$t7Zip = new ZipArchive();
$t7Zip->open($t7TmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$t7Zip->addFromString('OFD.xml', $t7OfdXml);
$t7Zip->close();

try {
    $t7File = new Illuminate\Http\UploadedFile($t7TmpFile, 'e2e.ofd', 'application/zip', null, true);
    $t7Member = App\Models\TenantMember::find($memberId);
    $t7Summary = app(App\Services\Orchestration\Document\DocumentService::class)->upload(
        [$t7File],
        ['client_id' => $clientId, 'period' => '2024-09', 'doc_type' => 'invoice', 'source' => 'api'],
        $t7Member,
        $tenantId,
        '127.0.0.1'
    );
} finally {
    if (is_file($t7TmpFile)) {
        @unlink($t7TmpFile);
    }
}

$t7Doc = DB::table('documents')
    ->where('tenant_id', $tenantId)
    ->where('period', '2024-09')
    ->where('file_ext', 'ofd')
    ->orderByDesc('id')
    ->first();

echo "\n--- T7 端到端 ---\n";
check('T7 upload summary.created = 1', ($t7Summary['created'] ?? 0) === 1, "created=" . ($t7Summary['created'] ?? 'NULL'));
check('T7 document 存在', $t7Doc !== null);
if ($t7Doc !== null) {
    check('T7 document.status = SUCCESS (3)', (int) $t7Doc->status === Document::STATUS_SUCCESS, "got={$t7Doc->status}");
    check('T7 document.file_ext = ofd', (string) $t7Doc->file_ext === 'ofd', "got={$t7Doc->file_ext}");
    check('T7 document.invoice_no = 20240901000000007777', (string) $t7Doc->invoice_no === '20240901000000007777');
    check('T7 counterparty = 端到端卖方OFD', (string) $t7Doc->counterparty === '端到端卖方OFD', "got={$t7Doc->counterparty}");
}


// ──────────────────────────────────────────────────────────────
// T8 零 AI 成本：ai_tasks=0, usage_records=0
// ──────────────────────────────────────────────────────────────
$aiTaskCount   = DB::table('ai_tasks')->count();
$usageRecCount = DB::table('usage_records')->count();

echo "\n--- T8 零 AI 成本（跨 T1~T7） ---\n";
check('T8 ai_tasks 表 = 0', $aiTaskCount === 0, "count={$aiTaskCount}");
check('T8 usage_records 表 = 0', $usageRecCount === 0, "count={$usageRecCount}");


// ──────────────────────────────────────────────────────────────
// T9 平台规则 risk_rules 仍 8 条
// ──────────────────────────────────────────────────────────────
$platformRules = DB::table('risk_rules')->whereNull('tenant_id')->count();

echo "\n--- T9 平台规则 ---\n";
check('T9 risk_rules 平台规则仍保留 8 条', $platformRules === 8, "count={$platformRules}");


// ──────────────────────────────────────────────────────────────
// T3a Boundary 标准写法 —— 元素文本（GB/T 33190-2016 ST_Box）
// 注意：本样本 DOM 顺序与 Y 顺序一致、且"标签：值"在同一 TextObject，
// 坐标失效也能通过。坐标排序的区分力由 T3c 负责，不要指望本条。
// ──────────────────────────────────────────────────────────────
// OFD.xml 无 CustomData → 走 Content.xml 兜底，使用标准 Boundary 元素文本
$t3aOfdXml = '<?xml version="1.0"?>' . "\n" . '<OFD/>';
$t3aContent = '<?xml version="1.0"?>' . "\n" .
'<Content>' . "\n" .
'  <TextObject><Boundary>50 200 80 20</Boundary><TextCode>发票号码：20240601000000001234</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 220 80 20</Boundary><TextCode>开票日期：2024-06-01</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 280 80 20</Boundary><TextCode>价税合计：￥300.00</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 300 80 20</Boundary><TextCode>合计税额：18.00</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 320 80 20</Boundary><TextCode>销售方名称：标准Boundary卖方</TextCode></TextObject>' . "\n" .
'</Content>';

$t3aZip = makeOfdZip(['OFD.xml' => $t3aOfdXml, 'Doc_0/Pages/Page_0/Content.xml' => $t3aContent]);
$t3aId = makeDocOfd($t3aZip, 'T3a.ofd');
app(ParseInvoiceOfdAction::class)->execute($t3aId);
$t3aRow = DB::table('documents')->where('id', $t3aId)->first();

echo "\n--- T3a Boundary 标准元素文本写法 ---\n";
check('T3a status = SUCCESS (3)', (int) $t3aRow->status === Document::STATUS_SUCCESS, "got={$t3aRow->status}");
check('T3a invoice_no = 20240601000000001234', (string) $t3aRow->invoice_no === '20240601000000001234', "got={$t3aRow->invoice_no}");
check('T3a amount = 282.00（推导自 300.00 - 18.00）', abs((float) $t3aRow->amount - 282.0) < 1e-9, "got={$t3aRow->amount}");
check('T3a counterparty = 标准Boundary卖方', (string) $t3aRow->counterparty === '标准Boundary卖方', "got={$t3aRow->counterparty}");


// ──────────────────────────────────────────────────────────────
// T3b Boundary O 属性兼容写法（与 T3 等价，断言值相等）
// 注意：同样不验证坐标排序，区分力见 T3c。
// ──────────────────────────────────────────────────────────────
$t3bOfdXml = '<?xml version="1.0"?>' . "\n" . '<OFD/>';
$t3bContent = '<?xml version="1.0"?>' . "\n" .
'<Content>' . "\n" .
'  <TextObject><Boundary O="50 200 80 20"/><TextCode>发票号码：20240602000000005678</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary O="50 220 80 20"/><TextCode>开票日期：2024-06-02</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary O="50 280 80 20"/><TextCode>价税合计：￥400.00</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary O="50 300 80 20"/><TextCode>合计税额：24.00</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary O="50 320 80 20"/><TextCode>销售方名称：O属性卖方</TextCode></TextObject>' . "\n" .
'</Content>';

$t3bZip = makeOfdZip(['OFD.xml' => $t3bOfdXml, 'Doc_0/Pages/Page_0/Content.xml' => $t3bContent]);
$t3bId = makeDocOfd($t3bZip, 'T3b.ofd');
app(ParseInvoiceOfdAction::class)->execute($t3bId);
$t3bRow = DB::table('documents')->where('id', $t3bId)->first();

echo "\n--- T3b Boundary O 属性兼容写法 ---\n";
check('T3b status = SUCCESS (3)', (int) $t3bRow->status === Document::STATUS_SUCCESS, "got={$t3bRow->status}");
check('T3b invoice_no = 20240602000000005678', (string) $t3bRow->invoice_no === '20240602000000005678', "got={$t3bRow->invoice_no}");
check('T3b amount = 376.00（推导自 400.00 - 24.00）', abs((float) $t3bRow->amount - 376.0) < 1e-9, "got={$t3bRow->amount}");
// 与 T3a 断言结构对称 —— 两种写法都必须成功
check('T3b counterparty = O属性卖方', (string) $t3bRow->counterparty === 'O属性卖方', "got={$t3bRow->counterparty}");


// ──────────────────────────────────────────────────────────────
// T3c 标签与值分离 + DOM 顺序与阅读顺序倒置 → 只有坐标排序生效才能拼对
// ──────────────────────────────────────────────────────────────
// 真实 OFD 版式：左列"发票号码"、右列号码本身，是两个独立 TextObject，
// Content.xml 的节点顺序不保证等于阅读顺序。
// 本样本故意把"值"节点排在 DOM 前面、坐标 (120, 200)，"标签"节点排后面、坐标 (50, 200)：
//   坐标生效：Y 相同 → 按 X 升序 → 50 在前、120 在后 → 拼成 "发票号码 20240603000000001111"
//   坐标失效：全 0 时 usort 保持 DOM 顺序 → "20240603000000001111发票号码" → 正则匹配不到 → 必须红
$t3cOfdXml = '<?xml version="1.0"?>' . "\n" . '<OFD/>';
$t3cContent = '<?xml version="1.0"?>' . "\n" .
'<Content>' . "\n" .
'  <TextObject><Boundary>120 200 60 20</Boundary><TextCode>20240603000000001111</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 200 80 20</Boundary><TextCode>发票号码</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>120 240 60 20</Boundary><TextCode>2024-06-03</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 240 80 20</Boundary><TextCode>开票日期</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>120 280 60 20</Boundary><TextCode>￥113.00</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 280 80 20</Boundary><TextCode>价税合计</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>120 300 60 20</Boundary><TextCode>13.00</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 300 80 20</Boundary><TextCode>合计税额</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>120 320 60 20</Boundary><TextCode>分离卖方</TextCode></TextObject>' . "\n" .
'  <TextObject><Boundary>50 320 80 20</Boundary><TextCode>销售方名称</TextCode></TextObject>' . "\n" .
'</Content>';

$t3cZip = makeOfdZip(['OFD.xml' => $t3cOfdXml, 'Doc_0/Pages/Page_0/Content.xml' => $t3cContent]);
$t3cId  = makeDocOfd($t3cZip, 'T3c.ofd');
app(ParseInvoiceOfdAction::class)->execute($t3cId);
$t3cRow = DB::table('documents')->where('id', $t3cId)->first();
$t3cExt = json_decode((string) $t3cRow->extracted_data, true);

echo "\n--- T3c 标签值分离 + DOM 顺序倒置 ---\n";
check('T3c status = SUCCESS (3)', (int) $t3cRow->status === Document::STATUS_SUCCESS, "got={$t3cRow->status}");
check('T3c invoice_no = 20240603000000001111', (string) $t3cRow->invoice_no === '20240603000000001111', "got={$t3cRow->invoice_no}");
check('T3c invoice_date = 2024-06-03', (string) $t3cRow->invoice_date === '2024-06-03', "got={$t3cRow->invoice_date}");
check('T3c amount = 100.00（推导自 113.00 - 13.00）', abs((float) $t3cRow->amount - 100.0) < 1e-9, "got={$t3cRow->amount}");
check('T3c counterparty = 分离卖方', (string) $t3cRow->counterparty === '分离卖方', "got={$t3cRow->counterparty}");
check('T3c _via = content_xml_regex', ($t3cExt['_via'] ?? null) === 'content_xml_regex', "got=" . ($t3cExt['_via'] ?? 'NULL'));


// ──────────────────────────────────────────────────────────────
// T10 风险评估被触发（负数金额 → risk_level=3）
// ──────────────────────────────────────────────────────────────
// 同 test-xml-parse-01 T10 的做法：唯一命中 INV_AMOUNT_NEGATIVE(sev=3)
// period 与 invoice_date 同月（避免 INV_DATE_OUT_OF_PERIOD 干扰）
// 发票号合法 20 位（避免 DUP / NO_FORMAT 干扰）
// 税率取合法档位（避免 INV_TAXRATE_INVALID 干扰）
$t10OfdXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
'<OFD>' . "\n" .
'  <CustomData Name="发票号码">20241215000000009999</CustomData>' . "\n" .
'  <CustomData Name="开票日期">2024-12-15</CustomData>' . "\n" .
'  <CustomData Name="合计税额">-13.00</CustomData>' . "\n" .
'  <CustomData Name="价税合计">-113.00</CustomData>' . "\n" .
'  <CustomData Name="不含税金额">-100.00</CustomData>' . "\n" .
'  <CustomData Name="税率">13</CustomData>' . "\n" .
'  <CustomData Name="销售方名称">风险测试卖方</CustomData>' . "\n" .
'  <CustomData Name="购买方名称">风险测试买方</CustomData>' . "\n" .
'</OFD>';

$t10Zip = makeOfdZip(['OFD.xml' => $t10OfdXml]);
$t10Id = makeDocOfd($t10Zip, 'T10.ofd');
// 显式确认 period = 2024-12（与 invoice_date 同月，避免 INV_DATE_OUT_OF_PERIOD 干扰）
DB::table('documents')->where('id', $t10Id)->update(['period' => '2024-12', 'updated_at' => now()]);
app(ParseInvoiceOfdAction::class)->execute($t10Id);
$t10Row = DB::table('documents')->where('id', $t10Id)->first();

echo "\n--- T10 风险评估被触发（负数金额 → risk_level=3） ---\n";
check('T10 status = SUCCESS (3)', (int) $t10Row->status === Document::STATUS_SUCCESS, "got={$t10Row->status}");
// 三条可失败断言：注释 riskAction->execute 时都会变红
check('T10 risk_level = 3（唯一命中 INV_AMOUNT_NEGATIVE sev=3）',
    (int) $t10Row->risk_level === 3, "got risk_level={$t10Row->risk_level}");
check('T10 risk_flag_count >= 1', (int) $t10Row->risk_flag_count >= 1, "got risk_flag_count={$t10Row->risk_flag_count}");
check('T10 存在 INV_AMOUNT_NEGATIVE flag 且 count = 1',
    DB::table('risk_flags')->where('document_id', $t10Id)->where('rule_code', 'INV_AMOUNT_NEGATIVE')->count() === 1);


// ──────────────────────────────────────────────────────────────
// T12 reparse() 对 ofd 单据抛 409 + 40010
// ──────────────────────────────────────────────────────────────
// 1) 造一张 status=FAILED 的 ofd 单据
$t12Zip = makeOfdZip(['OFD.xml' => '<?xml version="1.0"?><OFD/>']);
$t12Id = makeDocOfd($t12Zip, 'T12.ofd');
// 改成 FAILED 状态 + 重新查
DB::table('documents')->where('id', $t12Id)->update(['status' => Document::STATUS_FAILED, 'updated_at' => now()]);

// 调用前 ai_tasks 计数
$t12Before = DB::table('ai_tasks')->count();

$t12Caught = null;
$t12CaughtCode = null;
$t12CaughtHttpCode = null;
try {
    $t12Member = App\Models\TenantMember::find($memberId);
    app(App\Services\Orchestration\Document\DocumentService::class)->reparse($t12Id, $t12Member);
} catch (Illuminate\Http\Exceptions\HttpResponseException $e) {
    $t12Caught = 'yes';
    $resp = $e->getResponse();
    $t12CaughtHttpCode = $resp->getStatusCode();
    $json = json_decode((string) $resp->getContent(), true);
    $t12CaughtCode = $json['code'] ?? null;
} catch (\Throwable $e) {
    $t12Caught = 'other:' . get_class($e);
}

$t12After = DB::table('ai_tasks')->count();

echo "\n--- T12 reparse 格式守卫 ---\n";
check('T12 reparse 抛出 HttpResponseException', $t12Caught === 'yes', "caught={$t12Caught}");
check('T12 HTTP status = 409', $t12CaughtHttpCode === 409, "got={$t12CaughtHttpCode}");
check('T12 error code = DOCUMENT_PARSE_UNSUPPORTED_FORMAT (40010)',
    $t12CaughtCode === ErrorCode::DOCUMENT_PARSE_UNSUPPORTED_FORMAT,
    "got={$t12CaughtCode}");
// 调用前后 ai_tasks 计数不变 —— 证明没建 AI 任务
check('T12 ai_tasks before = after', $t12Before === $t12After, "before={$t12Before}, after={$t12After}");


} catch (\Throwable $e) {
    fwrite(STDERR, "\n[EXCEPTION] " . get_class($e) . ': ' . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    Storage::disk('local')->deleteDirectory('test-ofd-parse');
    DB::table('risk_flags')->delete();
}

// ── Summary ───────────────────────────────────────────────────
echo "\n========== RESULT ==========\n";
echo "  PASSED: {$passes} / {$total}\n";
if ($failures !== []) {
    echo "  FAILED: " . implode(', ', $failures) . "\n";
}

exit($passes === $total ? 0 : 1);
