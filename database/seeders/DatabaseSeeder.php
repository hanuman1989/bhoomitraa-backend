<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(SeasonSeeder::class);
        $this->call(ActivityCategorySeeder::class);
        $this->call(RegionSeeder::class);
        $this->call(CropCategorySeeder::class);
        $this->call(CropSeeder::class);
        $this->call(CropStageSeeder::class);
        $this->call(CropStageTimelineSeeder::class);
        $this->call(CropVarietySeeder::class);
        $this->call(SowingMethodSeeder::class);
        $this->call(CropFieldLayoutSeeder::class);
        $this->call(SoilAssessmentTypeSeeder::class);
        $this->call(SoilManagementSeeder::class);
        $this->call(FertilizerSeeder::class);
        $this->call(SoilTestStandardSeeder::class);
        $this->call(SoilTreatmentFertilizerSeeder::class);
    }
}
