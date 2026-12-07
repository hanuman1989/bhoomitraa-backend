<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoilTreatmentImage extends Model
{
    protected $fillable = ['image', 'sort_order'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    public function soilTreatment(): BelongsTo
    {
        return $this->belongsTo(SoilTreatment::class);
    }
}
