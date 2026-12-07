<?php

namespace App\Models;

use Database\Factories\SoilProblemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SoilProblem extends Model
{
    /** @use HasFactory<SoilProblemFactory> */
    use HasFactory;

    public const TYPES = ['physical', 'chemical', 'biological', 'nutrient', 'water', 'erosion', 'contamination'];

    public const PRIORITIES = ['low', 'medium', 'high', 'critical'];

    public const VERIFICATION_STATUSES = ['pending', 'verified', 'rejected', 'outdated'];

    public const TRANSLATABLE = ['name', 'short_description', 'description', 'possible_causes', 'crop_impact', 'identification_signs', 'confirmation_guidance'];

    protected $fillable = ['slug', 'problem_type', 'default_priority', 'sort_order'];

    protected $attributes = ['default_priority' => 'medium', 'sort_order' => 0, 'verification_status' => 'pending', 'is_active' => false];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function translations(): HasMany
    {
        return $this->hasMany(SoilProblemTranslation::class);
    }

    public function problemTreatments(): HasMany
    {
        return $this->hasMany(SoilProblemTreatment::class);
    }

    public function soilTreatments(): BelongsToMany
    {
        return $this->belongsToMany(SoilTreatment::class, 'soil_problem_treatments')->withTimestamps();
    }

    public function translation(?string $locale = null): ?SoilProblemTranslation
    {
        if (! $this->relationLoaded('translations')) {
            return null;
        }

        return $this->translations->firstWhere('locale', $locale ?? app()->getLocale())
            ?? $this->translations->firstWhere('locale', config('languages.default'));
    }
}
