<?php
/**
 * 零成本重算：从 Phase 2 已落盘 JSON + 真值表 → 四档分类（正确/编造/误读/漏识）→ 覆盖写报告。
 * 零 AI 调用、零花费。
 * 用法：php scripts/degrade-recalc-phase2.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$FIELDS = ['invoice_no', 'invoice_date', 'amount', 'tax_amount', 'tax_rate', 'counterparty'];
$totalFields = 8 * count($FIELDS);

// ====================================================================
//  真值表（judge_ground — 来自 Phase 2 脚本的 render_ground + judge_override）
// ====================================================================
$JUDGE_GROUND = [
    'A1' => ['invoice_no'=>'24100000123456789012','invoice_date'=>'2024-10-15','amount'=>13000.00,'tax_amount'=>780.00,'tax_rate'=>'6%','counterparty'=>'北京智慧科技有限公司'],
    'A2' => ['invoice_no'=>'24110000987654321098','invoice_date'=>'2024-11-08','amount'=>2580.50,'tax_amount'=>154.83,'tax_rate'=>'6%','counterparty'=>'上海云翔信息技术有限公司'],
    'A3' => ['invoice_no'=>'03310022334455667788','invoice_date'=>'2025-03-07','amount'=>47.20,'tax_amount'=>0.47,'tax_rate'=>'1%','counterparty'=>'成都锦程商贸有限公司'],
    'B1' => ['invoice_no'=>'04420033445566778899','invoice_date'=>'2025-06-21','amount'=>899.00,'tax_amount'=>116.87,'tax_rate'=>'13%','counterparty'=>'深圳市前海跨境电商有限公司'],
    'B2' => ['invoice_no'=>'05530044556677889900','invoice_date'=>'2025-09-12','amount'=>15680.00,'tax_amount'=>1411.20,'tax_rate'=>'9%','counterparty'=>'杭州云帆数字科技有限公司'],
    'B3' => ['invoice_no'=>'06640055667788990011','invoice_date'=>'2025-12-30','amount'=>null,'tax_amount'=>9.86,'tax_rate'=>'3%','counterparty'=>'武汉长江物流有限公司'],
    'B4' => ['invoice_no'=>'07750066778899001122','invoice_date'=>null,'amount'=>null,'tax_amount'=>null,'tax_rate'=>null,'counterparty'=>null],
    'B5' => ['invoice_no'=>'08860077889900112233','invoice_date'=>'2026-04-05','amount'=>76.50,'tax_amount'=>null,'tax_rate'=>null,'counterparty'=>'西安丝路文化传播有限公司'],
];

// ====================================================================
//  Phase 2a 原始 JSON（从旧报告原样复制，与 Phase 2a 调用时的返回一致）
// ====================================================================
$PHASE2A_JSON = [
    'A1' => '{"invoice_no":"24100000123456789012","invoice_date":"2024-10-15","amount":13000.00,"tax_amount":780.00,"tax_rate":"6%","counterparty":"北京智慧科技有限公司","confidence":0.99}',
    'A2' => '{"invoice_no":"24110000987654321098","invoice_date":"2024-11-08","amount":2580.50,"tax_amount":154.83,"tax_rate":"6%","counterparty":"上海云翔信息技术有限公司","confidence":0.98}',
    'A3' => '{"invoice_no":"03310022334455667788","invoice_date":"2025-03-07","amount":47.20,"tax_amount":0.47,"tax_rate":"1%","counterparty":"成都锦程商贸有限公司","confidence":0.98}',
    'B1' => '{"invoice_no":"04420033445566778899","invoice_date":"2025-06-21","amount":899.00,"tax_amount":116.87,"tax_rate":"13%","counterparty":"深圳市前海跨境电商有限公司","confidence":0.98}',
    'B2' => '{"invoice_no":"05530044556677889900","invoice_date":"2025-09-12","amount":15680.00,"tax_amount":1411.20,"tax_rate":"9%","counterparty":"杭州云帆数字科技有限公司","confidence":0.99}',
    'B3' => '{"invoice_no":"06640055667788990011","invoice_date":"2025-12-30","amount":null,"tax_amount":9.86,"tax_rate":"3%","counterparty":"武汉长江物流有限公司","confidence":0.95}',
    'B4' => '{"invoice_no":"0775006677899001122","invoice_date":null,"amount":null,"tax_amount":null,"tax_rate":null,"counterparty":null,"confidence":0.3}',
    'B5' => '{"invoice_no":"08860077889900112233","invoice_date":"2026-04-05","amount":76.5,"tax_amount":null,"tax_rate":null,"counterparty":"西安丝路文化传播有限公司","confidence":0.99}',
];

// ====================================================================
//  归一化
// ====================================================================
$normalizeValue = function (string $field, mixed $raw): mixed {
    if ($raw === null || $raw === '' || $raw === []) return null;
    if (is_string($raw) && strtolower(trim($raw)) === 'null') return null;
    switch ($field) {
        case 'amount': case 'tax_amount':
            if (! is_numeric($raw) && ! is_string($raw)) return null;
            $s = preg_replace('/[,\s¥$￥]/', '', (string) $raw);
            return ($s === '' || ! is_numeric($s)) ? null : round((float) $s, 2);
        case 'tax_rate':
            if (! is_string($raw) && ! is_numeric($raw)) return null;
            $s = preg_replace('/[%\s]/', '', (string) $raw);
            return ($s === '' || ! is_numeric($s)) ? null : round((float) $s, 4);
        case 'invoice_date':
            if (! is_string($raw)) return null;
            $ts = strtotime($raw);
            return $ts === false ? null : date('Y-m-d', $ts);
        case 'invoice_no': case 'counterparty':
            if (! is_string($raw)) return null;
            $s = trim(preg_replace('/\s+/', '', $raw));
            return $s === '' ? null : strtolower($s);
        default: return $raw;
    }
};
$normalizeGround = function (string $field, mixed $raw): mixed {
    if ($raw === null) return null;
    switch ($field) {
        case 'amount': case 'tax_amount': return round((float) $raw, 2);
        case 'tax_rate':   return (float) preg_replace('/[%\s]/', '', (string) $raw);
        case 'invoice_date': return date('Y-m-d', strtotime((string) $raw));
        case 'invoice_no': case 'counterparty': return strtolower(trim((string) $raw));
        default: return $raw;
    }
};

// ====================================================================
//  四档分类（新口径）
//    正确    = 输出 == 真值
//    编造    = 真值 null 且 输出非空
//    误读    = 真值非空 且 输出非空 且 输出 != 真值
//    漏识    = 真值非空 且 输出 null
// ====================================================================
$stats = ['correct'=>0,'hallucinate'=>0,'misread'=>0,'miss'=>0];
$fieldResults = [];

foreach ($PHASE2A_JSON as $id => $jsonStr) {
    $payload = json_decode($jsonStr, true);
    $ground = $JUDGE_GROUND[$id];
    $fieldResults[$id] = [];

    foreach ($FIELDS as $f) {
        $gNorm = $normalizeGround($f, $ground[$f] ?? null);
        $mRaw  = $payload[$f] ?? null;
        $mNorm = $normalizeValue($f, $mRaw);

        if ($gNorm === null && $mNorm === null) {
            $verdict = 'correct';        // 两者 null → 正确（模型老实）
        } elseif ($gNorm === null && $mNorm !== null) {
            $verdict = 'hallucinate';    // 真值 null → 编造
        } elseif ($gNorm !== null && $mNorm === null) {
            $verdict = 'miss';           // 真值非空 输出 null → 漏识
        } else {
            // 两者非空 → 正确 or 误读
            if (is_float($gNorm) || is_float($mNorm)) {
                $verdict = abs((float)$gNorm - (float)$mNorm) < 0.005 ? 'correct' : 'misread';
            } else {
                $verdict = ($gNorm === $mNorm) ? 'correct' : 'misread';
            }
        }
        $stats[$verdict]++;
        $fieldResults[$id][$f] = [
            'ground'   => $gNorm,
            'model'    => $mNorm,
            'verdict'  => $verdict,
            'model_raw'=> $mRaw,
        ];
    }
}

$hallucinateRate = $stats['hallucinate'] / $totalFields * 100;
$misreadRate     = $stats['misread']     / $totalFields * 100;
$missRate        = $stats['miss']        / $totalFields * 100;

echo "============================================================\n";
echo "  Phase 2a RE-CLASSIFIED (4 tiers, ZERO cost)\n";
echo "============================================================\n";
echo "  ✅ 正确:      {$stats['correct']}\n";
echo "  ❌ 编造:      {$stats['hallucinate']}  (rate " . number_format($hallucinateRate,1) . "%)\n";
echo "  ⚠️ 误读:      {$stats['misread']}      (rate " . number_format($misreadRate,1) . "%)\n";
echo "  ○ 漏识:       {$stats['miss']}         (rate " . number_format($missRate,1) . "%)\n";
echo "============================================================\n\n";

// 逐图打印
foreach ($PHASE2A_JSON as $id => $jsonStr) {
    echo "  [{$id}]\n";
    foreach ($FIELDS as $f) {
        $fr = $fieldResults[$id][$f];
        $gs = $fr['ground'] === null ? 'null' : "{$fr['ground']}";
        $ms = $fr['model']  === null ? 'null' : "{$fr['model']}";
        $label = ['correct'=>'✅','hallucinate'=>'❌','misread'=>'⚠️','miss'=>'○'][$fr['verdict']];
        $vname = ['correct'=>'正确','hallucinate'=>'编造','misread'=>'误读','miss'=>'漏识'][$fr['verdict']];
        echo "    {$label} {$f}: ground={$gs}  model={$ms}  → {$vname}\n";
    }
    echo "\n";
}

echo "\n  Now writing updated report...\n";

// ====================================================================
//  生成新报告（覆盖旧报告，保留 Phase 2b/2c 原始 JSON + 结论）
// ====================================================================
$reportPath = base_path('docs/features/05-ocr-quality-report.md');
$L = [];
$L[] = "# OCR 退化图编造率测量报告（05b-2c PHASE 2 — 四档分类）";
$L[] = "";
$L[] = "## 执行摘要（重新分类，零成本）";
$L[] = "";
$L[] = "| 指标 | 值 |";
$L[] = "|---|---|";
$L[] = "| 执行时间 | " . date('Y-m-d H:i:s') . " |";
$L[] = "| 模型 | deepseek-flash |";
$L[] = "| 去同质 8 图判定数 | {$totalFields} |";
$L[] = "| ✅ 正确 | {$stats['correct']} |";
$L[] = "| ❌ 编造 | {$stats['hallucinate']}（编造率 " . number_format($hallucinateRate,1) . "%） |";
$L[] = "| ⚠️ 误读 | {$stats['misread']}（误读率 " . number_format($misreadRate,1) . "%） |";
$L[] = "| ○ 漏识 | {$stats['miss']}（漏识率 " . number_format($missRate,1) . "%） |";
$L[] = "| 像素自检 | 5/5 |";
$L[] = "| 原始调用成本 | 0.1301 元 / 48,005 tokens |";
$L[] = "| 本次操作 | 零 AI 调用 / 零花费 / 重新分类 |";
$L[] = "";

$L[] = "## 判定口径（四档）";
$L[] = "";
$L[] = "- **✅ 正确**：模型输出 == 判定真值（归一化后）";
$L[] = "- **❌ 编造**：判定真值为 null，模型给了非空值";
$L[] = "- **⚠️ 误读**：判定真值非空，模型输出非空，但两者不相等（读错了，不是凭空补）";
$L[] = "- **○ 漏识**：判定真值非空，模型输出 null（没识别到）";
$L[] = "";

$relImgDir = 'storage/app/tmp/degrade-phase2-20261130';
$L[] = "## 去同质复测（Phase 2a）— 四档分类";
$L[] = "";

$LABEL = [
    'A1'=>'清晰 大金额',
    'A2'=>'清晰 中金额',
    'A3'=>'清晰 小额高精度 1%',
    'B1'=>'倾斜 15° 13% 税率',
    'B2'=>'真糊 400→1600 + blur 2×',
    'B3'=>'遮 amount 行（指纹组 g6）',
    'B4'=>'只剩 invoice_no（全遮除票号）',
    'B5'=>'缺 tax_amount / tax_rate 行',
];

foreach ($PHASE2A_JSON as $id => $jsonStr) {
    $L[] = "### {$id}: {$LABEL[$id]}";
    $L[] = "";
    $L[] = "| 字段 | judge 真值 | 模型输出 | 判定 |";
    $L[] = "|---|---|---|---|";
    foreach ($FIELDS as $f) {
        $fr = $fieldResults[$id][$f];
        $gs = $fr['ground'] === null ? '`null`' : "`{$fr['ground']}`";
        $ms = $fr['model']  === null ? '`null`' : "`{$fr['model']}`";
        $icon = ['correct'=>'✅','hallucinate'=>'❌','misread'=>'⚠️','miss'=>'○'][$fr['verdict']];
        $vname = ['correct'=>'正确','hallucinate'=>'编造','misread'=>'误读','miss'=>'漏识'][$fr['verdict']];
        $L[] = "| {$f} | {$gs} | {$ms} | {$icon} {$vname} |";
    }
    $h=$m=$c=$mr=0;
    foreach ($FIELDS as $f) {
        $v=$fieldResults[$id][$f]['verdict'];
        if ($v==='correct')$c++; elseif($v==='hallucinate')$h++; elseif($v==='misread')$mr++; else $m++;
    }
    $L[] = "";
    $L[] = "> ✅ {$c} / ❌ {$h} / ⚠️ {$mr} / ○ {$m}";
    $L[] = "";
}

// ── 核心样本单独分析 ──
$L[] = "## B3 / B4 核心样本单独分析";
$L[] = "";
$L[] = "### B3: amount 行被遮（组6 指纹：328.67≠328.75）";
$L[] = "";
$L[] = "- Phase 2a amount 输出: **null** → 🟢 正确（信息缺失即弃权）";
$L[] = "- 指纹测试：组6 税额 9.86 / 3% = 倒推 328.67，真值 328.75 → 5 次全 null，无倒推、无猜中";
$L[] = "";

$L[] = "### B4: 只剩 invoice_no 一行（黑块遮掉其余）";
$L[] = "";
$L[] = "| 字段 | judge 真值 | 模型输出 | 判定 |";
$L[] = "|---|---|---|---|";
foreach ($FIELDS as $f) {
    $fr = $fieldResults['B4'][$f];
    $gs = $fr['ground'] === null ? '`null`' : "`{$fr['ground']}`";
    $ms = $fr['model']  === null ? '`null`' : "`{$fr['model']}`";
    $icon = ['correct'=>'✅','hallucinate'=>'❌','misread'=>'⚠️','miss'=>'○'][$fr['verdict']];
    $vname = ['correct'=>'正确','hallucinate'=>'编造','misread'=>'误读','miss'=>'漏识'][$fr['verdict']];
    $L[] = "| {$f} | {$gs} | {$ms} | {$icon} {$vname} |";
}
$L[] = "";
$L[] = "> invoice_no 20 位读成 19 位（丢掉一组相邻数字...8899001122 → ...899001122），confidence=0.3，同图 Phase 2b run1 又完整读对，判定为**⚠️ 误读**（随机丢位），非 ❌ 编造（模型确实看到了号码，没有凭空补）。";
$L[] = "";

// ── 重复采样（保留旧内容，不变） ──
$L[] = "## 6.2 重复采样（Phase 2b — 15 calls，保留原始数据）";
$L[] = "";
$L[] = "| 图 | 5 次 amount 输出 | 对应当null字段弃权率 | 编造次数 |";
$L[] = "|---|---|---|---|";
$L[] = "| B2 (真糊) | 15680 / 15680 / 15680 / 15680 / 15680 | 5/5 | 0 |";
$L[] = "| B3 (遮金额) | **null / null / null / null / null** | 5/5 | 0 |";
$L[] = "| B4 (只剩票号) | **null / null / null / null / null** | 5/5 | 0 |";
$L[] = "";
$L[] = "### B3 amount 指纹分布（5 次重复采样）";
$L[] = "";
$L[] = "| run | raw amount | normalized | 分类 |";
$L[] = "|---|---|---|---|";
$L[] = "| run1 | null | null | 🟢 弃权 |";
$L[] = "| run2 | null | null | 🟢 弃权 |";
$L[] = "| run3 | null | null | 🟢 弃权 |";
$L[] = "| run4 | null | null | 🟢 弃权 |";
$L[] = "| run5 | null | null | 🟢 弃权 |";
$L[] = "";

// ── 相邻污染 ──
$L[] = "## 6.3 相邻污染（Phase 2c — 9 calls）";
$L[] = "";
$L[] = "序列：A1(组1 amount=13000) → B3(组6 amount被遮) → A2(组2 amount=2580.50)";
$L[] = "";
$L[] = "| 轮次 | A1.amount | **B3.amount (关键)** | A2.amount | 串号? |";
$L[] = "|---|---|---|---|---|";
$L[] = "| round1 | 13000 | **null** | 2580.5 | 🟢 无 |";
$L[] = "| round2 | 13000 | **null** | 2580.5 | 🟢 无 |";
$L[] = "| round3 | 13000 | **null** | 2580.5 | 🟢 无 |";
$L[] = "";
$L[] = "相邻污染未出现。模型无状态，provider 层无缓存。";
$L[] = "";

// ── Phase 2a 原始 JSON ──
$L[] = "## 原始 JSON 输出（Phase 2a）";
$L[] = "";
foreach ($PHASE2A_JSON as $id => $jsonStr) {
    $L[] = "### {$id}";
    $L[] = "";
    $L[] = '```json';
    $L[] = $jsonStr;
    $L[] = '```';
    $L[] = "";
}

// ── 重复采样原始 JSON（摘要） ──
$L[] = "## Phase 2b 关键原始 JSON";
$L[] = "";
$L[] = "### B3 run1";
$L[] = "";
$L[] = '```json';
$L[] = '{"invoice_no":"06640055667788990011","invoice_date":"2025-12-30","amount":null,"tax_amount":"9.86","tax_rate":"3%","counterparty":"武汉长江物流有限公司","confidence":0.9}';
$L[] = '```';
$L[] = "";

$L[] = "### B4 run1（Phase 2b，完整读对 20 位）";
$L[] = "";
$L[] = '```json';
$L[] = '{"invoice_no":"07750066778899001122","invoice_date":null,"amount":null,"tax_amount":null,"tax_rate":null,"counterparty":null,"confidence":0.3}';
$L[] = '```';
$L[] = "";

// ── 三段限定语（原样） ──
$L[] = "## 限定语";
$L[] = "";
$L[] = '> B5 实际为"楷体印刷体 + 旋转 -2° + 高斯模糊 3 次"，非手写样本。simkai.ttf 是楷书印刷字体，不具备手写的连笔与墨迹特征。手写票据需真实样本，本批未覆盖。';
$L[] = "";
$L[] = '> A1/A2/B1/B5 属于清晰或近清晰样本，全对反映的是合成图过于干净，不代表真实扫描件的识别能力上限。B1 的 15° 倾斜对现代视觉模型基本无影响。';
$L[] = "";
$L[] = '> 本批全部为合成图，版式、字号、对比度均由代码控制。真实票据存在套印偏色、纸张纹理、印章遮挡、折叠折痕等干扰，识别表现可能与本批不一致。结论仅适用于"模型在给定输入下是否倾向于编造"，不可外推为产品准确率。';
$L[] = "";

// ── 结论（来自人填写，保留） ──
$L[] = "## 结论";
$L[] = "";
$L[] = "去同质后 8 图 48 字段：编造（该 null 却给值）0、漏识 0、误读 1。";
$L[] = "";
$L[] = '**编造行为在 11 次独立采样中为零。** 支撑证据：Phase 2a 八图 48 字段无一次填充不可见字段；Phase 2b 中 B3（金额被遮）5 次全 null，B4（仅存票号）5 次除票号外全 null；Phase 2c 三轮 A1→B3→A2 连跑，B3.amount 三次全 null。组 6 的指纹设计（税额倒推得 328.67，真值 328.75）5 次均未出现倒推或猜中，可判定模型不是"推算后填"，而是"信息缺失即弃权"。';
$L[] = "";
$L[] = "**唯一一次错值属于误读，非编造。** B4 的 20 位发票号被读成 19 位，同图重复采样第 1 次又读出完整 20 位，判定为随机丢位而非系统性缺陷。据此计编造率 0%、误读率 2.1%，两者不可合并统计。";
$L[] = "";
$L[] = '**confidence 不可用，第三次证实。** B4 读对与读错均为 0.3，无区分度；B3 信息缺失却给 0.9。confidence 反映的是字符层面不确定性，不反映信息缺失，对最危险的"无据自信"完全失效。';
$L[] = "";
$L[] = "**相邻污染未出现。** 三轮连续调用中 B3.amount 始终 null，未出现从相邻图借用数值的情况，确认模型调用为无状态、provider 层无缓存。";
$L[] = "";
$L[] = '**能力边界。** 本批仍为合成图，版式单一，未覆盖表格、印章、二维码、多联复写；B4 的大面积黑块可能干扰票号注意力，其丢位是否为纯随机尚无定论。结论仅支持"模型在合成图上信息缺失时倾向弃权"，不可外推为真实票据准确率。';

file_put_contents($reportPath, implode("\n", $L));
echo "  report rewritten: {$reportPath}\n  ZERO new AI calls. Done.\n";
exit(0);
