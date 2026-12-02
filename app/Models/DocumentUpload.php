<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DocumentUpload = append-only event log for every document upload.
 * 单据上传事件表：append-only — 只有 created_at，无 updated_at，无软删除。
 * 任何"修正"都应新增一行事件，而不是改旧行。
 *
 * 与 Document 分工：
 *   documents          = 一张票据一行（当前态，unique hash per tenant）
 *   document_uploads   = 记录"这张票据被碰过几次"（1:N，用于追溯）
 *
 * 注意：表没有 updated_at 列 —— 必须显式把 UPDATED_AT 设为 null，
 * 否则 Eloquent 在 INSERT/UPDATE 时会尝试写 updated_at，报 Unknown column。
 */
class DocumentUpload extends Model
{
    use BelongsToTenant;

    // Append-only: created_at only, no updated_at column in table.
    const UPDATED_AT = null;

    // --- Action constants ---
    public const ACTION_CREATED = 'created';
    public const ACTION_DUPLICATE_HIT = 'duplicate_hit';
    public const ACTION_REASSIGNED = 'reassigned';
    public const ACTION_DELETED = 'deleted';
    public const ACTION_RESTORED = 'restored';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'document_id',
        'file_hash',
        'client_id',
        'period',
        'action',
        'from_client_id',
        'to_client_id',
        'uploaded_by',
        'source',
        'reason',
        'ip',
    ];

    /**
     * The owning document.
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /**
     * Client before reassignment (only populated when action = reassigned).
     */
    public function fromClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'from_client_id');
    }

    /**
     * Client after reassignment.
     */
    public function toClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'to_client_id');
    }

    /**
     * The member who performed this action — may have left, use whenLoaded for safety.
     * 执行该事件的成员（可能已离职），用 whenLoaded 安全访问。
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(TenantMember::class, 'uploaded_by');
    }

    /**
     * Chinese label for the action — used by timeline display.
     * 事件类型中文标签，前端时间线展示复用。
     */
    public function label(): string
    {
        return match ($this->action) {
            self::ACTION_CREATED => '创建',
            self::ACTION_DUPLICATE_HIT => '重复上传',
            self::ACTION_REASSIGNED => '归属变更',
            self::ACTION_DELETED => '删除',
            self::ACTION_RESTORED => '恢复',
            default => (string) $this->action,
        };
    }
}
