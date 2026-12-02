<?php
/**
 * DEPRECATED by batch 23 (2026-12-02).
 * 本脚本断言的是批 22 的 skipped_quota 契约（每分钟 429 → 标记跳过）。
 * 批 23 把每分钟配额改为排队延迟，该场景不再出现，脚本必然大面积失败。
 * 保留仅供追溯，不要再纳入回归；新契约见 scripts/test-ai-queue-01.php。
 */

/**
 * "批量上传撞限流后静默丢解析" → "明确告诉调用方哪几条没解析" 契约闭合测试。
 *
 * 覆盖 A / B / C / D 四组验收；E 回归组由 run-test.ps1 在外层编排。
 *
 * 关键断言（全部必须 pass）：
 *   A. 限额 3 + 4 jpg 上传 → total=4, created=3, skipped_quota=1, failed=0
 *      且 documents=4, ai_tasks=3（数据没丢，只是解析跳过且看得见）
 *   B. 计数不变量：created+duplicate+restored+failed+skipped_quota === total
 *      分别用 "3 张 + 限额 60" 和 "4 张 + 限额 3" 输入验证
 *   C. 限额 3 + POST /documents/parse 带 4 个 id → 前 3 task_id 非空，第 4 个 error_code=10005
 *   D. XML/OFD 本地解析不消耗 AI 配额：限额 1 + 2 ofd 上传 → 两个都不是 skipped_quota
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\UploadedFile;

// ── Safety guard ───────────────────────────────────────────────
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test (env={$app->environment()}, db=" . DB::connection()->getDatabaseName() . ")\n");
    exit(1);
}

// ── Destructive reset ────────────────────────────────────────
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
    DB::select('SET FOREIGN_KEY_CHECKS=1');
};

$teardown = function () use ($reset) {
    $reset();
    echo "\n  [teardown] test data cleared\n";
};

try {
    $reset();

    echo "========== QUOTA SKIPPED SELF-TEST ==========\n\n";

    config(['queue.default' => 'null']);
    config(['ai.force_fake' => true]);

    $passes = 0; $total = 0;
    function check($label, $ok) {
        global $passes, $total; $total++; $passes += $ok;
        echo ($ok ? '✅' : '❌') . " $label\n";
    }

    // ── Fixture ────────────────────────────────────────────────
    $PHONE = '13900000009';
    $PWD   = 'Pwd12345';
    $PREFIX = '/api/v1';

    function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
        $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
        if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
        return Request::create($url, $method, $body, [], [], $s, json_encode($body));
    }
    function handleRequest($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

    $ro = handleRequest(mkJsonRequest('POST', "$PREFIX/auth/register", [
        'name' => 'QuotaSkipped', 'phone' => $PHONE, 'password' => $PWD,
        'company_name' => 'QS Co', 'device_id' => 'QS-PC-01', 'device_type' => 'pc',
    ]));
    if ($ro->getStatusCode() !== 201) { echo "FATAL register: HTTP={$ro->getStatusCode()}\n"; exit(1); }
    $TENANT = (int) DB::table('tenants')->where('contact_phone', $PHONE)->value('id');
    $USER   = (int) DB::table('users')->where('phone', $PHONE)->value('id');
    $TOKEN  = 'tok-qs-' . bin2hex(random_bytes(8));
    $DEVICE = 'QS-' . bin2hex(random_bytes(4));
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $USER,
        'name' => 'qs', 'token' => hash('sha256', $TOKEN), 'abilities' => '["*"]',
        'last_used_at' => now(), 'expires_at' => now()->addHours(8),
        'tenant_id' => $TENANT, 'device_id' => $DEVICE, 'device_type' => 'pc',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $MEMBER = (int) DB::table('tenant_members')->where('tenant_id', $TENANT)->value('id');

    $clientId = DB::table('clients')->insertGetId([
        'tenant_id' => $TENANT, 'name' => 'QS Client',
        'taxpayer_type' => 1, 'accounting_standard' => 1,
        'service_start_date' => '2026-01-01', 'owner_member_id' => $MEMBER,
        'status' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    echo "  fixture: tenant=$TENANT member=$MEMBER client=$clientId\n\n";

    function makeJpg(string|int $idx): string {
        $p = tempnam(sys_get_temp_dir(), "qs_jpg_{$idx}_");
        $jpgHead = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
        $unique = "qs-jpg-{$idx}-" . bin2hex(random_bytes(4));
        file_put_contents($p, $jpgHead . str_repeat("\x00", 1024) . "\xFF\xD9\n{$unique}");
        return $p;
    }

    function makeFakeMultipartUploadedFiles(array $paths): array {
        $out = [];
        foreach ($paths as $i => $p) {
            $out[] = UploadedFile::createFromBase(
                new \Symfony\Component\HttpFoundation\File\UploadedFile(
                    $p, "qs-{$i}.jpg", 'image/jpeg', null, true
                ), true
            );
        }
        return $out;
    }

    // ====================================================================
    // A. 限额 3 + 4 jpg 上传 → created=3, skipped_quota=1, failed=0
    //    且 documents=4（不回滚），ai_tasks=3（限流生效）
    // ====================================================================
    echo "────────────── A: 批量上传撞限流 ──────────────\n";
    config(['ai.rate_per_minute' => 3]);
    Cache::flush();

    $pathsA = [];
    for ($i = 0; $i < 4; $i++) $pathsA[] = makeJpg($i);

    $roA = Request::create(
        "$PREFIX/documents", 'POST',
        ['client_id' => $clientId, 'period' => '2026-12', 'doc_type' => 'invoice', 'source' => 'api'],
        [],
        ['files' => makeFakeMultipartUploadedFiles($pathsA)],
        ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer $TOKEN"]
    );
    $respA = handleRequest($roA);
    $bodyA = json_decode($respA->getContent(), true);
    $summaryA = $bodyA['data'] ?? [];
    echo "   A-DEBUG HTTP={$respA->getStatusCode()} body=" . substr($respA->getContent(), 0, 600) . "\n";

    check("A-HTTP 200", $respA->getStatusCode() === 200);
    check("A-信封 code=0", ($bodyA['code'] ?? -1) === 0);
    check("A-total=4", ($summaryA['total'] ?? -1) === 4);
    check("A-created=3", ($summaryA['created'] ?? -1) === 3);
    check("A-skipped_quota=1", ($summaryA['skipped_quota'] ?? -1) === 1);
    check("A-failed=0", ($summaryA['failed'] ?? -1) === 0);

    check("A-items[3].status=skipped_quota", ($summaryA['items'][3]['status'] ?? '') === 'skipped_quota');
    check("A-items[3].code=10005", ($summaryA['items'][3]['code'] ?? -1) === 10005);
    // 前 3 个必须是 created
    for ($i = 0; $i < 3; $i++) {
        check("A-items[$i].status=created", ($summaryA['items'][$i]['status'] ?? '') === 'created');
    }
    // 4 条 items 全有 document_id（文档已落库，没回滚）
    foreach ($summaryA['items'] as $idx => $it) {
        check("A-items[$idx].document_id 非空", ! empty($it['document_id']));
    }
    check("A-documents 表 = 4", DB::table('documents')->where('tenant_id', $TENANT)->count() === 4);
    check("A-ai_tasks 表 = 3", DB::table('ai_tasks')->where('tenant_id', $TENANT)->count() === 3);

    // 清理
    foreach ($pathsA as $p) if (is_file($p)) @unlink($p);

    // ====================================================================
    // B. 计数不变量：created+duplicate+restored+failed+skipped_quota === total
    //    两组输入验证
    // ====================================================================
    echo "\n────────────── B: 计数不变量 ──────────────\n";

    $inv = function (array $s): bool {
        $keys = ['created', 'duplicate', 'restored', 'failed', 'skipped_quota'];
        $sum = 0;
        foreach ($keys as $k) $sum += (int) ($s[$k] ?? 0);
        return $sum === (int) ($s['total'] ?? -1);
    };

    // B1: 限额 60 + 3 jpg → 全 created
    config(['ai.rate_per_minute' => 60]);
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('document_uploads')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('documents')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');

    $pathsB1 = [];
    for ($i = 0; $i < 3; $i++) $pathsB1[] = makeJpg("b1-$i");
    $roB1 = Request::create(
        "$PREFIX/documents", 'POST',
        ['client_id' => $clientId, 'period' => '2026-12', 'source' => 'api'], [],
        ['files' => makeFakeMultipartUploadedFiles($pathsB1)],
        ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer $TOKEN"]
    );
    $bodyB1 = json_decode(handleRequest($roB1)->getContent(), true);
    $sb1 = $bodyB1['data'] ?? [];
    echo "   B1-DEBUG HTTP body=" . json_encode($sb1) . "\n";
    check("B1-全限额内：created=3", ($sb1['created'] ?? -1) === 3);
    check("B1-不变量成立", $inv($sb1));
    foreach ($pathsB1 as $p) if (is_file($p)) @unlink($p);

    // B2: 限额 3 + 4 jpg → 混合 created+skipped_quota
    config(['ai.rate_per_minute' => 3]);
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('document_uploads')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('documents')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');

    $pathsB2 = [];
    for ($i = 0; $i < 4; $i++) $pathsB2[] = makeJpg("b2-$i");
    $roB2 = Request::create(
        "$PREFIX/documents", 'POST',
        ['client_id' => $clientId, 'period' => '2026-12', 'source' => 'api'], [],
        ['files' => makeFakeMultipartUploadedFiles($pathsB2)],
        ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer $TOKEN"]
    );
    $bodyB2 = json_decode(handleRequest($roB2)->getContent(), true);
    $sb2 = $bodyB2['data'] ?? [];
    echo "   B2-DEBUG HTTP body=" . json_encode($sb2) . "\n";
    check("B2-混合：created=3", ($sb2['created'] ?? -1) === 3);
    check("B2-混合：skipped_quota=1", ($sb2['skipped_quota'] ?? -1) === 1);
    check("B2-不变量成立", $inv($sb2));
    foreach ($pathsB2 as $p) if (is_file($p)) @unlink($p);

    // ====================================================================
    // C. 限额 3 + POST /documents/parse 带 4 个 id
    //    → 前 3 个 task_id 非空，第 4 个 error_code=10005（不是 90001）
    // ====================================================================
    echo "\n────────────── C: 批量 parse 限流码正确 ──────────────\n";
    config(['ai.rate_per_minute' => 3]);
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('document_uploads')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('documents')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');

    // 手动插 4 条 PENDING documents（status=1，文件走真实 Storage 路径需要存在，
    // 所以用 Storage::fake? 但我们调 DispatchParseTaskAction 时它会读 mime...
    // 为简单起见，让它用一个真实文件，dispatch 时文件存在就能走通）
    $realFile = makeJpg('c-real');
    $docIds = [];
    for ($i = 0; $i < 4; $i++) {
        $docIds[] = DB::table('documents')->insertGetId([
            'tenant_id'   => $TENANT,
            'client_id'   => $clientId,
            'uploaded_by' => $MEMBER,
            'doc_type'    => 'invoice',
            'period'      => '2026-12',
            'file_name'   => "c-doc-{$i}.jpg",
            'file_path'   => Storage::disk('local')->putFileAs('documents', new UploadedFile($realFile, "c-doc-{$i}.jpg"), "c-doc-{$i}.jpg", true),
            'file_ext'    => 'jpg',
            'mime_type'   => 'image/jpeg',
            'file_size'   => filesize($realFile) ?: 1024,
            'file_hash'   => hash('sha256', "c-doc-{$i}-" . bin2hex(random_bytes(4))),
            'source'      => 'api',
            'status'      => App\Models\Document::STATUS_PENDING,
            'created_at'  => now(), 'updated_at' => now(),
        ]);
    }

    $roC = mkJsonRequest('POST', "$PREFIX/documents/parse", ['document_ids' => $docIds], $TOKEN);
    $respC = handleRequest($roC);
    $bodyC = json_decode($respC->getContent(), true);
    echo "   C-DEBUG HTTP={$respC->getStatusCode()} body=" . substr($respC->getContent(), 0, 600) . "\n";

    check("C-HTTP 200", $respC->getStatusCode() === 200);
    check("C-信封 code=0", ($bodyC['code'] ?? -1) === 0);
    $resultsC = $bodyC['data']['results'] ?? [];
    check("C-results 长度 = 4", count($resultsC) === 4);
    // 前 3 个成功建 task
    for ($i = 0; $i < 3; $i++) {
        check("C-[$i] task_id 非空", ! empty($resultsC[$i]['task_id']));
        check("C-[$i] error_code 为空（null）", $resultsC[$i]['error_code'] === null);
    }
    // 第 4 个应该是 TOO_MANY_REQUESTS 10005，不是 90001 SERVER_ERROR
    check("C-[3] error_code = 10005（TOO_MANY_REQUESTS）", ($resultsC[3]['error_code'] ?? -1) === 10005);
    check("C-[3] task_id = null", $resultsC[3]['task_id'] === null);
    check("C-[3] 不是 90001（SERVER_ERROR）", ($resultsC[3]['error_code'] ?? -1) !== 90001);

    @unlink($realFile);

    // ====================================================================
    // D. XML/OFD 本地解析不消耗 AI 配额
    //    限额 1 + 上传 2 个 ofd → 两个都不是 skipped_quota
    // ====================================================================
    echo "\n────────────── D: XML/OFD 不受 AI 配额影响 ──────────────\n";
    config(['ai.rate_per_minute' => 1]);
    Cache::flush();
    DB::select('SET FOREIGN_KEY_CHECKS=0');
    DB::table('document_uploads')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('documents')->delete();
    DB::select('SET FOREIGN_KEY_CHECKS=1');

    // 造两个最小合法 OFD（其实 OFD 是 ZIP，ParseInvoiceOfdAction 要能解析——
    // 它内部走 ZipArchive，用一个最小空 ZIP 会报格式非法但不会抛 ThrottleRequestsException。
    // 不管解析成不成功，只要它不走 DispatchParseTaskAction 就不会撞限流）
    $tmpOfd1 = tempnam(sys_get_temp_dir(), 'qs_ofd_1_') . '.ofd';
    $tmpOfd2 = tempnam(sys_get_temp_dir(), 'qs_ofd_2_') . '.ofd';
    file_put_contents($tmpOfd1, "PK\x03\x04" . bin2hex(random_bytes(32)));
    file_put_contents($tmpOfd2, "PK\x03\x04" . bin2hex(random_bytes(32)));

    // 为了不触发 ParseInvoiceOfdAction 本身的异常处理（它会自己 catch），
    // 我们用 "OFD 上传 → DispatchParseTaskAction 分支不会走" 这个核心断言。
    // 换一种方式：手动 upload 路径模拟 ofd，看它有没有被记成 skipped_quota。
    $uploadedOfds = [];
    foreach ([$tmpOfd1, $tmpOfd2] as $idx => $p) {
        $uploadedOfds[] = UploadedFile::createFromBase(
            new \Symfony\Component\HttpFoundation\File\UploadedFile(
                $p, "qs-ofd-{$idx}.ofd", 'application/ofd', null, true
            ), true
        );
    }

    $roD = Request::create(
        "$PREFIX/documents", 'POST',
        ['client_id' => $clientId, 'period' => '2026-12', 'source' => 'api'], [],
        ['files' => $uploadedOfds],
        ['CONTENT_TYPE' => 'multipart/form-data', 'ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer $TOKEN"]
    );
    $respD = handleRequest($roD);
    $bodyD = json_decode($respD->getContent(), true);
    $summaryD = $bodyD['data'] ?? [];
    echo "   D-DEBUG HTTP={$respD->getStatusCode()} body=" . substr($respD->getContent(), 0, 600) . "\n";

    check("D-HTTP 200", $respD->getStatusCode() === 200);
    check("D-total=2", ($summaryD['total'] ?? -1) === 2);
    // 两个 ofd 都不应该被限流——本地解析不消耗 AI 配额
    check("D-skipped_quota=0", ($summaryD['skipped_quota'] ?? -1) === 0);
    check("D-无任何 item 状态为 skipped_quota", ! collect($summaryD['items'] ?? [])->contains(fn ($it) => ($it['status'] ?? '') === 'skipped_quota'));
    // ai_tasks 应该为 0——ofd 本地解析不建 AI 任务
    check("D-ai_tasks 表 = 0", DB::table('ai_tasks')->where('tenant_id', $TENANT)->count() === 0);

    @unlink($tmpOfd1); @unlink($tmpOfd2);

    // ====================================================================
    // SUMMARY
    // ====================================================================
    echo "\n========== RESULT: {$passes} / {$total} CHECKS PASSED ==========\n";
    $allGreen = ($passes === $total);
    if ($allGreen) {
        echo "ALL {$total} SELF-TESTS PASSED -- QUOTA SKIPPED GREEN\n";
    } else {
        echo ($total - $passes) . " FAILURES -- review above markers\n";
    }

    $teardown();
    exit($allGreen ? 0 : 1);

} catch (\Throwable $e) {
    fwrite(STDERR, "\nFATAL EXCEPTION: " . get_class($e) . ": {$e->getMessage()}\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n\n");
    $teardown();
    exit(1);
}
