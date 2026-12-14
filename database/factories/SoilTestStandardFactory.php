<?php

namespace Database\Factories;

use App\Models\SoilTestStandard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An All India nitrogen standard, unverified and inactive. Test data only; not an agricultural standard.
 *
 * @extends Factory<SoilTestStandard>
 */
class SoilTestStandardFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => 'nitrogen_'.fake()->unique()->lexify('????????'),
            'parameter_code' => 'nitrogen',
            'unit_code' => 'kg_ha',
            'reporting_basis' => 'available_n',
            'test_method' => 'alkaline_permanganate',
            'region_scope' => 'all',
            'knowledge_source_id' => null,
            'review_notes' => null,
            'is_verified' => false,
            'is_active' => false,
        ];
    }

    public function approved(): static
    {
        return $this->state(['is_verified' => true, 'is_active' => true]);
    }

    /** Low below 10, medium from 10 to below 20, high from 20 (kg/ha). */
    public function withRanges(): static
    {
        return $this->afterCreating(function (SoilTestStandard $standard): void {
            $standard->ranges()->createMany([
                ['status_code' => 'low', 'min_value' => 0, 'min_operator' => '>=', 'max_value' => 10, 'max_operator' => '<', 'sort_order' => 0],
                ['status_code' => 'medium', 'min_value' => 10, 'min_operator' => '>=', 'max_value' => 20, 'max_operator' => '<', 'sort_order' => 1],
                ['status_code' => 'high', 'min_value' => 20, 'min_operator' => '>=', 'max_value' => null, 'max_operator' => null, 'sort_order' => 2],
            ]);
        });
    }
}
