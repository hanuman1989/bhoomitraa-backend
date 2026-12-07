<?php

namespace Database\Seeders;

use App\Models\SoilProblem;
use Illuminate\Validation\Rule;

class SoilProblemSeeder extends SoilDataSeeder
{
    public function run(): void
    {
        $this->seedCatalog(SoilProblem::class, $this->records(), 'soil_problem_translations', 'soil_problems.json', 'soil problem');
    }

    /** @return list<array<string, mixed>> */
    public function records(): array
    {
        return $this->readRecords('soil_problems.json', [
            'slug' => $this->slugRules(),
            'problem_type' => ['required', 'string', 'max:30', Rule::in(SoilProblem::TYPES)],
            'image' => ['present', 'nullable', 'string', 'max:500'],
            'default_priority' => ['required', 'string', 'max:20', Rule::in(SoilProblem::PRIORITIES)],
            'sort_order' => ['required', 'integer:strict', 'between:0,65535'],
            'verification_status' => $this->verificationRules(),
            'is_active' => $this->booleanRules(),
            ...$this->translationRules('soil_problem_translations', SoilProblem::TRANSLATABLE, config('soil_problems.text_max_length')),
        ]);
    }
}
