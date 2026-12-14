<?php

namespace App\Models;

use Database\Factories\CropVarietyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CropVariety extends Model
{
    /** @use HasFactory<CropVarietyFactory> */
    use HasFactory;

    /** @var list<string> */
    public const REQUIRED_LOCALES = ['en', 'hi'];

    /** @var list<string> */
    protected $fillable = [
        'crop_id',
        'slug',
        'variety_code',
        'maturity_days_min',
        'maturity_days_max',
        'is_active',
    ];

    /** @var array<string, bool> */
    protected $attributes = ['is_active' => false];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'crop_id' => 'integer',
            'maturity_days_min' => 'integer',
            'maturity_days_max' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class);
    }

    public function cropActivityTemplates(): BelongsToMany
    {
        return $this->belongsToMany(
            CropActivityTemplate::class,
            'crop_activity_template_varieties',
            'crop_variety_id',
            'crop_activity_template_id',
        );
    }

    public function cropStageTimelines(): BelongsToMany
    {
        return $this->belongsToMany(
            CropStageTimeline::class,
            'crop_stage_timeline_varieties',
            'crop_variety_id',
            'crop_stage_timeline_id',
        );
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CropVarietyTranslation::class);
    }

    public function seeds(): HasMany
    {
        return $this->hasMany(Seed::class);
    }

    public function yieldBenchmarks(): HasMany
    {
        return $this->hasMany(CropYieldBenchmark::class);
    }

    public function fertilizerRecommendations(): BelongsToMany
    {
        return $this->belongsToMany(FertilizerRecommendation::class, 'fertilizer_recommendation_varieties', 'crop_variety_id', 'fertilizer_recommendation_id');
    }

    public function knowledgeSources(): BelongsToMany
    {
        return $this->belongsToMany(
            KnowledgeSource::class,
            'crop_variety_sources',
            'crop_variety_id',
            'source_id',
        )->withTimestamps();
    }

    /**
     * Maturity days are used for harvest estimates only when the variety has a valid range
     * and at least one active, verified knowledge source.
     */
    public function hasVerifiedMaturity(): bool
    {
        $min = $this->maturity_days_min;
        $max = $this->maturity_days_max;
        if ($min === null && $max === null || $min !== null && $max !== null && $max < $min) {
            return false;
        }

        return $this->knowledgeSources->contains(fn (KnowledgeSource $source): bool => $source->is_active && $source->verification_status === 'verified')
            || $this->source_id !== null && KnowledgeSource::query()->whereKey($this->source_id)->where('is_active', true)->where('verification_status', 'verified')->exists();
    }

    public function translatedName(?string $locale = null): ?string
    {
        if (! $this->relationLoaded('translations')) {
            return null;
        }

        return $this->translations->firstWhere('locale', $locale ?? app()->getLocale())?->name
            ?? $this->translations->firstWhere('locale', config('languages.default'))?->name;
    }

    /** The requested translation's description, or the default language's when that translation is missing. */
    public function translatedDescription(?string $locale = null): ?string
    {
        if (! $this->relationLoaded('translations')) {
            return null;
        }

        return ($this->translations->firstWhere('locale', $locale ?? app()->getLocale())
            ?? $this->translations->firstWhere('locale', config('languages.default')))?->description;
    }

    public function scopeWithLocalizedName(Builder $query): void
    {
        $query->leftJoin('crop_variety_translations as requested_translation', function (JoinClause $join): void {
            $join->on('requested_translation.crop_variety_id', '=', 'crop_varieties.id')
                ->where('requested_translation.locale', app()->getLocale());
        })->leftJoin('crop_variety_translations as default_translation', function (JoinClause $join): void {
            $join->on('default_translation.crop_variety_id', '=', 'crop_varieties.id')
                ->where('default_translation.locale', config('languages.default'));
        })->select('crop_varieties.*')
            ->selectRaw('COALESCE(requested_translation.name, default_translation.name) as localized_name');
    }

    public function scopePublished(Builder $query): void
    {
        $query->where('crop_varieties.is_active', true)->whereHas('crop', fn (Builder $crop): Builder => $crop->published());
        foreach (self::REQUIRED_LOCALES as $locale) {
            $query->whereHas('translations', fn (Builder $translation): Builder => $translation->where('locale', $locale)->whereRaw("TRIM(name) <> ''"));
        }
    }

    /**
     * Recheck publication requirements while the parent records are locked.
     *
     * @param  array<string, array{name?: string, description?: string|null, region_notes?: string|null}>  $translations
     * @param  list<int>|null  $knowledgeSourceIds
     * @return array<string, list<string>>
     */
    public function publicationErrors(
        array $translations = [],
        bool $lockRelationships = false,
        ?array $knowledgeSourceIds = null,
    ): array {
        $cropQuery = Crop::query()->whereKey($this->crop_id);
        if ($lockRelationships) {
            $cropQuery->lockForUpdate();
        }
        $crop = $cropQuery->first();

        if ($crop === null) {
            return ['crop_id' => ['The selected crop does not exist.']];
        }

        if (! $this->is_active) {
            return [];
        }

        $errors = $crop->is_active ? [] : ['crop_id' => ['An active variety requires an active crop.']];
        $names = $this->exists
            ? $this->translations()->whereIn('locale', self::REQUIRED_LOCALES)->pluck('name', 'locale')->all()
            : [];

        foreach ($translations as $locale => $values) {
            if (array_key_exists('name', $values)) {
                $names[$locale] = $values['name'];
            }
        }

        foreach (self::REQUIRED_LOCALES as $locale) {
            if (blank($names[$locale] ?? null)) {
                $errors['translations.'.$locale.'.name'] = ['A nonempty '.$locale.' variety name is required before activation.'];
            }
        }

        if ($this->maturity_days_min === null && $this->maturity_days_max === null) {
            return $errors;
        }

        $sourceIds = $knowledgeSourceIds === null
            ? $this->knowledgeSources()->pluck('knowledge_sources.id')
            : collect($knowledgeSourceIds);
        if ($knowledgeSourceIds === null && $this->source_id !== null && ! $sourceIds->contains((int) $this->source_id)) {
            $sourceIds->push((int) $this->source_id);
        }

        if ($sourceIds->isEmpty()) {
            return $errors;
        }

        $sourceQuery = KnowledgeSource::query()->whereIn('id', $sourceIds->all());
        if ($lockRelationships) {
            $sourceQuery->lockForUpdate();
        }

        if (! $sourceQuery->where('is_active', true)->where('verification_status', 'verified')->exists()) {
            $errors['knowledge_sources'] = ['An active, verified knowledge source is required to publish maturity information.'];
        }

        return $errors;
    }

    public function hasExternalReferences(): bool
    {
        foreach (Schema::getTables() as $table) {
            if ($table['name'] === 'crop_variety_translations') {
                continue;
            }

            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                $foreignColumns = is_array($foreignKey['foreign_columns'] ?? null)
                    ? $foreignKey['foreign_columns']
                    : explode(',', $foreignKey['foreign_columns'] ?? '');
                $columns = is_array($foreignKey['columns'] ?? null)
                    ? $foreignKey['columns']
                    : explode(',', $foreignKey['columns'] ?? '');

                if (($foreignKey['foreign_table'] ?? null) !== $this->getTable()
                    || $foreignColumns !== ['id']
                    || count($columns) !== 1) {
                    continue;
                }

                if (DB::table($table['name'])->where($columns[0], $this->getKey())->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
