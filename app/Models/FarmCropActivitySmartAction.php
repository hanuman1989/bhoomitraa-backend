<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** When a required smart action last saved a record on a crop activity. */
class FarmCropActivitySmartAction extends Model
{
    protected $fillable = ['action', 'used_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farm_crop_activity_id' => 'integer', 'used_at' => 'immutable_datetime'];
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(FarmCropActivity::class, 'farm_crop_activity_id');
    }
}
