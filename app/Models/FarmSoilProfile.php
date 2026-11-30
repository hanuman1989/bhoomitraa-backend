<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One version of a farm area's soil type, colour and water behaviour. Never updated once referenced. */
class FarmSoilProfile extends Model
{
    public const FIELDS = ['soil_texture', 'soil_color', 'water_behavior'];

    protected $fillable = ['farm_id', 'area_scope', 'area_snapshot', ...self::FIELDS, 'source', 'recorded_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farm_id' => 'integer', 'area_snapshot' => 'array', 'recorded_at' => 'immutable_datetime'];
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return array<string, ?string> */
    public function values(): array
    {
        return collect(self::FIELDS)->mapWithKeys(fn (string $field): array => [$field => $this->{$field}])->all();
    }
}
