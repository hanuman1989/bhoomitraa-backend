<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\SoilProblemRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * "If the farmer's answers look like this, the soil may have this problem." The conditions are
 * stored exactly as the admin arranged them: {match, groups: [{match, conditions: [leaf]}]}.
 */
class SoilProblemRule extends Model
{
    /** @use HasFactory<SoilProblemRuleFactory> */
    use HasFactory;

    public const MATCHES = ['all', 'any'];

    public const SOURCES = ['assessment', 'soil_test'];

    public const INPUT_TYPES = ['assessment', 'soil_test', 'combined'];

    public const EVIDENCE = ['reported', 'suspected', 'lab_supported'];

    public const VERIFICATION_STATUSES = ['pending', 'verified', 'rejected', 'outdated'];

    protected $fillable = ['soil_problem_id', 'conditions', 'evidence_status', 'source_id', 'source_reference'];

    protected $attributes = ['evidence_status' => 'suspected', 'version' => 1, 'verification_status' => 'pending', 'is_active' => false];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['soil_problem_id' => 'integer', 'source_id' => 'integer', 'previous_rule_id' => 'integer',
            'conditions' => 'array', 'version' => 'integer', 'is_active' => 'boolean'];
    }

    public function soilProblem(): BelongsTo
    {
        return $this->belongsTo(SoilProblem::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSource::class, 'source_id');
    }

    public function previousRule(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_rule_id');
    }

    /** The revision made from this rule; the unique previous_rule_id allows at most one. */
    public function nextRevision(): HasOne
    {
        return $this->hasOne(self::class, 'previous_rule_id');
    }

    /** @return list<int> the assessment options the rule uses, in the order the admin placed them */
    public function optionIds(): array
    {
        return self::conditionOptionIds($this->conditions ?? []);
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<int>
     */
    public static function conditionOptionIds(array $conditions): array
    {
        $ids = [];
        foreach ($conditions['groups'] ?? [] as $group) {
            foreach ($group['conditions'] ?? [] as $leaf) {
                if (($leaf['source'] ?? null) === 'assessment') {
                    $ids[] = (int) $leaf['soil_assessment_type_id'];
                }
            }
        }

        return $ids;
    }

    /** Advance updated_at even when two writes share a clock tick, so stale-write checks stay reliable. */
    public function saveVersion(): void
    {
        if (! $this->exists) {
            $this->save();

            return;
        }
        $next = CarbonImmutable::now();
        if ($this->updated_at !== null && $next->lessThanOrEqualTo($this->updated_at)) {
            $next = CarbonImmutable::instance($this->updated_at)->addMicrosecond();
        }
        $this->updated_at = $next;
        $this->save();
    }
}
