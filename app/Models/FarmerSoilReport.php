<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of the Soil Report of a saved assessment: an unchangeable snapshot of the findings,
 * treatments and texts (English and Hindi) that the farmer sees. "Update report" adds a new version
 * and keeps this one, marked superseded; only the current version is shown, summarised and compared.
 */
class FarmerSoilReport extends Model
{
    /** `current_slot` of the current version; superseded versions have NULL. */
    public const CURRENT = 1;

    protected $fillable = ['farmer_soil_assessment_id', 'farm_id', 'farm_crop_cycle_id', 'revision', 'current_slot', 'basis', 'engine_version',
        'findings_count', 'treatments_count', 'locked_count', 'problem_ids', 'snapshot', 'content_hash', 'generated_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farmer_soil_assessment_id' => 'integer', 'farm_id' => 'integer', 'farm_crop_cycle_id' => 'integer',
            'revision' => 'integer', 'current_slot' => 'integer', 'superseded_at' => 'immutable_datetime',
            'findings_count' => 'integer', 'treatments_count' => 'integer', 'locked_count' => 'integer',
            'problem_ids' => 'array', 'snapshot' => 'array', 'generated_at' => 'immutable_datetime'];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(FarmerSoilAssessment::class, 'farmer_soil_assessment_id');
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function scopeCurrent(Builder $query): void
    {
        $query->where($query->qualifyColumn('current_slot'), self::CURRENT);
    }

    public function isCurrent(): bool
    {
        return $this->current_slot === self::CURRENT;
    }
}
