<?php
/**
 * Knowledge Base Phase 1 — keyword-only retrieval self-test.
 * 知识库批次 09a 全场景测试：qa_pair + file 创建、查重、校验、列表、过滤、详情、更新、软删 + 物理删 chunks、
 * 关键词检索、可见性隔离、跨租户隔离、角色权限矩阵、ChunkTextAction 直调、TokenEstimator 直调、零 AI 确认。
 *
 * 34 checks (K1–K34).
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

$passes = 0; $total = 0; $fatal = false;

function check($label, $http, $code, $expectHttp, $expectCode = null) {
    global $passes, $total; $total++;
    $ok = ($http === $expectHttp) && ($expectCode === null || $code === $expectCode);
    $passes += $ok;
    echo ($ok ? '✅' : '❌') . " $label\n   HTTP=$http code=$code  expect HTTP=$expectHttp" . ($expectCode !== null ? " code=$expectCode" : "") . "\n";
    return $ok;
}

// ── Destructive reset ──
$reset = function () {
    Cache::flush();
    // kb_chunks 必须在 kb_documents 之前（FK CASCADE 虽能处理，但显式顺序更安全）
    DB::table('kb_chunks')->delete();
    DB::table('kb_documents')->delete();
    DB::table('risk_flags')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('usage_records')->delete();
    DB::table('jobs')->delete();
    DB::table('tenants')->delete();
    DB::table('audit_logs')->delete();
    DB::table('users')->delete();

    // storage 清理 (disk-agnostic: follows local disk root)
    $storagePath = Storage::disk('local')->path('tenants');
    if (is_dir($storagePath)) {
        Storage::disk('local')->deleteDirectory('tenants');
    }
};

try {

$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13911112222';
$PHONE_VIEWER = '13988887777';
$PHONE_ACCOUNTANT = '13922223333';
$PHONE_REVIEWER = '13966667777';
$PHONE_OTHER = '13955556666'; // T2 owner
$PWD = 'Pwd12345';

// ── Helpers ──
function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function mkFileRequest(string $method, string $url, UploadedFile $file, array $payload, ?string $token = null): Request {
    $server = ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json'];
    if ($token) $server['HTTP_AUTHORIZATION'] = "Bearer $token";
    // 单文件字段名 'file' —— 与 FormRequest 定义一致
    return Request::create($url, $method, $payload, [], ['file' => $file], $server);
}
function doRequest($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

// ── Setup ──
echo "========== KB UNIT 09a — PHASE 1 KEYWORD RETRIEVAL ==========\n\n";
echo "[setup] Register T1 owner ({$PHONE_OWNER})...\n";
$ro = doRequest(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'KbOwner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'KB Co', 'device_id' => 'KB-09-PC', 'device_type' => 'pc',
]));
$do = json_decode($ro->getContent(), true);
if ($ro->getStatusCode() !== 201) { echo "   ❌ register failed\n"; exit(1); }
$OWNER_TOKEN = $do['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
$OWNER_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('role', 'owner')->value('id');
echo "   ✅ TENANT_ID=$TENANT_ID OWNER_MEMBER_ID=$OWNER_MEMBER_ID\n";

// Create clients in T1
$rcc1 = doRequest(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'ClientAlpha', 'credit_code' => '911101082024010199',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID_C1 = json_decode($rcc1->getContent(), true)['data']['id'];
echo "   ✅ client C1=$CLIENT_ID_C1 (in T1)\n";

$rcc2 = doRequest(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'ClientBeta', 'credit_code' => '911101082024010299',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID_C2 = json_decode($rcc2->getContent(), true)['data']['id'];
echo "   ✅ client C2=$CLIENT_ID_C2 (in T1)\n";

// ── Register T2 owner + cross-tenant client ──
echo "[setup] Register T2 owner ({$PHONE_OTHER})...\n";
$ro2 = doRequest(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'T2Owner', 'phone' => $PHONE_OTHER, 'password' => $PWD,
    'company_name' => 'T2 Co', 'device_id' => 'KB-09-PC2', 'device_type' => 'pc',
]));
$T2_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OTHER)->value('id');
$OTHER_CLIENT_ID = DB::table('clients')->insertGetId([
    'tenant_id' => $T2_ID,
    'name' => 'T2Client', 'credit_code' => '911101082024010399',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
    'owner_member_id' => (int) DB::table('tenant_members')->where('tenant_id', $T2_ID)->where('role', 'owner')->value('id'),
    'service_start_date' => today(), 'status' => 1,
    'created_at' => now(), 'updated_at' => now(),
]);
echo "   ✅ T2_ID=$T2_ID OTHER_CLIENT_ID=$OTHER_CLIENT_ID (in T2)\n";

// ── Create viewer, accountant, reviewer members in T1 — direct DB insert to bypass quota + rate-limit ──
// 直接 INSERT users + tenant_members，绕过 auth-register 的 3/min per IP 限流。
$makeRoleToken = function (string $phone, string $name, string $role, string $deviceId) use ($TENANT_ID, $PWD): string {
    // 1) Direct insert user (bypasses auth-register rate limit)
    DB::table('users')->insert([
        'name' => $name, 'phone' => $phone,
        'password' => Illuminate\Support\Facades\Hash::make($PWD),
        'status' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $userId = (int) DB::table('users')->where('phone', $phone)->value('id');
    // 2) Direct insert membership into T1
    DB::table('tenant_members')->insert([
        'tenant_id' => $TENANT_ID, 'user_id' => $userId, 'role' => $role,
        'status' => 1, 'is_default' => 0, 'permissions' => null,
        'invited_by' => null, 'joined_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    // 3) Direct Sanctum token
    $tokenPlain = bin2hex(random_bytes(20));
    $tokenHash = hash('sha256', $tokenPlain);
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $userId,
        'name' => "$role-test-" . substr(bin2hex(random_bytes(4)), 0, 8),
        'token' => $tokenHash, 'abilities' => '["*"]',
        'last_used_at' => now(), 'expires_at' => now()->addHours(8),
        'tenant_id' => $TENANT_ID, 'device_id' => $deviceId, 'device_type' => 'pc',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    return $tokenPlain;
};

$VIEWER_TOKEN    = $makeRoleToken($PHONE_VIEWER,    'KbViewer',    'viewer',     'KB-09-VIEWER');
$ACCOUNTANT_TOKEN = $makeRoleToken($PHONE_ACCOUNTANT, 'KbAccountant', 'accountant', 'KB-09-ACCT');
$REVIEWER_TOKEN  = $makeRoleToken($PHONE_REVIEWER,  'KbReviewer',  'reviewer',   'KB-09-REVIEWER');

// T2 owner token for cross-tenant test
$t2TokenResp = json_decode($ro2->getContent(), true);
$T2_TOKEN = $t2TokenResp['data']['token'];

echo "   ✅ viewer/accountant/reviewer tokens created\n\n";

// ── Test File Generators ──
function mkFakeTxtContent(int $words = 100): string {
    // 单段长文本（> 1400 字），确保每个文件被切成 ≥2 个 chunk
    $content = '小规模纳税人增值税起征点是多少？根据财税2024年第12号公告，小规模纳税人发生增值税应税销售行为，合计月销售额未超过10万元（以1个季度为1个纳税期的，季度销售额未超过30万元，下同）的，免征增值税。小规模纳税人发生增值税应税销售行为，合计月销售额超过10万元，但扣除本期发生的销售不动产的销售额后未超过10万元的，其销售货物、劳务、服务、无形资产取得的销售额免征增值税。纳税申报时，需要注意以下几点：第一，准确计算季度销售额；第二，合理选择纳税期限；第三，及时进行纳税申报。一般纳税人与小规模纳税人在认定标准上有什么区别？根据国家税务总局的规定，增值税一般纳税人的认定标准主要包括以下几个方面：一是连续12个月或四个季度累计应征增值税销售额超过500万元的企业和个体工商户，应当向主管税务机关申请一般纳税人资格认定。二是会计核算健全，能够提供准确税务资料的企业，即使年应征增值税销售额未超过规定标准，也可以自愿申请一般纳税人资格。小规模纳税人则是指年应征增值税销售额不超过500万元且会计核算不健全的纳税人。增值税专用发票与普通发票有什么区别？增值税专用发票是增值税一般纳税人销售货物或者提供应税劳务时，向购买方开具的用于抵扣进项税额的法定凭证。增值税普通发票则是向消费者或非增值税一般纳税人开具的发票，不得用于进项抵扣。两者在联次、用途、开票要求等方面均存在差异。小规模纳税人不能自行开具增值税专用发票，如需开具须向主管税务机关申请代开。此外，企业进行账务处理时还需要注意以下事项：凭证的整理与归档、账簿的登记与核对、会计报表的编制与审核、纳税申报表的填写与校验。企业在日常经营中应建立健全财务管理制度，确保各项收支有据可依，会计核算准确无误，按时完成各项纳税申报义务，避免因逾期或申报不实而产生税收风险。';
    return $content;
}
function mkFakeFile(string $name, string $content): UploadedFile {
    $tmp = tempnam(sys_get_temp_dir(), 'kb_');
    file_put_contents($tmp, $content);
    $mime = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'md' ? 'text/markdown' : 'text/plain';
    return UploadedFile::createFromBase(
        new Symfony\Component\HttpFoundation\File\UploadedFile($tmp, $name, $mime, null, true),
        true
    );
}

// ====================================================================
// K1  owner POST qa_pair 合法 → 201 + chunk_count≥1 + status=3
// ====================================================================
echo "\n[K1] owner POST qa_pair → 201 + chunk_count≥1 + status=3\n";
$qaPayload = [
    'doc_type' => 'qa_pair',
    'title' => '小规模纳税人增值税起征点',
    'category' => 'tax',
    'question' => '小规模纳税人增值税起征点是多少？',
    'answer' => '根据财税2024年第12号公告，小规模纳税人发生增值税应税销售行为，合计月销售额未超过10万元（季度30万元）的，免征增值税。该政策执行至2027年12月31日。',
];
$r1 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaPayload, $OWNER_TOKEN));
$d1 = json_decode($r1->getContent(), true);
check("K1 HTTP=201", $r1->getStatusCode(), $d1['code'], 201, 0);
$K1_DOC_ID = $d1['data']['id'];
$chunkCount = (int) DB::table('kb_chunks')->where('kb_document_id', $K1_DOC_ID)->count();
$statusOk = (int) DB::table('kb_documents')->where('id', $K1_DOC_ID)->value('status') === 3;
check("K1 chunk_count≥1", 0, $chunkCount, 0); // 占位，下面真正断言
$k1ChunkOk = $chunkCount >= 1;
$passes += ($k1ChunkOk ? 1 : 0); $total++;
echo ($k1ChunkOk ? '   ✅' : '   ❌') . " K1 chunk_count=$chunkCount\n";
$k1StatusOk = $statusOk;
$passes += ($k1StatusOk ? 1 : 0); $total++;
echo ($k1StatusOk ? '   ✅' : '   ❌') . " K1 status=3\n";

// ====================================================================
// K2  同内容再传 → 409 + 70002
// ====================================================================
echo "\n[K2] Duplicate content → 409 + 70002\n";
$r2 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaPayload, $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("K2 duplicate → 409 + 70002", $r2->getStatusCode(), $d2['code'], 409, 70002);

// ====================================================================
// K3  title 为空 → 422 + 10001
// ====================================================================
echo "\n[K3] Empty title → 422 + 10001\n";
$qaNoTitle = $qaPayload; $qaNoTitle['title'] = '';
$r3 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaNoTitle, $OWNER_TOKEN));
$d3 = json_decode($r3->getContent(), true);
check("K3 empty title → 422 + 10001", $r3->getStatusCode(), $d3['code'], 422, 10001);

// ====================================================================
// K4  question + answer 合计 < 30 字 → 400 + 70003
// ====================================================================
echo "\n[K4] qa content < 30 chars → 400 + 70003\n";
$qaShort = [
    'doc_type' => 'qa_pair', 'title' => '短问答', 'category' => 'qa',
    'question' => '短问', 'answer' => '短答',
];
$r4 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaShort, $OWNER_TOKEN));
$d4 = json_decode($r4->getContent(), true);
check("K4 qa too short → 400 + 70003", $r4->getStatusCode(), $d4['code'], 400, 70003);

// ====================================================================
// K5  category 非法 → 422 + 10001
// ====================================================================
echo "\n[K5] category 'unknown' → 422 + 10001\n";
$qaBadCat = $qaPayload; $qaBadCat['category'] = 'unknown';
$r5 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaBadCat, $OWNER_TOKEN));
$d5 = json_decode($r5->getContent(), true);
check("K5 bad category → 422 + 10001", $r5->getStatusCode(), $d5['code'], 422, 10001);

// ====================================================================
// K6  无效 PDF（100 字节非 PDF 内容）→ 400 + 70004
// ====================================================================
echo "\n[K6] 无效 PDF（100 字节非 PDF 内容）→ 400 + 70004\n";
$fakePdf = UploadedFile::fake()->create('a.pdf', 100);
$r6 = doRequest(mkFileRequest('POST', "$PREFIX/kb/documents", $fakePdf, [
    'doc_type' => 'file', 'title' => 'PDF File', 'category' => 'tax',
], $OWNER_TOKEN));
$d6 = json_decode($r6->getContent(), true);
check("K6 无效 PDF → 400 + 70004", $r6->getStatusCode(), $d6['code'], 400, 70004);

// ====================================================================
// K7  传 5 个 txt 文件（≥200 字） → 201×5，chunk_count 合计 > 5
// ====================================================================
echo "\n[K7] 5 txt files → 201 each + total chunks > 5\n";
$fileIds = [];
for ($i = 1; $i <= 5; $i++) {
    $content = mkFakeTxtContent() . "\n\n额外段落" . str_repeat($i, 20);
    $fakeTxt = mkFakeFile("kb_test_$i.txt", $content);
    $r = doRequest(mkFileRequest('POST', "$PREFIX/kb/documents", $fakeTxt, [
        'doc_type' => 'file',
        'title' => "税务文件 $i",
        'category' => $i <= 2 ? 'tax' : ($i <= 4 ? 'accounting' : 'registration'),
    ], $OWNER_TOKEN));
    $d = json_decode($r->getContent(), true);
    if ($r->getStatusCode() !== 201 || $d['code'] !== 0) {
        echo "   ❌ K7 file $i failed: HTTP={$r->getStatusCode()} code={$d['code']} msg={$d['message']}\n";
        $passes += 0; $total++;
    } else {
        $fileIds[] = $d['data']['id'];
        echo "   ✅ K7 file $i created (id={$d['data']['id']})\n";
        $passes += 1; $total++;
    }
}
$totalChunks = (int) DB::table('kb_chunks')->whereIn('kb_document_id', $fileIds)->count();
$k7ChunksOk = $totalChunks > 5;
$passes += ($k7ChunksOk ? 1 : 0); $total++;
echo ($k7ChunksOk ? '   ✅' : '   ❌') . " K7 total chunks for 5 files = $totalChunks (>5)\n";

// ====================================================================
// K8  正文只有空白 → 400 + 70003
// ====================================================================
echo "\n[K8] File content all whitespace → 400 + 70003\n";
$fakeBlank = mkFakeFile('blank.txt', str_repeat(" \n", 50));
$r8 = doRequest(mkFileRequest('POST', "$PREFIX/kb/documents", $fakeBlank, [
    'doc_type' => 'file', 'title' => 'Blank', 'category' => 'qa',
], $OWNER_TOKEN));
$d8 = json_decode($r8->getContent(), true);
check("K8 blank content → 400 + 70003", $r8->getStatusCode(), $d8['code'], 400, 70003);

// ====================================================================
// K9  GET /kb/documents → 200, 条数 = 6 (1 qa + 5 txt), created_at desc
// ====================================================================
echo "\n[K9] GET list → 200 + total=6 + created_at desc\n";
$r9 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents", [], $OWNER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("K9 list → 200", $r9->getStatusCode(), $d9['code'], 200, 0);
$totalItems = (int) $d9['data']['total'];
$k9TotalOk = $totalItems === 6;
$passes += ($k9TotalOk ? 1 : 0); $total++;
echo ($k9TotalOk ? '   ✅' : '   ❌') . " K9 total items = $totalItems (expect 6)\n";
// 验证 created_at desc
$items = $d9['data']['items'];
$prevTs = PHP_INT_MAX;
$descOk = true;
foreach ($items as $it) {
    $ts = strtotime($it['created_at']);
    if ($ts > $prevTs) { $descOk = false; break; }
    $prevTs = $ts;
}
$passes += ($descOk ? 1 : 0); $total++;
echo ($descOk ? '   ✅' : '   ❌') . " K9 created_at desc verified\n";

// ====================================================================
// K10 GET ?category=tax → 只返回 category=tax
// ====================================================================
echo "\n[K10] GET ?category=tax → only tax rows\n";
$r10 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents?category=tax", [], $OWNER_TOKEN));
$d10 = json_decode($r10->getContent(), true);
check("K10 filter → 200", $r10->getStatusCode(), $d10['code'], 200, 0);
$allTax = true;
foreach ($d10['data']['items'] as $it) {
    if ($it['category'] !== 'tax') { $allTax = false; break; }
}
$passes += ($allTax ? 1 : 0); $total++;
echo ($allTax ? '   ✅' : '   ❌') . " K10 all items category=tax\n";

// ====================================================================
// K11 GET /kb/documents/{id} → 200 + title + chunk_count + 前20 chunk
// ====================================================================
echo "\n[K11] GET detail → 200 + title + chunks\n";
$r11 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents/$K1_DOC_ID", [], $OWNER_TOKEN));
$d11 = json_decode($r11->getContent(), true);
check("K11 detail → 200", $r11->getStatusCode(), $d11['code'], 200, 0);
$hasTitle = ! empty($d11['data']['document']['title']);
$chunksPresent = isset($d11['data']['chunks']) && is_array($d11['data']['chunks']);
$passes += ($hasTitle ? 1 : 0); $total++;
echo ($hasTitle ? '   ✅' : '   ❌') . " K11 title present\n";
$passes += ($chunksPresent ? 1 : 0); $total++;
echo ($chunksPresent ? '   ✅' : '   ❌') . " K11 chunks array present\n";

// ====================================================================
// K12 GET /kb/documents/999999 → 404 + 10004
// ====================================================================
echo "\n[K12] GET /999999 → 404 + 10004\n";
$r12 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents/999999", [], $OWNER_TOKEN));
$d12 = json_decode($r12->getContent(), true);
check("K12 404 → 404 + 10004", $r12->getStatusCode(), $d12['code'], 404, 10004);

// ====================================================================
// K13 PUT 改 title → 200 + DB 变 + chunk 未变
// ====================================================================
echo "\n[K13] PUT update title → 200 + DB updated\n";
$r13 = doRequest(mkJsonRequest('PUT', "$PREFIX/kb/documents/$K1_DOC_ID", [
    'title' => '修改后的标题',
], $OWNER_TOKEN));
$d13 = json_decode($r13->getContent(), true);
check("K13 PUT → 200", $r13->getStatusCode(), $d13['code'], 200, 0);
$dbTitle = DB::table('kb_documents')->where('id', $K1_DOC_ID)->value('title');
$k13DbOk = $dbTitle === '修改后的标题';
$passes += ($k13DbOk ? 1 : 0); $total++;
echo ($k13DbOk ? '   ✅' : '   ❌') . " K13 DB title updated to '$dbTitle'\n";

// ====================================================================
// K14 PUT visibility=2 缺 client_id → 422 + 10001
// ====================================================================
echo "\n[K14] PUT visibility=2 missing client_id → 422 + 10001\n";
$r14 = doRequest(mkJsonRequest('PUT', "$PREFIX/kb/documents/$K1_DOC_ID", [
    'visibility' => 2,
], $OWNER_TOKEN));
$d14 = json_decode($r14->getContent(), true);
check("K14 vis=2 no client → 422 + 10001", $r14->getStatusCode(), $d14['code'], 422, 10001);

// ====================================================================
// K15 PUT visibility=2 + 跨租户 client_id → 404 + 10004
// ====================================================================
echo "\n[K15] PUT visibility=2 + cross-tenant client → 404 + 10004\n";
$r15 = doRequest(mkJsonRequest('PUT', "$PREFIX/kb/documents/$K1_DOC_ID", [
    'visibility' => 2, 'client_id' => $OTHER_CLIENT_ID,
], $OWNER_TOKEN));
$d15 = json_decode($r15->getContent(), true);
check("K15 cross-tenant client → 404 + 10004", $r15->getStatusCode(), $d15['code'], 404, 10004);

// ====================================================================
// K16 DELETE → 200 + doc.deleted_at 非空 + chunks=0
// ====================================================================
echo "\n[K16] DELETE → 200 + soft-deleted doc + physical chunks=0\n";
$r16 = doRequest(mkJsonRequest('DELETE', "$PREFIX/kb/documents/$K1_DOC_ID", [], $OWNER_TOKEN));
$d16 = json_decode($r16->getContent(), true);
check("K16 DELETE → 200", $r16->getStatusCode(), $d16['code'], 200, 0);
$k16SoftOk = DB::table('kb_documents')->where('id', $K1_DOC_ID)->whereNotNull('deleted_at')->exists();
$passes += ($k16SoftOk ? 1 : 0); $total++;
echo ($k16SoftOk ? '   ✅' : '   ❌') . " K16 doc soft-deleted\n";
$k16ChunksOk = DB::table('kb_chunks')->where('kb_document_id', $K1_DOC_ID)->count() === 0;
$passes += ($k16ChunksOk ? 1 : 0); $total++;
echo ($k16ChunksOk ? '   ✅' : '   ❌') . " K16 chunks physically deleted\n";

// ====================================================================
// K17 DELETE 后再 GET → 404
// ====================================================================
echo "\n[K17] After DELETE, GET detail → 404\n";
$r17 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents/$K1_DOC_ID", [], $OWNER_TOKEN));
$d17 = json_decode($r17->getContent(), true);
check("K17 404 after delete → 404 + 10004", $r17->getStatusCode(), $d17['code'], 404, 10004);

// ====================================================================
// 重建 qa_pair（因为 K16 删了）——用 K18 检索用
// ====================================================================
echo "\n[setup] Re-create qa_pair doc for retrieval tests...\n";
$qaPayload['title'] = '小规模纳税人增值税起征点是多少'; // 恢复原值（K13 改过）
$qaPayload['question'] = '小规模纳税人增值税起征点是多少？';
$qaPayload['answer'] = '根据财税2024年第12号公告，小规模纳税人发生增值税应税销售行为，合计月销售额未超过10万元（以1个季度为1个纳税期的，季度销售额未超过30万元，下同）的，免征增值税。该政策执行至2027年12月31日。';
$rr = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaPayload, $OWNER_TOKEN));
if ($rr->getStatusCode() !== 201) { echo "   ❌ qa_pair re-create failed\n"; exit(1); }
$QA_DOC_ID = json_decode($rr->getContent(), true)['data']['id'];
echo "   ✅ qa_pair re-created (id=$QA_DOC_ID)\n";

// 创建一个 visibility=2 的客户级知识
$vis2 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", [
    'doc_type' => 'qa_pair', 'title' => '客户专属：代账服务内容',
    'category' => 'accounting',
    'question' => '代账公司提供哪些服务？',
    'answer' => '我们为企业提供专业的代理记账服务，包括凭证录入、账簿登记、会计报表编制、纳税申报、工商年报等全套财税服务。具体包括：一、凭证整理与录入；二、账簿登记与核对；三、月度季度年度会计报表；四、增值税企业所得税个人所得税申报；五、工商年报报送等。',
    'visibility' => 2, 'client_id' => $CLIENT_ID_C1,
], $OWNER_TOKEN));
$VIS2_DOC_ID = json_decode($vis2->getContent(), true)['data']['id'];
echo "   ✅ visibility=2 doc created (id=$VIS2_DOC_ID, client_id=$CLIENT_ID_C1)\n";

// ── Search via direct action call ──
$searchAction = new App\Services\Actions\Kb\SearchKnowledgeAction();

// ====================================================================
// K18 检索 "小规模纳税人增值税起征点是多少" → top1 kb_document_id === QA_DOC_ID
// ====================================================================
echo "\n[K18] Search exact question → top1 id matches qa_pair\n";
$results = $searchAction->execute($TENANT_ID, '小规模纳税人增值税起征点是多少');
$k18Ok = count($results) > 0 && (int) $results[0]['kb_document_id'] === (int) $QA_DOC_ID;
$passes += ($k18Ok ? 1 : 0); $total++;
echo ($k18Ok ? '   ✅' : '   ❌') . " K18 top1 kb_document_id=" . ($results[0]['kb_document_id'] ?? 'null') . " expect $QA_DOC_ID\n";
if ($results) echo "      top1 score={$results[0]['score']} title={$results[0]['title']}\n";

// ====================================================================
// K19 检索 "小规模纳税人" → top1 仍是 QA_DOC_ID
// ====================================================================
echo "\n[K19] Search '小规模纳税人' → top1 still qa_pair\n";
$results19 = $searchAction->execute($TENANT_ID, '小规模纳税人');
$k19Ok = count($results19) > 0 && (int) $results19[0]['kb_document_id'] === (int) $QA_DOC_ID;
$passes += ($k19Ok ? 1 : 0); $total++;
echo ($k19Ok ? '   ✅' : '   ❌') . " K19 top1 kb_document_id=" . ($results19[0]['kb_document_id'] ?? 'null') . " expect $QA_DOC_ID\n";

// ====================================================================
// K20 完全无关词 → 返回 []
// ====================================================================
echo "\n[K20] Search irrelevant words → empty or score=0\n";
$results20 = $searchAction->execute($TENANT_ID, '今天成都天气怎么样');
$k20Ok = count($results20) === 0; // 理论上是 []
$passes += ($k20Ok ? 1 : 0); $total++;
echo ($k20Ok ? '   ✅' : '   ❌') . " K20 results count=" . count($results20) . "\n";

// ====================================================================
// K21 空字符串 → 返回 []
// ====================================================================
echo "\n[K21] Search empty string → []\n";
$results21 = $searchAction->execute($TENANT_ID, '');
$k21Ok = $results21 === [];
$passes += ($k21Ok ? 1 : 0); $total++;
echo ($k21Ok ? '   ✅' : '   ❌') . " K21 empty query → results=" . count($results21) . "\n";

// ====================================================================
// K22 limit=3 → 返回条数 ≤ 3
// ====================================================================
echo "\n[K22] Search with limit=3 → count ≤ 3\n";
$results22 = $searchAction->execute($TENANT_ID, '增值税', null, 3);
$k22Ok = count($results22) <= 3;
$passes += ($k22Ok ? 1 : 0); $total++;
echo ($k22Ok ? '   ✅' : '   ❌') . " K22 results=" . count($results22) . " (limit 3)\n";

// ====================================================================
// K23 visibility=2 客户级：传 clientId=C1 命中；传 clientId=C2 不命中
// ====================================================================
echo "\n[K23] Client-level visibility isolation\n";
// 用 visibility=2 文档里有的关键词 "代账" 检索
$r23a = $searchAction->execute($TENANT_ID, '代账服务', $CLIENT_ID_C1);
$hitC1 = false;
foreach ($r23a as $row) { if ((int) $row['kb_document_id'] === (int) $VIS2_DOC_ID) { $hitC1 = true; break; } }
$passes += ($hitC1 ? 1 : 0); $total++;
echo ($hitC1 ? '   ✅' : '   ❌') . " K23a with C1 → hit visibility=2 doc (id=$VIS2_DOC_ID)\n";

$r23b = $searchAction->execute($TENANT_ID, '代账服务', $CLIENT_ID_C2);
$hitC2 = false;
foreach ($r23b as $row) { if ((int) $row['kb_document_id'] === (int) $VIS2_DOC_ID) { $hitC2 = true; break; } }
$k23bOk = ! $hitC2;
$passes += ($k23bOk ? 1 : 0); $total++;
echo ($k23bOk ? '   ✅' : '   ❌') . " K23b with C2 → no hit (expect visibility=2 hidden)\n";

// ====================================================================
// K24 跨租户检索：T2 owner token 检索 T1 的知识词 → []
// ====================================================================
echo "\n[K24] Cross-tenant search isolation → empty\n";
// 直接调用 SearchKnowledgeAction —— 用 TENANT_ID=T2_ID 搜索 qa_pair 的关键词
$results24 = $searchAction->execute($T2_ID, '小规模纳税人增值税起征点');
$hitT1 = false;
foreach ($results24 as $row) { if ((int) $row['kb_document_id'] === (int) $QA_DOC_ID) { $hitT1 = true; break; } }
$k24Ok = ! $hitT1;
$passes += ($k24Ok ? 1 : 0); $total++;
echo ($k24Ok ? '   ✅' : '   ❌') . " K24 cross-tenant isolation verified\n";

// ====================================================================
// K25 viewer GET list → 200
// ====================================================================
echo "\n[K25] viewer GET /kb/documents → 200\n";
$r25 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents", [], $VIEWER_TOKEN));
$d25 = json_decode($r25->getContent(), true);
check("K25 viewer list → 200", $r25->getStatusCode(), $d25['code'], 200, 0);

// ====================================================================
// K26 viewer GET detail → 200
// ====================================================================
echo "\n[K26] viewer GET detail → 200\n";
$r26 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents/$QA_DOC_ID", [], $VIEWER_TOKEN));
$d26 = json_decode($r26->getContent(), true);
check("K26 viewer detail → 200", $r26->getStatusCode(), $d26['code'], 200, 0);

// ====================================================================
// K27 viewer POST → 403 + 10003 (no kb.manage)
// ====================================================================
echo "\n[K27] viewer POST → 403 + 10003\n";
$r27 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaPayload, $VIEWER_TOKEN));
$d27 = json_decode($r27->getContent(), true);
check("K27 viewer no manage → 403 + 10003", $r27->getStatusCode(), $d27['code'], 403, 10003);

// ====================================================================
// K28 viewer DELETE → 403 + 10003
// ====================================================================
echo "\n[K28] viewer DELETE → 403 + 10003\n";
$r28 = doRequest(mkJsonRequest('DELETE', "$PREFIX/kb/documents/$QA_DOC_ID", [], $VIEWER_TOKEN));
$d28 = json_decode($r28->getContent(), true);
check("K28 viewer no manage → 403 + 10003", $r28->getStatusCode(), $d28['code'], 403, 10003);

// ====================================================================
// K29 accountant POST → 201 (has kb.manage)
// ====================================================================
echo "\n[K29] accountant POST → 201\n";
$qaAcc = [
    'doc_type' => 'qa_pair', 'title' => '会计创建的财税问答', 'category' => 'tax',
    'question' => '一般纳税人可以转小规模吗？',
    'answer' => '根据财政部和国家税务总局2023年发布的公告，符合条件的增值税一般纳税人可在2023年12月31日前转为小规模纳税人。条件包括：转登记前连续12个月或四个季度累计应征增值税销售额未超过500万元。',
];
$r29 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaAcc, $ACCOUNTANT_TOKEN));
$d29 = json_decode($r29->getContent(), true);
check("K29 accountant has manage → 201", $r29->getStatusCode(), $d29['code'], 201, 0);

// ====================================================================
// K30 reviewer POST → 403 + 10003 (reviewer only kb.view)
// ====================================================================
echo "\n[K30] reviewer POST → 403 + 10003\n";
$r30 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qaPayload, $REVIEWER_TOKEN));
$d30 = json_decode($r30->getContent(), true);
check("K30 reviewer no manage → 403 + 10003", $r30->getStatusCode(), $d30['code'], 403, 10003);

// ====================================================================
// K31 未登录 GET → 401 + 10002
// ====================================================================
echo "\n[K31] No token GET → 401 + 10002\n";
$r31 = doRequest(mkJsonRequest('GET', "$PREFIX/kb/documents"));
$d31 = json_decode($r31->getContent(), true);
check("K31 unauth → 401 + 10002", $r31->getStatusCode(), $d31['code'], 401, 10002);

// ====================================================================
// K32 检索 Action 直调 → usage_records=0 && ai_tasks=0 (零 AI)
// ====================================================================
echo "\n[K32] Zero AI check — usage_records=0 & ai_tasks=0 after direct action call\n";
// 先触发一次 SearchKnowledgeAction（已在 K18-K24 中多次调用）——现在查库
$usageCount = (int) DB::table('usage_records')->count();
$aiTasksCount = (int) DB::table('ai_tasks')->count();
$k32Ok = $usageCount === 0 && $aiTasksCount === 0;
$passes += ($k32Ok ? 1 : 0); $total++;
echo ($k32Ok ? '   ✅' : '   ❌') . " K32 usage_records=$usageCount, ai_tasks=$aiTasksCount (expect both 0)\n";

// ====================================================================
// K33 ChunkTextAction 直调：2000 字 → ≥2 chunk + 相邻重叠
// ====================================================================
echo "\n[K33] ChunkTextAction direct — 2000 chars → ≥2 chunks + overlap\n";
$chunkAction = new App\Services\Actions\Kb\ChunkTextAction();
$longText = '';
for ($p = 0; $p < 40; $p++) {
    $longText .= "这是第{$p}段文本内容，用于测试切片器能否正确把长段落按照句子边界进行分割。每一段都包含多个完整的中文句子，且长度足够触发切片逻辑的缓冲区溢出。\n\n";
}
$chunks33 = $chunkAction->execute($longText);
$k33CountOk = count($chunks33) >= 2;
$passes += ($k33CountOk ? 1 : 0); $total++;
echo ($k33CountOk ? '   ✅' : '   ❌') . " K33 chunk count = " . count($chunks33) . " (expect ≥2)\n";
// 验证重叠：后一片开头 40 字能在前一片找到
$overlapFound = false;
if (count($chunks33) >= 2) {
    $prev = $chunks33[0];
    $curr = $chunks33[1];
    $currStart40 = mb_substr($curr, 0, 40, 'UTF-8');
    $overlapFound = mb_strpos($prev, $currStart40) !== false;
}
$k33OverlapOk = $overlapFound;
$passes += ($k33OverlapOk ? 1 : 0); $total++;
echo ($k33OverlapOk ? '   ✅' : '   ❌') . " K33 overlap verified (next chunk 1st 40 chars in prev)\n";

// ====================================================================
// K34 TokenEstimator: 中文 100 字 → [90, 130]
// ====================================================================
echo "\n[K34] TokenEstimator — 100 CJK chars → estimate in [90, 130]\n";
$han100 = str_repeat('税', 100);
$est34 = App\Support\TokenEstimator::estimate($han100);
$k34Ok = $est34 >= 90 && $est34 <= 130;
$passes += ($k34Ok ? 1 : 0); $total++;
echo ($k34Ok ? '   ✅' : '   ❌') . " K34 estimate = $est34 (expect 100 ± 10%)\n";

// ====================================================================
// K35 provider 失败 → 对外文案不得泄露内部细节（RISK-006）
// ====================================================================
echo "\n[K35] provider failure → 500 friendly message, internals stay in ai_tasks\n";
$origFakeMode = config('ai.fake.mode');
config(['ai.fake.mode' => 'fail_fatal']);   // 假 provider 直接抛不可重试异常
$r35 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点到底是多少金额',
    'limit'    => 3,
], $OWNER_TOKEN));
$d35 = json_decode($r35->getContent(), true);
$m35 = (string) ($d35['message'] ?? '');
check("K35 HTTP=500 + 50001", $r35->getStatusCode(), (int) ($d35['code'] ?? -1), 500, 50001);

$k35TextOk = $m35 === '模型服务暂时不可用，请稍后重试。';
$passes += ($k35TextOk ? 1 : 0); $total++;
echo ($k35TextOk ? '   ✅' : '   ❌') . " K35 message = 「{$m35}」 (expect friendly literal)\n";

// 泄露特征：PHP 类名/命名空间、参数签名、状态码拼接
foreach (['App\\', 'Exception', 'status=', 'code=', '::'] as $needle) {
    $leak = str_contains($m35, $needle);
    $k35LeakOk = ! $leak;
    $passes += ($k35LeakOk ? 1 : 0); $total++;
    echo ($k35LeakOk ? '   ✅' : '   ❌') . " K35 no leak of 「{$needle}」\n";
}

// 原始异常仍要落库，供运维按 request_id 排查
$t35 = App\Models\AiTask::query()->where('type', 'kb_query')->orderByDesc('id')->first();
$k35DetailOk = $t35 !== null && (string) $t35->error_message !== '';
$passes += ($k35DetailOk ? 1 : 0); $total++;
echo ($k35DetailOk ? '   ✅' : '   ❌') . " K35 ai_tasks keeps raw detail: " . ($t35->error_message ?? 'NULL') . "\n";

config(['ai.fake.mode' => $origFakeMode]);

// ====================================================================
// Teardown
// ====================================================================
echo "\n[teardown] Clean up DB + storage...\n";
$reset();
echo "   ✅ cleaned\n";

// ====================================================================
// RESULT
// ====================================================================
echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
if ($passes === $total) {
    echo "🎉 ALL KB UNIT 09a SELF-TESTS PASSED — Phase 1 keyword retrieval green\n";
} else {
    echo "💥 FAILURES — inspect output above\n";
    $fatal = true;
}

} catch (Throwable $e) {
    echo "\n💥 FATAL EXCEPTION: " . $e::class . " — " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $fatal = true;
} finally {
    $reset();
    if ($fatal) exit(1);
    exit($passes === $total ? 0 : 1);
}
