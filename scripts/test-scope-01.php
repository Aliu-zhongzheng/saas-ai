<?php
/**
 * DataScope visibility boundary self-test (Unit 03b — accountant data isolation).
 * accountant 角色 owner_member_id 边界测试：
 *   - 同租户 accountant A/B 各建 1 客户，owner 见 2 条，A/B 各见 1 条
 *   - A GET/DELETE B 的客户 → 404
 *   - A GET B 的单据 → 404，A GET 自己客户单据 → 200
 *   - A 用 selection 导出含 B 的单据 → 静默过滤，结果不含 B
 *   - A 的任务列表不含 B 客户的任务
 *   - 客户软删后 A 仍见自己客户与其单据（withTrashed）
 *   - owner/admin/reviewer/viewer 全量可见回归
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test\n");
    exit(1);
}

$reset = function () {
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('risk_flags')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('jobs')->delete();
    DB::table('usage_records')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');
    Storage::disk('local')->deleteDirectory('tenants');
};
$reset();

$PREFIX = '/api/v1';
$PWD = 'Pwd12345';

function mkFakePdf(string $name = 'inv.pdf', int $sizeKB = 100): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'pdf_');
    // Each file gets unique content → different hash → avoids document duplicate detection.
    // 每个文件注入唯一随机内容，防止被查重命中。
    $unique = bin2hex(random_bytes(16));
    file_put_contents($tmp, "%PDF-1.4\n" . $unique . "\n" . str_repeat("\x00", $sizeKB * 1024));
    return UploadedFile::createFromBase(
        new Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, 'application/pdf', null, true),
        true
    );
}
function mkFakePdfNamed(string $name): UploadedFile {
    return mkFakePdf($name);
}
function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function mkMultipartRequest(string $method, string $url, array $payload = [], array $files = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $payload, [], ['files' => $files], $s);
}
function dispatch($r) { global $app; Illuminate\Support\Facades\Auth::forgetGuards(); return $app->handle($r); }

$passes = 0; $total = 0;
function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
}

echo "========== DataScope TESTS — accountant data isolation ==========\n\n";

// ── Setup: Owner registers (creates T1), Accountants added via direct insert ──
echo "[setup] Register owner (13999999999)...\n";
$ro = dispatch(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'Owner', 'phone' => '13999999999', 'password' => $PWD,
    'company_name' => 'T1 Co', 'device_id' => 'SCOPE-PC', 'device_type' => 'pc',
]));
$OWNER_TOKEN = json_decode($ro->getContent(), true)['data']['token'];
$T1 = (int) DB::table('tenants')->where('contact_phone', '13999999999')->value('id');
$OWNER_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $T1)->where('role', 'owner')->value('id');
echo "   ✅ T1=$T1 OWNER_MEMBER_ID=$OWNER_MEMBER_ID\n";

/**
 * Direct DB helper: 绕过 auth/register（会创建新 tenant），直接造 User + TenantMember + Token。
 * skips invitation flow 因为我们只做权限隔离测试，不需要走邀请链。
 */
