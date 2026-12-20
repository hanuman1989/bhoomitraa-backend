<?php

use App\Models\AdminUser;
use App\Models\Crop;
use App\Models\CropActivityTemplate;
use App\Models\CropCategory;
use App\Models\CropStage;
use App\Models\CropStageTimeline;
use App\Models\CropYieldBenchmark;
use App\Models\FarmCropCycle;
use App\Models\FertilizerRecommendation;
use App\Models\Season;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

function cropSeasonToken(): string
{
    return AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken;
}

function cropSeason(string $name, bool $active = true): Season
{
    return Season::factory()->withNames($name, $name.' हिं')->create(['slug' => strtolower($name), 'is_active' => $active]);
}

/** @param  list<Season>  $seasons */
function cropWithSeasons(array $seasons = [], bool $active = true, string $name = 'Maize'): Crop
{
    $crop = Crop::factory()->withNames($name, $name.' हिं')
        ->for(CropCategory::factory()->published(), 'category')->create(['is_active' => $active]);
    $crop->seasons()->attach(collect($seasons)->pluck('id')->all());

    return $crop;
}

/** @return list<int> */
function cropSeasonIds(Crop $crop): array
{
    return DB::table('crop_seasons')->where('crop_id', $crop->id)->orderBy('season_id')->pluck('season_id')->map(fn ($id): int => (int) $id)->all();
}

/** @return array<string, mixed> */
function cropSeasonPayload(CropCategory $category, array $overrides = []): array
{
    return array_replace([
        'category_id' => $category->id,
        'slug' => 'maize',
        'translations' => ['en' => ['name' => 'Maize'], 'hi' => ['name' => 'मक्का']],
    ], $overrides);
}

function failQueriesOn(string $table): void
{
    DB::listen(function (QueryExecuted $query) use ($table): void {
        if (str_starts_with(strtolower($query->sql), 'insert into "'.$table.'"')) {
            throw new QueryException($query->connectionName, $query->sql, $query->bindings, new PDOException('Forced failure.'));
        }
    });
}

// Database

test('the crop seasons table has a composite key, reverse index and both foreign keys, and rolls back', function () {
    $migration = require database_path('migrations/2026_12_20_155212_create_crop_seasons_table.php');

    expect(Schema::getColumnListing('crop_seasons'))->toEqualCanonicalizing(['crop_id', 'season_id']);
    $indexes = collect(Schema::getIndexes('crop_seasons'));
    expect($indexes->firstWhere('primary', true)['columns'])->toBe(['crop_id', 'season_id']);
    expect($indexes->firstWhere('name', 'idx_crop_seasons_reverse')['columns'])->toBe(['season_id', 'crop_id']);
    $foreignKeys = collect(Schema::getForeignKeys('crop_seasons'))->keyBy('foreign_table');
    expect($foreignKeys['crops']['columns'])->toBe(['crop_id']);
    expect(strtolower($foreignKeys['crops']['on_delete']))->toBe('cascade');
    expect($foreignKeys['seasons']['columns'])->toBe(['season_id']);
    expect(strtolower($foreignKeys['seasons']['on_delete']))->toBe('restrict');

    $migration->down();
    expect(Schema::hasTable('crop_seasons'))->toBeFalse();
    $migration->up();
    expect(Schema::hasTable('crop_seasons'))->toBeTrue();
});

