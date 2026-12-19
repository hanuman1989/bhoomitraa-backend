<?php

use App\Models\AdminUser;
use App\Models\Crop;
use App\Models\CropStage;
use App\Models\CropStageTimeline;
use App\Models\CropVariety;
use App\Models\KnowledgeSource;
use App\Models\Region;
use App\Models\Season;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('the builder returns only active stages and all their saved selections in order with a fixed number of read queries', function () {
    Sanctum::actingAs(AdminUser::factory()->create(), ['admin'], 'admin');
    $crop = Crop::factory()->withNames('Mustard', 'Sarson')->create(['is_active' => true]);
    $empty = CropStage::factory()->for($crop)->withNames('Maturity', 'Maturity Hindi')->create(['sequence' => 3, 'is_active' => true]);
    $inactive = CropStage::factory()->for($crop)->withNames()->create(['sequence' => 2, 'is_active' => false]);
    $stage = CropStage::factory()->for($crop)->withNames('Germination', 'Germination Hindi')->create(['sequence' => 1, 'is_active' => true]);
    $draft = CropStageTimeline::factory()->for($stage, 'cropStage')->create([
        'variety_scope' => 'specific', 'season_scope' => 'specific', 'region_scope' => 'specific', 'days_after_sowing_min' => 3,
    ]);
    $country = Region::factory()->withEnglishName('India')->create();
    $state = Region::factory()->under($country)->withEnglishName('Rajasthan')->create();
    $districts = Region::factory()->count(6)->under($state)->withEnglishName('District')->create(['is_active' => false]);
    $varieties = CropVariety::factory()->count(6)->for($crop)->withNames('Mustard variety', 'Sarson variety')->create(['is_active' => false]);
    $season = Season::factory()->withNames('Rabi', 'Rabi Hindi')->create(['is_active' => false]);
    $source = KnowledgeSource::factory()->create(['title' => 'Field guide', 'is_active' => false]);
    $draft->varieties()->attach($varieties);
    $draft->seasons()->attach($season);
    $draft->regions()->attach($districts);
    $draft->knowledgeSources()->attach($source);
    CropStageTimeline::factory()->for($inactive, 'cropStage')->create(['is_active' => true]);
    CropStageTimeline::factory()->for($inactive, 'cropStage')->create(['is_active' => false]);
    CropStage::factory()->withNames()->create(['is_active' => true]);
    $url = '/api/admin/crop-stage-timeline-builders/'.$crop->id;

    DB::enableQueryLog();
    $this->getJson($url, ['Accept-Language' => 'hi'])->assertOk();
    $baselineQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    $published = CropStageTimeline::factory()->for($stage, 'cropStage')->create(['days_after_sowing_min' => 0, 'is_active' => true]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->getJson($url, ['Accept-Language' => 'hi']);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $response->assertOk()->assertJsonPath('status', true)->assertJsonPath('pagination', null)
        ->assertJsonPath('data.crop.id', $crop->id)->assertJsonPath('data.crop.name', 'Sarson')
        ->assertJsonCount(2, 'data.growth_stages')->assertJsonPath('data.growth_stages.0.id', $stage->id)
        ->assertJsonPath('data.growth_stages.0.name', 'Germination Hindi')
        ->assertJsonPath('data.growth_stages.1.id', $empty->id)->assertJsonPath('data.growth_stages.1.is_active', true)
        ->assertJsonPath('data.growth_stages.1.timelines', [])->assertJsonCount(2, 'data.growth_stages.0.timelines')
        ->assertJsonPath('data.growth_stages.0.timelines.0.id', $published->id)
        ->assertJsonPath('data.growth_stages.0.timelines.0.is_active', true);
    $path = 'data.growth_stages.0.timelines.1';
    $response->assertJsonPath($path.'.id', $draft->id)->assertJsonPath($path.'.is_active', false)
        ->assertJsonCount(6, $path.'.varieties')->assertJsonCount(6, $path.'.regions')
        ->assertJsonPath($path.'.varieties.0.name', 'Sarson variety')->assertJsonPath($path.'.varieties.0.is_active', false)
        ->assertJsonPath($path.'.seasons.0.id', $season->id)->assertJsonPath($path.'.seasons.0.name', 'Rabi Hindi')
        ->assertJsonPath($path.'.seasons.0.is_active', false)
        ->assertJsonPath($path.'.regions.0.name', 'District')->assertJsonPath($path.'.regions.0.is_active', false)
        ->assertJsonPath($path.'.regions.0.state', ['id' => $state->id, 'name' => 'Rajasthan'])
        ->assertJsonPath($path.'.region_ids', $districts->modelKeys())
        ->assertJsonPath($path.'.knowledge_sources.0.id', $source->id)->assertJsonPath($path.'.knowledge_sources.0.title', 'Field guide')
        ->assertJsonPath($path.'.created_at', $draft->created_at->toISOString())->assertJsonPath($path.'.updated_at', $draft->updated_at->toISOString());
    expect($response->json($path.'.crop_variety_ids'))->toEqualCanonicalizing($varieties->modelKeys());
    expect($queries)->toHaveCount($baselineQueryCount)->each(fn ($query) => $query->query->toStartWith('select'));
});

test('an admin bearer token receives an empty builder when the crop has no active growth stages', function (bool $hasInactiveStage) {
    $crop = Crop::factory()->withNames('Mustard')->create();
    if ($hasInactiveStage) {
        CropStage::factory()->for($crop)->withNames()->create(['is_active' => false]);
    }

    $token = AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken;

    $this->withToken($token)->getJson('/api/admin/crop-stage-timeline-builders/'.$crop->id)
        ->assertOk()->assertExactJson([
            'status' => true,
            'data' => ['crop' => ['id' => $crop->id, 'name' => 'Mustard', 'is_active' => false], 'growth_stages' => []],
            'pagination' => null,
            'message' => 'Stage timeline builder retrieved successfully.',
        ]);
})->with(['no stages' => false, 'only inactive stages' => true]);

test('management APIs still list and show inactive stages and their timelines', function () {
    Sanctum::actingAs(AdminUser::factory()->create(), ['admin'], 'admin');
    $crop = Crop::factory()->withNames()->create();
    $stage = CropStage::factory()->for($crop)->withNames()->create(['is_active' => false]);
    $timeline = CropStageTimeline::factory()->for($stage, 'cropStage')->create();

    $this->getJson('/api/admin/crop-stages?crop_id='.$crop->id)->assertOk()
        ->assertJsonPath('data.0.id', $stage->id)->assertJsonPath('data.0.is_active', false);
    $this->getJson('/api/admin/crop-stages/'.$stage->id)->assertOk()
        ->assertJsonPath('data.id', $stage->id)->assertJsonPath('data.is_active', false);
    $this->getJson('/api/admin/crop-stage-timelines?crop_id='.$crop->id)->assertOk()
        ->assertJsonPath('data.0.id', $timeline->id)->assertJsonPath('data.0.crop_stage_id', $stage->id);
    $this->getJson('/api/admin/crop-stage-timelines/'.$timeline->id)->assertOk()
        ->assertJsonPath('data.id', $timeline->id)->assertJsonPath('data.crop_stage_id', $stage->id);
});

test('the builder returns 401 without an admin identity', function (bool $farmer) {
    $crop = Crop::factory()->create();
    if ($farmer) {
        $this->withToken(User::factory()->create()->createToken('test', ['admin'])->plainTextToken);
    }

    $this->getJson('/api/admin/crop-stage-timeline-builders/'.$crop->id)->assertUnauthorized()->assertExactJson([
        'status' => false, 'data' => null, 'pagination' => null, 'message' => 'Unauthenticated.',
    ]);
})->with(['guest' => false, 'farmer' => true]);

test('the builder returns 403 for inactive administrators and enforces the admin ability and crop gate', function (bool $active, array $abilities, bool $canManage) {
    $crop = Crop::factory()->create();
    $admin = AdminUser::factory()->create(['status' => $active]);
    if (! $canManage) {
        Gate::define('manage-crops', fn (): bool => false);
    }

    $this->withToken($admin->createToken('test', $abilities)->plainTextToken)
        ->getJson('/api/admin/crop-stage-timeline-builders/'.$crop->id)->assertForbidden();
})->with([
    'inactive' => [false, ['admin'], true],
    'missing ability' => [true, ['frontend'], true],
    'denied by gate' => [true, ['admin'], false],
]);

test('the builder returns a JSON 404 when the crop is missing', function () {
    $token = AdminUser::factory()->create()->createToken('test', ['admin'])->plainTextToken;

    $this->withToken($token)->get('/api/admin/crop-stage-timeline-builders/999999')->assertNotFound()
        ->assertJsonPath('status', false)->assertJsonPath('data', null)->assertJsonPath('pagination', null);
});
