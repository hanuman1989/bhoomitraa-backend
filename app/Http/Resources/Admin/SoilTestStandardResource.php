<?php

namespace App\Http\Resources\Admin;

use App\Models\Region;
use App\Models\SoilTestStandard;
use App\Models\SoilTestStandardRange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A soil test standard for the admin screens. Write responses also carry `warnings` (gaps, a
 * nutrient other than the parameter's own, an active standard for the same scope, levels removed
 * that recommendations use), and update, unverify and deactivate carry `impact`.
 *
 * @mixin SoilTestStandard
 */
class SoilTestStandardResource extends JsonResource
{
    /** @var list<string>|null */
    private ?array $warnings = null;

    /** @param list<string> $warnings */
    public function withWarnings(array $warnings): static
    {
        $this->warnings = $warnings;

        return $this;
    }

    /** @var array<string, mixed>|null */
    private ?array $impact = null;

    /** @param array<string, mixed> $impact SoilTestStandardService::impact() */
    public function withImpact(array $impact): static
    {
        $this->impact = $impact;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'parameter_code' => $this->parameter_code,
            'parameter_label' => __('soil_test.parameters.'.$this->parameter_code.'.label'),
            'unit_code' => $this->unit_code,
            'unit_label' => __('soil_test.units.'.$this->unit_code),
            'reporting_basis' => $this->reporting_basis,
            'reporting_basis_label' => __('soil_test.basis.'.$this->reporting_basis),
            'test_method' => $this->test_method,
            'test_method_label' => $this->test_method === null ? null : config('soil_test.methods.'.$this->test_method.'.label'),
            'region_scope' => $this->region_scope,
            'regions' => $this->regions->map(fn (Region $region): array => ['id' => $region->id, 'name' => $region->translatedName()])->values()->all(),
            'nutrient_codes' => $this->nutrientCodes(),
            'ranges' => $this->ranges->map(fn (SoilTestStandardRange $range): array => [
                'id' => $range->id,
                'status_code' => $range->status_code,
                'status_name' => $range->statusName(),
                'range_label' => $range->rangeLabel(),
                'min_value' => SoilTestStandardRange::number($range->min_value),
                'min_operator' => $range->min_operator,
                'max_value' => SoilTestStandardRange::number($range->max_value),
                'max_operator' => $range->max_operator,
                'light_override' => $range->light_override,
                'light' => $range->light(),
                'sort_order' => $range->sort_order,
            ])->values()->all(),
            'knowledge_source' => $this->knowledgeSource === null ? null : ['id' => $this->knowledgeSource->id, 'title' => $this->knowledgeSource->title],
            'review_notes' => $this->review_notes,
            'is_verified' => $this->is_verified,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'warnings' => $this->when($this->warnings !== null, $this->warnings),
            'impact' => $this->when($this->impact !== null, $this->impact),
        ];
    }
}
