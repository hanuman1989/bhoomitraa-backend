<?php

namespace App\Models;

use Database\Factories\FertilizerRecommendationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class FertilizerRecommendation extends Model
{
    /** @use HasFactory<FertilizerRecommendationFactory> */
    use HasFactory;

    public const REGION_SCOPES = CropStageTimeline::REGION_SCOPES;

    public const VARIETY_SCOPES = CropStageTimeline::VARIETY_SCOPES;

    public const SEASON_SCOPES = CropStageTimeline::SEASON_SCOPES;

    public const IRRIGATION_CONDITIONS = ['irrigated', 'rainfed'];

    protected $fillable = ['crop_id', 'variety_scope', 'season_scope', 'region_scope', 'irrigation_condition', 'is_verified', 'is_active'];

    protected $attributes = ['variety_scope' => 'all', 'season_scope' => 'all', 'is_verified' => false, 'is_active' => false];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['crop_id' => 'integer', 'is_verified' => 'boolean', 'is_active' => 'boolean'];
    }

    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class);
    }

    public function varieties(): BelongsToMany
    {
        return $this->belongsToMany(CropVariety::class, 'fertilizer_recommendation_varieties', 'fertilizer_recommendation_id', 'crop_variety_id');
    }

    public function seasons(): BelongsToMany
    {
        return $this->belongsToMany(Season::class, 'fertilizer_recommendation_seasons', 'fertilizer_recommendation_id', 'season_id');
    }

    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class, 'fertilizer_recommendation_regions', 'fertilizer_recommendation_id', 'region_id');
    }

    public function nutrients(): HasMany
    {
        return $this->hasMany(FertilizerRecommendationNutrient::class)->orderBy('id');
    }

    /** @return array<string, array<mixed>> */
    public static function nutrientRules(): array
    {
        return [
            'nutrients' => ['required', 'array', 'list', 'min:1', 'max:'.(count(FertilizerRecommendationNutrient::doseCodes()) * count(FertilizerRecommendationNutrient::soilStatuses()))],
            'nutrients.*' => ['required', 'array:nutrient_code,soil_status,soil_test_standard_code,recommended_quantity,unit_code,area_unit_code'],
            'nutrients.*.nutrient_code' => ['required', Rule::in(FertilizerRecommendationNutrient::doseCodes())],
            'nutrients.*.soil_status' => ['required', Rule::in(FertilizerRecommendationNutrient::soilStatuses())],
            // Optional: a soil-test row left without one gets its nutrient's current standard (withResolvedStandards()).
            'nutrients.*.soil_test_standard_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            // A soil-test level may be left blank: it is not saved (filledNutrients()). 0 means "not needed".
            'nutrients.*.recommended_quantity' => ['required_if:nutrients.*.soil_status,general', 'nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:9999999999.9999'],
            'nutrients.*.unit_code' => ['required', Rule::in(FertilizerRecommendationNutrient::unitCodes())],
            'nutrients.*.area_unit_code' => ['required', Rule::in(FertilizerRecommendationNutrient::areaUnitCodes())],
        ];
    }

    /** @return array<string, string> */
    public static function validationMessages(): array
    {
        return __('fertilizer_recommendations.validation');
    }

    /**
     * Recheck mutable masters inside the write transaction. Retained inactive
     * selections may be edited, but cannot be verified or activated.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    public function validationErrors(array $input, bool $lock = false, bool $publication = false): array
    {
        $errors = [];
        $crop = Crop::query()->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->find($this->crop_id);
        if ($crop === null || ((! $this->exists || $this->isDirty('crop_id') || $publication)
            && ! Crop::query()->published()->whereKey($this->crop_id)->exists())) {
            $errors['crop_id'] = [__('fertilizer_recommendations.invalid_crop')];
        }
        foreach ([
            ['variety_scope', 'crop_variety_ids', 'varieties', CropVariety::class],
            ['season_scope', 'season_ids', 'seasons', Season::class],
            ['region_scope', 'region_ids', 'regions', Region::class],
        ] as [$scope, $field, $relation, $model]) {
            $ids = array_map('intval', $input[$field] ?? []);
            if (! in_array($this->{$scope}, ['all', 'specific'], true)) {
                $errors[$scope] = [__('fertilizer_recommendations.invalid_scope')];
            } elseif (($this->{$scope} === 'specific' && $ids === []) || ($this->{$scope} === 'all' && $ids !== [])) {
                $errors[$field] = [__('fertilizer_recommendations.scope_selection')];
            }
            $retained = $this->exists ? $this->{$relation}()->allRelatedIds()->map(fn (mixed $id): int => (int) $id)->all() : [];
            $records = $model::query()->whereIn('id', $ids)->orderBy('id')
                ->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->get()->keyBy('id');
            foreach ($ids as $index => $id) {
                $record = $records->get($id);
                if ($record === null || ($relation === 'regions' && $record->region_type !== 'district')
                    || ($relation === 'varieties' && $record->crop_id !== $this->crop_id)) {
                    $errors[$field.'.'.$index] = [__('fertilizer_recommendations.invalid_selection')];
                } elseif (! $record->is_active && ($publication || ! in_array($id, $retained, true))) {
                    $errors[$field.'.'.$index] = [__('fertilizer_recommendations.inactive_selection')];
                }
            }
        }
        if ($this->irrigation_condition !== null && ! in_array($this->irrigation_condition, self::IRRIGATION_CONDITIONS, true)) {
            $errors['irrigation_condition'] = [__('fertilizer_recommendations.invalid_selection')];
        }
        $nutrients = $input['nutrients'] ?? [];
        $nutrientErrors = Validator::make(['nutrients' => $nutrients], self::nutrientRules(), self::validationMessages())->errors()->messages();
        $errors = array_replace($errors, $nutrientErrors);
        if ($nutrientErrors !== []) {
            return $errors;
        }
        $filled = self::filledNutrients($nutrients);
        if ($filled === []) {
            $errors['nutrients'] = [__('fertilizer_recommendations.quantity_required')];
        }
        $seen = [];
        foreach ($this->withResolvedStandards($filled) as $index => $row) {
            $key = $row['nutrient_code'].':'.$row['soil_status'];
            if (isset($seen[$key])) {
                $errors['nutrients.'.$index.'.nutrient_code'] = [__('fertilizer_recommendations.duplicate_nutrient')];
            }
            $seen[$key] = true;
            // Every soil-test row of a nutrient must use the same current standard, so rows never mix scientific meanings.
            $error = FertilizerRecommendationNutrient::standardError($row['nutrient_code'], $row['soil_status'], $row['soil_test_standard_code']);
            if ($error !== null) {
                $errors['nutrients.'.$index.'.'.$error[0]] = [$error[1]];
            }
        }

        return $errors;
    }

    /**
     * The rows with a quantity: a soil-test level left blank is dropped. Keys are kept, so an
     * error still names the row's place in the request.
     *
     * @param  array<int, array<string, mixed>>  $nutrients
     * @return array<int, array<string, mixed>>
     */
    public static function filledNutrients(array $nutrients): array
    {
        return array_filter($nutrients, static fn (array $row): bool => ($row['recommended_quantity'] ?? null) !== null && $row['recommended_quantity'] !== '');
    }

    /**
     * Fills the standard of each soil-test row that leaves it out: the code its saved row (same
     * nutrient and status) already has, so an edit never silently re-points a saved row; otherwise
     * the nutrient's active, verified All India standard. When the nutrient has none the code stays
     * null and validation refuses the row. A General row has none.
     *
     * @param  array<int, array<string, mixed>>  $nutrients
     * @return array<int, array<string, mixed>>
     */
    public function withResolvedStandards(array $nutrients): array
    {
        $saved = $this->exists ? $this->nutrients()->get()->mapWithKeys(static fn (FertilizerRecommendationNutrient $row): array => [
            $row->nutrient_code.':'.$row->soil_status => $row->soil_test_standard_code])->all() : [];

        return array_map(static function (array $row) use ($saved): array {
            $code = $row['soil_test_standard_code'] ?? null;
            if ($code === null && $row['soil_status'] !== 'general') {
                $current = FertilizerRecommendationNutrient::standardFor($row['nutrient_code']);
                $code = $saved[$row['nutrient_code'].':'.$row['soil_status']] ?? ($current['reason'] === null ? $current['code'] : null);
            }

            return [...$row, 'soil_test_standard_code' => $code];
        }, $nutrients);
    }

    /** The crop lock serializes activation, including the first active row. */
    public function overlappingActiveRecommendation(): ?self
    {
        $query = self::query()->where('crop_id', $this->crop_id)
            ->where('is_verified', true)->where('is_active', true)->whereKeyNot($this->id);
        $this->loadMissing(['varieties', 'seasons', 'regions', 'nutrients']);
        foreach ([['variety_scope', 'varieties', 'crop_varieties'], ['season_scope', 'seasons', 'seasons'], ['region_scope', 'regions', 'regions']] as [$scope, $relation, $table]) {
            if ($this->{$scope} === 'specific') {
                $ids = $this->{$relation}()->allRelatedIds()->all();
                $query->where(fn (Builder $query): Builder => $query->where($scope, 'all')
                    ->orWhereHas($relation, fn (Builder $related): Builder => $related->whereIn($table.'.id', $ids)));
            }
        }
        if ($this->irrigation_condition !== null) {
            $query->where(fn (Builder $query): Builder => $query->whereNull('irrigation_condition')->orWhere('irrigation_condition', $this->irrigation_condition));
        }

        foreach ($query->with(['varieties', 'seasons', 'regions', 'nutrients'])->orderBy('id')->lockForUpdate()->get() as $other) {
            if ((! $this->isMoreSpecificThan($other) && ! $other->isMoreSpecificThan($this)) || $this->hasSameNutrientPlan($other)) {
                return $other;
            }
        }

        return null;
    }

    private function hasSameNutrientPlan(self $other): bool
    {
        $plan = static fn (self $recommendation): array => $recommendation->nutrients
            ->keyBy(fn (FertilizerRecommendationNutrient $row): string => $row->nutrient_code.':'.$row->soil_status)
            ->map(fn (FertilizerRecommendationNutrient $row): array => $row->only($row->getFillable()))->sortKeys()->all();

        return $plan($this) === $plan($other);
    }

    /**
     * Verified, active recommendations with nutrients for a published crop that fit the crop's
     * variety, season, irrigation and the farm's regions. A specific variety, season or region
     * matches only while it is active.
     *
     * @param  array{crop_id: ?int, crop_variety_id: ?int, season_id: ?int, irrigation_condition: ?string}  $conditions
     * @param  list<int>  $regionIds  the farm's region hierarchy
     */
    public function scopeApplicableTo(Builder $query, array $conditions, array $regionIds): void
    {
        $query->where('crop_id', $conditions['crop_id'])->where('is_verified', true)->where('is_active', true)
            ->whereHas('crop', fn (Builder $crop): Builder => $crop->published())->whereHas('nutrients');
        foreach ([['variety_scope', 'varieties', 'crop_variety_id', 'crop_varieties'], ['season_scope', 'seasons', 'season_id', 'seasons']] as [$scope, $relation, $field, $table]) {
            $query->where(fn (Builder $query): Builder => $query->where($scope, 'all')->orWhere(fn (Builder $specific): Builder => $specific->where($scope, 'specific')
                ->whereHas($relation, fn (Builder $related): Builder => $related->where($table.'.id', $conditions[$field])->where($table.'.is_active', true))));
        }
        $query->where(fn (Builder $query): Builder => $query->whereNull('irrigation_condition')->orWhere('irrigation_condition', $conditions['irrigation_condition']))
            ->where(fn (Builder $query): Builder => $query->where('region_scope', 'all')->orWhere(fn (Builder $specific): Builder => $specific->where('region_scope', 'specific')
                ->whereHas('regions', fn (Builder $regions): Builder => $regions->whereIn('regions.id', $regionIds)->where('regions.is_active', true))));
    }

    /**
     * The candidates that no other candidate is more specific than. Two that both remain are an
     * unresolved overlap.
     *
     * @param  Collection<int, self>  $candidates
     * @return Collection<int, self>
     */
    public static function mostSpecific(Collection $candidates): Collection
    {
        return $candidates->reject(fn (self $candidate): bool => $candidates->contains(
            fn (self $other): bool => $other->id !== $candidate->id && $other->isMoreSpecificThan($candidate)))->values();
    }

    /** Strict containment across every applicability dimension; no dimension has arbitrary priority. */
    public function isMoreSpecificThan(self $other): bool
    {
        if ($this->crop_id !== $other->crop_id
            || ($other->irrigation_condition !== null && $this->irrigation_condition !== $other->irrigation_condition)) {
            return false;
        }
        $strict = $other->irrigation_condition === null && $this->irrigation_condition !== null;
        $this->loadMissing(['varieties', 'seasons', 'regions']);
        $other->loadMissing(['varieties', 'seasons', 'regions']);
        foreach (['varieties' => 'variety_scope', 'seasons' => 'season_scope', 'regions' => 'region_scope'] as $relation => $scope) {
            if ($other->{$scope} === 'all') {
                $strict = $strict || $this->{$scope} === 'specific';
            } elseif ($this->{$scope} !== 'specific' || array_diff($this->{$relation}->modelKeys(), $other->{$relation}->modelKeys()) !== []) {
                return false;
            } else {
                $strict = $strict || count($this->{$relation}) < count($other->{$relation});
            }
        }

        return $strict;
    }

    public function hasExternalReferences(): bool
    {
        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            if (in_array($table['name'], ['fertilizer_recommendation_nutrients', 'fertilizer_recommendation_regions', 'fertilizer_recommendation_varieties', 'fertilizer_recommendation_seasons'], true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if (($foreignKey['foreign_table'] ?? null) === 'fertilizer_recommendations' && ($foreignKey['foreign_columns'] ?? []) === ['id']
                    && count($foreignKey['columns'] ?? []) === 1 && DB::table($table['name'])->where($foreignKey['columns'][0], $this->id)->exists()) {
                    return true;
                }
                if (($foreignKey['foreign_table'] ?? null) === 'fertilizer_recommendation_nutrients' && ($foreignKey['foreign_columns'] ?? []) === ['id']
                    && count($foreignKey['columns'] ?? []) === 1 && DB::table($table['name'])->whereIn($foreignKey['columns'][0], $this->nutrients()->select('id'))->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
