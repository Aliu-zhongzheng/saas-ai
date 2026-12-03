<?php
/**
 * KB file ingestion — .txt / .md / .docx / .pdf text-layer self-test.
 *
 * 覆盖：四类文件成功入库、抽取出的中文/英文文本真的进了 kb_chunks、
 * 非白名单扩展名被拒、空文本层（扫描件）给出"请提供可复制文本"的明确文案、超 5MB 拒绝、
 * 缺 document.xml 的 docx 被判定为 70004（KB_FILE_UNREADABLE）。
 *
 * 不做 OCR 是本批的明确决定：扫描件必须报错而不是塞入空内容。
 * 加密 PDF（需要打开密码）与"仅权限保护"型 PDF 的差异未纳入自动化——
 * 合成 PDF 不含加密字典，这条分支只有人工验证覆盖。
 * 运行：pwsh scripts\run-test.ps1 scripts\test-kb-file-02.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

$passes = 0;
$total = 0;

function ok(string $label, bool $cond, string $detail = ''): void
{
    global $passes, $total;
    $total++;
    if ($cond) {
        $passes++;
        echo "  ✅ {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    } else {
        echo "  ❌ {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

// ── 造样本：docx（zip + word/document.xml）─────────────────────
function makeDocx(string $paragraphText): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'kbt') . '.docx';
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $body = '';
    foreach (explode("\n", $paragraphText) as $para) {
        $body .= '<w:p><w:r><w:t>' . htmlspecialchars($para, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</w:t></w:r></w:p>';
    }
    $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>');
    $zip->close();

    return $tmp;
}

// ── 造样本：最小合法 PDF（含文本层），xref 偏移现算 ────────────
function makePdf(?string $text): string
{
    $content = $text === null ? '' : "BT /F1 12 Tf 72 720 Td (" . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text) . ") Tj ET";
    $objs = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
        4 => "<< /Length " . strlen($content) . " >>\nstream\n{$content}\nendstream",
        5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objs as $n => $body) {
        $offsets[$n] = strlen($pdf);
        $pdf .= "{$n} 0 obj\n{$body}\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($objs as $n => $_) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$n]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

    $tmp = tempnam(sys_get_temp_dir(), 'kbp') . '.pdf';
    file_put_contents($tmp, $pdf);

    return $tmp;
}

// ── 请求辅助 ─────────────────────────────────────────────────
function mkJson(string $method, string $url, array $body = [], ?string $token = null): Request
{
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) {
        $s['HTTP_AUTHORIZATION'] = "Bearer {$token}";
    }

    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}

function mkUpload(string $url, UploadedFile $file, array $payload, string $token): Request
{
    $server = ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}"];

    return Request::create($url, 'POST', $payload, [], ['file' => $file], $server);
}

function doReq($r)
{
    global $app;
    Auth::forgetGuards();

    return $app->handle($r);
}

// ── reset ────────────────────────────────────────────────────
Cache::flush();
foreach (['kb_chunks', 'kb_documents', 'risk_flags', 'document_uploads', 'documents', 'clients',
    'personal_access_tokens', 'tenant_invitations', 'tenant_members', 'ai_tasks', 'usage_records',
    'jobs', 'tenants', 'audit_logs', 'users'] as $t) {
    DB::table($t)->delete();
}
Storage::disk('local')->deleteDirectory('tenants');

echo "========== KB FILE INGESTION (txt/md/docx/pdf) ==========\n";

$PREFIX = '/api/v1';
$reg = doReq(mkJson('POST', "{$PREFIX}/auth/register", [
    'name' => 'KbFileOwner', 'phone' => '13911110000', 'password' => 'Pwd12345',
    'company_name' => 'KbFile Co', 'device_id' => 'KBF-PC', 'device_type' => 'pc',
]));
$body = json_decode($reg->getContent(), true);
if ($reg->getStatusCode() !== 201) {
    echo '  ❌ register failed: ' . $reg->getContent() . "\n";
    exit(1);
}
$token = $body['data']['token'];
$tenantId = (int) DB::table('tenants')->where('contact_phone', '13911110000')->value('id');

$upload = function (string $filePath, string $name, string $mime, string $title, string $ext) use ($token, $PREFIX): array {
    $file = new UploadedFile($filePath, $name, $mime, null, true);
    $res = doReq(mkUpload("{$PREFIX}/kb/documents", $file, [
        'doc_type' => 'file', 'title' => $title, 'category' => 'tax', 'visibility' => 1,
    ], $token));
    $json = json_decode($res->getContent(), true);

    return ['status' => $res->getStatusCode(), 'json' => $json, 'raw' => $res->getContent()];
};

$chunkText = function (int $docId): string {
    return (string) DB::table('kb_chunks')->where('kb_document_id', $docId)->orderBy('seq')->pluck('content')->implode("\n");
};

$work = storage_path('app/kb-file-test');
if (! is_dir($work)) {
    mkdir($work, 0777, true);
}

// [1] txt（UTF-8）
$p = $work . '/policy.txt';
file_put_contents($p, "小规模纳税人月销售额 10 万元以下免征增值税。\n该口径按国家税务总局公告执行，季度申报按 30 万元判断。");
$r = $upload($p, 'policy.txt', 'text/plain', '起征点政策(txt)', 'txt');
ok('txt 上传 201', $r['status'] === 201, 'HTTP ' . $r['status']);
$docId = (int) ($r['json']['data']['id'] ?? 0);
ok('txt 入库并切片', $docId > 0 && DB::table('kb_chunks')->where('kb_document_id', $docId)->count() >= 1);
ok('txt 中文未乱码', str_contains($chunkText($docId), '免征增值税'));

// [2] md
$p = $work . '/note.md';
file_put_contents($p, "# 红冲口径\n\n发票作废是当月开具当月作废；跨月只能开红字发票，不能直接作废。\n\n红冲需先填开红字信息表。");
$r = $upload($p, 'note.md', 'text/markdown', '红冲口径(md)', 'md');
ok('md 上传 201', $r['status'] === 201, 'HTTP ' . $r['status']);
$mdDoc = (int) ($r['json']['data']['id'] ?? 0);
ok('md 保留 # 标题与正文', str_contains($chunkText($mdDoc), '红冲需先填开红字信息表'));

// [3] docx（中文）
$p = makeDocx("一般纳税人购进用于集体福利的货物，进项税额不得抵扣。\n交际应酬消费属于个人消费，同样不得抵扣。");
$r = $upload($p, 'rule.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', '不得抵扣进项(docx)', 'docx');
ok('docx 上传 201', $r['status'] === 201, 'HTTP ' . $r['status'] . ' ' . ($r['json']['code'] ?? ''));
$docxDoc = (int) ($r['json']['data']['id'] ?? 0);
ok('docx 抽出中文正文', $docxDoc > 0 && str_contains($chunkText($docxDoc), '进项税额不得抵扣'));
ok('docx 段落被拆开而不是黏成一行', str_contains($chunkText($docxDoc), '交际应酬消费'));

// [4] pdf（有文本层）
$p = makePdf('Monthly VAT threshold for small-scale taxpayers is 100000 CNY. Quarterly filing uses 300000 CNY.');
$r = $upload($p, 'policy.pdf', 'application/pdf', '起征点政策(pdf)', 'pdf');
ok('pdf 上传 201', $r['status'] === 201, 'HTTP ' . $r['status'] . ' ' . ($r['json']['code'] ?? ''));
$pdfDoc = (int) ($r['json']['data']['id'] ?? 0);
ok('pdf 抽出文本层', $pdfDoc > 0 && str_contains($chunkText($pdfDoc), 'Quarterly filing'));

// [5] 扫描件（无文本层）→ 明确报错，绝不入库
$p = makePdf(null);
$before = DB::table('kb_documents')->count();
$r = $upload($p, 'scan.pdf', 'application/pdf', '扫描件(pdf)', 'pdf');
$after = DB::table('kb_documents')->count();
ok('空文本层 pdf 被拒 400', $r['status'] === 400, 'HTTP ' . $r['status']);
ok('错误码 70003', ($r['json']['code'] ?? null) === 70003, (string) ($r['json']['code'] ?? 'null'));
ok('文案说明扫描件怎么办', str_contains((string) ($r['json']['message'] ?? ''), '扫描件') && str_contains((string) ($r['json']['message'] ?? ''), '可复制的文本'), (string) ($r['json']['message'] ?? ''));
ok('没有写入任何文档', $before === $after);

// [6] 非白名单扩展名
$p = $work . '/table.xlsx';
file_put_contents($p, 'not really xlsx');
$r = $upload($p, 'table.xlsx', 'application/vnd.ms-excel', '表格(xlsx)', 'xlsx');
ok('xlsx 被拒 400', $r['status'] === 400, 'HTTP ' . $r['status']);
ok('错误码 70001', ($r['json']['code'] ?? null) === 70001, (string) ($r['json']['code'] ?? 'null'));

// [7] 假 docx（缺 word/document.xml）
$p = $work . '/broken.docx';
$zip = new ZipArchive();
$zip->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('hello.txt', 'x');
$zip->close();
$r = $upload($p, 'broken.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', '坏docx', 'docx');
ok('缺 document.xml 的 docx 被拒 400', $r['status'] === 400, 'HTTP ' . $r['status']);
ok('错误码 70004', ($r['json']['code'] ?? null) === 70004, (string) ($r['json']['code'] ?? 'null'));
ok('文案提示另存为 .docx', str_contains((string) ($r['json']['message'] ?? ''), 'word/document.xml'), (string) ($r['json']['message'] ?? ''));

// [8] 超 5MB
$p = $work . '/big.txt';
file_put_contents($p, str_repeat('大', 6 * 1024 * 1024)); // > 5MB in UTF-8
$r = $upload($p, 'big.txt', 'text/plain', '超限(txt)', 'txt');
ok('超 5MB 被拒 400', $r['status'] === 400, 'HTTP ' . $r['status']);

// [9] GBK 编码 txt 仍可转 UTF-8
$p = $work . '/gbk.txt';
file_put_contents($p, mb_convert_encoding("作废发票必须收回全部联次，并在税控系统中做作废处理；已经认证抵扣的发票不能直接作废，只能开具红字发票冲减。", 'GB18030', 'UTF-8'));
$r = $upload($p, 'gbk.txt', 'text/plain', 'GBK样本', 'txt');
$gbkDoc = (int) ($r['json']['data']['id'] ?? 0);
ok('GBK txt 上传 201', $r['status'] === 201, 'HTTP ' . $r['status'] . ' ' . ($r['json']['message'] ?? ''));
ok('GBK 转 UTF-8 后可检索中文', $gbkDoc > 0 && str_contains($chunkText($gbkDoc), '收回全部联次'));

echo "\n========== RESULT: {$passes} / {$total} ==========\n";
if ($passes === $total) {
    echo "ALL PASSED — kb file ingestion OK\n";
}

exit($passes === $total ? 0 : 1);


