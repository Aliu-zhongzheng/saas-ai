<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * KbDocument — 知识库文档主表。
 * BelongsToTenant 自动追加 tenant_id scope + creating 时自动填充 tenant_id。
 *
 * Phase 1: keyword-only retrieval — documents are immediately status=READY after chunking.
 * Phase 2 reserved: embedding / embedding_model columns are written only after vectorization.
 */
class KbDocument extends Model
{
    use BelongsToTenant, SoftDeletes;

    // --- Status constants ---
    public const STATUS_PENDING = 1;
    public const STATUS_PARSING = 2;
    public const STATUS_READY = 3;
    public const STATUS_FAILED = 4;

    // --- Visibility constants ---
    public const VISIBILITY_TENANT = 1;
    public const VISIBILITY_CLIENT = 2;

    // --- Document type constants ---
    public const DOC_TYPE_FILE = 'file';
    public const DOC_TYPE_QA_PAIR = 'qa_pair';

    /**
     * Mass assignable columns.
     * tenant_id MUST be in fillable — BelongsToTenant trait checks fillable for auto-fill.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'title',
        'category',
        'doc_type',
        'file_path',
        'file_ext',
        'file_size',
        'content_hash',
        'chunk_count',
        'token_count',
        'embedding_model',
        'status',
        'visibility',
        'client_id',
        'version',
        'uploaded_by',
        'error_message',
    ];

    /**
     * Cast attributes.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'chunk_count' => 'integer',
            'token_count' => 'integer',
            'status' => 'integer',
            'visibility' => 'integer',
            'version' => 'integer',
        ];
    }

    /**
     * All chunks belonging to this document.
     */
    public function chunks(): HasMany
    {
        return $this->hasMany(KbChunk::class, 'kb_document_id')->orderBy('seq');
    }
}
