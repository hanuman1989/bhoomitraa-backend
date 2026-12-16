<?php

use App\Models\AdminUser;
use App\Models\FertilizerNutrient;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;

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
});

test('soil test standards link to every nutrient dose code but never organic carbon', function () {
    expect(FertilizerNutrient::doseCodes())->toBe(['N', 'P2O5', 'K2O', 'S', 'Zn', 'Fe', 'Mn', 'Cu', 'B', 'Mo', 'Cl', 'Ni', 'Ca', 'Mg']);
});

test('the fertilizer nutrient codes, groups and labels are complete and unchanged', function () {
    $codes = ['N', 'P2O5', 'K2O', 'S', 'Zn', 'Fe', 'Mn', 'Cu', 'B', 'Mo', 'Cl', 'Ni', 'Ca', 'Mg', 'OC'];
    $groups = config('soil_test.fertilizers.groups');
    expect(FertilizerNutrient::codes())->toBe($codes)
        ->and(FertilizerNutrient::contentUnits())->toBe(['percent_ww', 'percent_wv', 'g_per_l'])
        ->and(array_diff(config('soil_test.fertilizers.nutrients'), $groups))->toBe([]);
    foreach (['en', 'hi'] as $locale) {
        foreach ([...array_map(fn (string $code): string => "nutrient_codes.$code", $codes),
            ...array_map(fn (string $group): string => "nutrient_groups.$group", $groups)] as $key) {
            expect(Lang::hasForLocale("fertilizers.$key", $locale))->toBeTrue("$key has no $locale label");
        }
    }
});

test('every nutrient a soil test parameter measures is a dose nutrient', function () {
    $measured = array_filter(array_column(config('soil_test.parameters'), 'nutrient_code'));
    expect($measured)->not->toBeEmpty()->and(array_diff($measured, FertilizerNutrient::doseCodes()))->toBe([]);
});

test('the nutrient options response is exactly the published contract', function (string $locale, string $hash) {
    $admin = AdminUser::factory()->create();
    $response = $this->withToken($admin->createToken('options', ['admin'])->plainTextToken)->withHeader('X-Locale', $locale)
        ->getJson('/api/admin/nutrients/options')->assertOk();
    expect(md5($response->getContent()))->toBe($hash);
})->with([
    'English' => ['en', '9f8e96a0c68eda1c7f43e9cc0064a246'],
    'Hindi' => ['hi', 'c30f176a23072d061fb65c4d84b0e45a'],
]);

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
