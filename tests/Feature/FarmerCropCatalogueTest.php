<?php

use App\Models\Crop;
use App\Models\CropVariety;
use App\Models\KnowledgeSource;
use App\Models\Season;
use App\Models\Seed;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

require_once __DIR__.'/../FarmCropFixtures.php';

uses(LazilyRefreshDatabase::class);

test('filters the exact recommendation flag for true false and omitted requests', function () {
    $context = cropManagerContext();
    $context['crop']->update(['is_recommendate' => true]);
    $ordinary = Crop::factory()->published('Rice', 'धान')->create(['is_recommendate' => false]);
    Crop::factory()->create(['is_recommendate' => true]);
    $this->withToken($context['user']->createToken('catalogue', ['frontend'])->plainTextToken);

    $this->getJson('/api/account/crops/list?is_recommendate=true')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $context['crop']->id);
    $this->getJson('/api/account/crops/list?is_recommendate=false')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ordinary->id);
    $this->getJson('/api/account/crops/list')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/account/crops/list?is_recommendate=maybe')->assertUnprocessable()->assertJsonValidationErrors('is_recommendate');
});

test('searches Hindi English and literal wildcards and sorts before pagination', function () {
    $context = cropManagerContext();
    $special = Crop::factory()->published('100% crop', 'विशेष फसल')->create();
    Crop::factory()->published('1000 crop', 'सामान्य फसल')->create();
    $this->withToken($context['user']->createToken('catalogue', ['frontend'])->plainTextToken);

    $this->getJson('/api/account/crops/list?search='.urlencode('विशेष'))->assertOk()->assertJsonPath('data.0.id', $special->id);
    $this->getJson('/api/account/crops/list?search='.urlencode('%'))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/account/crops/list?per_page=1&sort_by=name')->assertOk()->assertJsonPath('pagination.total', 3)->assertJsonPath('data.0.id', $special->id);
    $this->getJson('/api/account/crops/list?sort_by=password')->assertUnprocessable()->assertJsonValidationErrors('sort_by');
    $this->getJson('/api/account/crops/list?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    $this->getJson('/api/account/crops/list?search=unmatched-xyz')->assertOk()->assertJsonPath('data', []);
});

test('lists every active season and filters active crops by the selected season', function () {
    $context = cropManagerContext();
    $kharif = Season::factory()->withNames('Kharif', 'à¤–à¤°à¥€à¤«')->withPresentation(6, 10, 'leaf')->create(['slug' => 'kharif', 'is_active' => true]);
    $inactiveSeason = Season::factory()->withNames()->create(['is_active' => false]);
    $sharedCrop = Crop::factory()->published('Millet', 'à¤¬à¤¾à¤œà¤°à¤¾')->create();
    $unrelatedCrop = Crop::factory()->published('Cotton', 'à¤•à¤ªà¤¾à¤¸')->create();
    $inactiveCrop = Crop::factory()->withNames()->create(['is_active' => false]);
    $context['crop']->seasons()->attach([$context['season']->id, $kharif->id]);
    $sharedCrop->seasons()->attach([$context['season']->id, $kharif->id]);
    $unrelatedCrop->seasons()->attach($context['season']);
    $inactiveCrop->seasons()->attach($kharif);
    $this->withToken($context['user']->createToken('catalogue', ['frontend'])->plainTextToken);

    $this->getJson('/api/account/seasons')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonFragment(['id' => $kharif->id, 'slug' => 'kharif', 'start_month' => 6, 'end_month' => 10, 'icon' => 'leaf'])
        ->assertJsonMissing(['id' => $inactiveSeason->id]);
    $this->getJson('/api/account/crops/list')->assertOk()->assertJsonCount(3, 'data');
    $this->getJson('/api/account/crops/list?season_id='.$kharif->id)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonFragment(['id' => $context['crop']->id])->assertJsonFragment(['id' => $sharedCrop->id])
        ->assertJsonMissing(['id' => $unrelatedCrop->id])->assertJsonMissing(['id' => $inactiveCrop->id]);
});

test('rejects nonexistent and inactive season filters', function () {
    $context = cropManagerContext();
    $inactiveSeason = Season::factory()->withNames()->create(['is_active' => false]);
    $this->withToken($context['user']->createToken('catalogue', ['frontend'])->plainTextToken);

    $this->getJson('/api/account/crops/list?season_id=999999')->assertUnprocessable()->assertJsonValidationErrors('season_id');
    $this->getJson('/api/account/crops/list?season_id='.$inactiveSeason->id)->assertUnprocessable()->assertJsonValidationErrors('season_id');
});

test('returns an empty crop collection for an active season with no crops', function () {
    $context = cropManagerContext();
    $emptySeason = Season::factory()->withNames()->create(['is_active' => true]);
    $context['crop']->seasons()->attach($context['season']);
    $this->withToken($context['user']->createToken('catalogue', ['frontend'])->plainTextToken);

    $this->getJson('/api/account/crops/list?season_id='.$emptySeason->id)->assertOk()->assertJsonPath('data', [])
        ->assertJsonPath('pagination.total', 0);
});

test('lists seasons regions categories and only varieties belonging to the requested crop', function () {
    $context = cropManagerContext();
    $context['variety']->knowledgeSources()->update(['is_active' => false, 'verification_status' => 'pending']);
    CropVariety::factory()->withNames()->create(['is_active' => true]);
    $this->withToken($context['user']->createToken('catalogue', ['frontend'])->plainTextToken);

    $this->getJson('/api/account/seasons?search=Rabi')->assertOk()->assertJsonPath('data.0.id', $context['season']->id);
    $this->getJson('/api/account/regions?parent_id='.$context['state']->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Jaipur');
    $this->getJson('/api/account/crop-categories')->assertOk()->assertJsonPath('data.0.active_crops_count', 1);
    $this->getJson('/api/account/crop-varieties?crop_id='.$context['crop']->id)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $context['variety']->id)->assertJsonPath('data.0.maturity_days_min', 100)
        ->assertJsonPath('data.0.maturity_days_max', 120)->assertJsonPath('data.0.maturity_verified', false);
    $this->getJson('/api/account/crop-varieties')->assertUnprocessable()->assertJsonValidationErrors('crop_id');
});

test('includes generic compatible seeds without requiring regional prices and excludes other varieties', function () {
    $context = cropManagerContext();
    $source = KnowledgeSource::factory()->active()->create();
    $generic = Seed::factory()->active()->for($context['crop'])->create(['is_active' => true]);
    $specific = Seed::factory()->active()->for($context['crop'])->create(['crop_variety_id' => $context['variety']->id, 'is_active' => true]);
    $otherVariety = CropVariety::factory()->for($context['crop'])->withNames()->create(['is_active' => true]);
    Seed::factory()->active()->for($context['crop'])->create(['crop_variety_id' => $otherVariety->id, 'is_active' => true]);
    $this->withToken($context['user']->createToken('catalogue', ['frontend'])->plainTextToken);

    $response = $this->getJson('/api/account/seeds?crop_id='.$context['crop']->id.'&crop_variety_id='.$context['variety']->id)->assertOk()->assertJsonCount(2, 'data');
    expect(array_column($response->json('data'), 'id'))->toEqualCanonicalizing([$generic->id, $specific->id]);
    $response->assertJsonMissingPath('data.0.requested_is_active')->assertJsonMissingPath('data.0.setup_status');
});
