<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * KbChunk — 知识库文档切片。
 * No SoftDeletes: chunks are CASCADE-deleted when parent KbDocument is removed.
 * BelongsToTenant trait applies tenant scope to all queries.
 */
class KbChunk extends Model
{
    use BelongsToTenant;

    /**
     * Mass assignable columns.
     * tenant_id MUST be in fillable — BelongsToTenant trait checks fillable for auto-fill.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'kb_document_id',
        'seq',
        'content',
        'content_hash',
        'token_count',
        'embedding',
        'embedding_model',
    ];

    /**
     * Cast attributes.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'token_count' => 'integer',
            'embedding' => 'array',
        ];
    }

    /**
     * The parent KbDocument this chunk belongs to.
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(KbDocument::class, 'kb_document_id');
    }
}