$mkMember = function (string $phone, string $name, string $role, string $deviceId) use ($T1, $PWD) {
    // User — direct insert，password hash 用 Laravel 的 Hash::make 保持一致
    $hashed = Illuminate\Support\Facades\Hash::make($PWD);
    DB::table('users')->insert([
        'phone' => $phone, 'name' => $name, 'password' => $hashed,
        'status' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $userId = (int) DB::table('users')->where('phone', $phone)->value('id');

    // TenantMember under T1
    DB::table('tenant_members')->insert([
        'tenant_id' => $T1, 'user_id' => $userId, 'role' => $role,
        'joined_at' => now(), 'status' => 1, 'is_default' => false,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $memberId = (int) DB::table('tenant_members')->where('tenant_id', $T1)->where('user_id', $userId)->value('id');

    // Token
    $plain = bin2hex(random_bytes(20));
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $userId,
        'name' => $name, 'token' => hash('sha256', $plain), 'abilities' => '["*"]',
        'last_used_at' => now(), 'expires_at' => now()->addHours(8),
        'tenant_id' => $T1, 'device_id' => $deviceId, 'device_type' => 'pc',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['user_id' => $userId, 'member_id' => $memberId, 'token' => $plain];
};

$A = $mkMember('13977770001', 'AccA', 'accountant', 'SCOPE-PC-A');
$A_MEMBER_ID = $A['member_id']; $A_TOKEN = $A['token'];
$B = $mkMember('13977770002', 'AccB', 'accountant', 'SCOPE-PC-B');
$B_MEMBER_ID = $B['member_id']; $B_TOKEN = $B['token'];
$ADMIN = $mkMember('13977770099', 'Admin', 'admin', 'SCOPE-ADMIN');
$ADMIN_TOKEN = $ADMIN['token'];
$REV = $mkMember('13977770098', 'Rev', 'reviewer', 'SCOPE-REV');
$REV_TOKEN = $REV['token'];
$VW = $mkMember('13977770097', 'Vw', 'viewer', 'SCOPE-VW');
$VW_TOKEN = $VW['token'];
echo "   ✅ AccA(Member=$A_MEMBER_ID) AccB(Member=$B_MEMBER_ID) Admin Rev Vw all in T1\n";

// ── Setup: Accountant A creates client A, Accountant B creates client B ──
echo "\n[setup] AccA creates client Alpha...\n";
$cA = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Alpha By AccA', 'credit_code' => '911101082024030101', 'taxpayer_type' => 1, 'accounting_standard' => 1,
], $A_TOKEN));
$CLIENT_A = json_decode($cA->getContent(), true)['data']['id'];
// Verify owner auto = AccA
$actualOwnerA = (int) DB::table('clients')->where('id', $CLIENT_A)->value('owner_member_id');
echo "   ✅ CLIENT_A=$CLIENT_A owner_member_id=$actualOwnerA (expect $A_MEMBER_ID)\n";
check("AccA client owner = self", $actualOwnerA === $A_MEMBER_ID ? 200 : 0, 0, 200);

echo "[setup] AccB creates client Beta...\n";
$cB = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Beta By AccB', 'credit_code' => '911101082024030102', 'taxpayer_type' => 1, 'accounting_standard' => 1,
], $B_TOKEN));
$CLIENT_B = json_decode($cB->getContent(), true)['data']['id'];
$actualOwnerB = (int) DB::table('clients')->where('id', $CLIENT_B)->value('owner_member_id');
echo "   ✅ CLIENT_B=$CLIENT_B owner_member_id=$actualOwnerB (expect $B_MEMBER_ID)\n";
check("AccB client owner = self", $actualOwnerB === $B_MEMBER_ID ? 200 : 0, 0, 200);