test('a crop cannot be mapped to the same season twice', function () {
    $season = cropSeason('Kharif');
    $crop = cropWithSeasons([$season]);

    expect(fn () => DB::table('crop_seasons')->insert(['crop_id' => $crop->id, 'season_id' => $season->id]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('deleting a crop cascades its season mappings', function () {
    $crop = cropWithSeasons([cropSeason('Kharif'), cropSeason('Rabi')], active: false);

    $this->withToken(cropSeasonToken())->deleteJson('/api/admin/crops/'.$crop->id)->assertOk();

    $this->assertDatabaseCount('crop_seasons', 0);
    $this->assertModelExists(Season::query()->where('slug', 'kharif')->sole());
});

test('a mapped season cannot be deleted', function () {
    $season = cropSeason('Kharif');
    cropWithSeasons([$season]);

    expect(fn () => DB::table('seasons')->where('id', $season->id)->delete())->toThrow(QueryException::class);
    $this->withToken(cropSeasonToken())->deleteJson('/api/admin/seasons/'.$season->id)->assertStatus(409);
    $this->assertModelExists($season);
});

// Create

test('active crops are created with one or more seasons in Season Master order', function (array $names) {
    $seasons = collect($names)->map(fn (string $name): Season => cropSeason($name));
    $category = CropCategory::factory()->published()->create();

    $response = $this->withToken(cropSeasonToken())->postJson('/api/admin/crops', cropSeasonPayload($category, [
        'is_active' => true, 'season_ids' => $seasons->pluck('id')->all(),
    ]))->assertCreated()->assertJsonPath('data.is_active', true);

    $ordered = $seasons->sortBy('slug')->values();
    expect($response->json('data.season_ids'))->toBe($ordered->pluck('id')->all());
    expect($response->json('data.seasons.0'))->toBe([
        'id' => $ordered[0]->id, 'slug' => $ordered[0]->slug, 'name' => ucfirst($ordered[0]->slug), 'is_active' => true, 'icon' => null,
    ]);
    expect(cropSeasonIds(Crop::query()->sole()))->toBe($seasons->pluck('id')->sort()->values()->all());
})->with([
    'one season' => [['Kharif']],
    'several seasons' => [['Zaid', 'Kharif', 'Rabi']],
]);

test('inactive crops are created without seasons and return empty arrays', function () {
    $category = CropCategory::factory()->published()->create();

    $this->withToken(cropSeasonToken())->postJson('/api/admin/crops', cropSeasonPayload($category))
        ->assertCreated()->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.season_ids', [])->assertJsonPath('data.seasons', []);

    $this->assertDatabaseCount('crop_seasons', 0);
});

test('active crops cannot be created without an active season', function (array $changes) {
    cropSeason('Kharif');
    $category = CropCategory::factory()->published()->create();

    $this->withToken(cropSeasonToken())->postJson('/api/admin/crops', cropSeasonPayload($category, ['is_active' => true, ...$changes]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.season_ids', ['Assign at least one active season before activating this crop.']);

    $this->assertDatabaseCount('crops', 0);
})->with([
    'season_ids missing' => [[]],
    'season_ids empty' => [['season_ids' => []]],
]);

test('invalid season ids are rejected on create', function (Closure $seasonIds, string $field, ?string $message) {
    $category = CropCategory::factory()->published()->create();
    $active = cropSeason('Kharif');
    $inactive = cropSeason('Zaid', active: false);

    $response = $this->withToken(cropSeasonToken())->postJson('/api/admin/crops', cropSeasonPayload($category, [
        'season_ids' => $seasonIds($active, $inactive),
    ]))->assertUnprocessable()->assertJsonValidationErrors($field);

    if ($message !== null) {
        expect($response->json('errors')[$field])->toBe([$message]);
    }
    $this->assertDatabaseCount('crops', 0);
    $this->assertDatabaseCount('crop_seasons', 0);
})->with([
    'non-existent' => [fn (Season $active): array => [$active->id + 1000], 'season_ids.0', null],
    'non-integer' => [fn (): array => ['abc'], 'season_ids.0', null],
    'duplicate' => [fn (Season $active): array => [$active->id, $active->id], 'season_ids.0', null],
    'not a list' => [fn (): string => 'abc', 'season_ids', null],
    'inactive' => [fn (Season $active, Season $inactive): array => [$active->id, $inactive->id], 'season_ids.1',
        'Season "Zaid" is inactive and cannot be newly assigned.'],
]);

test('multipart creation accepts season_ids[] with an image', function () {
    Storage::fake(config('filesystems.crop_images_disk'));
    $kharif = cropSeason('Kharif');
    $rabi = cropSeason('Rabi');
    $category = CropCategory::factory()->published()->create();

    $this->withToken(cropSeasonToken())->post('/api/admin/crops', cropSeasonPayload($category, [
        'is_active' => '1', 'season_ids' => [(string) $kharif->id, (string) $rabi->id],
        'image' => UploadedFile::fake()->image('maize.png', 20, 20),
    ]), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.season_ids', [$kharif->id, $rabi->id]);

    expect(cropSeasonIds(Crop::query()->sole()))->toBe([$kharif->id, $rabi->id]);
});

test('a database failure while saving seasons rolls back the new crop and removes its image', function () {
    Storage::fake(config('filesystems.crop_images_disk'));
    $season = cropSeason('Kharif');
    $category = CropCategory::factory()->published()->create();
    failQueriesOn('crop_seasons');

    $this->withToken(cropSeasonToken())->post('/api/admin/crops', cropSeasonPayload($category, [
        'is_active' => '1', 'season_ids' => [(string) $season->id], 'image' => UploadedFile::fake()->image('maize.png', 20, 20),
    ]), ['Accept' => 'application/json'])->assertServerError()->assertJsonPath('status', false);

    $this->assertDatabaseCount('crops', 0);
    $this->assertDatabaseCount('crop_translations', 0);
    $this->assertDatabaseCount('crop_seasons', 0);
    expect(Storage::disk(config('filesystems.crop_images_disk'))->allFiles())->toBe([]);
});

// Update

test('updates add, remove and replace seasons', function (array $before, array $after) {
    $seasons = collect(['Kharif', 'Rabi', 'Zaid'])->mapWithKeys(fn (string $name): array => [$name => cropSeason($name)]);
    $crop = cropWithSeasons($seasons->only($before)->values()->all());
    $submitted = $seasons->only($after)->pluck('id')->all();

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['season_ids' => $submitted])
        ->assertOk()->assertJsonPath('data.season_ids', $seasons->only($after)->sortBy('slug')->pluck('id')->values()->all());

    expect(cropSeasonIds($crop))->toBe(collect($submitted)->sort()->values()->all());
})->with([
    'add' => [['Kharif'], ['Kharif', 'Zaid']],
    'remove' => [['Kharif', 'Rabi'], ['Rabi']],
    'replace' => [['Kharif'], ['Rabi', 'Zaid']],
]);

test('omitting season_ids keeps the mapping, including inactive seasons', function () {
    $active = cropSeason('Kharif');
    $inactive = cropSeason('Zaid', active: false);
    $crop = cropWithSeasons([$active, $inactive]);
    $active->forceFill(['is_active' => false])->save();

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['scientific_name' => 'Zea mays'])
        ->assertOk()->assertJsonPath('data.scientific_name', 'Zea mays')
        ->assertJsonPath('data.seasons.0.is_active', false)->assertJsonPath('data.seasons.1.is_active', false);

    expect(cropSeasonIds($crop))->toBe([$active->id, $inactive->id]);
});

test('an inactive mapped season can be kept while adding an active one', function () {
    $inactive = cropSeason('Zaid', active: false);
    $active = cropSeason('Kharif');
    $crop = cropWithSeasons([$inactive]);

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['season_ids' => [$inactive->id, $active->id]])
        ->assertOk()->assertJsonPath('data.season_ids', [$active->id, $inactive->id]);
});

test('an inactive season cannot be newly assigned on update', function () {
    $active = cropSeason('Kharif');
    $inactive = cropSeason('Zaid', active: false);
    $crop = cropWithSeasons([$active], active: false);

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['season_ids' => [$active->id, $inactive->id]])
        ->assertUnprocessable()->assertJsonPath('errors', ['season_ids.1' => ['Season "Zaid" is inactive and cannot be newly assigned.']]);

    expect(cropSeasonIds($crop))->toBe([$active->id]);
});

test('a configured active crop must keep an active season when its seasons are submitted', function (Closure $seasonIds) {
    $active = cropSeason('Kharif');
    $inactive = cropSeason('Zaid', active: false);
    $crop = cropWithSeasons([$active, $inactive]);

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['season_ids' => $seasonIds($inactive)])
        ->assertUnprocessable()
        ->assertJsonPath('errors.season_ids', ['An active crop must have at least one active applicable season.']);

    expect(cropSeasonIds($crop))->toBe([$active->id, $inactive->id]);
})->with([
    'empty selection' => [fn (): array => []],
    'only an inactive season left' => [fn (Season $inactive): array => [$inactive->id]],
]);

test('activating a crop through update requires an active season', function () {
    $season = cropSeason('Kharif');
    $crop = cropWithSeasons([], active: false);
    $token = cropSeasonToken();

    $this->withToken($token)->patchJson('/api/admin/crops/'.$crop->id, ['is_active' => true])
        ->assertUnprocessable()
        ->assertJsonPath('errors.season_ids', ['Assign at least one active season before activating this crop.']);
    $this->assertDatabaseHas('crops', ['id' => $crop->id, 'is_active' => false]);

    $this->withToken($token)->patchJson('/api/admin/crops/'.$crop->id, ['is_active' => true, 'season_ids' => [$season->id]])
        ->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.season_ids', [$season->id]);
});

test('legacy active crops without seasons stay editable', function (Closure $changes, array $expectedSeasonIds) {
    $season = cropSeason('Kharif');
    $crop = cropWithSeasons();

    expect($crop->fresh()->activationErrors())->toBe([]);
    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['scientific_name' => 'Zea mays', ...$changes($season)])
        ->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.scientific_name', 'Zea mays');

    expect(cropSeasonIds($crop))->toBe($expectedSeasonIds === [] ? [] : [$season->id]);
})->with([
    'season_ids omitted' => [fn (): array => [], []],
    'season_ids empty' => [fn (): array => ['season_ids' => []], []],
    'valid seasons' => [fn (Season $season): array => ['season_ids' => [$season->id]], ['kharif']],
]);

test('a legacy active crop cannot be given only inactive seasons', function () {
    $inactive = cropSeason('Zaid', active: false);
    $crop = cropWithSeasons();

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['season_ids' => [$inactive->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['season_ids.0', 'season_ids']);
});

test('the multipart empty selection convention clears seasons on an inactive crop', function () {
    $crop = cropWithSeasons([cropSeason('Kharif'), cropSeason('Rabi')], active: false);

    $this->withToken(cropSeasonToken())->post('/api/admin/crops/'.$crop->id, ['_method' => 'PATCH', 'season_ids' => ''], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.season_ids', [])->assertJsonPath('data.seasons', []);

    expect(cropSeasonIds($crop))->toBe([]);
});

test('multipart updates cast season_ids[] strings to integers', function () {
    $kharif = cropSeason('Kharif');
    $rabi = cropSeason('Rabi');
    $crop = cropWithSeasons([$kharif]);

    $this->withToken(cropSeasonToken())->post('/api/admin/crops/'.$crop->id, ['_method' => 'PATCH', 'season_ids' => [(string) $rabi->id]], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.season_ids', [$rabi->id]);
});

test('removing a season used by crop-level configuration is blocked', function (Closure $configure, string $message) {
    $kharif = cropSeason('Kharif');
    $rabi = cropSeason('Rabi');
    $crop = cropWithSeasons([$kharif, $rabi]);
    $configure($crop, $kharif);
    $otherCrop = cropWithSeasons([$kharif], name: 'Wheat');
    CropYieldBenchmark::factory()->create(['crop_id' => $otherCrop->id, 'season_id' => $kharif->id]);

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['scientific_name' => 'Zea mays', 'season_ids' => [$rabi->id]])
        ->assertUnprocessable()->assertJsonPath('errors.season_ids', [$message]);

    expect(cropSeasonIds($crop))->toBe([$kharif->id, $rabi->id]);
    $this->assertDatabaseHas('crops', ['id' => $crop->id, 'scientific_name' => null]);
})->with([
    'activity templates and a stage timeline' => [function (Crop $crop, Season $season): void {
        foreach (CropActivityTemplate::factory()->count(2)->create(['crop_id' => $crop->id]) as $template) {
            DB::table('crop_activity_template_seasons')->insert(['crop_activity_template_id' => $template->id, 'season_id' => $season->id]);
        }
        $timeline = CropStageTimeline::factory()->create([
            'crop_stage_id' => CropStage::factory()->create(['crop_id' => $crop->id])->id, 'season_scope' => 'specific', 'is_active' => true,
        ]);
        DB::table('crop_stage_timeline_seasons')->insert(['crop_stage_timeline_id' => $timeline->id, 'season_id' => $season->id]);
    }, 'Cannot remove Kharif: it is used by 2 crop activity templates and 1 growth stage timeline for this crop. Update those first.'],
    'yield benchmark' => [function (Crop $crop, Season $season): void {
        CropYieldBenchmark::factory()->create(['crop_id' => $crop->id, 'season_id' => $season->id, 'is_active' => false]);
    }, 'Cannot remove Kharif: it is used by 1 yield benchmark for this crop. Update those first.'],
    'fertilizer recommendation' => [function (Crop $crop, Season $season): void {
        $recommendation = FertilizerRecommendation::factory()->create(['crop_id' => $crop->id, 'season_scope' => 'specific']);
        DB::table('fertilizer_recommendation_seasons')->insert(['fertilizer_recommendation_id' => $recommendation->id, 'season_id' => $season->id]);
    }, 'Cannot remove Kharif: it is used by 1 fertilizer recommendation for this crop. Update those first.'],
]);

test('configuration for all seasons or other crops does not block removal', function () {
    $kharif = cropSeason('Kharif');
    $rabi = cropSeason('Rabi');
    $crop = cropWithSeasons([$kharif, $rabi]);
    CropActivityTemplate::factory()->create(['crop_id' => $crop->id, 'season_scope' => 'all']);
    FertilizerRecommendation::factory()->create(['crop_id' => $crop->id, 'season_scope' => 'all']);
    CropYieldBenchmark::factory()->create(['crop_id' => $crop->id, 'season_id' => null]);
    CropYieldBenchmark::factory()->create(['crop_id' => cropWithSeasons([$kharif], name: 'Wheat')->id, 'season_id' => $kharif->id]);

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['season_ids' => [$rabi->id]])->assertOk();

    expect(cropSeasonIds($crop))->toBe([$rabi->id]);
});

test('farmer crop cycles do not block removing a season and stay unchanged', function () {
    $kharif = cropSeason('Kharif');
    $rabi = cropSeason('Rabi');
    $crop = cropWithSeasons([$kharif, $rabi]);
    $cycle = FarmCropCycle::factory()->create(['crop_id' => $crop->id, 'season_id' => $kharif->id]);

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, ['season_ids' => [$rabi->id]])->assertOk();

    expect(cropSeasonIds($crop))->toBe([$rabi->id]);
    $this->assertDatabaseHas('farm_crop_cycles', ['id' => $cycle->id, 'crop_id' => $crop->id, 'season_id' => $kharif->id]);
});

test('a database failure while syncing seasons rolls back the whole update', function () {
    $kharif = cropSeason('Kharif');
    $rabi = cropSeason('Rabi');
    $crop = cropWithSeasons([$kharif]);
    failQueriesOn('crop_seasons');

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id, [
        'scientific_name' => 'Zea mays', 'season_ids' => [$rabi->id],
    ])->assertServerError()->assertJsonPath('status', false);

    expect(cropSeasonIds($crop))->toBe([$kharif->id]);
    $this->assertDatabaseHas('crops', ['id' => $crop->id, 'scientific_name' => null]);
});

