<?php

namespace Database\Factories;

use App\Models\FarmCropCycle;
use App\Models\FarmCropExpense;
use Illuminate\Database\Eloquent\Factories\Factory;

class FarmCropLabourFactory extends Factory
{
    public function definition(): array
    {
        return ['farm_crop_cycle_id' => FarmCropCycle::factory(), 'activity_id' => null, 'labour_contact_id' => null, 'farm_crop_expense_id' => fn (array $attributes): int => FarmCropExpense::query()->create(['farm_crop_cycle_id' => $attributes['farm_crop_cycle_id'], 'expense_category' => 'labour', 'amount' => '100.00', 'expense_date' => today()->toDateString()])->id, 'work_date' => today()->toDateString(), 'notes' => null];
    }
}
