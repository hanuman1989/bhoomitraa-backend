<?php

namespace Database\Seeders\stagesAndActivities;

use Illuminate\Database\Seeder;

class StagesAndActivitiesSeeder extends Seeder
{
    /**
     * Seed the stages and activities of every crop.
     */
    public function run(): void
    {
        $this->call(ActivityCategorySeeder::class);
        $this->call(WheatStageSeeder::class);
        $this->call(MustardStageSeeder::class);
    }
}
