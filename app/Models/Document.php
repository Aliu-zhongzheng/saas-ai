<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Document = 单据上传主表（当前态）。
 * 多租户隔离：BelongsToTenant 自动追加 tenant_id scope；unique hash 不含 deleted_at —
 * 软删行仍占索引位，查重必须 withTrashed()。
 *
 * This model only defines columns that 04a (upload + list) writes.
 * Parse/risk/review columns (extracted_data, amount, risk_level, etc.)
 * are intentionally omitted from $fillable — 04b (OCR) owns them.
 * 本模型只填 04a 上传+列表会写的列；解析产物、风险结论、复核留痕等
 * 列不写入 fillable —— 后续模块（OCR / 风险筛查 / 人工复核）负责写入。
 */
class Document extends Model
{
    use BelongsToTenant, SoftDeletes;

    // --- Status constants ---
    public const STATUS_PENDING = 1;
    public const STATUS_PARSING = 2;
    public const STATUS_SUCCESS = 3;
    public const STATUS_FAILED = 4;
    public const STATUS_REVIEWED = 5;

    // --- Document type constants ---
    public const DOC_TYPE_INVOICE = 'invoice';
    public const DOC_TYPE_BANK_RECEIPT = 'bank_receipt';
    public const DOC_TYPE_EXPENSE = 'expense';
    public const DOC_TYPE_VOUCHER = 'voucher';
    public const DOC_TYPE_OTHER = 'other';

    /**
     * The attributes that are mass assignable — 04a upload scope only.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'client_id',
        'uploaded_by',
        'doc_type',
        'period',
        'file_name',
        'file_path',
        'file_ext',
        'mime_type',
        'file_size',
        'file_hash',
        'source',
        'status',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'status' => 'integer',
            'risk_level' => 'integer',
            'risk_flag_count' => 'integer',
            'missing_fields' => 'array',
            'page_count' => 'integer',
            'extracted_data' => 'array',
            'invoice_date' => 'date',
            'amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
        ];
    }

    /**
     * The owning client (which company this document belongs to).
     * 【刻意加 withTrashed】客户软删后，其历史单据仍要能显示客户名。
     * 不加 withTrashed → DocumentResource 的 client_name 会变 null，
     * 前端看起来像一堆无主单据——客户停服后历史票据恰恰是最需要能查到的时候。
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id')->withTrashed();
    }

    /**
     * The member who uploaded this document — audit trail, no FK constraint.
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(TenantMember::class, 'uploaded_by');
    }

    /**
     * All upload events — time line for this document.
     * 命名刻意用 uploadEvents，不用 events —— Laravel 里 events 是保留语义，
     * 容易和事件系统（Model Events / Event::listen）混淆。
     */
    public function uploadEvents(): HasMany
    {
        return $this->hasMany(DocumentUpload::class, 'document_id')->orderBy('id');
    }

    /**
     * Risk flags attached to this document (rule-generated + model-generated).
     * 风险标记集合（规则 + 模型）。导出只做聚合：按 id 升序保证 rule_code 顺序稳定，读用 with() 预加载。
     */
    public function riskFlags(): HasMany
    {
        return $this->hasMany(RiskFlag::class, 'document_id')->orderBy('id');
    }
}
