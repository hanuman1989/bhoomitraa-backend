<?php

namespace Database\Seeders;

use App\Models\FarmCropLabour;
use Illuminate\Database\Seeder;

class FarmCropLabourSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        FarmCropLabour::factory()->count(5)->create();
    }
}
