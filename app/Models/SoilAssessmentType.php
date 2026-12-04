<?php

namespace App\Models;

use Database\Factories\SoilAssessmentTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SoilAssessmentType extends Model
{
    /** @use HasFactory<SoilAssessmentTypeFactory> */
    use HasFactory;

    public const CATEGORIES = ['soil_texture', 'soil_color', 'water_behavior', 'crop_performance', 'soil_moisture', 'soil_problems'];

    public const SPECIAL = ['other', 'unknown'];

    public const RESERVED = ['other', 'unknown', 'no_problem'];

    public static function supportsReserved(string $category, string $slug): bool
    {
        return match ($slug) {
            'other' => in_array($category, ['soil_texture', 'soil_color', 'soil_problems'], true),
            'unknown' => in_array($category, self::CATEGORIES, true),
            'no_problem' => $category === 'soil_problems',
            default => true,
        };
    }

    protected $fillable = ['assessment_type', 'slug', 'image', 'sort_order', 'status'];

    protected $attributes = ['sort_order' => 0, 'status' => true];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['status' => 'boolean', 'sort_order' => 'integer'];
    }

    public function translations(): HasMany
    {
        return $this->hasMany(SoilAssessmentTypeTranslation::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(FarmerSoilAssessmentResult::class);
    }

    public function translation(?string $locale = null): ?SoilAssessmentTypeTranslation
    {
        if (! $this->relationLoaded('translations')) {
            return null;
        }

        return $this->translations->firstWhere('locale', $locale ?? app()->getLocale())
            ?? $this->translations->firstWhere('locale', config('languages.default'));
    }

    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }

    public function scopePublished(Builder $query): void
    {
        $query->where('status', true)->with('translations')->ordered();
    }

    public function hasReferences(): bool
    {
        return FarmerSoilAssessmentResult::query()->where('soil_assessment_type_id', $this->id)
            ->orWhere(fn (Builder $query): Builder => $query->where('assessment_type', $this->assessment_type)
                ->where('other_type', $this->slug))->exists();
    }
}
