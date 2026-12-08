<?php

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(LazilyRefreshDatabase::class);

test('global nutrient options require an admin bearer token', function () {
    $this->getJson('/api/admin/nutrients/options')->assertUnauthorized()->assertExactJson([
        'status' => false, 'data' => null, 'pagination' => null, 'message' => 'Unauthenticated.',
    ]);
});

test('global nutrient options reject farmer tokens inactive admins and missing admin abilities', function (string $identity) {
    $user = $identity === 'farmer' ? User::factory()->create() : AdminUser::factory()->create(['status' => $identity !== 'inactive']);
    $response = $this->withToken($user->createToken('options', [$identity === 'ability' ? 'frontend' : 'admin'])->plainTextToken)
        ->getJson('/api/admin/nutrients/options');
    $identity === 'farmer' ? $response->assertUnauthorized() : $response->assertForbidden();
})->with(['farmer', 'inactive', 'ability']);

test('all active administrators can reuse nutrient options independently of module management gates', function (bool $superUser) {
    $admin = AdminUser::factory()->create(['is_super_user' => $superUser]);
    Gate::define('manage-crops', fn (Authenticatable $user): bool => false);
    Gate::define('manage-fertilizers', fn (Authenticatable $user): bool => false);
    $this->withToken($admin->createToken('options', ['admin'])->plainTextToken)->getJson('/api/admin/nutrients/options')
        ->assertOk()->assertJsonCount(15, 'data.nutrient_codes')->assertJsonCount(4, 'data.nutrient_groups');
})->with([false, true]);

test('global options preserve all existing groups and nutrient mappings and expose group wise choices', function () {
    $admin = AdminUser::factory()->create();
    $response = $this->withToken($admin->createToken('options', ['admin'])->plainTextToken)->getJson('/api/admin/nutrients/options')->assertOk()
        ->assertJsonPath('pagination', null)->assertJsonPath('message', 'Nutrient options retrieved successfully.');
    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message']);
    $groups = [
        ['value' => 'primary', 'label' => 'Primary Nutrients'],
        ['value' => 'secondary', 'label' => 'Secondary Nutrients'],
        ['value' => 'micronutrient', 'label' => 'Micronutrients'],
        ['value' => 'organic', 'label' => 'Organic Composition'],
    ];
    $expected = ['primary' => ['N', 'P2O5', 'K2O'], 'secondary' => ['S', 'Ca', 'Mg'],
        'micronutrient' => ['Zn', 'Fe', 'Mn', 'Cu', 'B', 'Mo', 'Cl', 'Ni'], 'organic' => ['OC']];
    expect($response->json('data.nutrient_groups'))->toBe($groups);
    $flat = array_column($response->json('data.nutrient_codes'), null, 'value');
    foreach ($expected as $group => $codes) {
        $items = $response->json('data.nutrients_by_group.'.$group);
        expect(array_column($items, 'value'))->toBe($codes);
        foreach ($items as $item) {
            expect($item)->toBe($flat[$item['value']]);
            expect($item['group'])->toBe($group);
        }
    }
    $legacy = $this->getJson('/api/admin/fertilizer-recommendations/options')->assertOk();
    foreach (['nutrient_codes', 'nutrient_groups', 'nutrients_by_group'] as $field) {
        expect($legacy->json('data.'.$field))->toBe($response->json('data.'.$field));
    }
    $configuration = $this->getJson('/api/admin/fertilizer-recommendations/configuration')->assertOk();
    expect($configuration->json('data.nutrient_groups'))->toBe($groups);
    expect(array_column($configuration->json('data.nutrient_codes'), 'value'))->not->toContain('OC');
    expect($configuration->json('data.nutrients_by_group.organic'))->toBe([]);
    foreach (['primary', 'secondary', 'micronutrient'] as $group) {
        expect($configuration->json('data.nutrients_by_group.'.$group))->toBe($response->json('data.nutrients_by_group.'.$group));
    }
});

test('shared nutrient options use the existing Hindi group labels', function () {
    $admin = AdminUser::factory()->create();
    $response = $this->withToken($admin->createToken('options', ['admin'])->plainTextToken)->withHeader('X-Locale', 'hi')
        ->getJson('/api/admin/nutrients/options')->assertOk()
        ->assertJsonPath('data.nutrient_codes.0.label', 'नाइट्रोजन (N)')
        ->assertJsonPath('data.nutrients_by_group.organic.0.label', 'जैविक कार्बन (OC)')
        ->assertJsonPath('message', 'पोषक तत्व विकल्प सफलतापूर्वक प्राप्त हुए।');
    expect($response->json('data.nutrient_groups'))->toBe([
        ['value' => 'primary', 'label' => 'प्राथमिक पोषक तत्व'],
        ['value' => 'secondary', 'label' => 'द्वितीयक पोषक तत्व'],
        ['value' => 'micronutrient', 'label' => 'सूक्ष्म पोषक तत्व'],
        ['value' => 'organic', 'label' => 'जैविक संघटन'],
    ]);
});
