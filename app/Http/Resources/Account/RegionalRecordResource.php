<?php

namespace App\Http\Resources\Account;

use App\Models\CropYieldBenchmark;
use App\Models\FertilizerRecommendation;
use App\Models\Region;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RegionalRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $fields = match (true) {
            $this->resource instanceof FertilizerRecommendation => ['crop_id', 'variety_scope', 'season_scope',
                'irrigation_condition', 'is_verified', 'is_active'],
            $this->resource instanceof CropYieldBenchmark => ['crop_id', 'crop_variety_id', 'season_id', 'yield_min_kg_ha',
                'yield_avg_kg_ha', 'yield_max_kg_ha', 'benchmark_type', 'reference_year', 'notes'],
            default => ['fertilizer_id', 'seller_name', 'price_type', 'package_quantity', 'package_unit_code', 'package_price', 'currency_code'],
        };
        $data = ['id' => $this->id, ...$this->resource->only($fields), 'region_scope' => $this->region_scope,
            'regions' => RegionResource::collection($this->regions),
            ...Region::agriculturalMatch($this->resource, $this->matching_region_ids ?? []),
            'availability_status' => 'available',
            'source' => $this->resource instanceof FertilizerRecommendation || $this->knowledgeSource === null ? null : ['id' => $this->knowledgeSource->id,
                'title' => $this->knowledgeSource->translatedTitle(), 'publisher' => $this->knowledgeSource->publisher,
                'source_url' => $this->knowledgeSource->source_url, 'reference_identifier' => $this->knowledgeSource->reference_identifier]];
        if ($this->resource instanceof FertilizerRecommendation) {
            $data['has_general'] = (bool) $this->has_general;
            $data['has_soil_test_based'] = (bool) $this->has_soil_test_based;
            $data['availability_status'] = $data['has_general'] ? 'available' : 'unavailable';
            $data['guidance_warning'] = __('fertilizer_recommendations.general_usage_warning');
            $data['availability_message'] = $data['has_general'] ? null : __('fertilizer_recommendations.general_guidance_unavailable');
            $data['crop_variety_ids'] = $this->varieties->modelKeys();
            $data['season_ids'] = $this->seasons->modelKeys();
            $data['nutrients'] = $this->nutrients->map->only(['nutrient_code', 'soil_status', 'soil_test_standard_code', 'recommended_quantity', 'unit_code', 'area_unit_code']);
        }
        if (array_key_exists('effective_from', $this->resource->getAttributes())) {
            $data['effective_from'] = $this->effective_from?->toDateString();
            $data['effective_to'] = $this->effective_to?->toDateString();
            $data['last_verified_at'] = $this->last_verified_at?->toISOString();
        }

        return $data;
    }
}
