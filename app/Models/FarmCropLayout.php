<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A crop cycle's accepted Field Layout & Spacing plan. It copies the layout, the accepted values,
 * the calculation and the crop context at save time, so later master edits never change it.
 */
class FarmCropLayout extends Model
{
    protected $fillable = ['farm_crop_cycle_id', 'crop_field_layout_id', 'layout_type', 'farming_type', 'growing_system',
        'configuration_version', 'configuration', 'calculation_result', 'context_snapshot', 'notes', 'revision'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farm_crop_cycle_id' => 'integer', 'crop_field_layout_id' => 'integer', 'configuration_version' => 'integer',
            'configuration' => 'array', 'calculation_result' => 'array', 'context_snapshot' => 'array', 'revision' => 'integer'];
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function layout(): BelongsTo
    {
        return $this->belongsTo(CropFieldLayout::class, 'crop_field_layout_id');
    }
}
