<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FarmerSoilAssessment extends Model
{
    use HasFactory;

    protected $fillable = ['notes', 'photos'];

    protected $attributes = ['setup_status' => 'draft', 'completed_step' => 0, 'source' => 'farmer'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'farm_id' => 'integer', 'crop_id' => 'integer', 'farm_crop_cycle_id' => 'integer',
            'completed_step' => 'integer', 'area_snapshot' => 'array', 'photos' => 'array', 'assessed_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class);
    }

    protected function historicalCropId(): Attribute
    {
        return Attribute::make(get: fn (): ?int => $this->crop_id ?? ($this->area_snapshot['crop_id'] ?? null));
    }

    public function historicalCrop(): BelongsTo
    {
        return $this->belongsTo(Crop::class, 'historical_crop_id');
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(FarmerSoilAssessmentResult::class)->orderBy('id');
    }

    /** The current version of the Soil Report built from this saved assessment, when one exists. */
    public function report(): HasOne
    {
        return $this->hasOne(FarmerSoilReport::class)->current();
    }

    /** Every version of the Soil Report, oldest first; superseded versions are kept. */
    public function reportVersions(): HasMany
    {
        return $this->hasMany(FarmerSoilReport::class)->orderBy('revision');
    }

    public function scopeCompleted(Builder $query): void
    {
        $query->where('setup_status', 'completed');
    }

    public function isOpen(): bool
    {
        return $this->setup_status === 'draft';
    }

    /** A microsecond timestamp stays within JavaScript's safe integer range. */
    public function version(): int
    {
        return (int) $this->updated_at->format('Uu');
    }

    /** Advance even when consecutive writes share the same clock tick. Call under the header lock. */
    public function saveVersion(): void
    {
        $next = CarbonImmutable::now();
        if ($this->updated_at !== null && $next->lessThanOrEqualTo($this->updated_at)) {
            $next = CarbonImmutable::instance($this->updated_at)->addMicrosecond();
        }
        $this->updated_at = $next;
        $this->save();
    }

    public function answers(): array
    {
        $answers = array_fill_keys(SoilAssessmentType::CATEGORIES, null);
        foreach ($this->results->groupBy('assessment_type') as $field => $rows) {
            $codes = $rows->map(fn (FarmerSoilAssessmentResult $row): ?string => $row->other_type ?? $row->option?->slug)->filter()->values()->all();
            if ($codes === []) {
                continue;
            }
            $answers[$field] = $field === 'soil_problems' ? ($codes === ['no_problem'] ? [] : $codes) : $codes[0];
        }

        return $answers;
    }

    public function photoRefs(): array
    {
        return $this->photos ?? [];
    }
}
