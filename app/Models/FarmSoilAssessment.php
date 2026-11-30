<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A finalized farmer soil assessment. Soil type, colour and water behaviour are read through its profile. */
class FarmSoilAssessment extends Model
{
    public const FIELDS = ['crop_performance', 'soil_moisture', 'soil_problems'];

    protected $fillable = [
        'farm_id', 'farm_crop_cycle_id', 'farm_soil_profile_id', 'area_scope', 'area_snapshot',
        ...self::FIELDS, 'notes', 'photos', 'source', 'assessed_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farm_id' => 'integer', 'farm_crop_cycle_id' => 'integer', 'farm_soil_profile_id' => 'integer',
            'area_snapshot' => 'array', 'soil_problems' => 'array', 'photos' => 'array', 'assessed_at' => 'immutable_datetime'];
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(FarmSoilProfile::class, 'farm_soil_profile_id');
    }

    /**
     * The six stored answers in step order, read through the originally linked profile.
     *
     * @return array<string, mixed>
     */
    public function answers(): array
    {
        $profile = $this->profile?->values() ?? array_fill_keys(FarmSoilProfile::FIELDS, null);

        return [...$profile, ...collect(self::FIELDS)->mapWithKeys(fn (string $field): array => [$field => $this->{$field}])->all()];
    }

    /** @return list<array{id: string, storage_key: string, mime_type: string, size: int}> */
    public function photoRefs(): array
    {
        return $this->photos ?? [];
    }
}
