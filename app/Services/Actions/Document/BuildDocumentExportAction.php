<?php

namespace App\Services\Actions\Document;

use App\Models\Document;
use App\Support\Disclaimer;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Stream documents into an xlsx file on disk — no HTTP concerns, no permission checks.
 * 流式将单据写入临时 xlsx 文件。职责单一：给定已确定的数据来源，返回文件路径 + 写入行数。
 *
 * Memory model:
 *   filter mode  → Document::query()-><scope>->chunk(chunk_size, …) — 1 行 = 1 个 chunk 在内存
 *   selection mode → id 数 ≤ max_selection → 一次性 get()，模型对象数可控
 *
 * Notes:
 *   - 金额/税额保留 decimal 字符串原样，(float) 仅用于显示；数字格式由 Style::setFormat 控制
 *   - 发票号码一律 StringCell，20 位不能走 NumericCell（会变科学计数法）
 *   - Writer 必须在 finally 里关闭，半成品文件必须删除
 */
final class BuildDocumentExportAction
{
    /** Rule code → Chinese name map, pre-loaded once per execute(). */
    private array $ruleNameMap = [];

    /** 18 fixed columns, order locked — header 与导出列一一对应。 */
    private const HEADERS = [
        '序号',
        '客户名称',
        '单据类型',
        '发票号码',
        '所属期',
        '开票日期',
        '货物或应税劳务名称',
        '销售方名称',
        '金额',
        '税额',
        '税率',
        '凭证摘要',
        '状态',
        '风险等级',
        '命中规则',
        '风险来源',
        '文件名',
        '上传时间',
    ];

    /** Column widths (1-based index). 单位 ≈ 字符宽度。 */
    private const COLUMN_WIDTHS = [
        8,   // 序号
        25,  // 客户名称
        12,  // 单据类型
        22,  // 发票号码
        10,  // 所属期
        12,  // 开票日期
        35,  // 货物或应税劳务名称
        30,  // 销售方名称
        14,  // 金额
        14,  // 税额
        10,  // 税率
        40,  // 凭证摘要
        10,  // 状态
        10,  // 风险等级
        40,  // 命中规则（中文规则名更长）
        12,  // 风险来源
        30,  // 文件名
        20,  // 上传时间
    ];

