<?php

use App\Models\AdminUser;
use App\Models\Crop;
use App\Models\FarmCropCycle;
use App\Models\Seed;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

require_once __DIR__.'/../FieldLayoutFixtures.php';

uses(LazilyRefreshDatabase::class);

test('admin and farmer seed options expose the same bilingual registry and unit basis', function () {
    $admin = AdminUser::factory()->create();
    $farmer = User::factory()->create();
    $adminData = $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/seeds/options')
        ->assertOk()->assertJsonCount(18, 'data.material_types')->json('data');
    app('auth')->forgetGuards();
    $farmerData = $this->withToken($farmer->createToken('test', ['frontend'])->plainTextToken)->getJson('/api/account/seeds/options')
        ->assertOk()->json('data');
    expect($farmerData)->toBe($adminData);
    expect($adminData)->not->toHaveKey('seed_sources');
    expect(array_keys($adminData))->toBe(['material_types', 'treatment_statuses', 'quantity_units', 'supported_locales', 'default_locale']);
    $materials = collect($farmerData['material_types'])->keyBy('value');
    expect($materials['seed'])->toMatchArray(['quantity_basis' => 'weight', 'default_unit_code' => 'kg', 'unit_codes' => ['g', 'kg', 'quintal'], 'viability_label' => 'Germination %']);
    expect($materials['tuber']['viability_label'])->toBe('Sprouting %');
    expect($materials['sapling'])->toMatchArray(['quantity_basis' => 'count', 'default_unit_code' => 'count', 'viability_label' => 'Survival %']);
    expect($materials['spawn']['viability_label'])->toBeNull();
    expect(array_column($farmerData['quantity_units'], 'value'))->toBe(['g', 'kg', 'quintal', 'count']);
    $this->withHeader('X-Locale', 'hi')->getJson('/api/account/seeds/options')->assertOk()->assertJsonPath('data.material_types.0.label', 'बीज');
});

test('farmer seed catalogue exposes retained localized fields and falls back to English', function () {
    $crop = Crop::factory()->published()->create();
    $first = Seed::factory()->for($crop)->hasTranslations(1, ['locale' => 'en', 'name' => 'English seed'])->create(['is_active' => true, 'sort_order' => 0]);
    Seed::factory()->active()->for($crop)->create(['sort_order' => 1]);
    Seed::factory()->for($crop)->withTranslations()->create(['is_active' => false]);
    $deleted = Seed::factory()->active()->for($crop)->create();
    $deleted->delete();
    $this->assertModelMissing($deleted);
    $farmer = User::factory()->create();
    $response = $this->withToken($farmer->createToken('test', ['frontend'])->plainTextToken)->withHeader('X-Locale', 'hi')
        ->getJson('/api/account/seeds?crop_id='.$crop->id)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $first->id)->assertJsonPath('data.0.name', 'English seed')
        ->assertJsonPath('data.0.material_type_label', 'बीज');
    foreach (['sku', 'slug', 'deleted_at', 'setup_status', 'verification_status', 'source_id', 'seeds_per_gram', 'planting_instructions'] as $key) {
        $response->assertJsonMissingPath('data.0.'.$key);
    }
});

test('farm crop list detail and Crop Details no longer carry a seed block', function () {
    $this->travelTo('2026-11-24 06:00:00');
    $setup = fieldLayoutSetup($this, ['crop_details']);
    $seed = Seed::factory()->for($setup['crop'])->withTranslations()->create();
    $this->getJson('/api/account/farm-crops/'.$setup['cycle_id'])->assertOk()->assertJsonMissingPath('data.seed');
    $this->getJson('/api/account/farm-crops')->assertOk()->assertJsonPath('data.0.id', $setup['cycle_id'])->assertJsonMissingPath('data.0.seed');
    $this->getJson('/api/account/crop-activities/'.$setup['activity']->id.'/smart-actions/crop-details')
        ->assertOk()->assertJsonMissingPath('data.seed')->assertJsonPath('data.activity.id', $setup['activity']->id);
    // No farmer crop references the seed, so it can be deleted once inactive.
    $seed->delete();
    $this->assertModelMissing($seed);
});

test('old edit drafts ignore removed seed attributes and preserve saved JSON and three-step progress', function () {
    $context = cropManagerContext();
    $ready = cropManagerReady($this, $context);
    $this->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();
    $cycle = FarmCropCycle::findOrFail($ready['id']);
    $historical = ['seed' => ['seed_lot_id' => 999, 'rate' => 25, 'price' => 100], ...$cycle->planning_snapshot];
    $cycle->editDraft()->create(['base_revision' => $cycle->revision, 'revision' => 1,
        'wizard_progress' => ['crop_selection' => 'completed', 'boundary' => 'completed', 'review_save' => 'pending', 'seed_sowing' => 'completed'],
        'draft_data' => ['attributes' => [...$cycle->only($cycle->getFillable()), 'seed_lot_id' => 999, 'seed_price_id' => 123,
            'seed_id' => 5, 'seed_source' => 'catalogue', 'seed_quantity' => '12.5', 'seed_quantity_unit' => 'kg', 'seed_notes' => 'Old'],
            'planning_snapshot' => $historical, 'boundary' => null, 'completed_step' => 2]]);
    $response = $this->getJson('/api/account/farm-crops/'.$cycle->id)->assertOk();
    expect(array_keys($response->json('data.wizard_progress')))->toBe(['crop_selection', 'boundary', 'review_save']);
    $this->postJson('/api/account/farm-crops/'.$cycle->id.'/finalize', ['revision' => 1])->assertOk();
    expect($cycle->fresh()->planning_snapshot['seed'])->toBe($historical['seed']);
    $this->assertDatabaseCount('farm_crop_edit_drafts', 0);
});
