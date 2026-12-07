<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoilTreatmentTranslation extends Model
{
    protected $fillable = ['locale', ...SoilTreatment::TRANSLATABLE];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function soilTreatment(): BelongsTo
    {
        return $this->belongsTo(SoilTreatment::class);
    }
}
