<?php

namespace Database\Factories;

use App\Models\SoilTestStandard;
use App\Models\SoilTestStandardRange;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SoilTestStandardRange> */
class SoilTestStandardRangeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'soil_test_standard_id' => SoilTestStandard::factory(),
            'status_code' => 'low',
            'min_value' => 0,
            'min_operator' => '>=',
            'max_value' => 10,
            'max_operator' => '<',
            'light_override' => null,
            'sort_order' => 0,
        ];
    }
}
