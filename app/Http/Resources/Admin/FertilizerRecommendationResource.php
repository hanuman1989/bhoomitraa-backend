<?php

namespace App\Http\Resources\Admin;

use App\Models\FertilizerRecommendationNutrient;
use App\Models\Region;
use App\Models\Season;
use App\Models\SoilTestStandardRange;
use App\Services\SoilTest\SoilTestClassifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class FertilizerRecommendationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $data = $this->resource->only(['id', 'crop_id', 'variety_scope', 'season_scope', 'region_scope', 'irrigation_condition', 'is_verified', 'is_active']);
        $data['has_general'] = $this->nutrients->contains(static fn (FertilizerRecommendationNutrient $row): bool => $row->soil_status === 'general');
        $data['has_soil_test_based'] = $this->nutrients->contains(static fn (FertilizerRecommendationNutrient $row): bool => $row->soil_status !== 'general');
        $data['irrigation_condition_label'] = __('fertilizer_recommendations.labels.'.($this->irrigation_condition ?? 'unrestricted'));
        $data['crop_name'] = $this->crop?->translatedName();
        $data['crop_color'] = $this->crop?->crop_color;
        $data['crop_image_url'] = $this->crop?->image === null ? null : Storage::disk(config('filesystems.crop_images_disk'))->url($this->crop->image);
        $data['crop'] = $this->crop === null ? null : ['id' => $this->crop->id, 'name' => $data['crop_name'], 'crop_color' => $data['crop_color'], 'image_url' => $data['crop_image_url']];
        foreach (['varieties' => 'crop_variety_ids', 'seasons' => 'season_ids', 'regions' => 'region_ids'] as $relation => $field) {
            $data[$field] = array_map('intval', $this->{$relation}->modelKeys());
            $data[$relation.'_count'] = $this->{$relation}->count();
            $data[$relation] = $this->{$relation}->map(static function (Model $record): array {
                $item = ['id' => $record->id, 'name' => $record->translatedName(), 'is_active' => $record->is_active];
                if ($record instanceof Season) {
                    $item = [...$item, ...$record->only(['slug', ...Season::PRESENTATION_FIELDS])];
                }
                if ($record instanceof Region) {
                    $item = [...$item, 'parent_id' => $record->parent_id, 'region_type' => $record->region_type,
                        'state' => $record->parent === null ? null : ['id' => $record->parent->id, 'name' => $record->parent->translatedName(), 'is_active' => $record->parent->is_active]];
                }

                return $item;
            })->all();
        }
        $rows = $this->nutrients->mapWithKeys(fn (FertilizerRecommendationNutrient $row): array => [$row->id => $this->nutrientRow($row)]);
        $data['nutrients'] = $rows->values()->all();
        $data['nutrient_groups'] = $this->nutrientGroups($rows->all());
        $data['nutrient_plan_summary'] = ['nutrients_count' => $this->nutrients->pluck('nutrient_code')->unique()->count(),
            'soil_statuses_count' => $this->nutrients->pluck('soil_status')->unique()->count(), 'records_count' => $this->nutrients->count()];
        $data['permissions'] = ['can_manage' => $request->user()?->can('manage-crops') ?? false,
            'can_activate' => $request->user()?->can('verify-fertilizer-recommendations') ?? false,
            'can_verify' => $request->user()?->can('verify-fertilizer-recommendations') ?? false];
        $data['created_at'] = $this->created_at?->toISOString();
        $data['updated_at'] = $this->updated_at?->toISOString();

        return $data;
    }

    /** @return array<string, mixed> one saved row, with its level name and light, and whether it is stale */
    private function nutrientRow(FertilizerRecommendationNutrient $row): array
    {
        $code = $row->soil_test_standard_code;
        // A saved code stays readable; one no standard has any more is shown as it is and marked retired.
        $standard = $code === null ? null : SoilTestClassifier::findByCode($code);
        $error = $code === null ? null : FertilizerRecommendationNutrient::standardError($row->nutrient_code, $row->soil_status, $code);
        $staleMessage = FertilizerRecommendationNutrient::staleMessage($row->nutrient_code, $row->soil_status, $code);

        return ['id' => $row->id, ...$row->only($row->getFillable()),
            'soil_test_standard_label' => $standard?->label() ?? $code,
            'soil_test_standard_available' => $code !== null && $error === null,
            'soil_test_standard_retired' => $code !== null && $standard === null,
            'current_soil_test_standard_code' => $row->soil_status === 'general' ? null : FertilizerRecommendationNutrient::standardFor($row->nutrient_code)['code'],
            'soil_test_standard_unavailable_reason' => $error[1] ?? null,
            'nutrient_label' => __('fertilizers.nutrient_codes.'.$row->nutrient_code),
            'soil_status_label' => FertilizerRecommendationNutrient::statusLabel($row->soil_status),
            'status_code' => $row->soil_status,
            'status_name' => FertilizerRecommendationNutrient::statusName($row->soil_status),
            'light' => $standard?->ranges->firstWhere('status_code', $row->soil_status)?->light(),
            'stale' => $staleMessage !== null,
            'stale_message' => $staleMessage,
            'unit_label' => __('fertilizer_recommendations.labels.'.$row->unit_code),
            'area_unit_label' => __('fertilizer_recommendations.labels.'.$row->area_unit_code),
            'created_at' => $row->created_at?->toISOString(), 'updated_at' => $row->updated_at?->toISOString(),
        ];
    }

    /**
     * The rows per nutrient for the edit form: the General row, the soil-test rows in the level
     * order of their standard (a level no longer in it last), and the linked standard's levels, so
     * the form shows a column for every level, filled or empty.
     *
     * @param  array<int, array<string, mixed>>  $rows  nutrientRow() by row id
     * @return list<array<string, mixed>>
     */
    private function nutrientGroups(array $rows): array
    {
        $byNutrient = collect($rows)->groupBy('nutrient_code');
        $codes = array_values(array_intersect(FertilizerRecommendationNutrient::doseCodes(), $byNutrient->keys()->all()));

        return array_map(function (string $nutrientCode) use ($byNutrient): array {
            $soilTest = FertilizerRecommendationNutrient::soilTestFor($nutrientCode);
            $levelOrder = static function (array $row): int {
                $position = SoilTestClassifier::findByCode((string) $row['soil_test_standard_code'])?->ranges->search(
                    fn (SoilTestStandardRange $range): bool => $range->status_code === $row['soil_status']);

                return is_int($position) ? $position : PHP_INT_MAX;
            };
            [$general, $soilTestRows] = $byNutrient->get($nutrientCode)->partition(fn (array $row): bool => $row['soil_status'] === 'general');

            return [
                'nutrient_code' => $nutrientCode,
                'nutrient_label' => __('fertilizers.nutrient_codes.'.$nutrientCode),
                'general' => $general->first(),
                'soil_test_rows' => $soilTestRows->sortBy([fn (array $first, array $second): int => $levelOrder($first) <=> $levelOrder($second),
                    fn (array $first, array $second): int => $first['id'] <=> $second['id']])->values()->all(),
                'levels' => $soilTest['levels'],
                'soil_test' => $soilTest,
            ];
        }, $codes);
    }
}
