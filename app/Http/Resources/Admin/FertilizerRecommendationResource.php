<?php

namespace App\Http\Resources\Admin;

use App\Models\FertilizerRecommendationNutrient;
use App\Models\Region;
use App\Models\Season;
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
        $recommendation = $this->resource;
        $data['nutrients'] = $this->nutrients->map(static function (FertilizerRecommendationNutrient $row) use ($recommendation, $data): array {
            $code = $row->soil_test_standard_code;
            // A saved code stays readable: the current standard, else the retired one it named.
            $standard = $code === null ? null : SoilTestClassifier::standard($code);
            $retired = $code === null || $standard !== null ? null : SoilTestClassifier::retiredStandard($code);
            $error = $code === null ? null : FertilizerRecommendationNutrient::standardError($row->nutrient_code, $row->soil_status, $code, $recommendation, $data);

            return ['id' => $row->id, ...$row->only($row->getFillable()),
                'soil_test_standard_label' => self::standardLabel($code, $standard ?? $retired, $standard !== null ? $code : ($retired['parameter_code'] ?? null)),
                'soil_test_standard_available' => $code !== null && $error === null,
                'soil_test_standard_retired' => $retired !== null,
                'current_soil_test_standard_code' => $row->soil_status === 'general' ? null : FertilizerRecommendationNutrient::standardFor($row->nutrient_code)['code'],
                'soil_test_standard_unavailable_reason' => $error[1] ?? null,
                'nutrient_label' => __('fertilizers.nutrient_codes.'.$row->nutrient_code),
                'soil_status_label' => __('fertilizer_recommendations.labels.'.$row->soil_status),
                'unit_label' => __('fertilizer_recommendations.labels.'.$row->unit_code),
                'area_unit_label' => __('fertilizer_recommendations.labels.'.$row->area_unit_code),
                'created_at' => $row->created_at?->toISOString(), 'updated_at' => $row->updated_at?->toISOString(),
            ];
        })->all();
        $data['nutrient_plan_summary'] = ['nutrients_count' => $this->nutrients->pluck('nutrient_code')->unique()->count(),
            'soil_statuses_count' => $this->nutrients->pluck('soil_status')->unique()->count(), 'records_count' => $this->nutrients->count()];
        $data['permissions'] = ['can_manage' => $request->user()?->can('manage-crops') ?? false,
            'can_activate' => $request->user()?->can('verify-fertilizer-recommendations') ?? false,
            'can_verify' => $request->user()?->can('verify-fertilizer-recommendations') ?? false];
        $data['created_at'] = $this->created_at?->toISOString();
        $data['updated_at'] = $this->updated_at?->toISOString();

        return $data;
    }

    /**
     * "Nitrogen (N) — 2011 Manual", or the standard's own label; the bare code when it is unknown.
     *
     * @param  array<string, mixed>|null  $standard  the current or retired definition
     */
    private static function standardLabel(?string $code, ?array $standard, ?string $parameterCode): ?string
    {
        if ($standard === null || $parameterCode === null) {
            return $code;
        }

        return $standard['labels'][app()->getLocale()] ?? $standard['labels']['en'] ?? __('fertilizer_recommendations.standard_label', [
            'parameter' => __('soil_test.parameters.'.$parameterCode.'.label'),
            'reference' => __('fertilizer_recommendations.references.'.$standard['source']),
        ]);
    }
}
