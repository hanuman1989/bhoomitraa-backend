<?php

namespace Database\Seeders;

use App\Models\SoilTreatment;
use Illuminate\Validation\Rule;

class SoilTreatmentSeeder extends SoilDataSeeder
{
    public function run(): void
    {
        $this->seedCatalog(SoilTreatment::class, $this->records(), 'soil_treatment_translations', 'soil_treatments.json', 'soil treatment');
    }

    /** @return list<array<string, mixed>> */
    public function records(): array
    {
        return $this->readRecords('soil_treatments.json', [
            'slug' => $this->slugRules(),
            'treatment_type' => ['required', 'string', 'max:30', Rule::in(SoilTreatment::TYPES)],
            'application_timing' => ['required', 'string', 'max:30', Rule::in(SoilTreatment::TIMINGS)],
            'application_days' => ['present', 'nullable', 'integer:strict', 'between:1,65535'],
            'requires_soil_test' => $this->booleanRules(),
            'requires_expert_review' => $this->booleanRules(),
            'sort_order' => ['required', 'integer:strict', 'between:0,65535'],
            'verification_status' => $this->verificationRules(),
            'is_active' => $this->booleanRules(),
            'requested_is_active' => $this->booleanRules(),
            'setup_status' => ['required', 'string', 'max:20', Rule::in(SoilTreatment::SETUP_STATUSES)],
            'completed_step' => ['required', 'integer:strict', 'between:1,5'],
            ...$this->translationRules('soil_treatment_translations', SoilTreatment::TRANSLATABLE, config('soil_treatments.text_max_length')),
        ]);
    }
}
