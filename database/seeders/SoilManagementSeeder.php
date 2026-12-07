<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SoilManagementSeeder extends Seeder
{
    public function run(): void
    {
        (new SoilProblemSeeder)->records();
        (new SoilTreatmentSeeder)->records();
        (new SoilProblemTreatmentSeeder)->records();

        DB::transaction(function (): void {
            $this->callSilent([
                SoilProblemSeeder::class,
                SoilTreatmentSeeder::class,
                SoilProblemTreatmentSeeder::class,
            ]);
        });
    }
}
