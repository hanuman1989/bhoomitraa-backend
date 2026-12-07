<?php

namespace Database\Factories;

use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoilProblemRule> */
class SoilProblemRuleFactory extends Factory
{
    protected $model = SoilProblemRule::class;

    public function definition(): array
    {
        return [
            'soil_problem_id' => SoilProblem::factory()->withTranslations(),
            'input_type' => 'assessment',
            'conditions' => fn (): array => self::conditions('all', [['all', [SoilAssessmentType::factory()->withTitles()->create()->id]]]),
            'evidence_status' => 'suspected',
            'version' => 1,
            'verification_status' => 'pending',
            'is_active' => false,
        ];
    }

    /**
     * Build the stored conditions from [match, option ids] pairs.
     *
     * @param  list<array{0: string, 1: list<int>}>  $groups
     * @return array<string, mixed>
     */
    public static function conditions(string $match, array $groups): array
    {
        return ['match' => $match, 'groups' => array_map(fn (array $group): array => [
            'match' => $group[0],
            'conditions' => array_map(fn (int $id): array => ['source' => 'assessment', 'soil_assessment_type_id' => $id], $group[1]),
        ], $groups)];
    }

    /** @param  list<array{0: string, 1: list<int>}>  $groups */
    public function using(string $match, array $groups): static
    {
        return $this->state(fn (): array => ['conditions' => self::conditions($match, $groups)]);
    }

    public function verified(): static
    {
        return $this->state(fn (): array => ['verification_status' => 'verified']);
    }

    public function active(): static
    {
        return $this->verified()->state(fn (): array => ['is_active' => true]);
    }
}
