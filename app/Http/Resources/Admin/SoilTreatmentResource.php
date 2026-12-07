<?php

namespace App\Http\Resources\Admin;

use App\Models\Fertilizer;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use App\Models\SoilTreatmentImage;
use App\Services\SoilTreatmentManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class SoilTreatmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $detail = ! $request->routeIs('admin.soil-treatments.index');
        $translation = $this->resource->translation();
        $primary = $detail ? $this->images->first() : $this->primaryImage;
        $data = [
            'id' => $this->id, 'slug' => $this->slug, 'name' => $translation?->name ?? $this->slug,
            'name_en' => $this->translations->firstWhere('locale', 'en')?->name,
            'name_hi' => $this->translations->firstWhere('locale', 'hi')?->name,
            'primary_image_url' => $primary === null ? null : Storage::disk(config('soil_treatments.images.disk'))->url($primary->image),
            'treatment_type' => $this->treatment_type, 'treatment_type_label' => __('soil_treatments.types.'.$this->treatment_type),
            'application_timing' => $this->application_timing, 'application_timing_label' => __('soil_treatments.timings.'.$this->application_timing),
            'application_days' => $this->application_days,
            'formatted_timing_label' => in_array($this->application_timing, SoilTreatment::RELATIVE_TIMINGS, true)
                ? trans_choice('soil_treatments.relative.'.$this->application_timing, $this->application_days, ['days' => $this->application_days])
                : __('soil_treatments.timings.'.$this->application_timing),
            'requires_soil_test' => $this->requires_soil_test, 'requires_expert_review' => $this->requires_expert_review,
            'verification_status' => $this->verification_status, 'verification_status_label' => __('soil_treatments.verification.'.$this->verification_status),
            'is_active' => $this->is_active, 'is_active_label' => __('soil_treatments.active.'.(int) $this->is_active),
            'requested_is_active' => $this->requested_is_active, 'setup_status' => $this->setup_status,
            'setup_status_label' => __('soil_treatments.setup.'.$this->setup_status), 'completed_step' => $this->completed_step,
            'next_step' => $this->resource->nextStep(), 'sort_order' => $this->sort_order,
            'expected_updated_at' => $this->updated_at->toISOString(), 'created_at' => $this->created_at->toISOString(), 'updated_at' => $this->updated_at->toISOString(),
        ];
        if (! $detail) {
            return $data;
        }
        $manager = app(SoilTreatmentManager::class);
        $eligible = $manager->eligibleFertilizerIds($this->resource);
        $issues = $manager->completionErrors($this->resource, $this->requested_is_active, $eligible);
        $data['validation_issues'] = (object) $issues;
        $data['can_finalize'] = $issues === [];
        $data['translations'] = (object) $this->translations->mapWithKeys(fn ($row): array => [$row->locale => $row->only(SoilTreatment::TRANSLATABLE)])->all();
        $data['images'] = $this->images->map(fn (SoilTreatmentImage $image): array => [
            'id' => $image->id, 'image_url' => Storage::disk(config('soil_treatments.images.disk'))->url($image->image),
            'sort_order' => $image->sort_order, 'is_primary' => $primary?->id === $image->id,
        ])->all();
        $data['image_count'] = $this->images->count();
        $data['primary_image'] = $data['images'][0] ?? null;
        $data['problem_mappings'] = $this->problemTreatments->map(function (SoilProblemTreatment $mapping): array {
            $problem = $mapping->soilProblem;
            $available = $problem !== null && $problem->is_active && $problem->verification_status === 'verified';

            return [
                'id' => $mapping->id, 'soil_problem_id' => $mapping->soil_problem_id,
                'soil_problem' => $problem === null ? null : [
                    'id' => $problem->id, 'name' => $problem->translation()?->name,
                    'name_en' => $problem->translations->firstWhere('locale', 'en')?->name,
                    'name_hi' => $problem->translations->firstWhere('locale', 'hi')?->name,
                    'image_url' => $problem->image === null ? null : Storage::disk(config('soil_problems.images.disk'))->url($problem->image),
                    'problem_type' => $problem->problem_type, 'verification_status' => $problem->verification_status,
                    'is_active' => $problem->is_active, 'is_eligible' => $available,
                ],
                'recommendation_type' => $mapping->recommendation_type, 'recommendation_type_label' => __('soil_treatments.recommendation.'.$mapping->recommendation_type),
                'allowed_evidence' => $mapping->allowed_evidence,
                'allowed_evidence_labels' => array_map(fn (string $value): string => __('soil_treatments.evidence.'.$value), $mapping->allowed_evidence ?? []),
                'applicability_conditions' => $mapping->applicability_conditions, 'applicability_label' => null,
                'sort_order' => $mapping->sort_order, 'verification_status' => $mapping->verification_status,
                'verification_status_label' => __('soil_treatments.verification.'.$mapping->verification_status),
                'is_active' => $mapping->is_active,
                'publication_eligible' => $available && $mapping->is_active && $mapping->verification_status === 'verified' && $this->resource->isPublished(),
            ];
        })->all();
        $data['fertilizers'] = $this->fertilizers->map(fn (Fertilizer $fertilizer): SoilTreatmentFertilizerResource => (new SoilTreatmentFertilizerResource($fertilizer))->eligibility(in_array($fertilizer->id, $eligible, true)))->all();

        return $data;
    }
}
