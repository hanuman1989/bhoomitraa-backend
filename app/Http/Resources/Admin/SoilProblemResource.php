<?php

namespace App\Http\Resources\Admin;

use App\Models\SoilProblem;
use App\Services\SoilProblemManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SoilProblemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $detail = ! $request->routeIs('admin.soil-problems.index');
        $translation = $this->resource->translation();
        $fields = $detail ? SoilProblem::TRANSLATABLE : ['name'];
        $data = [
            'id' => $this->id, 'slug' => $this->slug, 'name' => $translation?->name,
            'name_en' => $this->translations->firstWhere('locale', 'en')?->name,
            'name_hi' => $this->translations->firstWhere('locale', 'hi')?->name,
            'image' => $this->image, 'image_url' => app(SoilProblemManager::class)->imageUrl($this->image),
            'problem_type' => $this->problem_type, 'problem_type_label' => __('soil_problems.problem_types.'.$this->problem_type),
            'default_priority' => $this->default_priority, 'default_priority_label' => __('soil_problems.priorities.'.$this->default_priority),
            'verification_status' => $this->verification_status,
            'verification_status_label' => __('soil_problems.verification_statuses.'.$this->verification_status),
            'is_active' => $this->is_active, 'is_active_label' => __('soil_problems.active_statuses.'.(int) $this->is_active),
            'sort_order' => $this->sort_order,
            'translations' => (object) $this->translations->mapWithKeys(fn ($row): array => [$row->locale => $row->only($fields)])->all(),
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString(),
        ];
        if ($detail) {
            foreach (array_diff(SoilProblem::TRANSLATABLE, ['name']) as $field) {
                $data[$field] = $translation?->$field;
            }
        }

        return $data;
    }
}
