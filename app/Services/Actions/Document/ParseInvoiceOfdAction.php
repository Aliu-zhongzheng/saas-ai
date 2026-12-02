<?php

namespace App\Services\Actions\Document;

use App\Models\Document;
use App\Support\ErrorCode;
use App\Support\InvoicePayloadBuilder;
use App\Services\Actions\Ai\SyncDocumentFromTaskAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * OFD invoice parser — runs entirely locally via ZipArchive + DOMDocument.
 * OFD 票据本地解析器：OFD 是 ZIP 包，入口 OFD.xml，字段存在 CustomData（中文键）
 * 或 Content.xml（版式 TextCode）。纯本地解析，零 AI 调用、零 token 消耗。
 *
 * Design rules:
 *   - "解析不出来就明确失败" 比 "猜一个值" 重要 —— 本解析器是兜底通道，
 *     可靠性低于 XML 直读。
 *   - ZipArchive 只读指定条目，**绝不用 extractTo 解压到磁盘**。
 *   - 防 zip bomb：numFiles > 200 → 拒绝；单条目 statSize > 2MB → 跳过。
 *   - 关键词匹配走"包含"而非全等，有序候选表，先精确长匹配再回退短匹配。
 *   - amount 可由 total_with_tax - tax_amount 推导（四舍五入 2 位），
 *     推导路径写 _amount_derived=true 到 extracted_data。
 *   - 兜底路径（Content.xml 正则）写 _via='content_xml_regex'。
 *   - 主路径（CustomData）与兜底路径都没命中 invoice_no → XML_STRUCTURE_UNKNOWN。
 *   - NO AiTask, NO usage_records — OFD 解析不产生任何 AI 成本记录。
 *   - Risk screening fires locally (EvaluateDocumentRiskAction) same as XML path.
 *
 * 【额外注释 —— 本批不实现】
 *   - OFD 是版式呈现，官方要求归档以含签名的 XML 原件为准
 *     （财会便函〔2023〕18号），所以本解析器是兜底通道，
 *     命中率天然低于 XML 直读，前端应提示用户优先上传 XML。
 *   - 电子签章验真（Signatures.xml / Signatures/*.xml）本批不做。
 *     伪造的 OFD 也能解析出字段，这是本路径的固有风险。
 */
final class ParseInvoiceOfdAction
{
    /**
     * 主路径：CustomData Name 属性关键词候选表（有序，先精确长匹配再回退短匹配）。
     * 注意顺序陷阱：
     *   - "不含税金额" 必须排在 "合计金额" 前面（都含"金额"，长词优先）
     *   - "合计税额" 排在 "税额" 前面
     *   - "价税合计" 排在 "合计金额" 前面
     *   - "销售方名称" 排在 "销售方" 前面
     *   - "购买方名称" 排在 "购买方" 前面
     *
     * @var array<string, list<string>>
     */
    private const CUSTOMDATA_CANDIDATES = [
        'invoice_no'     => ['发票号码', '发票号'],
        'invoice_date'   => ['开票日期', '开票时间'],
        'tax_amount'     => ['合计税额', '税额合计', '税额'],
        // 真实发票口径下「合计金额」= 不含税合计（amount），「价税合计」= 含税总额（total_with_tax）。
        // 早期候选表把「合计金额」错放在 total_with_tax，导致真实样本把不含税额误识别为含税额。
        'total_with_tax' => ['价税合计', '总额'],
        'amount'         => ['合计金额', '不含税金额', '金额合计', '不含税'],
        'seller_name'    => ['销售方名称', '销方名称', '销售方'],
        'buyer_name'     => ['购买方名称', '购方名称', '购买方'],
        'tax_rate'       => ['税率'],
    ];

