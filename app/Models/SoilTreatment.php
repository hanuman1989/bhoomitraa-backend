<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\SoilTreatmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SoilTreatment extends Model
{
    /** @use HasFactory<SoilTreatmentFactory> */
    use HasFactory;

    public const TYPES = ['organic', 'biological', 'nutrient', 'soil_amendment', 'physical', 'irrigation', 'drainage', 'conservation', 'crop_management', 'testing',
        'chemical', 'water_management', 'cultural', 'remediation'];

    public const TIMINGS = ['immediate', 'before_sowing', 'at_sowing', 'after_sowing', 'during_crop', 'before_harvest', 'at_harvest', 'after_harvest', 'between_seasons', 'condition_based',
        'pre_sowing', 'between_crops', 'post_harvest'];

    /** Broad timing windows retain null days; only explicit offsets require a day count. */
    public const RELATIVE_TIMINGS = ['before_sowing', 'after_sowing', 'before_harvest', 'after_harvest'];

    public const SETUP_STATUSES = ['draft', 'completed'];

    public const TRANSLATABLE = ['name', 'short_description', 'description', 'benefits', 'application_guidance', 'precautions', 'expected_improvement'];

    protected $fillable = ['slug', 'treatment_type', 'application_timing', 'application_days', 'requires_soil_test', 'requires_expert_review', 'sort_order'];

    protected $attributes = ['application_timing' => 'condition_based', 'requires_soil_test' => false, 'requires_expert_review' => false,
        'sort_order' => 0, 'verification_status' => 'pending', 'is_active' => false, 'requested_is_active' => false, 'setup_status' => 'draft', 'completed_step' => 1];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['application_days' => 'integer', 'sort_order' => 'integer', 'completed_step' => 'integer',
            'requires_soil_test' => 'boolean', 'requires_expert_review' => 'boolean', 'is_active' => 'boolean', 'requested_is_active' => 'boolean'];
    }

    public function translations(): HasMany
    {
        return $this->hasMany(SoilTreatmentTranslation::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(SoilTreatmentImage::class)->orderBy('sort_order')->orderBy('id');
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(SoilTreatmentImage::class)->ofMany(['sort_order' => 'min', 'id' => 'min']);
    }

    public function problemTreatments(): HasMany
    {
        return $this->hasMany(SoilProblemTreatment::class)->orderBy('sort_order')->orderBy('id');
    }

    public function soilProblems(): BelongsToMany
    {
        return $this->belongsToMany(SoilProblem::class, 'soil_problem_treatments')
            ->withPivot(['id', 'recommendation_type', 'allowed_evidence', 'applicability_conditions', 'sort_order', 'verification_status', 'is_active'])->withTimestamps();
    }

    public function fertilizers(): BelongsToMany
    {
        return $this->belongsToMany(Fertilizer::class, 'soil_treatment_fertilizers')->withTimestamps();
    }

    public function translation(?string $locale = null): ?SoilTreatmentTranslation
    {
        return $this->translations->firstWhere('locale', $locale ?? app()->getLocale())
            ?? $this->translations->firstWhere('locale', config('languages.default'));
    }

    /** Publication depends on the setup, verification and active statuses only, never on the wizard step counter. */
    public function isPublished(): bool
    {
        return $this->setup_status === 'completed' && $this->verification_status === 'verified' && $this->is_active;
    }

    /** The query form of isPublished(). */
    public function scopePublished(Builder $query): void
    {
        $query->where('soil_treatments.setup_status', 'completed')
            ->where('soil_treatments.verification_status', 'verified')->where('soil_treatments.is_active', true);
    }

    public function nextStep(): ?int
    {
        return $this->setup_status === 'completed' ? null : min($this->completed_step + 1, 5);
    }

    public function saveVersion(): void
    {
        $next = CarbonImmutable::now();
        if ($this->updated_at !== null && $next->lessThanOrEqualTo($this->updated_at)) {
            $next = CarbonImmutable::instance($this->updated_at)->addMicrosecond();
        }
        $this->updated_at = $next;
        $this->save();
    }
}
