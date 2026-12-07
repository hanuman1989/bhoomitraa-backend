<?php

use App\Models\SoilProblem;
use App\Services\SoilProblemManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

test('soil problems preserve the approved schema Unicode constraints and media rollback on isolated MariaDB', function () {
    expect(app()->environment('testing'))->toBeTrue();
    $database = 'bhoomitraa_soil_problem_test_'.bin2hex(random_bytes(6));
    expect(preg_match('/^bhoomitraa_soil_problem_test_[a-f0-9]{12}$/D', $database))->toBe(1);
    $serverConfig = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.soil_problem_server' => $serverConfig,
        'database.connections.soil_problem_test' => [...$serverConfig, 'database' => $database]]);
    $server = DB::connection('soil_problem_server');
    $original = DB::getDefaultConnection();
    $created = false;
    try {
        $server->statement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        DB::setDefaultConnection('soil_problem_test');
        (require database_path('migrations/2026_12_04_130439_create_soil_problems_tables.php'))->up();
        expect(Schema::getColumnListing('soil_problems'))->toHaveCount(10);
        expect(Schema::getColumnListing('soil_problem_translations'))->toHaveCount(12);
        $problem = SoilProblem::factory()->withTranslations('Example condition', 'मिट्टी की समस्या')->create();
        expect($problem->load('translations')->translation('hi')?->name)->toBe('मिट्टी की समस्या');
        expect(SoilProblem::query()->whereHas('translations', fn ($query) => $query->where('name', 'like', '%मिट्टी%'))->count())->toBe(1);
        expect(fn () => SoilProblem::factory()->create(['slug' => $problem->slug]))->toThrow(QueryException::class);
        expect(fn () => $problem->translations()->create(['locale' => 'hi', 'name' => 'Duplicate', 'description' => 'Duplicate']))
            ->toThrow(QueryException::class);
        DB::table('soil_problems')->where('id', $problem->id)->update(['updated_at' => '2026-12-04 12:00:00.123456']);
        expect($problem->fresh()->updated_at->format('u'))->toBe('123456');

        Storage::fake('public');
        $problem->image = 'soil-problems/previous.jpg';
        $problem->save();
        Storage::disk('public')->put($problem->image, 'Original file');
        DB::beginTransaction();
        try {
            $changed = app(SoilProblemManager::class)->save($problem, ['image' => UploadedFile::fake()->image('new.jpg')]);
            $newPath = $changed->image;
            Storage::disk('public')->assertExists($newPath);
            Storage::disk('public')->assertExists('soil-problems/previous.jpg');
        } finally {
            DB::rollBack();
        }
        expect($problem->fresh()->image)->toBe('soil-problems/previous.jpg');
        Storage::disk('public')->assertMissing($newPath);
        Storage::disk('public')->assertExists('soil-problems/previous.jpg');

        expect(app(SoilProblemManager::class)->delete($problem))->toBeTrue();
        $this->assertDatabaseCount('soil_problems', 0);
        $this->assertDatabaseCount('soil_problem_translations', 0);
        Storage::disk('public')->assertMissing('soil-problems/previous.jpg');
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('soil_problem_test');
        if ($created && preg_match('/^bhoomitraa_soil_problem_test_[a-f0-9]{12}$/D', $database) === 1) {
            $server->statement('DROP DATABASE '.$database);
        }
        DB::purge('soil_problem_server');
    }
})->skip(fn (): bool => getenv('SOIL_PROBLEM_MARIADB') !== '1', 'Set SOIL_PROBLEM_MARIADB=1 to run the isolated native database check.');