    /**
     * 兜底路径：Content.xml 正则候选表。
     *
     * @var array<string, string>
     */
    private const REGEX_PATTERNS = [
        'invoice_no'     => '/发票号码[：:\s]*([0-9]{20}|[0-9]{8})/',
        'invoice_date'   => '/开票日期[：:\s]*([0-9]{4}[-年\.][0-9]{1,2}[-月\.][0-9]{1,2})/',
        'tax_amount'     => '/(?:合计)?税额[：:\s]*(?:[¥￥]?\s*)([\-0-9.,]+)/u',
        'total_with_tax' => '/价税合计[：:\s]*(?:[¥￥]?\s*)([\-0-9.,]+)/u',
        'amount'         => '/(?:不含税)?金额[：:\s]*(?:[¥￥]?\s*)([\-0-9.,]+)/u',
        'seller_name'    => '/销售方(?:名称)?[：:\s]*([^\s<>\n]{1,50})/u',
        'buyer_name'     => '/购买方(?:名称)?[：:\s]*([^\s<>\n]{1,50})/u',
        'tax_rate'       => '/税率[：:\s]*([0-9]+(?:\.[0-9]+)?)/',
    ];

    // Safety limits
    private const MAX_ENTRIES = 200;       // zip bomb: too many entries
    private const MAX_ENTRY_BYTES = 2 * 1024 * 1024; // single entry cap (2MB)

    public function __construct(
        private readonly SyncDocumentFromTaskAction $syncDoc,
        private readonly EvaluateDocumentRiskAction $riskAction,
    ) {}

    /**
     * Parse one document's OFD (ZIP) file and sync result into documents table.
     *
     * @return array{status:string, code:int, message:string, fields?:array<string,mixed>}
     */
    public function execute(int $documentId): array
    {
        // ── Step a) load document row ──────────────────────────
        $doc = DB::table('documents')->where('id', $documentId)->first();
        if (! $doc) {
            return ['status' => 'failed', 'code' => ErrorCode::NOT_FOUND, 'message' => 'Document not found in database'];
        }

        // ── Status guard — SUCCESS / REVIEWED 不重解析 ────────
        $status = (int) $doc->status;
        if ($status === Document::STATUS_SUCCESS || $status === Document::STATUS_REVIEWED) {
            return [
                'status'  => 'skipped',
                'code'    => ErrorCode::DOCUMENT_ALREADY_REVIEWED,
                'message' => "单据状态 {$status} 已是终态，跳过 OFD 重解析",
            ];
        }

        // ── Step b) open file + ZipArchive ────────────────────
        $absPath = Storage::disk('local')->path((string) $doc->file_path);
        if (! is_file($absPath)) {
            $reason = "OFD 文件不存在：{$absPath}";
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $reason, $reason);

            return ['status' => 'failed', 'code' => ErrorCode::NOT_FOUND, 'message' => $reason];
        }

        $zip = new \ZipArchive();
        $openResult = $zip->open($absPath);
        if ($openResult !== true) {
            $reason = '不是合法的 OFD/ZIP 包';
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $reason, $reason);

