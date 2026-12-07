<?php

namespace Database\Factories;

use App\Models\SoilTreatment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoilTreatment> */
class SoilTreatmentFactory extends Factory
{
    protected $model = SoilTreatment::class;

    public function definition(): array
    {
        return ['slug' => fake()->unique()->slug(2), 'treatment_type' => 'organic', 'application_timing' => 'condition_based',
            'setup_status' => 'draft', 'completed_step' => 1, 'verification_status' => 'pending', 'is_active' => false, 'requested_is_active' => false];
    }

    public function authored(): static
    {
        return $this->state(['completed_step' => 4])->afterCreating(function (SoilTreatment $treatment): void {
            foreach (['en' => 'Example treatment', 'hi' => 'उदाहरण उपचार'] as $locale => $name) {
                $treatment->translations()->create(['locale' => $locale, 'name' => $name, 'description' => $name.' description']);
            }
        });
    }

    public function completed(): static
    {
        return $this->authored()->state(['setup_status' => 'completed', 'completed_step' => 5]);
    }

    public function published(): static
    {
        return $this->completed()->state(['verification_status' => 'verified', 'is_active' => true, 'requested_is_active' => true]);
    }
}
