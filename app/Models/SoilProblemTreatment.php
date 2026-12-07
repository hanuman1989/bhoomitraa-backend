<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoilProblemTreatment extends Model
{
    public const RECOMMENDATION_TYPES = ['primary', 'supportive', 'alternative', 'preventive', 'confirmation'];

    public const EVIDENCE = ['reported', 'suspected', 'lab_supported'];

    protected $fillable = ['soil_problem_id', 'recommendation_type', 'allowed_evidence', 'applicability_conditions', 'sort_order'];

    protected $attributes = ['recommendation_type' => 'supportive', 'sort_order' => 0, 'verification_status' => 'pending', 'is_active' => false];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['allowed_evidence' => 'array', 'applicability_conditions' => 'array', 'sort_order' => 'integer', 'is_active' => 'boolean'];
    }

    public function soilProblem(): BelongsTo
    {
        return $this->belongsTo(SoilProblem::class);
    }

    public function soilTreatment(): BelongsTo
    {
        return $this->belongsTo(SoilTreatment::class);
    }

    public function isEffective(): bool
    {
        return $this->is_active && $this->verification_status === 'verified'
            && $this->soilProblem?->is_active && $this->soilProblem?->verification_status === 'verified'
            && $this->soilTreatment?->isPublished();
    }
}
