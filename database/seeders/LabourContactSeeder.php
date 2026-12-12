<?php

namespace Database\Seeders;

use App\Models\LabourContact;
use Illuminate\Database\Seeder;

class LabourContactSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        LabourContact::factory()->count(5)->create();
    }
}