            return ['status' => 'failed', 'code' => ErrorCode::OFD_PACKAGE_INVALID, 'message' => $reason];
        }

        // ── Step c) zip bomb protection ───────────────────────
        if ($zip->numFiles > self::MAX_ENTRIES) {
            $reason = 'OFD 包条目数超过上限 (' . self::MAX_ENTRIES . ')，拒绝解析';
            $zip->close();
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $reason, $reason);

            return ['status' => 'failed', 'code' => ErrorCode::OFD_PACKAGE_INVALID, 'message' => $reason];
        }

        // Collect entries list (max 30 for diagnostics)
        $entriesList = [];
        $ofdXmlIndex = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $entriesList[] = $stat['name'];
            // Case-insensitive match for OFD.xml (basename)
            $basename = strtolower(basename($stat['name']));
            if ($ofdXmlIndex === null && $basename === 'ofd.xml') {
                $ofdXmlIndex = $i;
            }
        }
        $entriesList = array_slice($entriesList, 0, 30);

        // ── Step d) find OFD.xml entry ────────────────────────
        if ($ofdXmlIndex === null) {
            $reason = 'OFD 包缺少 OFD.xml 入口';
            $zip->close();
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $reason, $reason, ['_entries' => $entriesList]);

            return ['status' => 'failed', 'code' => ErrorCode::OFD_PACKAGE_INVALID, 'message' => $reason];
        }

        // Read OFD.xml content (size check first)
        $stat = $zip->statIndex($ofdXmlIndex);
        if ($stat === false || $stat['size'] > self::MAX_ENTRY_BYTES) {
            $reason = 'OFD.xml 条目过大或无法读取';
            $zip->close();
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $reason, $reason, ['_entries' => $entriesList]);

            return ['status' => 'failed', 'code' => ErrorCode::OFD_PACKAGE_INVALID, 'message' => $reason];
        }

        $ofdXmlContent = $zip->getFromIndex($ofdXmlIndex);
        if ($ofdXmlContent === false) {
            $reason = '无法读取 OFD.xml 入口';
            $zip->close();
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $reason, $reason, ['_entries' => $entriesList]);

            return ['status' => 'failed', 'code' => ErrorCode::OFD_PACKAGE_INVALID, 'message' => $reason];
        }
        $rawHead = mb_substr($ofdXmlContent, 0, 2000);

        // ── Step e) XXE-hardened parse OFD.xml ────────────────
        $prevUseErrors = libxml_use_internal_errors(true);
        $prevLoader = @libxml_set_external_entity_loader(function () { return null; });

        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($ofdXmlContent, LIBXML_NONET);

        $errors = libxml_get_errors();
        libxml_clear_errors();
        if ($prevLoader === null || is_callable($prevLoader)) {
            libxml_set_external_entity_loader($prevLoader);
        }
        libxml_use_internal_errors($prevUseErrors);

        if (! $loaded || $dom->documentElement === null) {
            $firstErr = $errors[0] ?? null;
            $reason = $firstErr !== null
                ? sprintf('OFD.xml 语法错误：%s（line %d）', trim((string) $firstErr->message), (int) $firstErr->line)
                : 'OFD.xml 语法错误：文件无法解析';

            $zip->close();
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $rawHead, $reason, ['_entries' => $entriesList]);

            return ['status' => 'failed', 'code' => ErrorCode::XML_PARSE_INVALID, 'message' => $reason];
        }

        // ── Step f) 主路径：CustomData 关键词匹配 ──────────────
        $fields = $this->extractFromCustomData($dom);

        // ── Step g) 兜底路径：Content.xml TextCode + 正则 ─────
        $viaContentRegex = false;
        if (empty($fields['invoice_no'])) {
            $contentFields = $this->extractFromContentXml($zip, $entriesList);
            if ($contentFields !== null) {
                // 兜底路径只填补主路径没抽到的字段
                foreach ($contentFields as $k => $v) {
                    if (! isset($fields[$k]) && $v !== '' && $v !== null) {
                        $fields[$k] = $v;
                    }
                }
                // 顺手清：原来只要 contentFields !== null 就置 true（即使空数组），
                // 改成真的贡献了 invoice_no 才算走了正则兜底路径。
                if (! empty($contentFields['invoice_no'])) {
                    $viaContentRegex = true;
                }
            }
        }

        $zip->close();

        // ── Step h) mandatory invoice_no check ────────────────
        if (empty($fields['invoice_no'])) {
            $reason = 'OFD 结构未识别：CustomData 与 Content.xml 均未提取到发票号';
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeFailureBlob($documentId, $rawHead, $reason, ['_entries' => $entriesList]);

            return ['status' => 'failed', 'code' => ErrorCode::XML_STRUCTURE_UNKNOWN, 'message' => $reason];
        }

        // ── Step i) amount 推导 + 数值归一化 ──────────────────
        $this->normalizeFields($fields);

        // ── Step j) build payload + sync SUCCESS ───────────────
        $extra = [];
        if ($viaContentRegex) {
            $extra['_via'] = 'content_xml_regex';
        }
        if (isset($fields['_amount_derived']) && $fields['_amount_derived'] === true) {
            $extra['_amount_derived'] = true;
        }

        $payload = InvoicePayloadBuilder::buildPayload($fields, $rawHead, 'ofd', $extra);

        $synced = $this->syncDoc->execute($documentId, Document::STATUS_SUCCESS, $payload);

        if ($synced === false) {
            Log::warning('OFD parse skipped because SyncDocumentFromTask did not update row', [
                'document_id' => $documentId,
            ]);

            return [
                'status'  => 'failed',
                'code'    => ErrorCode::DOCUMENT_ALREADY_REVIEWED,
                'message' => '单据状态不允许写入 OFD 解析结果（已被其他流程改写）',
            ];
        }

        // ── Step k) risk screening (best-effort) ───────────────
        try {
            $this->riskAction->execute($documentId);
        } catch (\Throwable $e) {
            Log::warning('OFD parse risk screening failed', [
                'document_id' => $documentId,
                'error'       => $e->getMessage(),
            ]);
        }

        return [
            'status'  => 'success',
            'code'    => ErrorCode::SUCCESS,
            'message' => null,
            'fields'  => $fields,
            'synced'  => $synced,
        ];
    }

    // ────────────────────────────────────────────────────────────
    //  CustomData 主路径解析
    // ────────────────────────────────────────────────────────────

    /**
     * 扫描所有 local-name='CustomData' 的元素，取 Name 属性做关键词包含匹配。
     * 按候选表顺序取第一个命中的非空值。
     *
     * @return array<string, mixed>
     */
    private function extractFromCustomData(\DOMDocument $dom): array
    {
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query("//*[local-name()='CustomData']");
        if ($nodes === false) {
            return [];
        }

        // Build a quick lookup: Name attribute → text value
        $customDataMap = [];
        foreach ($nodes as $node) {
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            $nameAttr = trim((string) $node->getAttribute('Name'));
            if ($nameAttr === '') {
                continue;
            }
            $text = trim((string) $node->nodeValue);
            if ($text !== '' && ! isset($customDataMap[$nameAttr])) {
                $customDataMap[$nameAttr] = $text;
            }
        }

        // 名称类 key（seller_name / buyer_name）的候选词过宽，容易先命中"纳税人识别号""开户行账号"
        // 等含"名称"字样但其实是附属信息的条目。命中后需做排除词筛查，
        // 排除词命中时 continue 找下一条 CustomData，不要 break。
        $nameLikeKeys = ['seller_name', 'buyer_name'];
        $nameExcludes = ['识别号', '税号', '纳税人', '地址', '电话', '开户行', '账号', '银行', '代码'];

        $result = [];
        foreach (self::CUSTOMDATA_CANDIDATES as $canonicalKey => $keywords) {
            foreach ($keywords as $kw) {
                // "包含"匹配，按候选表顺序先命中先取
                foreach ($customDataMap as $nameAttr => $value) {
                    if (str_contains($nameAttr, $kw)) {
                        // 名称类 key：含排除词则跳过本条，继续找下一条 CustomData
                        if (in_array($canonicalKey, $nameLikeKeys, true)) {
                            $hitExclude = false;
                            foreach ($nameExcludes as $excl) {
                                if (str_contains($nameAttr, $excl)) {
                                    $hitExclude = true;
                                    break;
                                }
                            }
                            if ($hitExclude) {
                                continue; // 跳过含排除词的 CustomData，继续 $customDataMap 循环
                            }
                        }
                        $result[$canonicalKey] = $value;
                        break 2;
                    }
                }
            }
        }

        return $result;
    }

    // ────────────────────────────────────────────────────────────
    //  Content.xml 兜底路径
    // ────────────────────────────────────────────────────────────

    /**
     * 在 ZIP 包内找 Content.xml（不区分大小写，Doc_0/Pages/Page_0 优先），
     * 收集 TextCode 文本 + Boundary Y/X 坐标，按 Y 升序（Y 相同按 X 升序）拼接，
     * 然后用正则提取各字段。
     *
     * @return array<string, mixed>|null  null 表示没找到 Content.xml 或无法解析
     */
    private function extractFromContentXml(\ZipArchive $zip, array $knownEntries): ?array
    {
        // Find Content.xml entry — case-insensitive, prefer Page_0
        $contentXmlIndex = null;
        $page0Index = null;
        $fallbackIndex = null;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $name = strtolower($stat['name']);
            if (str_ends_with($name, 'content.xml')) {
                if (str_contains($name, 'page_0')) {
                    $page0Index = $i;
                    break; // Page_0 优先，找到就停
                } elseif ($fallbackIndex === null) {
                    $fallbackIndex = $i;
                }
            }
        }
        $contentXmlIndex = $page0Index ?? $fallbackIndex;

        if ($contentXmlIndex === null) {
            return null; // 没找到 Content.xml
        }

        // Size guard
        $stat = $zip->statIndex($contentXmlIndex);
        if ($stat === false || $stat['size'] > self::MAX_ENTRY_BYTES) {
            return null;
        }

        $contentXmlContent = $zip->getFromIndex($contentXmlIndex);
        if ($contentXmlContent === false) {
            return null;
        }

        // Parse DOM (XXE hardening same as OFD.xml)
        $prevUseErrors = libxml_use_internal_errors(true);
        $prevLoader = @libxml_set_external_entity_loader(function () { return null; });

        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($contentXmlContent, LIBXML_NONET);

        libxml_clear_errors();
        if ($prevLoader === null || is_callable($prevLoader)) {
            libxml_set_external_entity_loader($prevLoader);
        }
        libxml_use_internal_errors($prevUseErrors);

        if (! $loaded || $dom->documentElement === null) {
            return null;
        }

        // Collect TextCode + Boundary coordinates
        $xpath = new \DOMXPath($dom);
        // TextCode 元素：TextObject/TextCode（嵌套结构）
        // OFD 规范里 TextObject 有 Boundary 子元素，TextCode 是其文本子节点
        $textObjects = $xpath->query("//*[local-name()='TextObject']");
        if ($textObjects === false || $textObjects->length === 0) {
            // 有些 OFD 可能把 TextCode 直接放在更外层
            $textCodes = $xpath->query("//*[local-name()='TextCode']");
            if ($textCodes === false || $textCodes->length === 0) {
                return null;
            }
            // 没有坐标信息，按 DOM 顺序拼接
            $concatParts = [];
            foreach ($textCodes as $tc) {
                $t = trim((string) $tc->nodeValue);
                if ($t !== '') {
                    $concatParts[] = $t;
                }
            }
            $concatText = implode('', $concatParts);
        } else {
            // 有 TextObject + Boundary → 按 Y/X 排序
            $items = [];
            foreach ($textObjects as $obj) {
                // Get TextCode text
                $textCodeNodes = $xpath->query(".//*[local-name()='TextCode']", $obj);
                if ($textCodeNodes === false || $textCodeNodes->length === 0) {
                    continue;
                }
                $text = trim((string) $textCodeNodes->item(0)->nodeValue);
                if ($text === '') {
                    continue;
                }

                // Get Boundary coordinates — 同时支持 GB/T 33190-2016 标准写法和兼容写法。
                // 标准：Boundary 元素的文本内容直接是 "x y w h"（空格分隔）
                //       GB/T 33190-2016 ST_Box 类型：前两个值是左上角坐标，后两个是宽高
                // 兼容：Boundary 元素带 O 属性（部分厂商自定义）
                //
                // 已知边界（本批不深挖）：真实 OFD 的坐标还可能写在 CTM 属性或父节点上，
                // 那些场景本解析器会退化为无坐标拼接（不排序），属于可接受的兜底。
                $boundaryNodes = $xpath->query(".//*[local-name()='Boundary']", $obj);
                $y = 0.0;
                $x = 0.0;
                if ($boundaryNodes !== false && $boundaryNodes->length > 0) {
                    $bNode = $boundaryNodes->item(0);
                    $fromText = trim((string) $bNode->textContent);      // 标准：元素文本
                    $fromAttr = trim((string) $bNode->getAttribute('O')); // 兼容：O 属性
                    $raw = $fromText !== '' ? $fromText : $fromAttr;
                    if ($raw !== '') {
                        $parts = preg_split('/[\s,]+/', $raw);
                        if (count($parts) >= 2) {
                            $x = (float) $parts[0];
                            $y = (float) $parts[1];
                        }
                    }
                }

                $items[] = ['text' => $text, 'y' => $y, 'x' => $x];
            }

            // Sort by Y asc, then X asc
            usort($items, function ($a, $b) {
                if (abs($a['y'] - $b['y']) > 0.5) {
                    return $a['y'] <=> $b['y'];
                }
                return $a['x'] <=> $b['x'];
            });

            $concatText = '';
            $lastY = null;
            $lastX = 0.0; // 顺手清：原来未显式初始化，进入 elseif 时 $lastX 可能未定义
            foreach ($items as $item) {
                // 简单启发：Y 差大就换行，否则空格
                if ($lastY !== null && abs($item['y'] - $lastY) > 5) {
                    $concatText .= "\n";
                } elseif ($lastY !== null && abs($item['x'] - $lastX) > 10) {
                    $concatText .= ' ';
                }
                $concatText .= $item['text'];
                $lastY = $item['y'];
                $lastX = $item['x'] ?? 0;
            }
        }

        if ($concatText === '') {
            return null;
        }

        // 正则提取各字段
        $result = [];
        foreach (self::REGEX_PATTERNS as $key => $pattern) {
            if (preg_match($pattern, $concatText, $m) && isset($m[1])) {
                $result[$key] = $m[1];
            }
        }

        return $result;
    }

    // ────────────────────────────────────────────────────────────
    //  数值归一化 + amount 推导
    // ────────────────────────────────────────────────────────────

    /**
     * 归一化：日期 → Y-m-d，金额 → float，amount 可由 total_with_tax - tax_amount 推导。
     */
    private function normalizeFields(array &$fields): void
    {
        // 日期统一转成 Y-m-d（同 ParseInvoiceXmlAction 策略：先截取前 10 字符，
        // 再兼容 "2024年01月15日" 这种中文格式）
        if (! empty($fields['invoice_date'])) {
            $date = trim((string) $fields['invoice_date']);
            // 先截取前 10 字符：如果是 "2024-12-01 14:30:00"，取 "2024-12-01"
            $dateCandidate = substr($date, 0, 10);
            // 如果前 10 字符已经是 YYYY-MM-DD，直接用
            if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $dateCandidate, $m)) {
                $fields['invoice_date'] = sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
            } else {
                // 处理中文格式 "2024年12月01日"：去掉时间后缀，替换年月日为 -
                $date = preg_replace('/\s.*$/', '', $date); // 去掉空格后的时间部分
                $date = str_replace(['年', '月', '日', '.'], ['-', '-', '', '-'], $date);
                if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $date, $m)) {
                    $fields['invoice_date'] = sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
                } else {
                    unset($fields['invoice_date']);
                }
            }
        }

        // 金额去除千分位、货币符号
        foreach (['amount', 'tax_amount', 'total_with_tax'] as $numKey) {
            if (isset($fields[$numKey])) {
                $v = (string) $fields[$numKey];
                $v = preg_replace('/[,\s￥¥]/u', '', $v) ?? $v;
                if (is_numeric($v)) {
                    $fields[$numKey] = (float) $v;
                } else {
                    unset($fields[$numKey]);
                }
            }
        }

        // 税率归一化（去掉末尾 %）
        if (isset($fields['tax_rate'])) {
            $tr = trim((string) $fields['tax_rate']);
            $tr = rtrim($tr, '%');
            if (is_numeric($tr)) {
                $fields['tax_rate'] = (float) $tr;
            }
        }

        // 三角互推：amount / tax_amount / total_with_tax 三者知二补一。
        // 三分支互斥，按优先级 amount → tax → total（优先保证不含税金额，其次税额，最后总额）。
        // 标记字段写入 $fields 后由 Step j 的 payload builder 透传到 extracted_data。
        if (! isset($fields['amount']) || $fields['amount'] === null) {
            if (isset($fields['total_with_tax']) && isset($fields['tax_amount'])) {
                $fields['amount'] = round((float) $fields['total_with_tax'] - (float) $fields['tax_amount'], 2);
                $fields['_amount_derived'] = true;
            }
        } elseif (! isset($fields['tax_amount']) || $fields['tax_amount'] === null) {
            if (isset($fields['total_with_tax']) && isset($fields['amount'])) {
                $fields['tax_amount'] = round((float) $fields['total_with_tax'] - (float) $fields['amount'], 2);
                $fields['_tax_derived'] = true;
            }
        } elseif (! isset($fields['total_with_tax']) || $fields['total_with_tax'] === null) {
            if (isset($fields['amount']) && isset($fields['tax_amount'])) {
                $fields['total_with_tax'] = round((float) $fields['amount'] + (float) $fields['tax_amount'], 2);
                $fields['_total_derived'] = true;
            }
        }
    }

    // ────────────────────────────────────────────────────────────
    //  Failure blob helper
    // ────────────────────────────────────────────────────────────

    private function storeFailureBlob(int $documentId, string $rawHead, string $error, array $extra = []): void
    {
        $blob = InvoicePayloadBuilder::buildFailureBlob('ofd', $rawHead, $error, $extra);

        DB::table('documents')
            ->where('id', $documentId)
            ->update([
                'extracted_data' => json_encode($blob, JSON_UNESCAPED_UNICODE),
                'updated_at'     => now(),
            ]);
    }
}
