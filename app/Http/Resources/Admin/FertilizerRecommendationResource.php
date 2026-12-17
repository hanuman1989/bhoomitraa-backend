<?php

namespace App\Http\Resources\Admin;

use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Models\SoilTestStandardRange;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * A fertilizer recommendation for the admin view and edit screens. The activate response also
 * carries `warnings` (active recommendations that overlap).
 *
 * @mixin FertilizerRecommendation
 */
class FertilizerRecommendationResource extends JsonResource
{
    /**
     * @param  array<string, array<string, mixed>>  $soilTests  from FertilizerRecommendationService::soilTests()
     * @param  list<string>|null  $warnings
     */
    public function __construct(FertilizerRecommendation $recommendation, private array $soilTests, private ?array $warnings = null)
    {
        parent::__construct($recommendation);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $rows = $this->nutrients->groupBy('nutrient_code');

        return [
            'id' => $this->id,
            'crop' => ['id' => $this->crop->id, 'name' => $this->crop->translatedName()],
            'variety_scope' => $this->variety_scope,
            'varieties' => $this->names($this->varieties),
            'season_scope' => $this->season_scope,
            'seasons' => $this->names($this->seasons),
            'region_scope' => $this->region_scope,
            'regions' => $this->names($this->regions),
            'irrigation_condition' => $this->irrigation_condition === null ? null : ['code' => $this->irrigation_condition,
                'label' => __('fertilizer_recommendations.irrigation_conditions.'.$this->irrigation_condition)],
            'knowledge_source' => $this->knowledgeSource === null ? null : ['id' => $this->knowledgeSource->id, 'title' => $this->knowledgeSource->title],
            'nutrients' => collect(FertilizerNutrient::doseCodes())->filter(fn (string $code): bool => $rows->has($code))
                ->map(fn (string $code): array => $this->nutrient($code, $rows->get($code)))->values()->all(),
            'is_verified' => $this->is_verified,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'warnings' => $this->when($this->warnings !== null, $this->warnings),
        ];
    }

    /**
     * @param  Collection<int, FertilizerRecommendationNutrient>  $rows
     * @return array<string, mixed>
     */
    private function nutrient(string $code, Collection $rows): array
    {
        $soilTest = $this->soilTests[$code];
        $general = $rows->firstWhere('soil_status', FertilizerRecommendationNutrient::GENERAL);
        $saved = $rows->where('soil_status', '!=', FertilizerRecommendationNutrient::GENERAL);
        $current = $saved->reject(fn (FertilizerRecommendationNutrient $row): bool => $row->isStale($soilTest))->keyBy('soil_status');
        $coverage = $current->isEmpty() ? null : ['filled' => $current->count(), 'total' => count($soilTest['levels'])];

        return [
            'nutrient_code' => $code,
            'label' => __('fertilizers.nutrient_codes.'.$code),
            'unit_code' => $rows->first()->unit_code,
            'unit_label' => __('fertilizer_recommendations.units.'.$rows->first()->unit_code),
            'area_unit_code' => $rows->first()->area_unit_code,
            'area_unit_label' => __('fertilizer_recommendations.area_units.'.$rows->first()->area_unit_code),
            'general_quantity' => SoilTestStandardRange::number($general?->recommended_quantity),
            'soil_test' => Arr::except($soilTest, 'levels'),
            'levels' => array_map(fn (array $level): array => [...$level,
                'quantity' => SoilTestStandardRange::number($current->get($level['status_code'])?->recommended_quantity)], $soilTest['levels']),
            'saved_levels' => $saved->map(fn (FertilizerRecommendationNutrient $row): array => [
                'status_code' => $row->soil_status,
                'label' => __('soil_test.statuses.'.$row->soil_status),
                'quantity' => SoilTestStandardRange::number($row->recommended_quantity),
                'standard_code' => $row->soil_test_standard_code,
                'stale' => $row->isStale($soilTest),
            ])->values()->all(),
            'coverage' => [
                'label' => $coverage === null ? __('fertilizer_recommendations.coverage.general_only') : __('fertilizer_recommendations.coverage.general_plus', $coverage),
                'general_plus' => $coverage,
            ],
        ];
    }

    /**
     * @param  Collection<int, Model>  $records
     * @return list<array{id: int, name: ?string}>
     */
    private function names(Collection $records): array
    {
        return $records->map(fn (Model $record): array => ['id' => $record->id, 'name' => $record->translatedName()])->values()->all();
    }
}
