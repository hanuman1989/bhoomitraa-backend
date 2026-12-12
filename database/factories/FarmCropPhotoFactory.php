<?php

namespace Database\Factories;

use App\Models\FarmCropCycle;
use Illuminate\Database\Eloquent\Factories\Factory;

class FarmCropPhotoFactory extends Factory
{
    public function definition(): array
    {
        return ['farm_crop_cycle_id' => FarmCropCycle::factory(), 'activity_id' => null, 'image' => 'farm-crop-photos/'.fake()->uuid().'.jpg', 'photo_date' => today()->toDateString(), 'notes' => null];
    }
}
