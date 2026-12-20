<?php

namespace App\Models;

use App\Services\CropSeasonDependencyChecker;
use Closure;
use Database\Factories\CropFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Crop extends Model
{
    /** @use HasFactory<CropFactory> */
    use HasFactory;

    /** @var list<string> */
    public const REQUIRED_LOCALES = ['en', 'hi'];

    /** @var list<string> */
    protected $fillable = ['category_id', 'slug', 'scientific_name', 'crop_code', 'crop_color', 'is_active', 'ai_diagnosis_enabled', 'is_recommendate'];

    /** @var list<string> */
    protected $hidden = ['image'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'is_active' => 'boolean',
            'ai_diagnosis_enabled' => 'boolean',
            'is_recommendate' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CropCategory::class, 'category_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CropTranslation::class);
    }

    public function varieties(): HasMany
    {
        return $this->hasMany(CropVariety::class);
    }

    public function stages(): HasMany
    {
        return $this->hasMany(CropStage::class);
    }

    public function seeds(): HasMany
    {
        return $this->hasMany(Seed::class);
    }

    public function sowingMethods(): BelongsToMany
    {
        return $this->belongsToMany(SowingMethod::class, 'sowing_method_crops');
    }

    public function yieldBenchmarks(): HasMany
    {
        return $this->hasMany(CropYieldBenchmark::class);
    }

    /** General crop-level season applicability; separate from timeline and template season scopes. */
    public function seasons(): BelongsToMany
    {
        return $this->belongsToMany(Season::class, 'crop_seasons', 'crop_id', 'season_id');
    }

    /**
     * Eager-load definition that returns mapped seasons in the Season Master order.
     *
     * @return array{seasons: Closure(BelongsToMany): BelongsToMany}
     */
    public static function seasonsInMasterOrder(): array
    {
        return ['seasons' => fn (BelongsToMany $seasons): BelongsToMany => $seasons->inMasterOrder()];
    }

    /** @return list<int> */
    public function assignedSeasonIds(): array
    {
        return $this->seasons()->pluck('seasons.id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    public function translatedName(?string $locale = null): ?string
    {
        if (! $this->relationLoaded('translations')) {
            return null;
        }

        return $this->translations->firstWhere('locale', $locale ?? app()->getLocale())?->name
            ?? $this->translations->firstWhere('locale', config('languages.default'))?->name;
    }

    public function scopeWithLocalizedName(Builder $query): void
    {
        $query->leftJoin('crop_translations as requested_translation', function (JoinClause $join): void {
            $join->on('requested_translation.crop_id', '=', 'crops.id')->where('requested_translation.locale', app()->getLocale());
        })->leftJoin('crop_translations as default_translation', function (JoinClause $join): void {
            $join->on('default_translation.crop_id', '=', 'crops.id')->where('default_translation.locale', config('languages.default'));
        })->select('crops.*')
            ->selectRaw('COALESCE(requested_translation.name, default_translation.name) as localized_name');
    }

    /** Filter new catalogue selections without globally hiding historical crops. */
    public function scopePublished(Builder $query): void
    {
        $locale = app()->getLocale();
        $defaultLocale = config('languages.default');

        $query->where('crops.is_active', true)
            ->whereHas('category', fn (Builder $category): Builder => $category->where('is_active', true))
            ->withLocalizedName()
            ->with([
                'translations' => fn (HasMany $translations): HasMany => $translations->whereIn('locale', array_unique([$locale, $defaultLocale])),
                'category' => fn (BelongsTo $category): BelongsTo => $category->withLocalizedName(),
            ]);
        foreach (self::REQUIRED_LOCALES as $requiredLocale) {
            $query->whereHas('translations', fn (Builder $translations): Builder => $translations
                ->where('locale', $requiredLocale)->whereRaw("TRIM(name) <> ''"));
        }
    }

    /**
     * Rechecked while holding the category lock during persistence.
     *
     * @param  array<string, array{name: string, description?: string|null}>  $translations
     * @param  list<int>|null  $seasonIds  Submitted season IDs, or null when the request leaves the mapping unchanged.
     * @return array<string, list<string>>
     */
    public function activationErrors(array $translations = [], bool $lockCategory = false, ?array $seasonIds = null): array
    {
        $category = CropCategory::query()->when($lockCategory, fn (Builder $query): Builder => $query->lockForUpdate())->find($this->category_id);
        if ($category === null) {
            return ['category_id' => ['The selected crop category does not exist.']];
        }
        $errors = $this->seasonErrors($seasonIds, $lockCategory);
        if (! $this->is_active) {
            return $errors;
        }

        if (! $category->is_active) {
            $errors['category_id'] = ['An active crop requires an active category.'];
        }
        $names = $this->exists ? $this->translations()->whereIn('locale', self::REQUIRED_LOCALES)->pluck('name', 'locale')->all() : [];
        foreach ($translations as $locale => $values) {
            $names[$locale] = $values['name'];
        }
        foreach (self::REQUIRED_LOCALES as $locale) {
            if (blank($names[$locale] ?? null)) {
                $errors['translations.'.$locale.'.name'] = ['A nonempty '.$locale.' crop name is required before activation.'];
            }
        }

        return $errors;
    }

    /**
     * Newly assigned seasons must be active. An active crop needs an active season when it is
     * activated, or when its mapping is submitted unless it stays an unconfigured legacy crop.
     * Already active crops that leave the mapping unchanged are never checked.
     *
     * @param  list<int>|null  $seasonIds
     * @return array<string, list<string>>
     */
    private function seasonErrors(?array $seasonIds, bool $lockSeasons): array
    {
        $wasActive = $this->exists && (bool) $this->getOriginal('is_active');
        $isActivation = $this->is_active && ! $wasActive;
        if ($seasonIds === null && ! $isActivation) {
            return [];
        }

        $existingIds = $this->exists ? $this->assignedSeasonIds() : [];
        $finalIds = $seasonIds ?? $existingIds;
        $seasons = $finalIds === [] ? collect() : Season::query()->withLocalizedName()->whereIn('seasons.id', $finalIds)
            ->when($lockSeasons, fn (Builder $query): Builder => $query->lockForUpdate())->get()->keyBy('id');

        $errors = [];
        foreach ($seasonIds ?? [] as $index => $seasonId) {
            $season = $seasons->get($seasonId);
            if ($season !== null && ! $season->is_active && ! in_array($seasonId, $existingIds, true)) {
                $errors['season_ids.'.$index] = ['Season "'.($season->getAttribute('localized_name') ?? $season->slug).'" is inactive and cannot be newly assigned.'];
            }
        }
        if (! $this->is_active) {
            return $errors;
        }

        $hasActiveSeason = $seasons->contains(fn (Season $season): bool => $season->is_active);
        if ($isActivation && ! $hasActiveSeason) {
            $errors['season_ids'] = ['Assign at least one active season before activating this crop.'];
        } elseif (! $isActivation && ($existingIds !== [] || $finalIds !== []) && ! $hasActiveSeason) {
            $errors['season_ids'] = ['An active crop must have at least one active applicable season.'];
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array{name: string, description?: string|null}>  $translations
     * @param  list<int>|null  $seasonIds  Replaces the season mapping when given; null keeps it unchanged.
     */
    public function saveWithTranslations(array $attributes, array $translations, ?array $seasonIds = null): self
    {
        $cropId = $this->exists ? $this->id : null;

        return DB::transaction(function () use ($cropId, $attributes, $translations, $seasonIds): self {
            $crop = $cropId === null ? new self : self::query()->lockForUpdate()->findOrFail($cropId);
            if (! $crop->exists) {
                $crop->is_active = false;
                $crop->ai_diagnosis_enabled = false;
                $crop->is_recommendate = false;
            }
            $crop->fill($attributes);
            $errors = $crop->activationErrors($translations, lockCategory: true, seasonIds: $seasonIds);
            if ($seasonIds !== null && $crop->exists) {
                $removedSeasonIds = array_values(array_diff($crop->assignedSeasonIds(), $seasonIds));
                $errors = array_merge_recursive($errors, (new CropSeasonDependencyChecker)->errors($crop, $removedSeasonIds));
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $crop->save();
            foreach ($translations as $locale => $values) {
                $crop->translations()->updateOrCreate(['locale' => $locale], $values);
            }
            if ($seasonIds !== null) {
                $crop->seasons()->sync($seasonIds);
            }

            return $crop->load(['translations', 'category.translations', ...self::seasonsInMasterOrder()]);
        }, attempts: 3);
    }
}
