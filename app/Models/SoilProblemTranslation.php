<?php

namespace App\Models;

use Database\Factories\SoilProblemTranslationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoilProblemTranslation extends Model
{
    /** @use HasFactory<SoilProblemTranslationFactory> */
    use HasFactory;

    protected $fillable = ['locale', ...SoilProblem::TRANSLATABLE];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function soilProblem(): BelongsTo
    {
        return $this->belongsTo(SoilProblem::class);
    }
}