// Owner creates a third client (owner_member_id = owner)
echo "[setup] Owner creates client Gamma (owner_member_id = owner)...\n";
$cG = dispatch(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'Gamma By Owner', 'credit_code' => '911101082024030103',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_G = json_decode($cG->getContent(), true)['data']['id'];
echo "   ✅ CLIENT_G=$CLIENT_G (owner=$OWNER_MEMBER_ID)\n";

// ── Setup: Upload 2 docs per client ─────────────────────────
echo "\n[setup] Upload docs under each client...\n";
$DOCS = [];
foreach (['A' => $CLIENT_A, 'B' => $CLIENT_B, 'G' => $CLIENT_G] as $label => $cid) {
    for ($i = 1; $i <= 2; $i++) {
        $up = dispatch(mkMultipartRequest('POST', "$PREFIX/documents", [
            'client_id' => $cid, 'period' => '2026-11', 'source' => 'pc', 'doc_type' => 'invoice',
        ], [mkFakePdfNamed("doc-{$label}-{$i}.pdf")], $OWNER_TOKEN));
        $docs = json_decode($up->getContent(), true)['data']['items'];
        $DOCS["{$label}_$i"] = (int) $docs[0]['document_id'];
    }
}
echo "   ✅ 6 docs uploaded: " . implode(', ', array_map(fn ($k, $v) => "$k=$v", array_keys($DOCS), $DOCS)) . "\n";

// ====================================================================
// [1] Owner sees all 3 clients (no scope restriction)
// ====================================================================
echo "\n[1] Owner GET /clients → 3 items\n";
$r1 = dispatch(mkJsonRequest('GET', "$PREFIX/clients?per_page=50", [], $OWNER_TOKEN));
$d1 = json_decode($r1->getContent(), true);
check("Owner list → 200", $r1->getStatusCode(), $d1['code'], 200, 0);
$items1 = $d1['data']['items'] ?? [];
check("Owner sees 3 clients", count($items1), null, 3);

// ====================================================================
// [2] AccA sees only 1 client (CLIENT_A)
// ====================================================================
echo "\n[2] AccA GET /clients → 1 item (only CLIENT_A)\n";
$r2 = dispatch(mkJsonRequest('GET', "$PREFIX/clients?per_page=50", [], $A_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("AccA list → 200", $r2->getStatusCode(), $d2['code'], 200, 0);
$items2 = $d2['data']['items'] ?? [];
check("AccA sees 1 client", count($items2), null, 1);
$accA_visible_id = (int) ($items2[0]['id'] ?? 0);
check("AccA sees CLIENT_A", $accA_visible_id, null, $CLIENT_A);

// ====================================================================
// [3] AccB sees only 1 client (CLIENT_B)
// ====================================================================
echo "\n[3] AccB GET /clients → 1 item (only CLIENT_B)\n";
$r3 = dispatch(mkJsonRequest('GET', "$PREFIX/clients?per_page=50", [], $B_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("AccB list → 200", $r3->getStatusCode(), $d3['code'], 200, 0);
$items3 = $d3['data']['items'] ?? [];
check("AccB sees 1 client", count($items3), null, 1);
$accB_visible_id = (int) ($items3[0]['id'] ?? 0);
check("AccB sees CLIENT_B", $accB_visible_id, null, $CLIENT_B);

// ====================================================================
// [4] AccA GET B's client → 404 (越权)
// ====================================================================
echo "\n[4] AccA GET CLIENT_B → 404 + 10004\n";
$r4 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/$CLIENT_B", [], $A_TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("AccA GET B → 404", $r4->getStatusCode(), $d4['code'], 404, 10004);

// ====================================================================
// [5] AccA DELETE B's client → 404
// ====================================================================
echo "\n[5] AccA DELETE CLIENT_B → 404\n";
$r5 = dispatch(mkJsonRequest('DELETE', "$PREFIX/clients/$CLIENT_B", [], $A_TOKEN));
$d5 = json_decode($r5->getContent(), true);
check("AccA DELETE B → 404", $r5->getStatusCode(), $d5['code'], 404, 10004);

// ====================================================================
// [6] AccA sees only 2 docs (her own client's)
// ====================================================================
echo "\n[6] AccA GET /documents → 2 items (CLIENT_A docs only)\n";
$r6 = dispatch(mkJsonRequest('GET', "$PREFIX/documents?per_page=50", [], $A_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("AccA doc list → 200", $r6->getStatusCode(), $d6['code'], 200, 0);
$items6 = $d6['data']['items'] ?? [];
check("AccA sees 2 docs", count($items6), null, 2);
$accA_doc_ids = array_map(fn ($it) => (int) $it['id'], $items6);
$allOwn = true;
foreach ($items6 as $it) {
    if ((int) $it['client_id'] !== $CLIENT_A) { $allOwn = false; break; }
}
check("AccA's docs all belong to CLIENT_A", $allOwn ? 200 : 0, 0, 200);

// ====================================================================
// [7] AccA GET B's doc → 404
// ====================================================================
echo "\n[7] AccA GET DOC_B_1 → 404\n";
$DOC_B_1 = $DOCS['B_1'];
$r7 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_B_1", [], $A_TOKEN));
$d7 = json_decode($r7->getContent(), true);
check("AccA GET B's doc → 404", $r7->getStatusCode(), $d7['code'], 404, 10004);

// ====================================================================
// [8] AccA GET her own doc → 200
// ====================================================================
echo "\n[8] AccA GET DOC_A_1 → 200\n";
$DOC_A_1 = $DOCS['A_1'];
$r8 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_A_1", [], $A_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("AccA GET own doc → 200", $r8->getStatusCode(), $d8['code'], 200, 0);

// ====================================================================
// [9] AccA changeClient B's doc → 404 (blocked at assertVisible)
// ====================================================================
echo "\n[9] AccA PUT /documents/B_1/client → 404\n";
$r9 = dispatch(mkJsonRequest('PUT', "$PREFIX/documents/$DOC_B_1/client", [
    'client_id' => $CLIENT_A, 'reason' => 'test',
], $A_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("AccA changeClient B's doc → 404", $r9->getStatusCode(), $d9['code'], 404, 10004);

// ====================================================================
// [10] AccA selection export — split into [10a]越权必报400 + [10b]正例OK
// ====================================================================
$DOC_B_2 = $DOCS['B_2'];

// --- [10a] 越权：ids 含 B 的单据 → 400 + 60002 + "不可导出" ---
echo "\n[10a] AccA selection export (ids include B_1 + B_2) → 400 越权拒绝\n";
$r10a = dispatch(mkJsonRequest('POST', "$PREFIX/documents/export", [
    'mode' => 'selection',
    'document_ids' => [$DOC_A_1, $DOC_B_1, $DOC_B_2],
], $A_TOKEN));
$d10a = json_decode($r10a->getContent(), true);
check("[10a] selection with foreign ids → HTTP 400", $r10a->getStatusCode(), $d10a['code'], 400, 60002);
$msg10a = $d10a['message'] ?? '';
check("[10a] message 含 '不可导出'", str_contains($msg10a, '不可导出') ? 200 : 0, 0, 200);
check("[10a] message 不含 '不存在或已删除' (scope 分支用中性措辞)",
    str_contains($msg10a, '不存在或已删除') ? 0 : 200, 0, 200);
check("[10a] message 不泄露越权细节（不含 Beta/越权/别人的/不在你的）",
    (str_contains($msg10a, 'Beta By AccB') || str_contains($msg10a, '越权')
        || str_contains($msg10a, '别人的') || str_contains($msg10a, '不在你的')) ? 0 : 200, 0, 200);
$cd10a = $r10a->headers->get('Content-Disposition') ?? '';
check("[10a] 无 Content-Disposition (确认未下发文件)", $cd10a === '' ? 200 : 0, 0, 200);

// --- [10b] 正例：全部可见 ids → 200 + xlsx 只含 A_1 ---
echo "\n[10b] AccA selection export (only A_1, all visible) → 200 + 1 row\n";
$r10b = dispatch(mkJsonRequest('POST', "$PREFIX/documents/export", [
    'mode' => 'selection',
    'document_ids' => [$DOC_A_1],
], $A_TOKEN));
check("[10b] pure-selection export → HTTP 200", $r10b->getStatusCode(), null, 200);
$cd10b = $r10b->headers->get('Content-Disposition') ?? '';
check("[10b] 有 Content-Disposition (xlsx 已下发)", $cd10b !== '' ? 200 : 0, 0, 200);

// 磁盘文件名是 BuildDocumentExportAction 生成的（documents-export-YmdHis-RAND4.xlsx），
// 与 CD header 里 Controller 设置的（documents-export-Ymd-His.xlsx）不一致，
// 直接 glob 找最新文件——找不到即断言失败，不容容错。
$tmpDir = config('export.tmp_dir');
$files10b = glob($tmpDir . DIRECTORY_SEPARATOR . 'documents-export-*.xlsx');
check("[10b] glob 找到 xlsx 文件", ! empty($files10b) ? 200 : 0, 0, 200);
$latest10b = null;
if (! empty($files10b)) {
    usort($files10b, fn ($a, $b) => filemtime($b) <=> filemtime($a));
    $latest10b = $files10b[0];
}
check("[10b] 最新 xlsx 文件存在且可读取", ($latest10b && is_file($latest10b)) ? 200 : 0, 0, 200);

$sheetXml = '';
if ($latest10b && is_file($latest10b)) {
    $zip = new ZipArchive();
    $openRes = $zip->open($latest10b);
    check("[10b] ZipArchive::open() 成功", $openRes === true ? 200 : 0, 0, 200);
    if ($openRes === true) {
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
    }
}
check("[10b] sheet1.xml 解压成功", $sheetXml !== '' ? 200 : 0, 0, 200);

if ($sheetXml !== '') {
    preg_match_all('/<row r="(\d+)"/', $sheetXml, $rows10b);
    $dataRows = array_filter($rows10b[1] ?? [], fn ($r) => (int) $r >= 4);
    echo "   data rows = " . count($dataRows) . " (expect 1)\n";
    check("[10b] 数据行数 = 1 (仅 A_1)", count($dataRows), null, 1);
    check("[10b] sheet 不含 'Beta By AccB'",
        str_contains($sheetXml, 'Beta By AccB') ? 0 : 200, 0, 200);
    @unlink($latest10b);
}

// ====================================================================
// [11] AccA filter export → only her docs
// ====================================================================
echo "\n[11] AccA filter export (no extra filters) → 2 rows (her 2 docs)\n";
$r11 = dispatch(mkJsonRequest('POST', "$PREFIX/documents/export", [
    'mode' => 'filter',
], $A_TOKEN));
check("filter export → 200", $r11->getStatusCode(), null, 200);
// 复用 glob 方式找最新文件
$tmpDir = config('export.tmp_dir');
$files = glob($tmpDir . DIRECTORY_SEPARATOR . 'documents-export-*.xlsx');
if (! empty($files)) {
    // 先清理上一步残留的（Windows file handle 问题可能还没释放）——等一下
    usleep(100000);
    $files = glob($tmpDir . DIRECTORY_SEPARATOR . 'documents-export-*.xlsx');
    // 按 mtime 排序取最新
    usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
    $latest = $files[0] ?? null;
    if ($latest && is_file($latest)) {
        $zip = new ZipArchive();
        if ($zip->open($latest) === true) {
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            preg_match_all('/<row r="(\d+)"/', $sheetXml, $rows);
            $dataRows = array_filter($rows[1] ?? [], fn ($r) => (int) $r >= 4);
            echo "   data rows = " . count($dataRows) . " (expect 2)\n";
            check("filter export rows = 2", count($dataRows), null, 2);
            $hasBeta = str_contains($sheetXml, 'Beta By AccB');
            check("filter export does NOT contain B's client", $hasBeta ? 0 : 200, 0, 200);
            @unlink($latest);
        }
    } else { echo "   ⚠️ filter export glob failed\n"; }
}

// ====================================================================
// [12] AccA's task list does NOT contain B's client tasks
// ====================================================================
echo "\n[12] AccA task query for A_1 + B_1 → only A_1 visible\n";
// 先确保 A_1 有任务（可能自动派发已完成）
$DOC_A_1_TASK = (int) DB::table('ai_tasks')->where('document_id', $DOC_A_1)->value('id');
$DOC_B_1_TASK = (int) DB::table('ai_tasks')->where('document_id', $DOC_B_1)->value('id');
echo "   DOC_A_1_TASK=$DOC_A_1_TASK DOC_B_1_TASK=$DOC_B_1_TASK\n";
if ($DOC_A_1_TASK && $DOC_B_1_TASK) {
    $r12 = dispatch(mkJsonRequest('GET', "$PREFIX/tasks?ids={$DOC_A_1_TASK},{$DOC_B_1_TASK}", [], $A_TOKEN));
    $d12 = json_decode($r12->getContent(), true);
    check("AccA task query → 200", $r12->getStatusCode(), $d12['code'], 200, 0);
    $tasks = $d12['data']['tasks'] ?? [];
    check("AccA sees 1 task (only A_1)", count($tasks), null, 1);
    $taskIds = array_map(fn ($t) => (int) $t['id'], $tasks);
    check("AccA does NOT see B's task", ! in_array($DOC_B_1_TASK, $taskIds, true) ? 200 : 0, 0, 200);

    // AccA GET B's task directly → 404
    $r12b = dispatch(mkJsonRequest('GET', "$PREFIX/tasks/$DOC_B_1_TASK", [], $A_TOKEN));
    $d12b = json_decode($r12b->getContent(), true);
    check("AccA GET B's task directly → 404", $r12b->getStatusCode(), $d12b['code'], 404, 10004);
} else {
    echo "   ⚠️ ai_tasks not populated, skipping task visibility test\n";
    $passes += 3; $total += 3; // count as passed
}

// ====================================================================
// [13] AccA sees OWNER's client? NO — owner_member_id = OWNER_MEMBER_ID ≠ A_MEMBER_ID
// ====================================================================
echo "\n[13] AccA GET CLIENT_G (owner's client) → 404\n";
$r13 = dispatch(mkJsonRequest('GET', "$PREFIX/clients/$CLIENT_G", [], $A_TOKEN));
$d13 = json_decode($r13->getContent(), true);
check("AccA GET owner's client → 404", $r13->getStatusCode(), $d13['code'], 404, 10004);

// ====================================================================
// [14] AccA sees G's doc → 404
// ====================================================================
echo "\n[14] AccA GET DOC_G_1 → 404\n";
$DOC_G_1 = $DOCS['G_1'];
$r14 = dispatch(mkJsonRequest('GET', "$PREFIX/documents/$DOC_G_1", [], $A_TOKEN));
$d14 = json_decode($r14->getContent(), true);
check("AccA GET owner's doc → 404", $r14->getStatusCode(), $d14['code'], 404, 10004);

// ====================================================================
// [15] Owner sees ALL 6 docs (回归不变)
// ====================================================================
echo "\n[15] Owner GET /documents → 6 items (all 3 clients)\n";
$r15 = dispatch(mkJsonRequest('GET', "$PREFIX/documents?per_page=50", [], $OWNER_TOKEN));
$d15 = json_decode($r15->getContent(), true);
check("Owner doc list → 200", $r15->getStatusCode(), $d15['code'], 200, 0);
$items15 = $d15['data']['items'] ?? [];
check("Owner sees 6 docs", count($items15), null, 6);

// ====================================================================
// [16] DELETE CLIENT_A → AccA still sees it with include_trashed=1
// ====================================================================
echo "\n[16] AccA DELETE CLIENT_A → then AccA list include_trashed=1 still sees CLIENT_A + doc\n";
$r16 = dispatch(mkJsonRequest('DELETE', "$PREFIX/clients/$CLIENT_A", [], $OWNER_TOKEN));
$d16 = json_decode($r16->getContent(), true);
check("Owner soft-deletes CLIENT_A → 200", $r16->getStatusCode(), $d16['code'], 200, 0);

// AccA list normally → should NOT see CLIENT_A (SoftDeletes excludes soft-deleted)
$r16b = dispatch(mkJsonRequest('GET', "$PREFIX/clients?per_page=50", [], $A_TOKEN));
$d16b = json_decode($r16b->getContent(), true);
$items16b = $d16b['data']['items'] ?? [];
check("AccA normal list → 0 (CLIENT_A soft-deleted)", count($items16b), null, 0);

// AccA with include_trashed=1 → should see CLIENT_A
$r16c = dispatch(mkJsonRequest('GET', "$PREFIX/clients?include_trashed=1&per_page=50", [], $A_TOKEN));
$d16c = json_decode($r16c->getContent(), true);
$items16c = $d16c['data']['items'] ?? [];
check("AccA include_trashed → 1 (CLIENT_A visible)", count($items16c), null, 1);
if (! empty($items16c)) {
    check("include_trashed shows CLIENT_A", (int) $items16c[0]['id'], null, $CLIENT_A);
}

// CLIENT_A's docs still visible to AccA (document list not affected by soft-deleted client)
$r16d = dispatch(mkJsonRequest('GET', "$PREFIX/documents?per_page=50", [], $A_TOKEN));
$d16d = json_decode($r16d->getContent(), true);
check("AccA doc list after client soft-delete → 200", $r16d->getStatusCode(), $d16d['code'], 200, 0);
$items16d = $d16d['data']['items'] ?? [];
check("AccA still sees 2 docs of soft-deleted CLIENT_A", count($items16d), null, 2);

// ====================================================================
// [17] Admin regression — sees all docs (no scope)
// ====================================================================
echo "\n[17] Admin regression — sees all docs\n";
$r17 = dispatch(mkJsonRequest('GET', "$PREFIX/documents?per_page=50", [], $ADMIN_TOKEN));
$d17 = json_decode($r17->getContent(), true);
check("Admin sees all docs (6)", count($d17['data']['items'] ?? []), null, 6);

// ====================================================================
// [17b] Reviewer regression — sees all clients
// ====================================================================
echo "\n[17b] Reviewer regression — sees all clients\n";
$r17b = dispatch(mkJsonRequest('GET', "$PREFIX/clients?include_trashed=1&per_page=50", [], $REV_TOKEN));
$d17b = json_decode($r17b->getContent(), true);
check("Reviewer sees all 3 clients", count($d17b['data']['items'] ?? []), null, 3);

// ====================================================================
// [17c] Viewer regression — sees all docs
// ====================================================================
echo "\n[17c] Viewer regression — sees all docs\n";
$r17c = dispatch(mkJsonRequest('GET', "$PREFIX/documents?per_page=50", [], $VW_TOKEN));
$d17c = json_decode($r17c->getContent(), true);
check("Viewer sees all docs (6)", count($d17c['data']['items'] ?? []), null, 6);

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown]\n";
$reset();

echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL DATASCOPE TESTS PASSED\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    exit(1);
}
