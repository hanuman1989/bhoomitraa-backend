<?php

use App\Models\Farm;
use App\Models\FarmCropCycle;
use App\Models\FarmCropExpense;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

function expenseFarmer(): array
{
    $farmer = User::factory()->create();

    return [$farmer, $farmer->createToken('expense', ['frontend'])->plainTextToken];
}

test('returns the global expense category master in display order', function () {
    [, $token] = expenseFarmer();

    $this->withToken($token)->getJson('/api/account/expense-categories')
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('pagination', null)
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('data.0.key', 'seeds')
        ->assertJsonPath('data.3.key', 'machinery_rental')
        ->assertJsonPath('data.14.key', 'soil_testing');
});

test('creates lists shows updates and permanently deletes an owned expense', function () {
    Storage::fake('expense-attachments');
    [$farmer, $token] = expenseFarmer();
    $farm = Farm::factory()->for($farmer)->create();
    $cycle = FarmCropCycle::factory()->for($farm)->create();

    $created = $this->withToken($token)->postJson('/api/account/farm-crop-expenses', [
        'farm_crop_cycle_id' => $cycle->id,
        'expense_category' => 'seeds',
        'amount' => '1250.50',
        'expense_date' => '2026-12-11',
        'notes' => 'Seed purchase',
    ])->assertCreated()->assertJsonPath('status', true)
        ->assertJsonPath('data.amount', '1250.50')
        ->assertJsonPath('data.category.key', 'seeds')
        ->assertJsonPath('data.attachments', []);

    $expenseId = $created->json('data.id');

    $this->withToken($token)->getJson('/api/account/farm-crop-expenses')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('pagination.total', 1);

    $this->withToken($token)->patchJson('/api/account/farm-crop-expenses/'.$expenseId, [
        'amount' => '1300',
        'notes' => null,
    ])->assertOk()->assertJsonPath('data.amount', '1300.00')->assertJsonPath('data.notes', null);

    $this->withToken($token)->deleteJson('/api/account/farm-crop-expenses/'.$expenseId)
        ->assertOk()->assertJsonPath('status', true)->assertJsonPath('data', null);

    expect(FarmCropExpense::query()->find($expenseId))->toBeNull();
});

test('stores and removes private attachments and hides another farmers expense', function () {
    Storage::fake('expense-attachments');
    [$farmer, $token] = expenseFarmer();
    $farm = Farm::factory()->for($farmer)->create();
    $cycle = FarmCropCycle::factory()->for($farm)->create();
    [$other, $otherToken] = expenseFarmer();
    $otherFarm = Farm::factory()->for($other)->create();
    $otherCycle = FarmCropCycle::factory()->for($otherFarm)->create();
    expect((int) $otherCycle->farm->user_id)->toBe((int) $other->id);
    expect(FarmCropCycle::query()->ownedBy((int) $other->id)->find($otherCycle->id))->not->toBeNull();

    $created = $this->withToken($token)->post(
        '/api/account/farm-crop-expenses',
        [
            'farm_crop_cycle_id' => $cycle->id,
            'expense_category' => 'machinery_rental',
            'amount' => '800',
            'expense_date' => '2026-12-11',
            'attachments' => [UploadedFile::fake()->image('tractor.jpg')],
        ],
    )->assertCreated();

    $expenseId = $created->json('data.id');
    $attachmentId = $created->json('data.attachments.0.id');
    expect(Storage::disk('expense-attachments')->allFiles())->not->toBeEmpty();

    $this->withToken($token)->getJson('/api/account/farm-crop-expenses/'.$expenseId.'/attachments/'.$attachmentId)
        ->assertOk();

    $foreign = FarmCropExpense::query()->create([
        'farm_crop_cycle_id' => $otherCycle->id,
        'expense_category' => 'other',
        'amount' => '50.00',
        'expense_date' => '2026-12-11',
        'notes' => null,
    ]);

    $this->withToken($token)->getJson('/api/account/farm-crop-expenses/'.$foreign->id)->assertNotFound();
    $this->withToken($token)->patchJson('/api/account/farm-crop-expenses/'.$expenseId, [
        'remove_attachment_ids' => [$attachmentId],
    ])->assertOk()->assertJsonCount(0, 'data.attachments');
});

test('rejects invalid category and another farmers crop cycle', function () {
    [$farmer, $token] = expenseFarmer();
    $farm = Farm::factory()->for($farmer)->create();
    $cycle = FarmCropCycle::factory()->for($farm)->create();
    $other = User::factory()->create();
    $otherFarm = Farm::factory()->for($other)->create();
    $otherCycle = FarmCropCycle::factory()->for($otherFarm)->create();

    $this->withToken($token)->postJson('/api/account/farm-crop-expenses', [
        'farm_crop_cycle_id' => $cycle->id,
        'expense_category' => 'unknown',
        'amount' => '10',
        'expense_date' => '2026-12-11',
    ])->assertUnprocessable()->assertJsonValidationErrors(['expense_category']);

    $this->withToken($token)->postJson('/api/account/farm-crop-expenses', [
        'farm_crop_cycle_id' => $otherCycle->id,
        'expense_category' => 'seeds',
        'amount' => '10',
        'expense_date' => '2026-12-11',
    ])->assertUnprocessable()->assertJsonValidationErrors(['farm_crop_cycle_id']);
});
