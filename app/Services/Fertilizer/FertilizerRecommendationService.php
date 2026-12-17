<?php

namespace App\Services\Fertilizer;

use App\Models\Crop;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Models\SoilTestStandard;
use App\Models\SoilTestStandardRange;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves fertilizer recommendations, changes their approval and finds each nutrient's usable soil
 * test standard. A scientific change (crop, applicability or nutrient quantities) makes a
 * recommendation unverified and inactive again; the knowledge source and removed stale rows do not.
 */
final class FertilizerRecommendationService
{
    /** Each applicability scope with its relation and input field. */
    private const APPLICABILITY = [
        'variety_scope' => ['varieties', 'crop_variety_ids'],
        'season_scope' => ['seasons', 'season_ids'],
        'region_scope' => ['regions', 'region_ids'],
    ];

    /**
     * The soil test levels of every dose nutrient, in config order. A standard is usable when it is
     * the nutrient's only All India standard that is active and verified; otherwise `reason` says
     * why only the General quantity can be used.
     *
     * @return array<string, array{available: bool, standard: ?array<string, ?string>, levels: list<array<string, string>>, reason: ?string}>
     */
    public function soilTests(): array
    {
        $standards = SoilTestStandard::query()->with('ranges')->get();
        SoilTestStandard::loadNutrientCodes($standards);
        $soilTests = [];
        foreach (FertilizerNutrient::doseCodes() as $code) {
            $linked = $standards->filter(fn (SoilTestStandard $standard): bool => in_array($code, $standard->nutrientCodes(), true));
            $usable = $linked->filter(fn (SoilTestStandard $standard): bool => $standard->region_scope === 'all' && $standard->is_active && $standard->is_verified);
            $reason = match (true) {
                $linked->isEmpty() => 'not_linked',
                $usable->isEmpty() => 'not_active',
                $usable->count() > 1 => 'ambiguous',
                default => null,
            };
            $soilTests[$code] = $reason === null ? $this->availableSoilTest($usable->first()) : [
                'available' => false, 'standard' => null, 'levels' => [],
                'reason' => __('fertilizer_recommendations.soil_test_unavailable.'.$reason, ['nutrient' => __('fertilizers.nutrient_codes.'.$code)]),
            ];
        }

        return $soilTests;
    }

    /** @param array<string, mixed> $input validated by FertilizerRecommendationRequest */
    public function create(array $input): FertilizerRecommendation
    {
        return DB::transaction(function () use ($input): FertilizerRecommendation {
            $recommendation = new FertilizerRecommendation($input);
            $recommendation->save();
            $this->writeRelations($recommendation, $input, $this->soilTests());

            return $recommendation;
        });
    }

    /** @param array<string, mixed> $input validated by FertilizerRecommendationRequest */
    public function update(FertilizerRecommendation $recommendation, array $input): FertilizerRecommendation
    {
        return DB::transaction(function () use ($recommendation, $input): FertilizerRecommendation {
            $record = $this->lock($recommendation);
            $soilTests = $this->soilTests();
            $before = $this->scientificData($record, $soilTests);
            $record->fill($input)->save();
            $this->writeRelations($record, $input, $soilTests);
            if ($this->scientificData($record, $soilTests) !== $before) {
                $record->forceFill(['is_verified' => false, 'is_active' => false]);
            }
            $record->touch();

            return $record;
        });
    }

    public function verify(FertilizerRecommendation $recommendation): FertilizerRecommendation
    {
        return $this->changeApproval($recommendation, ['is_verified' => true]);
    }

    /** An unverified recommendation cannot stay active. */
    public function unverify(FertilizerRecommendation $recommendation): FertilizerRecommendation
    {
        return $this->changeApproval($recommendation, ['is_verified' => false, 'is_active' => false]);
    }

    /** Needs verification, and no other active recommendation with exactly the same crop and applicability. */
    public function activate(FertilizerRecommendation $recommendation): FertilizerRecommendation
    {
        return DB::transaction(function () use ($recommendation): FertilizerRecommendation {
            $record = $this->lock($recommendation);
            // Two activations for one crop wait for each other.
            Crop::query()->whereKey($record->crop_id)->lockForUpdate()->first();
            if (! $record->is_verified) {
                $this->fail('is_active', __('fertilizer_recommendations.validation.verification_required'));
            }
            $applicability = $this->applicability($record);
            $duplicate = $this->otherActive($record)->first(fn (FertilizerRecommendation $other): bool => $this->applicability($other) === $applicability);
            if ($duplicate !== null) {
                $this->fail('is_active', __('fertilizer_recommendations.validation.active_duplicate', ['id' => $duplicate->id]));
            }
            $record->forceFill(['is_active' => true])->save();

            return $record;
        });
    }

