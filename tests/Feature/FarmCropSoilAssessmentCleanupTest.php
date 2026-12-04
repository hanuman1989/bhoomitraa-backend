<?php

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(LazilyRefreshDatabase::class);

function obsoleteCropSoilMigration(): Migration
{
    return require database_path('migrations/2026_12_04_043211_drop_obsolete_farm_crop_soil_assessments_table.php');
}

test('fresh installs omit the old crop wizard soil table and keep normalized assessments', function () {
    FarmerSoilAssessment::query()->count();

    expect(Schema::hasTable('farm_crop_soil_assessments'))->toBeFalse();
    obsoleteCropSoilMigration()->up();
    expect(Schema::hasTable('farmer_soil_assessments'))->toBeTrue();
    expect(Schema::hasTable('farmer_soil_assessment_results'))->toBeTrue();
});

test('removing the empty old crop soil table preserves current observations', function () {
    $assessment = FarmerSoilAssessment::factory()->completed()->create();
    $result = $assessment->results()->create(['assessment_type' => 'soil_moisture', 'other_type' => 'unknown']);
    $migration = obsoleteCropSoilMigration();
    $migration->down();
    expect(Schema::hasTable('farm_crop_soil_assessments'))->toBeTrue();
    $migration->down();

    $migration->up();

    expect(Schema::hasTable('farm_crop_soil_assessments'))->toBeFalse();
    $this->assertModelExists($assessment);
    $this->assertModelExists($result);
    $this->assertDatabaseHas('farmer_soil_assessment_results', ['id' => $result->id, 'assessment_type' => 'soil_moisture', 'other_type' => 'unknown']);
});

test('a populated old crop soil table blocks removal without discarding legacy observations', function () {
    $cycle = FarmCropCycle::factory()->create();
    $migration = obsoleteCropSoilMigration();
    $migration->down();
    $date = now()->format('Y-m-d H:i:s.u');
    $id = DB::table('farm_crop_soil_assessments')->insertGetId(['farm_crop_cycle_id' => $cycle->id, 'fertile_capacity' => 'unknown',
        'assessment_source' => 'farmer', 'created_at' => $date, 'updated_at' => $date]);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'contains data');

    $this->assertDatabaseHas('farm_crop_soil_assessments', ['id' => $id, 'farm_crop_cycle_id' => $cycle->id, 'fertile_capacity' => 'unknown']);
    $this->assertModelExists($cycle);
});