    /**
     * @param array{mode: 'filter'|'selection', filters?: array<string, mixed>, document_ids?: array<int>, scope_client_ids?: array<int>} $source
     * @return array{path: string, rows: int, file_name: string}
     */
    public function execute(array $source): array
    {
        // Pre-load rule name map once — avoid N+1 DB queries in aggregateRuleCodes.
        // 规则 code → 中文名映射，一次性载入避免逐行查库。
        $this->ruleNameMap = DB::table('risk_rules')->pluck('name', 'code')->all();

        $tmpDir = config('export.tmp_dir');
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0o755, true);
        }

        // Single source of truth for the file name: this same $filename is returned
        // to the caller and used verbatim as the Content-Disposition download name,
        // so "file on disk" and "file the user downloaded" never drift apart.
        // 文件名只在一处生成，原样回传，作为下载名；磁盘名与下载名必须一致，
        // 否则用下载到的名字在导出目录里找不到文件，测试也只能靠猜测。
        // 保留 4 位随机后缀：同一秒内并发导出不会互相覆盖对方的半成品。
        $stamp = now();
        $filename = 'documents-export-'
            . $stamp->format('Ymd') . '-' . $stamp->format('His')
            . '-' . $this->randomSuffix() . '.xlsx';
        $path = $tmpDir . DIRECTORY_SEPARATOR . $filename;

        $writer = new Writer();
        $rowsWritten = 0;
        // Track whether the write phase threw — only exceptions must trigger
        // file cleanup; a legitimate 0-row result (header-only xlsx) is valid.
        // 仅写入抛异常才触发清理；合法的 0 行结果（只有表头的 xlsx）必须保留。
        $writeFailed = false;

        try {
            $writer->openToFile($path);

            // --- Row 1: Compliance disclaimer (merged across all 16 columns) ---
            // A1:P1 merge — writer Options.mergeCells: columns 0-based (A=0..P=15), rows 1-based.
            // 免责声明合并横跨全部 16 列，避免下游按行读取时被拆成碎片。
            $disclaimerStyle = (new Style())->setFontItalic()->setFontColor('#666666')->setShouldWrapText();
            $disclaimerCells = [];
            foreach (self::HEADERS as $_) {
                $disclaimerCells[] = new StringCell(Disclaimer::EXPORT, $disclaimerStyle);
            }
            $writer->addRow(new Row($disclaimerCells));
            $writer->getOptions()->mergeCells(0, 1, count(self::HEADERS) - 1, 1);

            // --- Row 2: blank spacer — keeps disclaimer visually separated from the header. ---
            // 留空第二行，把声明和表头视觉上隔开，同时声明不会插入到数据行中间。
            $blankCells = [];
            foreach (self::HEADERS as $_) {
                $blankCells[] = new EmptyCell(null, null);
            }
            $writer->addRow(new Row($blankCells));

            // --- Row 3: Header row (bold) — column position unchanged. ---
            $headerStyle = (new Style())->setFontBold();
            $headerCells = [];
            foreach (self::HEADERS as $title) {
                $headerCells[] = new StringCell($title, $headerStyle);
            }
            $writer->addRow(new Row($headerCells));

            // --- Column widths (1-based) ---
            $sheet = $writer->getCurrentSheet();
            foreach (self::COLUMN_WIDTHS as $idx => $w) {
                $sheet->setColumnWidth($w, $idx + 1);
            }

            // --- Data rows ---
            $numberStyle = (new Style())->setFormat('#,##0.00');
            $rowsWritten = match ($source['mode']) {
                'filter'    => $this->writeFilterMode($writer, $source['filters'] ?? [], $source['scope_client_ids'] ?? null, $numberStyle),
                'selection' => $this->writeSelectionMode($writer, $source['document_ids'] ?? [], $source['scope_client_ids'] ?? null, $numberStyle),
            };
        } catch (\Throwable $e) {
            $writeFailed = true;
            throw $e;
        } finally {
            try {
                $writer->close();
            } catch (\Throwable) {
                // swallow — we're in finally, original exception (if any) must propagate
            }
            // PHP ZipArchive on Windows does not release the OS file handle when
            // ZipArchive::close() is called — the handle survives until the ZipArchive
            // object is garbage-collected AND PHP internals flush the stream wrapper.
            // Kick it loose: unset the writer, force GC, reopen+fclose to break any
            // remaining stream-wrapper cache, then clear stat.
            unset($writer);
            @gc_collect_cycles();
            if (is_file($path)) {
                $h = @fopen($path, 'r');
                if ($h !== false) { @fclose($h); }
            }
            clearstatcache(true, $path);
            // Clean up ONLY when the write phase threw — removes half-baked files.
            // A legitimate 0-row result (header-only xlsx) must be KEPT; downstream
            // controller returns 200 with an empty-but-valid spreadsheet.
            // 仅当写入阶段抛异常时才清理半成品；合法 0 行（只有表头的 xlsx）必须保留，
            // 下游 controller 返回 200 + 空但合法的表格。
            if ($writeFailed && is_file($path)) {
                @unlink($path);
            }
        }

        return ['path' => $path, 'rows' => $rowsWritten, 'file_name' => $filename];
    }

    // ─── Writers ─────────────────────────────────────────────────

    private function writeFilterMode(Writer $writer, array $filters, ?array $scopeClientIds, Style $numberStyle): int
    {
        $chunkSize = (int) config('export.chunk_size', 1000);
        $written = 0;

        // Build query — mirror DocumentService::list filter semantics
        $query = Document::query();

        // Data scope — accountant 只导出其所属客户的单据；null 不限制；空数组 = 拒查。
        // 同 DocumentController::export 的 scope 语义。
        if ($scopeClientIds !== null) {
            if ($scopeClientIds === []) {
                return 0; // 没有可见客户 → 直接返回 0 行
            }
            $query->whereIn('client_id', $scopeClientIds);
        }

        if (! empty($filters['client_id'])) {
            $query->where('client_id', (int) $filters['client_id']);
        }
        if (! empty($filters['period'])) {
            $query->where('period', $filters['period']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (int) $filters['status']);
        }
        if (! empty($filters['doc_type'])) {
            $query->where('doc_type', $filters['doc_type']);
        }
        if (! empty($filters['keyword'])) {
            $kw = trim((string) $filters['keyword']);
            $query->where(function ($q) use ($kw) {
                $q->where('file_name', 'like', "%{$kw}%")
                  ->orWhere('invoice_no', 'like', "%{$kw}%");
            });
        }

        // 只 SELECT 导出需要的字段 — 避免把 summary/extracted_data（大 JSON）拉进内存
        $select = ['id', 'tenant_id', 'client_id', 'doc_type', 'period', 'file_name',
            'invoice_no', 'invoice_date', 'amount', 'tax_amount', 'tax_rate',
            'item_name', 'counterparty', 'summary', 'status', 'risk_level', 'created_at'];

        $query->select($select)->with(['client:id,name', 'riskFlags:document_id,rule_code,source']);
        // 导出顺序必须与前端列表一致：created_at desc, id desc 作 tie-breaker。
        // 使用 chunk（offset 分页）而非 chunkById，因为 chunkById 强制 id asc 并移除已有排序，
        // 无法保留 created_at desc 的语义。
        // 取舍：chunk 在数据集导出期间有增删时可能出现边界重复/遗漏；导出是快照语义，可接受。
        $query->orderByDesc('created_at')->orderByDesc('id');

        $query->chunk($chunkSize, function ($docs) use ($writer, $numberStyle, &$written) {
            foreach ($docs as $doc) {
                $written++;
                $writer->addRow($this->buildDataRow($doc, $numberStyle, $written));
            }
        });

        return $written;
    }

    private function writeSelectionMode(Writer $writer, array $ids, ?array $scopeClientIds, Style $numberStyle): int
    {
        if ($ids === []) {
            return 0;
        }

        // BelongsToTenant scope 自动限定租户 + 过滤软删
        $query = Document::query()->whereIn('id', $ids);

        // Data scope — accountant 越权 ids 静默过滤（scopeClientIds 可能是 [] → 无可见客户）
        if ($scopeClientIds !== null) {
            if ($scopeClientIds === []) {
                return 0;
            }
            $query->whereIn('client_id', $scopeClientIds);
        }

        $docs = $query
            ->with(['client:id,name', 'riskFlags:document_id,rule_code,source'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $written = 0;
        foreach ($docs as $doc) {
            $written++;
            $writer->addRow($this->buildDataRow($doc, $numberStyle, $written));
        }

        return $written;
    }

    // ─── Row builder ─────────────────────────────────────────────

    private function buildDataRow(Document $doc, Style $numberStyle, int $seq): Row
    {
        $clientName = $doc->client?->name;

        $cells = [];

        // Column 1 is a 1-based row counter, independent of the Excel row index.
        $cells[] = new NumericCell($seq, null);

        // [1] 客户名称
        $cells[] = $this->str($clientName);

        // [2] 单据类型
        $cells[] = $this->str($this->mapDocType($doc->doc_type));

        // [3] 发票号码 — 20 位 StringCell，绝对不能 Numeric
        $cells[] = $this->str($doc->invoice_no);

        // [4] 所属期
        $cells[] = $this->str($doc->period);

        // [5] 开票日期
        $cells[] = $this->str($doc->invoice_date?->format('Y-m-d'));

        // [6] 货物或应税劳务名称
        $cells[] = $this->str($doc->item_name);

        // [7] 销售方名称
        $cells[] = $this->str($doc->counterparty);

        // [8] 金额 — NumericCell + #,##0.00
        $cells[] = $this->numericCell($doc->amount, $numberStyle);

        // [9] 税额
        $cells[] = $this->numericCell($doc->tax_amount, $numberStyle);

        // [10] 税率 — 也是金额格式 (#,##0.00 对 13.00% 的 13.00 没问题)
        $cells[] = $this->numericCell($doc->tax_rate, $numberStyle);

        // [11] 凭证摘要
        $cells[] = $this->str($doc->summary);

        // [12] 状态
        $cells[] = $this->str($this->mapStatus((int) $doc->status));

        // [13] 风险等级
        $cells[] = $this->str($this->mapRisk((int) $doc->risk_level));

        // [14] 命中规则 — 聚合 riskFlags 的 rule_code（去空去重，最多 3 条，超出加 …）
        $cells[] = $this->str($this->aggregateRuleCodes($doc));

        // [15] 风险来源 — 看 source 集合：1=规则 / 2=模型 / 混合
        $cells[] = $this->str($this->aggregateRiskSource($doc));

        // [16] 文件名
        $cells[] = $this->str($doc->file_name);

        // [17] 上传时间
        $cells[] = $this->str($doc->created_at?->format('Y-m-d H:i:s'));

        return new Row($cells);
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function str(?string $value): StringCell
    {
        return new StringCell($value ?? '', null);
    }

    private function numericCell(mixed $raw, Style $style): Cell
    {
        // Only treat null / empty string as blank. 0, '0', '0.00', null tax_rate etc.
        // must render as NumericCell so Excel shows 0 rather than an empty cell.
        if ($raw === null || $raw === '') {
            return new EmptyCell(null, null);
        }

        // $raw 可能是 decimal 字符串 "13000.00" 或 number
        return new NumericCell((float) $raw, $style);
    }

    private function mapDocType(?string $type): string
    {
        return match ($type) {
            'invoice'      => '发票',
            'bank_receipt' => '银行回单',
            'expense'      => '费用票据',
            'voucher'      => '凭证',
            'other'        => '其他',
            default        => '',
        };
    }

    private function mapStatus(int $status): string
    {
        return match ($status) {
            Document::STATUS_PENDING  => '待解析',
            Document::STATUS_PARSING  => '解析中',
            Document::STATUS_SUCCESS  => '已解析',
            Document::STATUS_FAILED   => '解析失败',
            Document::STATUS_REVIEWED => '已复核',
            default => '',
        };
    }

    private function mapRisk(int $risk): string
    {
        return match ($risk) {
            0 => '无',
            1 => '低',
            2 => '中',
            3 => '高',
            default => '',
        };
    }

    /**
     * Aggregate rule_code from riskFlags — dedup by code, then map to Chinese name,
     * max 3 joined by ", ", trailing "…" if more than 3.
     * 聚合 riskFlags.rule_code：按 code 去空去重 → 映射中文名 → 最多 3 条用 ", " 拼接，超过 3 条末尾加 "…"。
     */
    private function aggregateRuleCodes(Document $doc): string
    {
        $codes = $doc->riskFlags
            ->pluck('rule_code')
            ->filter(fn ($c) => is_string($c) && $c !== '')
            ->unique()
            ->map(fn ($c) => $this->ruleNameMap[$c] ?? $c)
            ->values();

        $count = $codes->count();
        if ($count === 0) {
            return '';
        }

        $top3 = $codes->take(3)->values()->all();

        return $count > 3
            ? implode(', ', $top3) . '…'
            : implode(', ', $top3);
    }

    /**
     * Aggregate risk source from riskFlags — 1=规则 / 2=模型 / 两者都有=规则+模型 / 无=空。
     * 聚合 riskFlags.source：仅含 1 → "规则"；仅含 2 → "模型"；两者都有 → "规则+模型"；无标记 → ""。
     */
    private function aggregateRiskSource(Document $doc): string
    {
        $sources = $doc->riskFlags->pluck('source')->unique()->values()->all();

        if ($sources === []) {
            return '';
        }

        $hasRule   = in_array(1, $sources, true);
        $hasModel  = in_array(2, $sources, true);

        return match (true) {
            $hasRule && $hasModel => '规则+模型',
            $hasRule              => '规则',
            $hasModel             => '模型',
            default               => '',
        };
    }

    private function randomSuffix(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // exclude O/0/I/1
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }
}
