<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\TenantMember;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Rebuild demo business data for one existing tenant.
 * 重建某个既有租户的演示数据（客户 / 知识库 / 可选单据），幂等可重复执行。
 *
 * 用法：
 *   php artisan db:seed --class=DemoTenantSeeder --force
 *   php artisan db:seed --class=DemoTenantSeeder --force -- --tenant=TS4G3AC --with-documents --sample-dir=D:\saas-samples
 *
 * 设计约束：
 *   - 只删该租户的业务数据（clients / documents / kb_* / risk_flags / document_uploads），
 *     保留 users、tenant_members、ai_tasks、usage_records、audit_logs（历史留痕与用量面板不被清空）。
 *   - ai_tasks / usage_records 通过把 document_id、client_id 置 NULL 断开引用，行本身保留。
 *   - 单据是可选项：只有给了 --with-documents 且样本目录存在时才灌；
 *     样本文件在本地，不入仓库（真实票据不进 git）。
 */
class DemoTenantSeeder extends Seeder
{
    /** Default tenant code (dev tenant 1412). */
    private const DEFAULT_TENANT_CODE = 'TS4G3AC';

    public function run(): void
    {
        $argv = $_SERVER['argv'] ?? [];
        $opts = $this->parseOptions($argv);

        $tenantCode = $opts['tenant'] ?? ((string) getenv('DEMO_TENANT') ?: self::DEFAULT_TENANT_CODE);
        $withDocuments = array_key_exists('with-documents', $opts)
            || getenv('DEMO_WITH_DOCUMENTS') === '1';
        $sampleDir = $opts['sample-dir'] ?? ((string) getenv('DEMO_SAMPLE_DIR') ?: (string) getenv('SAMPLE_DIR'));

        $tenant = Tenant::query()->where('code', $tenantCode)->first();
        if (! $tenant) {
            throw new \RuntimeException("租户 code={$tenantCode} 不存在，先建租户再跑演示数据");
        }

        $tenantId = (int) $tenant->id;
        $owner = TenantMember::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
        if (! $owner) {
            throw new \RuntimeException("租户 {$tenantId} 没有任何成员，先建 owner 再跑演示数据");
        }

        $this->say("== DemoTenantSeeder: tenant={$tenantId} code={$tenantCode} owner_member={$owner->id}");

        // 1) 断开引用并清掉该租户的业务数据（顺序满足 RESTRICT 外键）
        DB::table('ai_tasks')->where('tenant_id', $tenantId)->update([
            'document_id' => null,
            'client_id'   => null,
        ]);
        DB::table('risk_flags')->where('tenant_id', $tenantId)->delete();
        DB::table('document_uploads')->where('tenant_id', $tenantId)->delete();
        DB::table('documents')->where('tenant_id', $tenantId)->delete();
        // 文件系统同步清理：tenants/{tid}/documents/ 只装 demo 单据物理文件，
        // 随 DB 行一起清，避免残留旧 uuid 文件（幂等）；tenants/{tid}/kb / 其它业务目录不动。
        $tenantDocDir = "tenants/{$tenantId}/documents";
        if (Storage::disk('local')->exists($tenantDocDir)) {
            Storage::disk('local')->deleteDirectory($tenantDocDir);
        }
        DB::table('kb_documents')->where('tenant_id', $tenantId)->delete(); // kb_chunks 级联删除
        DB::table('clients')->where('tenant_id', $tenantId)->delete();
        $this->say('   已清空 clients / documents+物理文件 / kb_* / risk_flags / document_uploads');

        // 2) 客户台账（三家，覆盖小规模 + 一般纳税人两种口径）
        // credit_code / tax_no / service_end_date 均为 DEMO 示例值，非真实企业信息。
        // seeder 注释：示例值，不对应任何真实市场主体。
        $clients = [
            [
                'name' => '成都锦程贸易有限公司', 'taxpayer_type' => 1, 'accounting_standard' => 1,
                'industry' => '批发和零售业', 'legal_person' => '李伟', 'contact_name' => '张明',
                'contact_phone' => '13800009999', 'service_items' => ['bookkeeping', 'tax_filing'],
                'monthly_fee' => 300.00,
                // DEMO 示例值（以下三项均为虚构，不对应真实企业）
                'credit_code'       => '91510100DEMO0001X',
                'tax_no'            => '5101DEMO0001X',
                'service_start_date' => '2026-01-01',
                'service_end_date'   => '2026-12-31',
                'remark' => '演示数据：小规模纳税人，按月记账',
            ],
            [
                'name' => '成都云珀栖棠酒店管理有限公司', 'taxpayer_type' => 2, 'accounting_standard' => 2,
                'industry' => '住宿和餐饮业', 'legal_person' => '周岚', 'contact_name' => '王倩',
                'contact_phone' => '13800008888', 'service_items' => ['bookkeeping', 'annual_report'],
                'monthly_fee' => 800.00,
                // DEMO 示例值
                'credit_code'        => '91510100DEMO0002Y',
                'tax_no'             => '5101DEMO0002Y',
                'service_start_date' => '2026-03-01',
                'service_end_date'   => '2026-12-31',
                'remark' => '演示数据：一般纳税人，含年度报告',
            ],
            [
                'name' => '四川鑫和建材有限公司', 'taxpayer_type' => 2, 'accounting_standard' => 2,
                'industry' => '制造业', 'legal_person' => '陈立', 'contact_name' => '刘敏',
                'contact_phone' => '13800007777', 'service_items' => ['bookkeeping', 'tax_filing'],
                'monthly_fee' => 600.00,
                // DEMO 示例值
                'credit_code'        => '91510100DEMO0003Z',
                'tax_no'             => '5101DEMO0003Z',
                'service_start_date' => '2026-05-01',
                'service_end_date'   => '2026-12-31',
                'remark' => '演示数据：一般纳税人 13% 货物销售',
            ],
        ];
        $clientIds = [];
        foreach ($clients as $c) {
            $clientIds[] = DB::table('clients')->insertGetId(array_merge($c, [
                'tenant_id'         => $tenantId,
                'owner_member_id'   => $owner->id,
                'status'            => 1,
                'service_items'     => json_encode($c['service_items'], JSON_UNESCAPED_UNICODE),
                'created_at'        => now(),
                'updated_at'        => now(),
            ]));
        }
        $this->say('   客户 3 家: ' . implode(' / ', array_column($clients, 'name')));

        // 3) 知识库问答（问答对，单切片；标题带「示例」标记，避免被当成正式政策口径）
        $qa = [
            [
                'title' => '小规模纳税人增值税起征点（示例）', 'category' => 'tax',
                'question' => '小规模纳税人月销售额多少以下免征增值税？',
                'answer' => '按月纳税的，月销售额 10 万元以下（按季纳税 30 万元以下）免征增值税；执行口径以当期政策与申报表为准，本条目仅作演示。',
            ],
            [
                'title' => '发票作废与红冲的区别（示例）', 'category' => 'tax',
                'question' => '发票开错了，是作废还是开红字？',
                'answer' => '当月开具且购买方未认证、未勾选的，可作废并保留全联次；跨月或已认证勾选的，只能按规定开具红字发票冲销，不能直接作废。',
            ],
            [
                'title' => '一般纳税人不得抵扣的进项（示例）', 'category' => 'tax',
                'question' => '一般纳税人哪些进项税额不能抵扣？',
                'answer' => '用于简易计税项目、免税项目、集体福利或个人消费的购进货物服务，以及非正常损失对应的进项税额，不得抵扣。',
            ],
            [
                'title' => '代理记账客户交接清单（示例）', 'category' => 'accounting',
                'question' => '客户交接时需要收哪些资料？',
                'answer' => '营业执照与章程、银行开户信息、税控设备及账号密码、往期申报表与账簿凭证、未入账票据、社保公积金账户信息。',
            ],
        ];
        foreach ($qa as $i => $q) {
            $content = "问题：{$q['question']}\n答案：{$q['answer']}";
            $docId = DB::table('kb_documents')->insertGetId([
                'tenant_id'    => $tenantId,
                'title'        => $q['title'],
                'category'     => $q['category'],
                'doc_type'     => 'qa_pair',
                'file_path'    => null,
                'file_ext'     => null,
                'file_size'    => null,
                'content_hash' => hash('sha256', $q['question'] . '|' . $q['answer']),
                'chunk_count'  => 1,
                'token_count'  => \App\Support\TokenEstimator::estimate($content),
                'status'       => 3, // 可用
                'visibility'   => 1, // 全租户可见
                'client_id'    => null,
                'version'      => 1,
                'uploaded_by'  => $owner->id,
                'created_at'   => now(),
                'updated_at'   => now(),
            ]);
            DB::table('kb_chunks')->insert([
                'tenant_id'      => $tenantId,
                'kb_document_id' => $docId,
                'seq'            => 0,
                'content'        => $content,
                'content_hash'   => hash('sha256', $content),
                'token_count'    => \App\Support\TokenEstimator::estimate($content),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
            $this->say('   知识库 ' . ($i + 1) . ": {$q['title']}");
        }

        // 4) 可选：本地样本灌 3 张已解析单据（样本不进仓库）
        if (! $withDocuments) {
            $this->say('   单据: 跳过（加 --with-documents 且 --sample-dir 存在时才灌）');

            return;
        }
        if ($sampleDir === '' || ! is_dir($sampleDir)) {
            $this->say("   单据: 跳过（样本目录不存在: {$sampleDir}）");

            return;
        }

        $docs = [
            [
                'file' => 'public/pub-vat-special-gx.jpg', 'mime' => 'image/jpeg', 'ext' => 'jpg',
                'client' => 0, 'period' => '2013-08', 'invoice_no' => '00277901', 'invoice_date' => '2013-08-02',
                'amount' => 323726.42, 'tax_amount' => 19423.58, 'total' => 343150.00, 'tax_rate' => 6.00,
                'counterparty' => '广西电视台', 'item_name' => '广告发布费', 'conf' => 0.95,
            ],
            [
                'file' => 'photo/hw-blockchain-invoice.png', 'mime' => 'image/png', 'ext' => 'png',
                'client' => 1, 'period' => '2021-02', 'invoice_no' => '03279617', 'invoice_date' => '2021-02-03',
                'amount' => 232.67, 'tax_amount' => 2.33, 'total' => 235.00, 'tax_rate' => 1.00,
                'counterparty' => '深圳市味中香餐饮管理有限公司', 'item_name' => '*餐饮服务*餐费', 'conf' => 0.99,
            ],
            [
                'file' => 'public/pub-vat-roll-sz.jpg', 'mime' => 'image/jpeg', 'ext' => 'jpg',
                'client' => 2, 'period' => '2015-09', 'invoice_no' => '02624887', 'invoice_date' => '2015-09-30',
                'amount' => 20033.33, 'tax_amount' => 1202.00, 'total' => 21235.33, 'tax_rate' => 6.00,
                'counterparty' => '深圳市盈华讯方通信技术有限公司', 'item_name' => '服务费', 'conf' => 0.90,
            ],
            // 河南通用定额发票（伍拾元整）—— 票面只有大写金额，OCR 读不出数字金额（RISK-010 的演示样本）
            // period 取当前演示月度；invoice_date / amount / tax_amount 全为 null，故意保留"待人工补录"状态
            [
                'file' => 'public/pub-quota-hn-50.jpg', 'mime' => 'image/jpeg', 'ext' => 'jpg',
                'client' => 2, 'period' => now()->format('Y-m'), 'invoice_no' => '31668111', 'invoice_date' => null,
                'amount' => null, 'tax_amount' => null, 'total' => null, 'tax_rate' => null,
                'counterparty' => '紫风医药连锁有限公司建材路大药房', 'item_name' => '定额发票', 'conf' => 0.88,
            ],
            // 第 5 张 —— 命中 PARTY_KEYWORD_SUSPECT 演示风险初筛：
            // counterparty 含关键词「个人」，severity=1，risk_level 预期 = 1。
            // 其余字段按 6% 增值税口径自洽，避免误命中 INV_TAX_MISMATCH / INV_NO_FORMAT 等规则。
            [
                'file' => 'photo/hw-vat-invoice.png', 'mime' => 'image/png', 'ext' => 'png',
                'client' => 1, // 成都云珀栖棠（一般纳税人）
                'period' => '2025-06', 'invoice_no' => '88776655', 'invoice_date' => '2025-06-15',
                'amount' => 10000.00, 'tax_amount' => 600.00, 'total' => 10600.00, 'tax_rate' => 6.00,
                'counterparty' => '个人劳务代开 — 张某某', 'item_name' => '*劳务服务*软件开发服务费', 'conf' => 0.92,
            ],
        ];

        foreach ($docs as $d) {
            $abs = rtrim($sampleDir, '\\/') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $d['file']);
            if (! is_file($abs)) {
                // 源样本缺失 → warning 跳过，不中断整批 seeder
                $this->say("   ⚠ WARNING: 单据 {$d['invoice_no']} 跳过（缺样本 {$d['file']}）");
                continue;
            }
            $relDir = "tenants/{$tenantId}/documents/" . now()->format('Y/m');
            $name = \Illuminate\Support\Str::uuid() . ".{$d['ext']}";
            // putFileAs 返回完整相对路径，失败时返回 false
            $stored = Storage::disk('local')->putFileAs($relDir, new \Illuminate\Http\File($abs), $name);
            if ($stored === false) {
                $this->say("   ⚠ WARNING: 单据 {$d['invoice_no']} 跳过（写入磁盘失败：{$relDir}/{$name}）");
                continue;
            }
            $relPath = "{$relDir}/{$name}";

            $docId = DB::table('documents')->insertGetId([
                'tenant_id'      => $tenantId,
                'client_id'      => $clientIds[$d['client']],
                'uploaded_by'    => $owner->id,
                'doc_type'       => 'invoice',
                'period'         => $d['period'],
                'file_name'      => basename($d['file']),
                'file_path'      => $relPath,
                'file_ext'       => $d['ext'],
                'mime_type'      => $d['mime'],
                'file_size'      => filesize($abs),
                'file_hash'      => hash_file('sha256', $abs),
                'page_count'     => 1,
                'source'         => 'pc',
                'status'         => 3, // 已解析
                'extracted_data' => json_encode([
                    '_source'          => 'seed-demo',
                    '_parser_version'  => 'seed',
                    'invoice_no'       => $d['invoice_no'],
                    'invoice_date'     => $d['invoice_date'],
                    'amount'           => $d['amount'],
                    'tax_amount'       => $d['tax_amount'],
                    'tax_rate'         => $d['tax_rate'],
                    'counterparty'     => $d['counterparty'],
                    'item_name'        => $d['item_name'],
                    'total_with_tax'   => $d['total'],
                    'confidence'       => $d['conf'],
                    '_checks'          => \App\Support\InvoicePayloadBuilder::integrityChecks([
                        'amount'          => $d['amount'],
                        'tax_amount'      => $d['tax_amount'],
                        'total_with_tax'   => $d['total'],
                    ]),
                ], JSON_UNESCAPED_UNICODE),
                'invoice_no'     => $d['invoice_no'],
                'invoice_date'   => $d['invoice_date'],
                'amount'         => $d['amount'],
                'tax_amount'     => $d['tax_amount'],
                'tax_rate'       => $d['tax_rate'],
                'counterparty'   => $d['counterparty'],
                'item_name'      => $d['item_name'],
                'ocr_confidence' => $d['conf'],
                'risk_level'     => 0,
                'risk_flag_count' => 0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            DB::table('document_uploads')->insert([
                'tenant_id'   => $tenantId,
                'document_id' => $docId,
                'file_hash'   => hash_file('sha256', $abs),
                'client_id'   => $clientIds[$d['client']],
                'period'      => $d['period'],
                'action'      => 'created',
                'uploaded_by' => $owner->id,
                'source'      => 'pc',
                'created_at'  => now(),
            ]);

            $this->say("   单据 {$d['invoice_no']} → client#" . $clientIds[$d['client']]);
        }

        $this->say('== 完成。演示单据来自本地公开票样，仅用于本机演示，不随仓库分发。');
    }

    /**
     * Console output helper — Seeder has no line(); forward to the command when bound.
     */
    private function say(string $message): void
    {
        if ($this->command !== null) {
            $this->command->line($message);
        } else {
            echo $message, PHP_EOL;
        }
    }

    /**
     * Minimal "--key=value / --flag" parser for seed options.
     *
     * @param  array<int, string>  $argv
     * @return array<string, string>
     */
    private function parseOptions(array $argv): array
    {
        $out = [];
        foreach ($argv as $arg) {
            if (! str_starts_with($arg, '--')) {
                continue;
            }
            $arg = substr($arg, 2);
            if (str_contains($arg, '=')) {
                [$k, $v] = explode('=', $arg, 2);
                $out[$k] = $v;
            } else {
                $out[$arg] = '1';
            }
        }

        return $out;
    }
}


