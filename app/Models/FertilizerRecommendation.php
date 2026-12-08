<?php

namespace App\Models;

use Database\Factories\FertilizerRecommendationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
            'nutrients' => ['required', 'array', 'list', 'min:1', 'max:'.(count(FertilizerRecommendationNutrient::doseCodes()) * count(FertilizerRecommendationNutrient::SOIL_STATUSES))],
            'nutrients.*' => ['required', 'array:nutrient_code,soil_status,soil_test_standard_code,recommended_quantity,unit_code,area_unit_code'],
            'nutrients.*.nutrient_code' => ['required', Rule::in(FertilizerRecommendationNutrient::doseCodes())],
            'nutrients.*.soil_status' => ['required', Rule::in(FertilizerRecommendationNutrient::SOIL_STATUSES)],
            'nutrients.*.soil_test_standard_code' => ['present', 'nullable', 'required_unless:nutrients.*.soil_status,general', 'string', 'max:100'],
            'nutrients.*.recommended_quantity' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:9999999999.9999'],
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
        $standards = FertilizerRecommendationNutrient::availableStandards();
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
        $seen = [];
        $nutrientStandards = [];
        foreach ($nutrients as $index => $row) {
            $key = ($row['nutrient_code'] ?? '').':'.($row['soil_status'] ?? '');
            if (isset($seen[$key])) {
                $errors['nutrients.'.$index.'.nutrient_code'] = [__('fertilizer_recommendations.duplicate_nutrient')];
            }
            $seen[$key] = true;
            if ($row['soil_status'] === 'general') {
                if ($row['soil_test_standard_code'] !== null) {
                    $errors['nutrients.'.$index.'.soil_test_standard_code'] = [__('fertilizer_recommendations.general_standard_forbidden')];
                }
            } else {
                $standard = $standards[$row['soil_test_standard_code']] ?? null;
                if ($standard === null || ! in_array($row['nutrient_code'], $standard['compatible_nutrient_codes'], true)
                    || ! $this->standardApplies($standard['applicability'] ?? [], $input)) {
                    $errors['nutrients.'.$index.'.soil_test_standard_code'] = [__('fertilizer_recommendations.invalid_standard')];
                } elseif (! in_array($row['soil_status'], array_column($standard['classification_ranges'], 'status'), true)) {
                    $errors['nutrients.'.$index.'.soil_status'] = [__('fertilizer_recommendations.unsupported_soil_status')];
                }
                if (isset($nutrientStandards[$row['nutrient_code']]) && $nutrientStandards[$row['nutrient_code']] !== $row['soil_test_standard_code']) {
                    $errors['nutrients.'.$index.'.soil_test_standard_code'] = [__('fertilizer_recommendations.mixed_standards')];
                }
                $nutrientStandards[$row['nutrient_code']] = $row['soil_test_standard_code'];
            }
        }

        return $errors;
    }

    /** @param array<string, list<int|string>> $restrictions @param array<string, mixed> $input */
    public function standardApplies(array $restrictions, array $input): bool
    {
        if (($restrictions['crop_ids'] ?? []) !== [] && ! in_array($this->crop_id, $restrictions['crop_ids'])) {
            return false;
        }
        if (($restrictions['irrigation_conditions'] ?? []) !== [] && ! in_array($this->irrigation_condition, $restrictions['irrigation_conditions'], true)) {
            return false;
        }
        foreach (['crop_variety_ids' => 'variety_scope', 'season_ids' => 'season_scope', 'region_ids' => 'region_scope'] as $field => $scope) {
            if (($restrictions[$field] ?? []) !== [] && ($this->{$scope} !== 'specific'
                || ($input[$field] ?? []) === [] || array_diff($input[$field], $restrictions[$field]) !== [])) {
                return false;
            }
        }

        return true;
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
