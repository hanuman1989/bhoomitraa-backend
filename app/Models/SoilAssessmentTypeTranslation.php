<?php

namespace App\Models;

use Database\Factories\SoilAssessmentTypeTranslationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoilAssessmentTypeTranslation extends Model
{
    /** @use HasFactory<SoilAssessmentTypeTranslationFactory> */
    use HasFactory;

    protected $fillable = ['locale', 'title', 'short_description', 'description'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function soilAssessmentType(): BelongsTo
    {
        return $this->belongsTo(SoilAssessmentType::class);
    }
}
