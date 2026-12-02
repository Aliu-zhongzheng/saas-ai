<?php

namespace App\Services\Actions\Document;

use App\Models\Document;
use App\Support\ErrorCode;
use App\Support\InvoiceNoFormat;
use App\Support\InvoicePayloadBuilder;
use App\Services\Actions\Ai\SyncDocumentFromTaskAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * XML invoice parser — runs entirely locally, zero AI calls, zero token cost.
 * XML 票据本地解析器：纯 DOM 语义锚点匹配，零 AI 调用、零 token 消耗。
 *
 * Design rules:
 *   - Semantic anchor, NOT fixed paths — 税务数电票 XML / 财政电子票据 CZ-EI / 未来其他 XML 票据
 *     根节点、命名空间前缀、标签大小写都可能不同；我们按候选标签名归一化（小写 + 去 -_）匹配。
 *     语义锚点匹配，不按固定路径取。
 *   - XXE hardened — libxml_set_external_entity_loader 拦截所有外部实体/DTD；
 *     LIBXML_NONET 禁网络；libxml_use_internal_errors 把语法错误收进 errors 数组。
 *   - NO AiTask, NO usage_records — XML 解析不产生任何 AI 成本记录。
 *   - Risk screening fires locally (EvaluateDocumentRiskAction) because XML path never hits
 *     AiTaskService::runOcrExtract (where the OCR risk branch lives).
 *
 * Candidate tag names (case-insensitive, [-_ stripped before compare):
 *   invoice_no      : InvoiceNumber, EInvoiceNumber, InvoiceNo
 *   invoice_date    : IssueTime, IssueDate, InvoiceDate, InvoicingTime
 *   amount          : TotalAmWithoutTax, TotalAmountWithoutTax, AmountWithoutTax
 *                     【刻意不映 TotalAmount —— 财政票据里它是含税总额，跟 amount 语义不同】
 *   tax_amount      : TotalTaxAm, TotalTaxAmount, TaxAmount
 *   total_with_tax  : TotalTaxIncludedAmount, TotalAmountWithTax, AmountWithTax
 *   tax_rate        : TaxRate, Rate
 *   seller_name     : SellerName, InvoicingPartyName, Seller
 *   buyer_name      : BuyerName, PurchaserName, Buyer
 *   item_name       : 扫所有 local-name 归一化后含 itemname / iteminformation 的元素
 *                     （跨产品 item_name 变化最大，不做固定路径）
 *
 * 勾稽关系（amount + tax_amount ≈ total_with_tax，公差 0.01）只写诊断，不阻断解析——
 * 不同票种/差额征税会出现偏差。勾稽结果写进 extracted_data._checks。
 *
 * ---------------------------------------------------------------------------
 * 【下批做 OFD 时注意点 —— 留注释，本批不实现】
 *   OFD 本质是 zip 包，内部 Content.xml / PublicRes/*.xml 的 XML 结构
 *   跟本批解析器完全兼容（都是语义锚点）。下批只要 ZipArchive 解包
 *   → 拿入口 XML → 调本文件的 parseDom() 即可，零改。
 *
 *   另外：PDF 内嵌 XML 探测，实测三个官方票样都是 0 个内嵌文件，
 *   无法证明真实数电票是否有内嵌。后续可在 PDF 链路加一步
 *   "先探测内嵌 XML → 有就走本解析器、没有就走原 OCR 链路"，
 *   属于零风险旁路，本批不做。
 * ---------------------------------------------------------------------------
 */
final class ParseInvoiceXmlAction
{
    /**
     * Candidate names grouped by semantic field.
     * Key is our canonical payload key; values are raw XML tag names (any order, any case/separator).
     *
     * @var array<string, list<string>>
     */
    private const CANDIDATES = [
        'invoice_no'     => ['InvoiceNumber', 'EInvoiceNumber', 'InvoiceNo'],
        'invoice_date'   => ['IssueTime', 'IssueDate', 'InvoiceDate', 'InvoicingTime'],
        'amount'         => ['TotalAmWithoutTax', 'TotalAmountWithoutTax', 'AmountWithoutTax'],
        'tax_amount'     => ['TotalTaxAm', 'TotalTaxAmount', 'TaxAmount'],
        'total_with_tax' => ['TotalTaxIncludedAmount', 'TotalAmountWithTax', 'AmountWithTax'],
        'tax_rate'       => ['TaxRate', 'Rate'],
        'seller_name'    => ['SellerName', 'InvoicingPartyName', 'Seller'],
        'buyer_name'     => ['BuyerName', 'PurchaserName', 'Buyer'],
    ];

    /**
     * item_name 匹配用 —— local-name 归一化后含这些子串即认为是 item 名称/描述节点。
     */
    private const ITEM_HINTS = ['itemname', 'iteminformation', 'productname', 'goodsname', 'commodityname'];

    public function __construct(
        private readonly SyncDocumentFromTaskAction $syncDoc,
        private readonly EvaluateDocumentRiskAction $riskAction,
    ) {}

    /**
     * Parse one document's XML file and sync result into documents table.
     * 入口：读文件 → XXE 防护 loadXML → 语义锚点抽取 → 关键校验 → SyncDocumentFromTask → 风险评估。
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

        // ── P4: status guard — SUCCESS / REVIEWED 不重解析 ─────
        // 与 DispatchParseTaskAction「只放行 PENDING」对齐。
        // 场景：StoreDocumentFileAction::handleRestore 恢复时不重置 status，
        // 若原状态已是 SUCCESS/REVIEWED，SyncDocumentFromTask 会因 whereIn([1,2]) 返回 false，
        // 但本 Action 之前仍 return success —— 单据停在旧状态，前端显示矛盾。
        // 现在直接 skip，不调 syncDoc、不触发风险评估。
        $status = (int) $doc->status;
        if ($status === Document::STATUS_SUCCESS || $status === Document::STATUS_REVIEWED) {
            return [
                'status'  => 'skipped',
                'code'    => ErrorCode::DOCUMENT_ALREADY_REVIEWED,
                'message' => "单据状态 {$status} 已是终态，跳过 XML 重解析",
            ];
        }

        // ── Step b) read file ──────────────────────────────────

        $absPath = Storage::disk('local')->path((string) $doc->file_path);
        if (! is_file($absPath)) {
            $reason = "XML 文件不存在：{$absPath}";
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeRawHeadOnFailure($documentId, (string) $doc->file_path, $reason);

            return ['status' => 'failed', 'code' => ErrorCode::NOT_FOUND, 'message' => $reason];
        }

        $rawContent = @file_get_contents($absPath);
        if ($rawContent === false) {
            $reason = "无法读取 XML 文件：{$absPath}";
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeRawHeadOnFailure($documentId, (string) $doc->file_path, $reason);

            return ['status' => 'failed', 'code' => ErrorCode::DOCUMENT_STORE_FAILED, 'message' => $reason];
        }

        $rawHead = mb_substr($rawContent, 0, 2000);

        // ── Step b) XXE-hardened load ──────────────────────────
        $prevUseErrors = libxml_use_internal_errors(true);
        // Intercept ALL external entities / DTD —— XXE dead-bolt.
        // PHP 8 libxml_set_external_entity_loader 若之前未设置过，返回值类型不稳定；
        // 用 null-safe restore 避免 TypeError。
        $prevLoader = @libxml_set_external_entity_loader(function () { return null; });

        $dom = new \DOMDocument();
        // LIBXML_NONET 禁网络；不设 LIBXML_DTDLOAD / LIBXML_NOENT 等扩展 flag，
        // 让 loadXML 只做最基础的解析（libxml 默认也不会自动加载外部 DTD 了）。
        $loaded = $dom->loadXML($rawContent, LIBXML_NONET);

        $errors = libxml_get_errors();
        libxml_clear_errors();
        if ($prevLoader === null || is_callable($prevLoader)) {
            libxml_set_external_entity_loader($prevLoader);
        }
        libxml_use_internal_errors($prevUseErrors);

        if (! $loaded || $dom->documentElement === null) {
            $firstErr = $errors[0] ?? null;
            $reason = $firstErr !== null
                ? sprintf('XML 语法错误：%s（line %d）', trim((string) $firstErr->message), (int) $firstErr->line)
                : 'XML 语法错误：文件无法解析';

            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeRawHeadOnFailure($documentId, $rawHead, $reason);

            return ['status' => 'failed', 'code' => ErrorCode::XML_PARSE_INVALID, 'message' => $reason];
        }

        // ── Step c) semantic anchor extraction ─────────────────
        $fields = $this->extractFields($dom);

        // ── Step d) mandatory invoice_no check ──────────────────
        if (empty($fields['invoice_no'])) {
            $reason = 'XML 结构未识别：未找到发票号节点（候选 InvoiceNumber/EInvoiceNumber/InvoiceNo）';
            $this->syncDoc->execute($documentId, Document::STATUS_FAILED, [], $reason);
            $this->storeRawHeadOnFailure($documentId, $rawHead, $reason, [
                '_candidates_tried' => self::CANDIDATES['invoice_no'],
            ]);

            return ['status' => 'failed', 'code' => ErrorCode::XML_STRUCTURE_UNKNOWN, 'message' => $reason];
        }

        // ── Step e) invoice_no canonical flag ───────────────────
        $fields['_invoice_no_is_canonical'] = InvoiceNoFormat::isCanonical((string) $fields['invoice_no']);

        // ── Step g) integrity check on amount fields ────────────
        $checks = InvoicePayloadBuilder::integrityChecks($fields);
        if ($checks !== []) {
            $fields['_checks'] = $checks;
        }

        // ── Step f) build payload + sync SUCCESS ────────────────
        $payload = InvoicePayloadBuilder::buildPayload($fields, $rawHead, 'xml');

        // SyncDocumentFromTask 会挑它认识的 key 写入正式列，其余原样进 extracted_data。
        $synced = $this->syncDoc->execute($documentId, Document::STATUS_SUCCESS, $payload);

        // P4: $synced === false 时（通常是单据已被其他流程改写过 status）
        // 不能继续触发风险评估 —— 字段根本没写进去，评估的是旧值。
        if ($synced === false) {
            Log::warning('XML parse skipped because SyncDocumentFromTask did not update row', [
                'document_id' => $documentId,
            ]);

            return [
                'status'  => 'failed',
                'code'    => ErrorCode::DOCUMENT_ALREADY_REVIEWED,
                'message' => '单据状态不允许写入 XML 解析结果（已被其他流程改写）',
            ];
        }

        // ── Step g) risk screening (best-effort) ────────────────
        try {
            $this->riskAction->execute($documentId);
        } catch (\Throwable $e) {
            Log::warning('XML parse risk screening failed', [
                'document_id' => $documentId,
                'error'       => $e->getMessage(),
            ]);
            // 失败不影响解析成功——风险只是附加能力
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
    //  Field extraction
    // ────────────────────────────────────────────────────────────

    /**
     * Walk every element in the DOM once; match local-name-normalized tags
     * against the candidate table (first non-empty wins per field).
     *
     * @return array<string, mixed>
     */
    private function extractFields(\DOMDocument $dom): array
    {
        // Build lookup: normalized lowercased tag → canonical payload key
        // so each element can be classified in O(1) per visit.
        $tagToField = [];
        foreach (self::CANDIDATES as $canonicalKey => $tagNames) {
            foreach ($tagNames as $tagName) {
                $tagToField[$this->normalizeTag($tagName)] = $canonicalKey;
            }
        }

        $xpath = new \DOMXPath($dom);
        // No namespace —— query all elements; local-name already handles ns-prefixes.
        $nodes = $xpath->query('//*');
        if ($nodes === false) {
            return [];
        }

        $result = [];
        // item_name accumulator —— 跨多个节点拼接。
        $itemParts = [];

        foreach ($nodes as $node) {
            $localName = $node->localName;
            if ($localName === null || $node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            $normalized = $this->normalizeTag($localName);

            // 1) Match fixed candidate tags → first non-empty wins
            if (isset($tagToField[$normalized])) {
                $key = $tagToField[$normalized];
                if (! isset($result[$key])) {
                    $text = trim((string) $node->nodeValue);
                    if ($text !== '') {
                        $result[$key] = $text;
                    }
                }
            }

            // 2) item_name hints —— accumulate.
            // 陷阱：item_name 候选标签在真实数电票里可能是容器节点（如 IssuItemInformation，
            // 内含 <ItemName>、<TaxRate>、<TotalAmount> 等子元素），容器的 nodeValue 会把整段
            // 明细拼成一串，被误当成项目名。必须先判断是否含 XML_ELEMENT_NODE 子节点：
            //   - 含元素子节点 = 容器节点 → 跳过，只取叶子节点的文本
            foreach (self::ITEM_HINTS as $hint) {
                if (str_contains($normalized, $hint)) {
                    $isContainer = false;
                    foreach ($node->childNodes as $child) {
                        if ($child->nodeType === XML_ELEMENT_NODE) {
                            $isContainer = true;
                            break;
                        }
                    }
                    if ($isContainer) {
                        break; // 容器节点跳过，不取 nodeValue
                    }
                    $text = trim((string) $node->nodeValue);
                    if ($text !== '' && ! in_array($text, $itemParts, true)) {
                        $itemParts[] = $text;
                    }
                    break;
                }
            }
        }

        if ($itemParts !== []) {
            $result['item_name'] = mb_substr(implode(' / ', $itemParts), 0, 255);
        }

        // invoice_date: only keep valid YYYY-MM-DD — strip time portion
        if (! empty($result['invoice_date'])) {
            $dateOnly = substr((string) $result['invoice_date'], 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOnly)) {
                $result['invoice_date'] = $dateOnly;
            } else {
                // 非法日期 —— 丢弃，不写入
                unset($result['invoice_date']);
            }
        }

        // Numeric coercion — amount/tax_amount/total_with_tax MUST be numeric.
        // tax_rate intentionally skipped here — SyncDocumentFromTaskAction handles
        // "6%" → 6 conversion with preg, we pass raw string through.
        foreach (['amount', 'tax_amount', 'total_with_tax'] as $numKey) {
            if (isset($result[$numKey])) {
                $v = (string) $result[$numKey];
                // Strip 千分位逗号、人民币符号等常见干扰字符
                $v = preg_replace('/[,\s￥¥]/', '', $v) ?? $v;
                if (is_numeric($v)) {
                    $result[$numKey] = (float) $v;
                } else {
                    unset($result[$numKey]);
                }
            }
        }

        return $result;
    }

    /**
     * Normalize a tag name for fuzzy comparison:
     *   - lowercase
     *   - strip hyphens and underscores (e.g. 'TotalTax-includedAmount' → 'totaltaxincludedamount')
     */
    private function normalizeTag(string $name): string
    {
        return strtolower(str_replace(['-', '_'], '', trim($name)));
    }

    // ────────────────────────────────────────────────────────────
    //  Helpers
    // ────────────────────────────────────────────────────────────

    /**
     * On FAILED path, SyncDocumentFromTask only writes status + error_message,
     * never extracted_data. We separately write extracted_data so downstream can
     * diagnose the real XML structure. BelongsToTenant scope may not kick in here
     * (FAILED state won't match ResolveTenant either), so use raw table.
     *
     * @param  string  $rawHead  first 2000 chars of XML (or original file_path for missing-file case)
     * @param  string  $error    user-facing error message (matches what was sent to SyncDocumentFromTask)
     * @param  array<string, mixed>  $extra  additional diagnostics
     */
    private function storeRawHeadOnFailure(int $documentId, string $rawHead, string $error, array $extra = []): void
    {
        $blob = InvoicePayloadBuilder::buildFailureBlob('xml', $rawHead, $error, $extra);

        DB::table('documents')
            ->where('id', $documentId)
            ->update([
                'extracted_data' => json_encode($blob, JSON_UNESCAPED_UNICODE),
                'updated_at'     => now(),
            ]);
    }

    /**
     * Convenience wrapper — only used when doc row itself is missing.
     * Normally we fall through to storeRawHeadOnFailure for detailed failure diagnostics.
     *
     * @return array{status:string, code:int, message:string}
     */
    private function fail(int $documentId, int $code, string $message): array
    {
        return ['status' => 'failed', 'code' => $code, 'message' => $message];
    }
}
