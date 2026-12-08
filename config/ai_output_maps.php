<?php

/**
 * AI output key alias maps — per-supplier, standard-key-first resolution.
 * AI 输出键别名映射：按供应商标识组织，标准键优先、其次别名。
 *
 * Usage (inside App\Services\Ai\AiOutputNormalizer):
 *   $maps = config("ai_output_maps.{$supplier}", config('ai_output_maps.default'));
 *   foreach ($maps as $stdKey => $aliases) { ... }
 *
 * Adding a new supplier: append one top-level key; the resolver falls back
 * to 'default' when the provider name is not listed, so the majority of
 * OpenAI-compatible providers can share the default map.
 */
return [

    /**
     * Standard invoice OCR keys this normalizer knows about.
     * 归一化器处理的标准发票 OCR 键集合。
     */
    'standard_keys' => [
        'is_invoice',
        'invoice_no',
        'invoice_date',
        'amount',
        'tax_amount',
        'tax_rate',
        'counterparty',
        'item_name',
        'confidence',
        'flags',
        'evidence',
    ],

    /**
     * Default map shared by most OpenAI-compatible providers.
     * 大部分 OpenAI 兼容模型共用的默认别名。
     */
    'default' => [
        'is_invoice'   => ['isInvoice', 'is_invoice'],
        'invoice_no'   => ['invoiceNumber', 'invoice_code', 'number', 'invoiceNo'],
        'invoice_date' => ['date', 'invoiceDate', 'issue_date', '开票日期'],
        'amount'       => ['total', 'total_amount', 'amount_without_tax', '金额'],
        'tax_amount'   => ['tax', 'taxAmount', 'tax_money'],
        'tax_rate'     => ['rate', 'taxRate', '税率'],
        'counterparty' => ['seller', 'seller_name', 'vendor', '销售方'],
        'item_name'    => ['itemName', 'goods_name', 'product_name', '货物名称'],
        'confidence'   => ['score', 'confidence_score'],
        'flags'        => ['risk_flags', 'riskFlags'],
        'evidence'     => ['evidence', 'raw_evidence'],
    ],

    /**
     * DeepSeek-specific overrides — currently identical to default,
     * but kept as a top-level supplier so we can tune it without touching default.
     * DeepSeek 专属映射——目前与 default 一致，单独保留顶层 key 便于后续微调。
     */
    'deepseek' => [
        'is_invoice'   => ['isInvoice', 'is_invoice'],
        'invoice_no'   => ['invoiceNumber', 'invoice_code', 'number', 'invoiceNo'],
        'invoice_date' => ['date', 'invoiceDate', 'issue_date', '开票日期'],
        'amount'       => ['total', 'total_amount', 'amount_without_tax', '金额'],
        'tax_amount'   => ['tax', 'taxAmount', 'tax_money'],
        'tax_rate'     => ['rate', 'taxRate', '税率'],
        'counterparty' => ['seller', 'seller_name', 'vendor', '销售方'],
        'item_name'    => ['itemName', 'goods_name', 'product_name', '货物名称'],
        'confidence'   => ['score', 'confidence_score'],
        'flags'        => ['risk_flags', 'riskFlags'],
        'evidence'     => ['evidence', 'raw_evidence'],
    ],
];
