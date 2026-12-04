<?php

namespace Database\Factories;

use App\Models\SoilAssessmentType;
use Illuminate\Database\Eloquent\Factories\Factory;

class SoilAssessmentTypeFactory extends Factory
{
    protected $model = SoilAssessmentType::class;

    public function definition(): array
    {
        return ['assessment_type' => 'soil_texture', 'slug' => fake()->unique()->slug(2),
            'image' => null, 'sort_order' => 0, 'status' => true];
    }

    public function withTitles(string $english = 'Example option', string $hindi = 'उदाहरण'): static
    {
        return $this->afterCreating(function (SoilAssessmentType $option) use ($english, $hindi): void {
            foreach (['en' => $english, 'hi' => $hindi] as $locale => $title) {
                $option->translations()->create(['locale' => $locale, 'title' => $title]);
            }
        });
    }
}
