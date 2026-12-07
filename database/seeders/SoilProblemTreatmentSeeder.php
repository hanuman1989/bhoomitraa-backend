<?php

namespace Database\Seeders;

use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use UnexpectedValueException;

class SoilProblemTreatmentSeeder extends SoilDataSeeder
{
    public function run(): void
    {
        $records = $this->records();

        DB::transaction(function () use ($records): void {
            $problems = SoilProblem::query()->whereIn('slug', array_column($records, 'soil_problem_slug'))->pluck('id', 'slug');
            $treatments = SoilTreatment::query()->whereIn('slug', array_column($records, 'soil_treatment_slug'))->pluck('id', 'slug');
            $errors = [];
            foreach ($records as $record) {
                $context = 'soil_problem_treatment_mappings.json ['.$record['soil_problem_slug'].' => '.$record['soil_treatment_slug'].']';
                if (! isset($problems[$record['soil_problem_slug']])) {
                    $errors[] = $context.' soil_problem_slug: unresolved soil problem reference.';
                }
                if (! isset($treatments[$record['soil_treatment_slug']])) {
                    $errors[] = $context.' soil_treatment_slug: unresolved soil treatment reference.';
                }
            }
            if ($errors !== []) {
                throw new UnexpectedValueException(implode(PHP_EOL, $errors));
            }

            $created = 0;
            $unchanged = 0;
            $conflicts = [];
            foreach ($records as $record) {
                $identity = [
                    'soil_problem_id' => $problems[$record['soil_problem_slug']],
                    'soil_treatment_id' => $treatments[$record['soil_treatment_slug']],
                ];
                $values = [
                    'recommendation_type' => $record['recommendation_type'],
                    'allowed_evidence' => $record['allowed_evidence'],
                    'applicability_conditions' => $record['applicability_conditions'],
                    'sort_order' => $record['sort_order'],
                    'verification_status' => $record['verification_status'],
                    'is_active' => $record['is_active'],
                ];
                $mapping = SoilProblemTreatment::query()->where($identity)->first();
                if ($mapping === null) {
                    $mapping = new SoilProblemTreatment;
                    $mapping->forceFill([...$identity, ...$values])->save();
                    $created++;

                    continue;
                }

                $unchanged++;
                $comparison = clone $mapping;
                $comparison->forceFill($values);
                foreach (array_keys($comparison->getDirty()) as $field) {
                    $conflicts[] = 'soil_problem_treatment_mappings.json ['.$record['soil_problem_slug'].' => '.$record['soil_treatment_slug'].'] '
                        .$field.': differs from JSON; existing value preserved for administrator review.';
                }
            }

            DB::afterCommit(function () use ($created, $unchanged, $conflicts): void {
                $this->command?->info('Problem-treatment relationships: '.$created.' created, 0 updated, '.$unchanged.' unchanged.');
                foreach ($conflicts as $conflict) {
                    $this->command?->warn($conflict);
                }
            });
        });
    }

    /** @return list<array<string, mixed>> */
    public function records(): array
    {
        return $this->readRecords('soil_problem_treatment_mappings.json', [
            'soil_problem_slug' => $this->slugRules(),
            'soil_treatment_slug' => $this->slugRules(),
            'recommendation_type' => ['required', 'string', 'max:20', Rule::in(SoilProblemTreatment::RECOMMENDATION_TYPES)],
            'allowed_evidence' => ['required', 'array', 'list', 'min:1', 'max:'.count(SoilProblemTreatment::EVIDENCE)],
            'allowed_evidence.*' => ['required', 'string', Rule::in(SoilProblemTreatment::EVIDENCE)],
            'applicability_conditions' => ['present', 'nullable', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null) {
                    $fail('Non-null applicability conditions are not currently supported by the application.');
                }
            }],
            'sort_order' => ['required', 'integer:strict', 'between:0,65535'],
            'verification_status' => $this->verificationRules(),
            'is_active' => $this->booleanRules(),
        ]);
    }
}