    public function deactivate(FertilizerRecommendation $recommendation): FertilizerRecommendation
    {
        return $this->changeApproval($recommendation, ['is_active' => false]);
    }

    /** The copy starts unverified and inactive. */
    public function duplicate(FertilizerRecommendation $recommendation): FertilizerRecommendation
    {
        return DB::transaction(function () use ($recommendation): FertilizerRecommendation {
            $original = $this->lock($recommendation);
            $copy = $original->replicate()->forceFill(['is_verified' => false, 'is_active' => false]);
            $copy->save();
            foreach (self::APPLICABILITY as [$relation]) {
                $copy->{$relation}()->sync($original->{$relation}->modelKeys());
            }
            $copy->nutrients()->saveMany($original->nutrients->map(fn (FertilizerRecommendationNutrient $row): FertilizerRecommendationNutrient => $row->replicate()));

            return $copy;
        });
    }

    /** Only an inactive recommendation that no farmer plan uses. */
    public function delete(FertilizerRecommendation $recommendation): void
    {
        DB::transaction(function () use ($recommendation): void {
            $record = $this->lock($recommendation);
            if ($record->is_active) {
                $this->fail('is_active', __('fertilizer_recommendations.validation.delete_active'));
            }
            if (DB::table('farm_crop_fertilizer_plans')->where('fertilizer_recommendation_id', $record->id)->exists()) {
                $this->fail('id', __('fertilizer_recommendations.validation.delete_referenced'));
            }
            $record->delete();
        });
    }

    /**
     * The other active recommendations of the crop that share part of its applicability.
     *
     * @return list<string>
     */
    public function overlapWarnings(FertilizerRecommendation $recommendation): array
    {
        $applicability = $this->applicability($recommendation);

        return $this->otherActive($recommendation)
            ->filter(fn (FertilizerRecommendation $other): bool => $this->overlaps($applicability, $this->applicability($other)))
            ->map(fn (FertilizerRecommendation $other): string => __('fertilizer_recommendations.warnings.overlap', ['id' => $other->id]))
            ->values()->all();
    }

    /** @return array{available: bool, standard: array<string, ?string>, levels: list<array<string, string>>, reason: null} */
    private function availableSoilTest(SoilTestStandard $standard): array
    {
        return [
            'available' => true,
            'standard' => [
                'code' => $standard->code,
                'parameter_label' => __('soil_test.parameters.'.$standard->parameter_code.'.label'),
                'method_label' => $standard->test_method === null ? null : __('soil_test.methods.'.$standard->test_method),
                'unit_label' => __('soil_test.units.'.$standard->unit_code),
            ],
            'levels' => $standard->ranges->map(fn (SoilTestStandardRange $range): array => [
                'status_code' => $range->status_code,
                'label' => __('soil_test.statuses.'.$range->status_code),
                'light' => $range->light(),
                'range_label' => $this->rangeLabel($range),
            ])->all(),
            'reason' => null,
        ];
    }

    /** "< 280", "280–560" or "> 560". A minimum of 0 is left out, because values are never negative. */
    private function rangeLabel(SoilTestStandardRange $range): string
    {
        $min = SoilTestStandardRange::number($range->min_value);
        $max = SoilTestStandardRange::number($range->max_value);
        if ($max === null) {
            return ($range->min_operator === '>' ? '> ' : '≥ ').$min;
        }
        if ($min === null || $min === '0') {
            return ($range->max_operator === '<' ? '< ' : '≤ ').$max;
        }

        return $min.'–'.$max;
    }

