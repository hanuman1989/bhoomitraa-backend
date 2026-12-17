<?php

namespace App\Http\Resources\Admin;

use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the admin list: applicability and coverage as short texts.
 *
 * @mixin FertilizerRecommendation
 */
class FertilizerRecommendationListResource extends JsonResource
{
    private const MAX_NAMES = 3;

    /** @param array<string, array<string, mixed>> $soilTests from FertilizerRecommendationService::soilTests() */
    public function __construct(FertilizerRecommendation $recommendation, private array $soilTests)
    {
        parent::__construct($recommendation);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $nutrientCount = $this->nutrients->unique('nutrient_code')->count();

        return [
            'id' => $this->id,
            'crop' => ['id' => $this->crop->id, 'name' => $this->crop->translatedName()],
            'applicability' => [
                'varieties' => $this->summary($this->variety_scope, 'varieties'),
                'seasons' => $this->summary($this->season_scope, 'seasons'),
                'regions' => $this->summary($this->region_scope, 'regions'),
                'irrigation' => $this->irrigation_condition === null ? __('fertilizer_recommendations.applicability.irrigation')
                    : __('fertilizer_recommendations.irrigation_conditions.'.$this->irrigation_condition),
            ],
            'nutrient_count' => $nutrientCount,
            'coverage' => $this->coverage($nutrientCount),
            'is_verified' => $this->is_verified,
            'is_active' => $this->is_active,
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /** "All seasons", "Rabi, Kharif" or "Punjab, Haryana, Bihar +4 more". */
    private function summary(string $scope, string $relation): string
    {
        if ($scope === 'all') {
            return __('fertilizer_recommendations.applicability.'.$relation);
        }
        $names = $this->{$relation}->map->translatedName();
        $shown = $names->take(self::MAX_NAMES)->implode(', ');
        $hidden = $names->count() - self::MAX_NAMES;

        return $hidden > 0 ? __('fertilizer_recommendations.applicability.more', ['names' => $shown, 'count' => $hidden]) : $shown;
    }

    /** @return array{label: string, with_levels: int, general_only: int} */
    private function coverage(int $nutrientCount): array
    {
        $withLevels = $this->nutrients->filter(fn (FertilizerRecommendationNutrient $row): bool => $row->soil_status !== FertilizerRecommendationNutrient::GENERAL
            && ! $row->isStale($this->soilTests[$row->nutrient_code]))->unique('nutrient_code')->count();
        $counts = ['with_levels' => $withLevels, 'general_only' => $nutrientCount - $withLevels];

        return ['label' => $withLevels === 0 ? __('fertilizer_recommendations.coverage.general_only') : __('fertilizer_recommendations.coverage.summary', $counts), ...$counts];
    }
}
