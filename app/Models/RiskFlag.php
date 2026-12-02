<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Individual risk hit on a single document — produced by the rule engine (source=1)
 * or the model (source=2). App-level soft-delete off; each row is a factual event.
 * 单据风险命中明细 —— 规则引擎（source=1）或模型（source=2）产生的单次命中记录。
 *
 * Design:
 * - BelongsToTenant: every RiskFlag row MUST carry a tenant_id — soft-deleting
 *   the tenant would otherwise orphan all flags.
 * - No SoftDeletes: flags are factual audit rows for risk analysis dashboards.
 * - rule_id nullable + SET NULL on delete — rule_code survives as traceable key
 *   even if the rule is retired.
 */
class RiskFlag extends Model
{
    use BelongsToTenant;

    /**
     * Risk severity levels (1=low, 2=medium, 3=high).
     */
    public const SEVERITY_LOW    = 1;
    public const SEVERITY_MEDIUM = 2;
    public const SEVERITY_HIGH   = 3;

    /**
     * Source of the flag (1=rule engine, 2=model helper).
     */
    public const SOURCE_RULE  = 1;
    public const SOURCE_MODEL = 2;

    /**
     * Processing status (1=pending, 2=confirmed, 3=ignored).
     */
    public const STATUS_PENDING  = 1;
    public const STATUS_CONFIRMED = 2;
    public const STATUS_IGNORED  = 3;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'document_id',
        'client_id',
        'rule_id',
        'rule_code',
        'severity',
        'source',
        'matched_field',
        'matched_content',
        'status',
        'handled_by',
        'handled_at',
        'remark',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'severity' => 'integer',
            'status'   => 'integer',
            'source'   => 'integer',
        ];
    }

    /**
     * The document this flag was raised on.
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /**
     * The rule that produced this flag — nullable because model-assisted hits
     * (source=2) have no specific rule, and rules can be retired (SET NULL FK).
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(RiskRule::class, 'rule_id');
    }
}