    /**
     * Replaces the pivots and the nutrient rows: one General row per nutrient and one row per filled level.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, array<string, mixed>>  $soilTests
     */
    private function writeRelations(FertilizerRecommendation $recommendation, array $input, array $soilTests): void
    {
        $this->ensureCurrentLevels($input['nutrients'], $soilTests);
        foreach (self::APPLICABILITY as [$relation, $field]) {
            $recommendation->{$relation}()->sync($input[$field]);
        }
        $recommendation->nutrients()->delete();
        foreach ($input['nutrients'] as $nutrient) {
            $units = ['unit_code' => $nutrient['unit_code'], 'area_unit_code' => $nutrient['area_unit_code']];
            $recommendation->nutrients()->create(['nutrient_code' => $nutrient['nutrient_code'],
                'recommended_quantity' => $nutrient['general_quantity'], ...$units]);
            foreach ($nutrient['levels'] ?? [] as $status => $quantity) {
                if ($quantity !== null) {
                    $recommendation->nutrients()->create(['nutrient_code' => $nutrient['nutrient_code'], 'soil_status' => $status,
                        'soil_test_standard_code' => $soilTests[$nutrient['nutrient_code']]['standard']['code'],
                        'recommended_quantity' => $quantity, ...$units]);
                }
            }
        }
        $recommendation->unsetRelations();
    }

    /**
     * Refuses a level that is not in the nutrient's usable standard.
     *
     * @param  list<array<string, mixed>>  $nutrients
     * @param  array<string, array<string, mixed>>  $soilTests
     */
    private function ensureCurrentLevels(array $nutrients, array $soilTests): void
    {
        $errors = [];
        foreach ($nutrients as $index => $nutrient) {
            $soilTest = $soilTests[$nutrient['nutrient_code']];
            foreach (array_diff(array_keys($nutrient['levels'] ?? []), array_column($soilTest['levels'], 'status_code')) as $status) {
                $errors["nutrients.$index.levels.$status"] = $soilTest['reason']
                    ?? __('fertilizer_recommendations.validation.level', ['nutrient' => __('fertilizers.nutrient_codes.'.$nutrient['nutrient_code'])]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * What gives the recommendation its scientific meaning. Stale rows are left out, so removing them is not a change.
     *
     * @param  array<string, array<string, mixed>>  $soilTests
     * @return array<string, mixed>
     */
    private function scientificData(FertilizerRecommendation $recommendation, array $soilTests): array
    {
        $rows = $recommendation->nutrients
            ->reject(fn (FertilizerRecommendationNutrient $row): bool => $row->isStale($soilTests[$row->nutrient_code]))
            ->mapWithKeys(fn (FertilizerRecommendationNutrient $row): array => [
                $row->nutrient_code.':'.$row->soil_status => [$row->recommended_quantity, $row->unit_code, $row->area_unit_code],
            ])->sortKeys()->all();

        return ['crop_id' => $recommendation->crop_id, ...$this->applicability($recommendation), 'nutrients' => $rows];
    }

    /**
     * The selected values of each condition; null means "all".
     *
     * @return array<string, list<int|string>|null>
     */
    private function applicability(FertilizerRecommendation $recommendation): array
    {
        $applicability = ['irrigation' => $recommendation->irrigation_condition === null ? null : [$recommendation->irrigation_condition]];
        foreach (self::APPLICABILITY as $scope => [$relation]) {
            $applicability[$relation] = $recommendation->{$scope} === 'all' ? null : $recommendation->{$relation}->modelKeys();
        }

        return $applicability;
    }

    /**
     * Two recommendations overlap when every condition shares a value.
     *
     * @param  array<string, list<int|string>|null>  $first
     * @param  array<string, list<int|string>|null>  $second
     */
    private function overlaps(array $first, array $second): bool
    {
        foreach ($first as $condition => $values) {
            if ($values !== null && $second[$condition] !== null && array_intersect($values, $second[$condition]) === []) {
                return false;
            }
        }

        return true;
    }

    /** @return Collection<int, FertilizerRecommendation> */
    private function otherActive(FertilizerRecommendation $recommendation): Collection
    {
        return FertilizerRecommendation::query()->with(['varieties', 'seasons', 'regions'])
            ->where('crop_id', $recommendation->crop_id)->where('is_active', true)->whereKeyNot($recommendation->id)
            ->orderBy('id')->get();
    }

    /** @param array<string, bool> $flags */
    private function changeApproval(FertilizerRecommendation $recommendation, array $flags): FertilizerRecommendation
    {
        return DB::transaction(function () use ($recommendation, $flags): FertilizerRecommendation {
            $record = $this->lock($recommendation);
            $record->forceFill($flags)->save();

            return $record;
        });
    }

    private function lock(FertilizerRecommendation $recommendation): FertilizerRecommendation
    {
        return FertilizerRecommendation::query()->lockForUpdate()->findOrFail($recommendation->id);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