// Status endpoint

test('status activation requires an active season', function () {
    $inactive = cropSeason('Zaid', active: false);
    $active = cropSeason('Kharif');
    $crop = cropWithSeasons([], active: false);
    $token = cropSeasonToken();

    $this->withToken($token)->patchJson('/api/admin/crops/'.$crop->id.'/status', ['is_active' => true])
        ->assertUnprocessable()->assertExactJson([
            'status' => false, 'data' => null, 'pagination' => null, 'message' => 'Validation failed.',
            'errors' => ['season_ids' => ['Assign at least one active season before activating this crop.']],
        ]);
    $crop->seasons()->attach($inactive);
    $this->withToken($token)->patchJson('/api/admin/crops/'.$crop->id.'/status', ['is_active' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('season_ids');
    $this->assertDatabaseHas('crops', ['id' => $crop->id, 'is_active' => false]);

    $crop->seasons()->attach($active);
    $this->withToken($token)->patchJson('/api/admin/crops/'.$crop->id.'/status', ['is_active' => true])
        ->assertOk()->assertJsonPath('data.is_active', true)->assertJsonPath('data.season_ids', [$active->id, $inactive->id]);
});

test('status deactivation always works', function (bool $withInactiveSeason) {
    $crop = cropWithSeasons($withInactiveSeason ? [cropSeason('Zaid', active: false)] : []);

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id.'/status', ['is_active' => false])
        ->assertOk()->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('crops', ['id' => $crop->id, 'is_active' => false]);
})->with(['legacy crop without seasons' => false, 'crop with only an inactive season' => true]);

test('setting an already active legacy crop active again through the status endpoint works', function () {
    $crop = cropWithSeasons();

    $this->withToken(cropSeasonToken())->patchJson('/api/admin/crops/'.$crop->id.'/status', ['is_active' => true])
        ->assertOk()->assertJsonPath('data.is_active', true);
});

// Read APIs

test('crop details return active and inactive mapped seasons, or empty arrays', function () {
    $zaid = cropSeason('Zaid', active: false);
    $kharif = cropSeason('Kharif');
    $mapped = cropWithSeasons([$zaid, $kharif]);
    $unmapped = cropWithSeasons(name: 'Wheat');
    $token = cropSeasonToken();

    $this->withToken($token)->getJson('/api/admin/crops/'.$mapped->id)->assertOk()
        ->assertJsonPath('data.season_ids', [$kharif->id, $zaid->id])
        ->assertJsonPath('data.seasons', [
            ['id' => $kharif->id, 'slug' => 'kharif', 'name' => 'Kharif', 'is_active' => true, 'icon' => null],
            ['id' => $zaid->id, 'slug' => 'zaid', 'name' => 'Zaid', 'is_active' => false, 'icon' => null],
        ]);
    $this->withToken($token)->getJson('/api/admin/crops/'.$unmapped->id)->assertOk()
        ->assertJsonPath('data.season_ids', [])->assertJsonPath('data.seasons', []);
});

test('season names follow the requested locale with English fallback', function () {
    $season = cropSeason('Kharif');
    $crop = cropWithSeasons([$season]);

    $this->withToken(cropSeasonToken())->withHeader('X-Locale', 'hi')->getJson('/api/admin/crops/'.$crop->id)
        ->assertOk()->assertJsonPath('data.seasons.0.name', 'Kharif हिं');
});

test('the crop listing returns seasons per row without extra queries per row', function () {
    $seasons = [cropSeason('Kharif'), cropSeason('Rabi')];
    $token = cropSeasonToken();
    $countQueries = function () use ($token): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($token)->getJson('/api/admin/crops')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    cropWithSeasons($seasons, name: 'Maize');
    cropWithSeasons(name: 'Barley');
    $this->withToken($token)->getJson('/api/admin/crops')->assertOk()
        ->assertJsonPath('data.0.name', 'Barley')->assertJsonPath('data.0.season_ids', [])->assertJsonPath('data.0.seasons', [])
        ->assertJsonPath('data.1.season_ids', [$seasons[0]->id, $seasons[1]->id])->assertJsonPath('data.1.seasons.1.name', 'Rabi');
    $baseline = $countQueries();

    foreach (['Millet', 'Sorghum', 'Oats'] as $name) {
        cropWithSeasons($seasons, name: $name);
    }

    expect($countQueries())->toBe($baseline);
});

test('the season filter combines with search, category, status and pagination', function () {
    $kharif = cropSeason('Kharif');
    $rabi = cropSeason('Rabi');
    $category = CropCategory::factory()->published()->create();
    $matches = collect(['Maize One', 'Maize Two'])->map(function (string $name) use ($kharif, $category): Crop {
        $crop = cropWithSeasons([$kharif], name: $name);
        $crop->update(['category_id' => $category->id]);

        return $crop;
    });
    cropWithSeasons([$kharif], name: 'Maize Other Category');
    cropWithSeasons([$rabi], name: 'Maize Rabi')->update(['category_id' => $category->id]);
    cropWithSeasons([$kharif], active: false, name: 'Maize Inactive')->update(['category_id' => $category->id]);
    cropWithSeasons(name: 'Maize Unmapped')->update(['category_id' => $category->id]);

    $response = $this->withToken(cropSeasonToken())->getJson('/api/admin/crops?'.http_build_query([
        'season_id' => $kharif->id, 'keyword' => 'maize', 'category_id' => $category->id, 'is_active' => 1, 'per_page' => 1,
    ]))->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('data.0.id', $matches[0]->id);

    expect($response->json('pagination.next_page_url'))->toContain('season_id='.$kharif->id);
});

test('the default listing still includes crops without seasons', function () {
    cropWithSeasons([cropSeason('Kharif')]);
    cropWithSeasons(name: 'Wheat');

    $this->withToken(cropSeasonToken())->getJson('/api/admin/crops')->assertOk()->assertJsonPath('pagination.total', 2);
});

test('the season filter validates the season but allows inactive seasons', function () {
    $inactive = cropSeason('Zaid', active: false);
    $crop = cropWithSeasons([$inactive]);
    cropWithSeasons(name: 'Wheat');
    $token = cropSeasonToken();

    $this->withToken($token)->getJson('/api/admin/crops?season_id='.$inactive->id)->assertOk()
        ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $crop->id);
    foreach ([$inactive->id + 1000, 'abc'] as $invalid) {
        $this->withToken($token)->getJson('/api/admin/crops?season_id='.$invalid)
            ->assertUnprocessable()->assertJsonValidationErrors('season_id');
    }
});

test('the season filter requires an authorized admin', function () {
    $season = cropSeason('Kharif');

    $this->getJson('/api/admin/crops?season_id='.$season->id)->assertUnauthorized();
    $token = cropSeasonToken();
    Gate::define('manage-crops', fn (Authenticatable $user): bool => false);
    $this->withToken($token)->getJson('/api/admin/crops?season_id='.$season->id)->assertForbidden();
});
