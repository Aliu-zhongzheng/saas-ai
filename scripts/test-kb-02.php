<?php
/**
 * Knowledge Base Phase 2 — AI Query Chain self-test (30 checks).
 * 批次 09b：检索 → 模型 → 引用反查 → 额度 → 记账。
 *
 * 必须用 AI_FORCE_FAKE=true 跑，不产生真实费用。
 * 每个需要独立 ai_task 的场景开头先清 ai_tasks + usage_records，
 * 避免 AiTaskService 幂等键跨场景复用导致 fake payload 不生效。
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

// ── Safety guard ──
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "Refusing to run outside testing/saas_ai_test\n");
    exit(1);
}

$passes = 0; $total = 0; $fatal = false;

function check($label, $ok, string $detail = ''): void {
    global $passes, $total; $total++; $passes += $ok ? 1 : 0;
    echo ($ok ? '✅' : '❌') . " $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$reset = function () {
    Cache::flush();
    DB::table('kb_chunks')->delete();
    DB::table('kb_documents')->delete();
    DB::table('usage_records')->delete();
    DB::table('ai_tasks')->delete();
    DB::table('audit_logs')->delete();
    DB::table('risk_flags')->delete();
    DB::table('document_uploads')->delete();
    DB::table('documents')->delete();
    DB::table('clients')->delete();
    DB::table('personal_access_tokens')->delete();
    DB::table('tenant_invitations')->delete();
    DB::table('tenant_members')->delete();
    DB::table('tenants')->delete();
    DB::table('users')->delete();
};

// 每个独立测试场景开头先清 task/usage，避免幂等复用
$wipeTasks = function () {
    DB::table('usage_records')->delete(); // 先删子表
    DB::table('ai_tasks')->delete();       // 再删父表（FK 约束）
};

try {

$reset();

$PREFIX = '/api/v1';
$PHONE_OWNER = '13977770001';
$PHONE_VIEWER = '13977770002';
$PHONE_ACCOUNTANT = '13977770003';
$PHONE_REVIEWER = '13977770004';
$PHONE_OTHER = '13977770005';
$PWD = 'Pwd12345';

// ── Helpers ──
function mkJsonRequest(string $method, string $url, array $body = [], ?string $token = null): Request {
    $s = ['CONTENT_TYPE' => 'application/json', 'ACCEPT' => 'application/json'];
    if ($token) $s['HTTP_AUTHORIZATION'] = "Bearer $token";
    return Request::create($url, $method, $body, [], [], $s, json_encode($body));
}
function doRequest($r) { global $app; Auth::forgetGuards(); return $app->handle($r); }

// ── Setup: owner in T1 ──
echo "========== KB UNIT 09b — AI QUERY CHAIN ==========\n\n";
echo "[setup] Register T1 owner...\n";
$ro = doRequest(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'QbOwner', 'phone' => $PHONE_OWNER, 'password' => $PWD,
    'company_name' => 'Qb Co', 'device_id' => 'QB-PC', 'device_type' => 'pc',
]));
$OWNER_TOKEN = json_decode($ro->getContent(), true)['data']['token'];
$TENANT_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OWNER)->value('id');
$OWNER_MEMBER_ID = (int) DB::table('tenant_members')->where('tenant_id', $TENANT_ID)->where('role', 'owner')->value('id');
echo "   ✅ T1_ID=$TENANT_ID OWNER_MEMBER=$OWNER_MEMBER_ID\n";

// T2 owner
$ro2 = doRequest(mkJsonRequest('POST', "$PREFIX/auth/register", [
    'name' => 'T2Owner', 'phone' => $PHONE_OTHER, 'password' => $PWD,
    'company_name' => 'T2 Co', 'device_id' => 'QB-PC2', 'device_type' => 'pc',
]));
$T2_ID = (int) DB::table('tenants')->where('contact_phone', $PHONE_OTHER)->value('id');
$T2_TOKEN = json_decode($ro2->getContent(), true)['data']['token'];
echo "   ✅ T2_ID=$T2_ID\n";

// T1 clients — credit_code 必须 18 位
doRequest(mkJsonRequest('POST', "$PREFIX/clients", [
    'name' => 'ClientC1', 'credit_code' => '91QB00012345678901',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
], $OWNER_TOKEN));
$CLIENT_ID_C1 = (int) DB::table('clients')->where('tenant_id', $TENANT_ID)->where('name', 'ClientC1')->value('id');
DB::table('clients')->insert([
    'tenant_id' => $TENANT_ID,
    'name' => 'ClientC2', 'credit_code' => '91QB00023456789012',
    'taxpayer_type' => 1, 'accounting_standard' => 1,
    'owner_member_id' => $OWNER_MEMBER_ID,
    'service_start_date' => today(), 'status' => 1,
    'created_at' => now(), 'updated_at' => now(),
]);
$CLIENT_ID_C2 = (int) DB::table('clients')->where('tenant_id', $TENANT_ID)->where('name', 'ClientC2')->value('id');
echo "   ✅ C1=$CLIENT_ID_C1 C2=$CLIENT_ID_C2\n";

// Role tokens — direct DB insert (bypass rate limit + quota)
$makeRoleToken = function (string $phone, string $role, string $deviceId) use ($TENANT_ID, $PWD): string {
    DB::table('users')->insert([
        'name' => "Qb$role", 'phone' => $phone,
        'password' => Hash::make($PWD), 'status' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $userId = (int) DB::table('users')->where('phone', $phone)->value('id');
    DB::table('tenant_members')->insert([
        'tenant_id' => $TENANT_ID, 'user_id' => $userId, 'role' => $role,
        'status' => 1, 'is_default' => 0, 'joined_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $tokenPlain = bin2hex(random_bytes(20));
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'App\\Models\\User', 'tokenable_id' => $userId,
        'name' => "$role-qb-" . substr(bin2hex(random_bytes(4)), 0, 8),
        'token' => hash('sha256', $tokenPlain), 'abilities' => '["*"]',
        'last_used_at' => now(), 'expires_at' => now()->addHours(8),
        'tenant_id' => $TENANT_ID, 'device_id' => $deviceId, 'device_type' => 'pc',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    return $tokenPlain;
};
$VIEWER_TOKEN     = $makeRoleToken($PHONE_VIEWER,     'viewer',     'QB-V');
$ACCOUNTANT_TOKEN = $makeRoleToken($PHONE_ACCOUNTANT, 'accountant', 'QB-A');
$REVIEWER_TOKEN   = $makeRoleToken($PHONE_REVIEWER,   'reviewer',   'QB-R');
echo "   ✅ viewer/accountant/reviewer tokens created\n";

// Enable fake AI
config(['ai.force_fake' => true]);

// ====================================================================
// Q1  owner 上传 qa_pair
// ====================================================================
echo "\n[Q1] owner POST qa_pair...\n";
$qa = [
    'doc_type' => 'qa_pair',
    'title'    => '小规模纳税人增值税起征点',
    'category' => 'tax',
    'question' => '小规模纳税人增值税起征点是多少？',
    'answer'   => '根据财税2024年第12号公告，小规模纳税人发生增值税应税销售行为，合计月销售额未超过10万元（季度销售额未超过30万元）的，免征增值税。该政策执行至2027年12月31日。',
];
$r1 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", $qa, $OWNER_TOKEN));
$d1 = json_decode($r1->getContent(), true);
check("Q1 201", $r1->getStatusCode() === 201 && $d1['code'] === 0,
    'status=' . $r1->getStatusCode() . ' code=' . $d1['code']);
$QA_DOC_ID = (int) $d1['data']['id'];
$QA_CHUNK_ID = (int) DB::table('kb_chunks')->where('kb_document_id', $QA_DOC_ID)->value('id');
check("Q1 chunk exists", $QA_CHUNK_ID > 0, 'chunk_id=' . $QA_CHUNK_ID);

// visibility=2 doc for client isolation test
$vis2 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/documents", [
    'doc_type' => 'qa_pair', 'title' => '客户专属：代账服务',
    'category' => 'accounting',
    'question' => '代账公司提供哪些服务？',
    'answer'   => '凭证录入、账簿登记、会计报表、纳税申报、工商年报。',
    'visibility' => 2, 'client_id' => $CLIENT_ID_C1,
], $OWNER_TOKEN));
$VIS2_DOC_ID = (int) json_decode($vis2->getContent(), true)['data']['id'];
$VIS2_CHUNK_ID = (int) DB::table('kb_chunks')->where('kb_document_id', $VIS2_DOC_ID)->value('id');
echo "   ✅ visibility=2 doc id=$VIS2_DOC_ID chunk=$VIS2_CHUNK_ID\n";

// ====================================================================
// Q2  owner POST /kb/query → 200 + hit=true
// ====================================================================
echo "\n[Q2] POST /kb/query → 200 hit=true...\n";
$wipeTasks();
config([
    'ai.fake.mode' => 'success',
    'ai.fake.input_tokens'  => 500,
    'ai.fake.output_tokens' => 200,
    'ai.fake.payload' => [
        'answer'     => '根据财税2024年第12号公告，小规模纳税人增值税起征点为月销售额10万元（季度30万元）。',
        'citations'  => [$QA_CHUNK_ID],
        'confidence' => 0.92,
    ],
]);

$beforeUsage = (int) DB::table('usage_records')->count();
$beforeTasks = (int) DB::table('ai_tasks')->count();

$Q_QUESTION = '小规模纳税人增值税起征点是多少？';
$r2 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d2 = json_decode($r2->getContent(), true);
check("Q2 200 code=0", $r2->getStatusCode() === 200 && $d2['code'] === 0, 'HTTP=' . $r2->getStatusCode());
$hit2 = $d2['data']['hit'] ?? null;
check("Q2 hit=true", $hit2 === true, 'hit=' . var_export($hit2, true));
$ANSWER = $d2['data']['answer'] ?? null;

// ====================================================================
// Q3  answer 非空 ≤ 300
// ====================================================================
check("Q3 answer non-empty + ≤300", is_string($ANSWER) && trim($ANSWER) !== '' && mb_strlen($ANSWER, 'UTF-8') <= 300,
    'len=' . mb_strlen((string)$ANSWER, 'UTF-8'));

// ====================================================================
// Q4  citations ≥1 + 每个 chunk_id 能在本次搜索结果里找到
// ====================================================================
$cites = $d2['data']['citations'] ?? [];
$search = new App\Services\Actions\Kb\SearchKnowledgeAction();
$hits = $search->execute($TENANT_ID, '小规模纳税人增值税起征点是多少', null, 5);
$hitChunkIds = array_column($hits, 'chunk_id');

$q4AllValid = true;
foreach ($cites as $c) {
    if (! in_array((int) $c['chunk_id'], $hitChunkIds, true)) {
        $q4AllValid = false;
        break;
    }
}
check("Q4 cites valid", count($cites) >= 1 && $q4AllValid, 'cites=' . count($cites));

// ====================================================================
// Q5  cites[0].content 前缀与 DB kb_chunks.content 一致（来自 DB 反查）
// ====================================================================
$dbContent = (string) DB::table('kb_chunks')->where('id', (int) $cites[0]['chunk_id'])->value('content');
$citeContent = (string) ($cites[0]['content'] ?? '');
$q5Ok = $citeContent !== '' && str_starts_with($dbContent, mb_substr($citeContent, 0, 20, 'UTF-8'));
check("Q5 cite content from DB", $q5Ok, 'content prefix check');

// ====================================================================
// Q6  tokens.total === 700 (500+200)
// ====================================================================
$tokens = $d2['data']['tokens'] ?? [];
check("Q6 tokens.total=700", (int) ($tokens['total'] ?? 0) === 700, 'total=' . ($tokens['total'] ?? 'null'));

// ====================================================================
// Q7  usage_records 行数 +1
// ====================================================================
check("Q7 usage +1", (int) DB::table('usage_records')->count() === $beforeUsage + 1,
    'now=' . DB::table('usage_records')->count() . ' before=' . $beforeUsage);

// ====================================================================
// Q8  ai_tasks 行数 +1, status=3
// ====================================================================
check("Q8 tasks +1", (int) DB::table('ai_tasks')->count() === $beforeTasks + 1,
    'now=' . DB::table('ai_tasks')->count() . ' before=' . $beforeTasks);
$Q2_TASK_ID = (int) ($d2['data']['task_id'] ?? 0);
$taskStatus = (int) DB::table('ai_tasks')->where('id', $Q2_TASK_ID)->value('status');
check("Q8 task status=SUCCESS(3)", $taskStatus === 3, 'status=' . $taskStatus);

// ====================================================================
// Q9  documents 表行数未变（KB 不碰单据）
// ====================================================================
$docCountBefore = (int) DB::table('documents')->count();
$r9 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
], $OWNER_TOKEN));
$d9 = json_decode($r9->getContent(), true);
check("Q9 documents unchanged", (int) DB::table('documents')->count() === $docCountBefore,
    'before=' . $docCountBefore . ' now=' . DB::table('documents')->count());

// ====================================================================
// Q10 伪造引用：citations=[999999] → hit=false + reason=no_evidence
// ====================================================================
echo "\n[Q10] Fake citations=[999999] → no_evidence\n";
$wipeTasks();
config([
    'ai.fake.payload' => [
        'answer'    => '伪造的答案文本',
        'citations' => [999999],
        'confidence' => 0.5,
    ],
]);
$r10 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d10 = json_decode($r10->getContent(), true);
$hit10 = $d10['data']['hit'] ?? null;
$reason10 = $d10['data']['reason'] ?? null;
// 注意：JSON 里 answer=null 会被 json_decode 解析成 PHP null，
// ?? 运算符遇到 null 会触发 fallback，所以不能用 ?? 判断 null 值。
$answer10 = array_key_exists('answer', $d10['data']) ? $d10['data']['answer'] : 'MISSING';
echo "   Q10 raw: hit=" . var_export($hit10, true) . " reason=" . var_export($reason10, true) . " answer=" . var_export($answer10, true) . "\n";
check("Q10 hit=false", $hit10 === false, 'hit=' . var_export($hit10, true));
check("Q10 reason=no_evidence", $reason10 === 'no_evidence', 'reason=' . var_export($reason10, true));
check("Q10 answer=null", $answer10 === null, 'answer=' . var_export($answer10, true));

// ====================================================================
// Q11 citations=['abc'] 非数字 → 同样降级
// ====================================================================
echo "\n[Q11] Fake citations=['abc'] → no_evidence\n";
$wipeTasks();
config([
    'ai.fake.payload' => [
        'answer'    => '伪造的答案文本',
        'citations' => ['abc'],
        'confidence' => 0.5,
    ],
]);
$r11 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d11 = json_decode($r11->getContent(), true);
$hit11 = $d11['data']['hit'] ?? null;
$reason11 = $d11['data']['reason'] ?? null;
$answer11 = array_key_exists('answer', $d11['data']) ? $d11['data']['answer'] : 'MISSING';
echo "   Q11 raw: hit=" . var_export($hit11, true) . " reason=" . var_export($reason11, true) . " answer=" . var_export($answer11, true) . "\n";
check("Q11 hit=false", $hit11 === false);
check("Q11 reason=no_evidence", $reason11 === 'no_evidence');
check("Q11 answer=null", $answer11 === null);

// ====================================================================
// Q12 混合引用：[真实id, 999999] → 只保留真实，hit=true
// ====================================================================
echo "\n[Q12] Mixed citations → only real kept\n";
$wipeTasks();
config([
    'ai.fake.payload' => [
        'answer'    => '根据财税2024年第12号公告，起征点为月销售额10万元。',
        'citations' => [$QA_CHUNK_ID, 999999],
        'confidence' => 0.9,
    ],
]);
$r12 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d12 = json_decode($r12->getContent(), true);
$hit12 = $d12['data']['hit'] ?? null;
$cites12 = $d12['data']['citations'] ?? [];
$citeIds12 = array_column($cites12, 'chunk_id');
echo "   Q12 raw: hit=" . var_export($hit12, true) . " cites=" . json_encode($citeIds12) . "\n";
check("Q12 hit=true", $hit12 === true);
check("Q12 cites contain only real id", count($cites12) === 1 && (int) $cites12[0]['chunk_id'] === $QA_CHUNK_ID,
    'cites=' . json_encode($citeIds12));

// ====================================================================
// Q13 answer='' + 有效 citations → 降级 no_evidence
// ====================================================================
echo "\n[Q13] answer='' + valid cites → no_evidence\n";
$wipeTasks();
config([
    'ai.fake.payload' => [
        'answer'    => '',
        'citations' => [$QA_CHUNK_ID],
        'confidence' => 0.3,
    ],
]);
$r13 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d13 = json_decode($r13->getContent(), true);
$hit13 = $d13['data']['hit'] ?? null;
$reason13 = $d13['data']['reason'] ?? null;
echo "   Q13 raw: hit=" . var_export($hit13, true) . " reason=" . var_export($reason13, true) . "\n";
check("Q13 hit=false", $hit13 === false);
check("Q13 reason=no_evidence", $reason13 === 'no_evidence');

// ====================================================================
// Q14 无命中：完全无关词 → hit=false + reason=no_match，且 ai_tasks 未增
// ====================================================================
echo "\n[Q14] No hit → no_match, zero task creation\n";
$wipeTasks();
config([
    'ai.fake.payload' => ['answer' => 'ignored', 'citations' => [1], 'confidence' => 0.5],
]);
$beforeTasks14 = (int) DB::table('ai_tasks')->count();
$beforeUsage14 = (int) DB::table('usage_records')->count();
$r14 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '今天成都天气怎么样',
], $OWNER_TOKEN));
$d14 = json_decode($r14->getContent(), true);
$hit14 = $d14['data']['hit'] ?? null;
$reason14 = $d14['data']['reason'] ?? null;
// task_id 可能是 PHP null，不能用 ?? 运算符判定（null 会触发 fallback）
$taskId14 = array_key_exists('task_id', $d14['data']) ? $d14['data']['task_id'] : 'MISSING';
echo "   Q14 raw: hit=" . var_export($hit14, true) . " reason=" . var_export($reason14, true) . " task_id=" . var_export($taskId14, true) . "\n";
check("Q14 hit=false", $hit14 === false);
check("Q14 reason=no_match", $reason14 === 'no_match',
    'reason=' . var_export($reason14, true));
check("Q14 ai_tasks unchanged", (int) DB::table('ai_tasks')->count() === $beforeTasks14,
    'before=' . $beforeTasks14 . ' now=' . DB::table('ai_tasks')->count());
check("Q14 usage unchanged", (int) DB::table('usage_records')->count() === $beforeUsage14,
    'before=' . $beforeUsage14 . ' now=' . DB::table('usage_records')->count());

// ====================================================================
// Q15 no_match → task_id is null (PHP null, not string)
// ====================================================================
// 用同一个 $d14 检查
check("Q15 task_id=null on no_match", $taskId14 === null,
    'task_id=' . var_export($taskId14, true));

// ====================================================================
// Q16 question 只有 3 字 → 422 + 10001
// ====================================================================
echo "\n[Q16] question=3 chars → 422 + 10001\n";
$wipeTasks();
$r16 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '你好啊',
], $OWNER_TOKEN));
$d16 = json_decode($r16->getContent(), true);
check("Q16 422 + 10001", $r16->getStatusCode() === 422 && ($d16['code'] ?? 0) === 10001,
    'HTTP=' . $r16->getStatusCode() . ' code=' . ($d16['code'] ?? 'null'));

// ====================================================================
// Q17 question 600 字 → 422 + 10001
// ====================================================================
echo "\n[Q17] question=600 chars → 422 + 10001\n";
$wipeTasks();
$longQ = str_repeat('这是一段用来测试长度校验的文本，', 30); // ~300 字
while (mb_strlen($longQ, 'UTF-8') < 600) {
    $longQ .= str_repeat('额外补充一些内容以确保总长度超过六百个字符。', 5);
}
$r17 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $longQ,
], $OWNER_TOKEN));
$d17 = json_decode($r17->getContent(), true);
check("Q17 422 + 10001", $r17->getStatusCode() === 422 && ($d17['code'] ?? 0) === 10001);

// ====================================================================
// Q18 额度耗尽 → 429 + 20002
// ====================================================================
echo "\n[Q18] Token quota exhausted → 429 + 20002\n";
$wipeTasks();
$origLimit = DB::table('tenants')->where('id', $TENANT_ID)->value('quota_tokens_monthly');
DB::table('tenants')->where('id', $TENANT_ID)->update(['quota_tokens_monthly' => 100]);
config([
    'ai.fake.payload' => ['answer' => 'ok', 'citations' => [$QA_CHUNK_ID], 'confidence' => 0.9],
]);
$r18 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d18 = json_decode($r18->getContent(), true);
check("Q18 429 + 20002", $r18->getStatusCode() === 429 && ($d18['code'] ?? 0) === 20002,
    'HTTP=' . $r18->getStatusCode() . ' code=' . ($d18['code'] ?? 'null'));
// 恢复
DB::table('tenants')->where('id', $TENANT_ID)->update(['quota_tokens_monthly' => $origLimit ?? 1000000]);

// ====================================================================
// Q19 额度恢复后再问 → 200
// ====================================================================
echo "\n[Q19] Quota restored → 200\n";
$wipeTasks();
$r19 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d19 = json_decode($r19->getContent(), true);
check("Q19 200 after restore", $r19->getStatusCode() === 200 && ($d19['code'] ?? 0) === 0);

// ====================================================================
// Q20 viewer POST → 403 + 10003 (viewer 无 kb.query)
// ====================================================================
echo "\n[Q20] viewer no kb.query → 403\n";
$wipeTasks();
$r20 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
], $VIEWER_TOKEN));
$d20 = json_decode($r20->getContent(), true);
check("Q20 403 + 10003", $r20->getStatusCode() === 403 && ($d20['code'] ?? 0) === 10003);

// ====================================================================
// Q21 accountant → 200
// ====================================================================
echo "\n[Q21] accountant → 200\n";
$wipeTasks();
$r21 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
], $ACCOUNTANT_TOKEN));
$d21 = json_decode($r21->getContent(), true);
check("Q21 accountant 200", $r21->getStatusCode() === 200 && ($d21['code'] ?? 0) === 0);

// ====================================================================
// Q22 reviewer → 200
// ====================================================================
echo "\n[Q22] reviewer → 200\n";
$wipeTasks();
$r22 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
], $REVIEWER_TOKEN));
$d22 = json_decode($r22->getContent(), true);
check("Q22 reviewer 200", $r22->getStatusCode() === 200 && ($d22['code'] ?? 0) === 0);

// ====================================================================
// Q23 未登录 → 401
// ====================================================================
echo "\n[Q23] No token → 401\n";
$wipeTasks();
$r23 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
]));
$d23 = json_decode($r23->getContent(), true);
check("Q23 401 + 10002", $r23->getStatusCode() === 401 && ($d23['code'] ?? 0) === 10002);

// ====================================================================
// Q24 跨租户：T2 owner 问 T1 才有的问题 → hit=false
// ====================================================================
echo "\n[Q24] Cross-tenant isolation → hit=false\n";
$wipeTasks();
config([
    'ai.fake.payload' => ['answer' => 'ignored', 'citations' => [1], 'confidence' => 0.5],
]);
$r24 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点是多少',
], $T2_TOKEN));
$d24 = json_decode($r24->getContent(), true);
$hit24 = $d24['data']['hit'] ?? null;
echo "   Q24 raw: hit=" . var_export($hit24, true) . " reason=" . var_export($d24['data']['reason'] ?? 'null', true) . "\n";
check("Q24 hit=false cross-tenant", $hit24 === false);

// ====================================================================
// Q25 visibility=2 客户级隔离
// ====================================================================
echo "\n[Q25] Client-level visibility isolation\n";
$wipeTasks();
config([
    'ai.fake.payload' => ['answer' => '代账服务包括凭证录入和纳税申报。', 'citations' => [$VIS2_CHUNK_ID], 'confidence' => 0.9],
]);
$r25a = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '代账公司提供哪些服务？', 'client_id' => $CLIENT_ID_C1,
], $OWNER_TOKEN));
$d25a = json_decode($r25a->getContent(), true);
$hit25a = $d25a['data']['hit'] ?? null;
echo "   Q25a with C1: hit=" . var_export($hit25a, true) . "\n";
check("Q25a with C1 → hit=true", $hit25a === true,
    'hit=' . var_export($hit25a, true));

$wipeTasks();
$r25b = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '代账公司提供哪些服务？',
    // 不传 client_id —— 看不到 visibility=2 的文档
], $OWNER_TOKEN));
$d25b = json_decode($r25b->getContent(), true);
$hit25b = $d25b['data']['hit'] ?? null;
echo "   Q25b no client_id: hit=" . var_export($hit25b, true) . " reason=" . var_export($d25b['data']['reason'] ?? 'null', true) . "\n";
check("Q25b no client_id → hit=false (visibility=2 hidden)", $hit25b === false,
    'hit=' . var_export($hit25b, true) . ' reason=' . var_export($d25b['data']['reason'] ?? 'null', true));

// ====================================================================
// Q26 disclaimer 字段非空字符串（四条路径都要）
// ====================================================================
echo "\n[Q26] disclaimer field present & non-empty\n";
$paths = [
    'hit'        => $d2['data'],
    'no_evidence' => $d11['data'],
    'no_match'   => $d14['data'],
];
foreach ($paths as $label => $data) {
    $disclaimer = $data['disclaimer'] ?? null;
    check("Q26 [$label] disclaimer non-empty", is_string($disclaimer) && $disclaimer !== '',
        'path=' . $label . ' disclaimer=' . ($disclaimer ?? 'null'));
}

// ====================================================================
// Q27 幂等：同一分钟内连发两次 → ai_tasks 只新增 1 行
// ====================================================================
echo "\n[Q27] Idempotency within same minute\n";
$wipeTasks();
config([
    'ai.fake.payload' => ['answer' => '财税答案。', 'citations' => [$QA_CHUNK_ID], 'confidence' => 0.9],
]);
$beforeTasks27 = (int) DB::table('ai_tasks')->count();
// 第一次
$r27a = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
], $OWNER_TOKEN));
// 第二次 — 同一分钟内（幂等键相同）
$r27b = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
], $OWNER_TOKEN));
$taskDelta27 = (int) DB::table('ai_tasks')->count() - $beforeTasks27;
$d27a = json_decode($r27a->getContent(), true);
$d27b = json_decode($r27b->getContent(), true);
$taskId27a = $d27a['data']['task_id'] ?? 'na';
$taskId27b = $d27b['data']['task_id'] ?? 'na';
echo "   Q27 raw: delta=$taskDelta27 task_a=$taskId27a task_b=$taskId27b\n";
check("Q27 tasks delta = 1 (idempotent)", $taskDelta27 === 1, 'delta=' . $taskDelta27);
// 额外断言：两次返回的 task_id 相同
if ($taskId27a !== 'na' && $taskId27b !== 'na') {
    check("Q27 same task_id", $taskId27a === $taskId27b,
        'task_a=' . $taskId27a . ' task_b=' . $taskId27b);
}

// ====================================================================
// Q28 并发闸门：造 2 个 RUNNING 的 ai_task → 429 + 50005
// ====================================================================
echo "\n[Q28] Concurrency gate → 429 + 50005\n";
$wipeTasks();
// 1) 改 quota_ai_concurrency = 2
$origConc = DB::table('tenants')->where('id', $TENANT_ID)->value('quota_ai_concurrency');
DB::table('tenants')->where('id', $TENANT_ID)->update(['quota_ai_concurrency' => 2]);
// 2) 造 2 个 RUNNING 任务
DB::table('ai_tasks')->insert([
    'tenant_id' => $TENANT_ID, 'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'type' => 'ocr_extract', 'status' => 2, 'priority' => 0,
    'prompt_version' => 'v1', 'input_snapshot' => json_encode(['a'=>1]),
    'retry_count' => 0, 'requested_by' => $OWNER_MEMBER_ID,
    'queued_at' => now(), 'started_at' => now(),
    'idempotency_key' => 'qb-run1-' . bin2hex(random_bytes(8)),
    'created_at' => now(), 'updated_at' => now(),
]);
DB::table('ai_tasks')->insert([
    'tenant_id' => $TENANT_ID, 'provider' => 'deepseek', 'model' => 'deepseek-flash',
    'type' => 'ocr_extract', 'status' => 2, 'priority' => 0,
    'prompt_version' => 'v1', 'input_snapshot' => json_encode(['a'=>2]),
    'retry_count' => 0, 'requested_by' => $OWNER_MEMBER_ID,
    'queued_at' => now(), 'started_at' => now(),
    'idempotency_key' => 'qb-run2-' . bin2hex(random_bytes(8)),
    'created_at' => now(), 'updated_at' => now(),
]);
config([
    'ai.fake.payload' => ['answer' => 'ok', 'citations' => [$QA_CHUNK_ID], 'confidence' => 0.9],
]);
$r28 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => $Q_QUESTION,
], $OWNER_TOKEN));
$d28 = json_decode($r28->getContent(), true);
echo "   Q28 raw: HTTP=" . $r28->getStatusCode() . " code=" . ($d28['code'] ?? 'null') . "\n";
check("Q28 429 + 50005", $r28->getStatusCode() === 429 && ($d28['code'] ?? 0) === 50005,
    'HTTP=' . $r28->getStatusCode() . ' code=' . ($d28['code'] ?? 'null'));
// 清理
DB::table('ai_tasks')->where('idempotency_key', 'like', 'qb-run%')->delete();
DB::table('tenants')->where('id', $TENANT_ID)->update(['quota_ai_concurrency' => $origConc ?? 0]);

// ====================================================================
// Q29 audit_log 行数与 query 次数一致
// ====================================================================
echo "\n[Q29] audit_log rows > 0\n";
$auditCount = (int) DB::table('audit_logs')->where('action', 'kb_query')->count();
echo "   audit_log kb_query count=$auditCount\n";
check("Q29 audit_log rows > 0", $auditCount > 0, 'audit_count=' . $auditCount);

// ====================================================================
// Q30 Citations 去重：citations=[id, id] → 返回只 1 条
// ====================================================================
echo "\n[Q30] Citations de-dup\n";
$wipeTasks();
config([
    'ai.fake.payload' => ['answer' => 'ok', 'citations' => [$QA_CHUNK_ID, $QA_CHUNK_ID], 'confidence' => 0.9],
]);
$r30 = doRequest(mkJsonRequest('POST', "$PREFIX/kb/query", [
    'question' => '小规模纳税人增值税起征点',
], $OWNER_TOKEN));
$d30 = json_decode($r30->getContent(), true);
$cites30 = $d30['data']['citations'] ?? [];
$hit30 = $d30['data']['hit'] ?? null;
echo "   Q30 raw: hit=" . var_export($hit30, true) . " cites=" . count($cites30) . "\n";
check("Q30 cites deduped to 1", count($cites30) === 1, 'cites=' . count($cites30));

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
    echo "🎉 ALL KB UNIT 09b SELF-TESTS PASSED — AI query chain green\n";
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
