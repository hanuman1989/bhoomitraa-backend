<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A server-side Soil Assessment wizard draft, owned by a crop activity (Crop Timeline) or by a
 * farm (Farm Manager). `payload` holds the server-derived context, the fixed
 * previous reference, the six answers, per-question state, notes and staged photos. See
 * SoilAssessmentDraftService for its shape.
 */
class FarmSoilAssessmentDraft extends Model
{
    public const STATES = ['in_progress', 'finalized', 'discarded'];

    protected $fillable = ['state', 'active_slot', 'current_step', 'revision', 'payload', 'final_assessment_id', 'finalized_at'];

    protected $attributes = ['state' => 'in_progress', 'current_step' => 1, 'revision' => 1];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farm_crop_activity_id' => 'integer', 'farm_id' => 'integer', 'active_slot' => 'integer', 'current_step' => 'integer',
            'revision' => 'integer', 'payload' => 'array', 'final_assessment_id' => 'integer', 'finalized_at' => 'immutable_datetime'];
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(FarmCropActivity::class, 'farm_crop_activity_id');
    }

    /** Set for a Farm Manager draft, which has no activity. */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function finalAssessment(): BelongsTo
    {
        return $this->belongsTo(FarmSoilAssessment::class, 'final_assessment_id');
    }

    public function isOpen(): bool
    {
        return $this->state === 'in_progress';
    }

    /** @return list<array{id: string, storage_key: string, mime_type: string, size: int}> */
    public function photoRefs(): array
    {
        return $this->payload['photos'] ?? [];
    }
}
