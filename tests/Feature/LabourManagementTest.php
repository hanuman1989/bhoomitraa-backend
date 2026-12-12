<?php

use App\Models\CropActivityTemplate;
use App\Models\Farm;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropExpense;
use App\Models\FarmCropLabour;
use App\Models\LabourContact;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);
function labourSetup(): array
{
    $user = User::factory()->create();
    $farm = Farm::factory()->for($user)->create();
    $cycle = FarmCropCycle::factory()->for($farm)->create();

    return [$user, $user->createToken('labour', ['frontend'])->plainTextToken, $cycle];
}
test('contact CRUD scopes ownership and searches names and mobiles', function () {
    [$user,$token] = labourSetup();
    $this->withToken($token);
    $id = $this->postJson('/api/account/labour-contacts', ['name' => ' Ramesh ', 'mobile_number' => '9876543210', 'user_id' => 999])->assertCreated()->assertJsonPath('data.name', 'Ramesh')->json('data.id');
    $this->assertDatabaseHas('labour_contacts', ['id' => $id, 'user_id' => $user->id]);
    $this->getJson('/api/account/labour-contacts?keyword=Ramesh')->assertOk()->assertJsonPath('pagination.total', 1);
    $this->getJson('/api/account/labour-contacts?keyword=9876')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/account/labour-contacts?keyword=%25')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/account/labour-contacts/'.$id)->assertOk();
    $this->patchJson('/api/account/labour-contacts/'.$id, ['name' => 'Updated', 'mobile_number' => null])->assertOk()->assertJsonPath('data.mobile_number', null);
    $other = LabourContact::factory()->create();
    $this->getJson('/api/account/labour-contacts/'.$other->id)->assertNotFound();
    $this->patchJson('/api/account/labour-contacts/'.$other->id, ['name' => 'No'])->assertNotFound();
    $this->deleteJson('/api/account/labour-contacts/'.$other->id)->assertNotFound();
    $this->deleteJson('/api/account/labour-contacts/'.$id)->assertOk();
    $this->assertDatabaseMissing('labour_contacts', ['id' => $id]);
});
test('creates labour with each contact option and deletes linked financial records on deletion', function (string $option) {
    [$user,$token,$cycle] = labourSetup();
    $this->withToken($token);
    $contact = match ($option) {
        'existing' => ['labour_contact_id' => LabourContact::factory()->for($user)->create()->id], 'new' => ['labour_contact' => ['name' => 'Worker']], default => []
    };
    $data = $this->postJson('/api/account/farm-crop-labours', ['farm_crop_cycle_id' => $cycle->id, 'work_date' => '2020-01-01', 'amount' => '500', 'payment_date' => '2020-01-02'] + $contact)->assertCreated()->assertJsonPath('data.amount', '500.00')->assertJsonPath('data.payment_date', '2020-01-02')->json('data');
    $this->getJson('/api/account/farm-crop-labours?farm_crop_cycle_id='.$cycle->id)->assertOk()->assertJsonPath('pagination.total', 1);
    $this->getJson('/api/account/farm-crop-labours/'.$data['id'])->assertOk();
    $this->patchJson('/api/account/farm-crop-labours/'.$data['id'], ['amount' => '600.25', 'payment_date' => '2020-01-03'])->assertOk()->assertJsonPath('data.amount', '600.25');
    $this->assertDatabaseHas('farm_crop_expenses', ['id' => $data['farm_crop_expense_id'], 'amount' => '600.25', 'expense_category' => 'labour']);
    $this->deleteJson('/api/account/farm-crop-expenses/'.$data['farm_crop_expense_id'])->assertUnprocessable();
    $this->patchJson('/api/account/farm-crop-expenses/'.$data['farm_crop_expense_id'], ['expense_category' => 'seeds'])->assertUnprocessable();
    $this->patchJson('/api/account/farm-crop-expenses/'.$data['farm_crop_expense_id'], ['expense_date' => '2019-12-31'])->assertUnprocessable();
    $this->patchJson('/api/account/farm-crop-labours/'.$data['id'], ['payment_date' => '2019-12-31'])->assertUnprocessable();
    $this->deleteJson('/api/account/farm-crop-labours/'.$data['id'])->assertOk();
    $this->assertDatabaseMissing('farm_crop_expenses', ['id' => $data['farm_crop_expense_id']]);
    $this->assertDatabaseMissing('farm_crop_labours', ['id' => $data['id']]);
})->with(['existing', 'new', 'none']);
test('links an expense once and protects contact history', function () {
    [$user,$token,$cycle] = labourSetup();
    $this->withToken($token);
    $contact = LabourContact::factory()->for($user)->create();
    $expense = FarmCropExpense::query()->create(['farm_crop_cycle_id' => $cycle->id, 'expense_category' => 'labour', 'amount' => '300', 'expense_date' => '2020-01-02']);
    $payload = ['farm_crop_cycle_id' => $cycle->id, 'farm_crop_expense_id' => $expense->id, 'work_date' => '2020-01-01', 'labour_contact_id' => $contact->id];
    $this->postJson('/api/account/farm-crop-labours', $payload)->assertCreated();
    $this->postJson('/api/account/farm-crop-labours', $payload)->assertUnprocessable()->assertJsonValidationErrors('farm_crop_expense_id');
    $this->deleteJson('/api/account/labour-contacts/'.$contact->id)->assertUnprocessable();
    $this->assertDatabaseCount('farm_crop_expenses', 1);
});
test('rejects invalid payments dates and conflicting contact choices without writing', function (array $override, string $field) {
    [, $token,$cycle] = labourSetup();
    $this->withToken($token);
    $this->postJson('/api/account/farm-crop-labours', array_replace(['farm_crop_cycle_id' => $cycle->id, 'work_date' => '2020-01-01', 'amount' => '10', 'payment_date' => '2020-01-02'], $override))->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('farm_crop_labours', 0);
    $this->assertDatabaseCount('farm_crop_expenses', 0);
})->with([
    'zero' => [['amount' => 0], 'amount'], 'precision' => [['amount' => '1.001'], 'amount'], 'negative' => [['amount' => -1], 'amount'], 'bad date' => [['work_date' => '2020-02-30'], 'work_date'], 'future' => [['work_date' => '2099-01-01'], 'work_date'], 'after payment' => [['work_date' => '2020-01-03'], 'work_date'], 'missing amount' => [['amount' => null], 'amount'], 'empty contact' => [['labour_contact' => []], 'labour_contact.name'],
]);
test('rejects foreign contacts cycles expenses and mismatched activities', function () {
    [$user,$token,$cycle] = labourSetup();
    [$other,,$otherCycle] = labourSetup();
    $this->withToken($token);
    $contact = LabourContact::factory()->for($other)->create();
    $base = ['farm_crop_cycle_id' => $cycle->id, 'work_date' => '2020-01-01', 'amount' => '10', 'payment_date' => '2020-01-02'];
    $this->postJson('/api/account/farm-crop-labours', $base + ['labour_contact_id' => $contact->id])->assertUnprocessable();
    $this->postJson('/api/account/farm-crop-labours', array_replace($base, ['farm_crop_cycle_id' => $otherCycle->id]))->assertUnprocessable();
    $expense = FarmCropExpense::query()->create(['farm_crop_cycle_id' => $otherCycle->id, 'expense_category' => 'labour', 'amount' => 10, 'expense_date' => '2020-01-02']);
    $this->postJson('/api/account/farm-crop-labours', ['farm_crop_cycle_id' => $cycle->id, 'farm_crop_expense_id' => $expense->id, 'work_date' => '2020-01-01'])->assertUnprocessable();
    $labour = FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $otherCycle->id]);
    $this->getJson('/api/account/farm-crop-labours/'.$labour->id)->assertNotFound();
    $this->patchJson('/api/account/farm-crop-labours/'.$labour->id, ['notes' => 'No'])->assertNotFound();
    $this->deleteJson('/api/account/farm-crop-labours/'.$labour->id)->assertNotFound();
    $this->getJson('/api/account/farm-crop-labours')->assertJsonCount(0, 'data');
});
test('requires authentication for labour resources', function () {
    $this->getJson('/api/account/labour-contacts')->assertUnauthorized();
    $this->getJson('/api/account/farm-crop-labours')->assertUnauthorized();
});
test('rolls back new contacts and expenses when labour persistence fails', function () {
    [, $token,$cycle] = labourSetup();
    FarmCropLabour::creating(function (): void {
        throw new RuntimeException('Simulated failure');
    });
    try {
        $this->withToken($token)->postJson('/api/account/farm-crop-labours', ['farm_crop_cycle_id' => $cycle->id, 'labour_contact' => ['name' => 'Worker'], 'work_date' => '2020-01-01', 'amount' => '10', 'payment_date' => '2020-01-02'])->assertStatus(500);
        $this->assertDatabaseCount('labour_contacts', 0);
        $this->assertDatabaseCount('farm_crop_expenses', 0);
        $this->assertDatabaseCount('farm_crop_labours', 0);
    } finally {
        FarmCropLabour::flushEventListeners();
    }
});

test('enforces activity and category matching when linking expenses', function () {
    [, $token,$cycle] = labourSetup();
    [,,$otherCycle] = labourSetup();
    $this->withToken($token);
    $template = CropActivityTemplate::factory()->create();
    $activity = FarmCropActivity::query()->create(['farm_crop_cycle_id' => $cycle->id, 'crop_activity_template_id' => $template->id, 'planned_start_date' => '2020-01-01', 'planned_end_date' => '2020-01-02', 'start_date' => '2020-01-01', 'end_date' => '2020-01-02']);
    $base = ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'work_date' => '2020-01-01', 'amount' => '10', 'payment_date' => '2020-01-02'];
    $this->postJson('/api/account/farm-crop-labours', array_replace($base, ['farm_crop_cycle_id' => $otherCycle->id]))->assertUnprocessable()->assertJsonValidationErrors('activity_id');
    $expense = FarmCropExpense::query()->create(['farm_crop_cycle_id' => $cycle->id, 'expense_category' => 'seeds', 'amount' => 10, 'expense_date' => '2020-01-02']);
    $link = ['farm_crop_cycle_id' => $cycle->id, 'farm_crop_expense_id' => $expense->id, 'work_date' => '2020-01-01'];
    $this->postJson('/api/account/farm-crop-labours', $link)->assertUnprocessable()->assertJsonValidationErrors('farm_crop_expense_id');
    $expense->update(['expense_category' => 'labour', 'activity_id' => $activity->id]);
    $this->postJson('/api/account/farm-crop-labours', $link)->assertUnprocessable()->assertJsonValidationErrors('farm_crop_expense_id');
    $this->postJson('/api/account/farm-crop-labours', $link + ['activity_id' => $activity->id, 'amount' => '50'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson('/api/account/farm-crop-labours', $link + ['activity_id' => $activity->id])->assertCreated();
});
test('partial updates preserve associations and deleting labour removes expense files', function () {
    Storage::fake('expense-attachments');
    [$user,$token,$cycle] = labourSetup();
    $this->withToken($token);
    $contact = LabourContact::factory()->for($user)->create(['name' => 'Worker']);
    $labour = FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $cycle->id, 'labour_contact_id' => $contact->id, 'work_date' => '2020-01-01']);
    $expense = $labour->expense;
    Storage::disk('expense-attachments')->put('receipt.pdf', 'receipt');
    $expense->attachments()->create(['image' => 'receipt.pdf', 'sort_order' => 0]);
    $this->patchJson('/api/account/farm-crop-labours/'.$labour->id, ['notes' => 'Changed', 'labour_contact_id' => null])->assertOk()->assertJsonPath('data.labour_contact', null);
    $this->assertDatabaseHas('labour_contacts', ['id' => $contact->id, 'name' => 'Worker']);
    $this->patchJson('/api/account/farm-crop-labours/'.$labour->id, ['farm_crop_cycle_id' => $cycle->id])->assertUnprocessable();
    $this->deleteJson('/api/account/farm-crop-labours/'.$labour->id)->assertOk();
    $this->assertDatabaseMissing('farm_crop_expense_attachments', ['farm_crop_expense_id' => $expense->id, 'image' => 'receipt.pdf']);
    Storage::disk('expense-attachments')->assertMissing('receipt.pdf');
    $this->deleteJson('/api/account/labour-contacts/'.$contact->id)->assertOk();
    $this->deleteJson('/api/account/farm-crop-expenses/'.$expense->id)->assertNotFound();
});
test('localizes labour responses and validates pagination and mobile numbers', function () {
    [, $token] = labourSetup();
    $this->withToken($token);
    $this->withHeader('X-Locale', 'hi')->getJson('/api/account/labour-contacts')->assertOk()->assertJsonPath('message', __('labour.contacts_list', [], 'hi'));
    $this->getJson('/api/account/labour-contacts?per_page=101')->assertUnprocessable();
    $this->getJson('/api/account/farm-crop-labours?page=0')->assertUnprocessable();
    $this->postJson('/api/account/labour-contacts', ['name' => 'Worker', 'mobile_number' => '123'])->assertUnprocessable()->assertJsonValidationErrors('mobile_number');
    $this->postJson('/api/account/labour-contacts', ['name' => ' '])->assertUnprocessable()->assertJsonValidationErrors('name');
});

test('deletes a previously linked expense while preserving contact and unrelated records', function () {
    [$user, $token, $cycle] = labourSetup();
    $contact = LabourContact::factory()->for($user)->create();
    $expense = FarmCropExpense::query()->create(['farm_crop_cycle_id' => $cycle->id, 'expense_category' => 'labour', 'amount' => 100, 'expense_date' => '2020-01-02']);
    $other = FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $cycle->id, 'labour_contact_id' => $contact->id]);
    $created = $this->withToken($token)->postJson('/api/account/farm-crop-labours', ['farm_crop_cycle_id' => $cycle->id, 'farm_crop_expense_id' => $expense->id, 'labour_contact_id' => $contact->id, 'work_date' => '2020-01-01'])->assertCreated()->json('data.id');
    $this->deleteJson('/api/account/farm-crop-expenses/'.$expense->id)->assertUnprocessable()->assertJsonPath('errors.expense.0', __('labour.expense_in_use'));
    $this->withHeader('X-Locale', 'hi')->deleteJson('/api/account/farm-crop-labours/'.$created)->assertOk()->assertJsonPath('message', __('labour.labour_deleted', [], 'hi'));
    $this->assertDatabaseMissing('farm_crop_expenses', ['id' => $expense->id]);
    $this->assertDatabaseHas('labour_contacts', ['id' => $contact->id]);
    $this->assertDatabaseHas('farm_crop_labours', ['id' => $other->id]);
    $this->assertDatabaseHas('farm_crop_expenses', ['id' => $other->farm_crop_expense_id]);
    $this->assertDatabaseHas('farm_crop_cycles', ['id' => $cycle->id, 'status' => $cycle->status]);
});

test('rolls back labour deletion and keeps files when expense deletion fails', function () {
    Storage::fake('expense-attachments');
    [, $token, $cycle] = labourSetup();
    $labour = FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $cycle->id]);
    $expense = $labour->expense;
    Storage::disk('expense-attachments')->put('rollback.pdf', 'receipt');
    $expense->attachments()->create(['image' => 'rollback.pdf', 'sort_order' => 0]);
    FarmCropExpense::deleting(function (): void {
        throw new RuntimeException('Simulated database failure');
    });
    try {
        $this->withToken($token)->deleteJson('/api/account/farm-crop-labours/'.$labour->id)->assertStatus(500);
        $this->assertDatabaseHas('farm_crop_labours', ['id' => $labour->id]);
        $this->assertDatabaseHas('farm_crop_expenses', ['id' => $expense->id]);
        $this->assertDatabaseHas('farm_crop_expense_attachments', ['farm_crop_expense_id' => $expense->id]);
        Storage::disk('expense-attachments')->assertExists('rollback.pdf');
    } finally {
        FarmCropExpense::flushEventListeners();
    }
});

test('rejects deletion when the linked expense has a different cycle or activity', function (string $field) {
    [, $token, $cycle] = labourSetup();
    $labour = FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $cycle->id]);
    if ($field === 'cycle') {
        $other = FarmCropCycle::factory()->create();
        $labour->expense->update(['farm_crop_cycle_id' => $other->id]);
    } else {
        $template = CropActivityTemplate::factory()->create();
        $activity = FarmCropActivity::query()->create(['farm_crop_cycle_id' => $cycle->id, 'crop_activity_template_id' => $template->id, 'planned_start_date' => '2020-01-01', 'planned_end_date' => '2020-01-02', 'start_date' => '2020-01-01', 'end_date' => '2020-01-02']);
        $labour->expense->update(['activity_id' => $activity->id]);
    }
    $response = $this->withToken($token)->deleteJson('/api/account/farm-crop-labours/'.$labour->id);
    expect(in_array($response->status(), [404, 422], true))->toBeTrue();
    $this->assertDatabaseHas('farm_crop_labours', ['id' => $labour->id]);
    $this->assertDatabaseHas('farm_crop_expenses', ['id' => $labour->farm_crop_expense_id]);
})->with(['cycle', 'activity']);

test('logs file cleanup failure after committing labour and expense deletion', function () {
    [, $token, $cycle] = labourSetup();
    $labour = FarmCropLabour::factory()->create(['farm_crop_cycle_id' => $cycle->id]);
    $labour->expense->attachments()->create(['image' => 'failed.pdf', 'sort_order' => 0]);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->once()->with('failed.pdf')->andThrow(new RuntimeException('Storage unavailable'));
    Storage::shouldReceive('disk')->with(config('filesystems.expense_attachments_disk'))->andReturn($disk);
    Log::spy();
    $this->withToken($token)->deleteJson('/api/account/farm-crop-labours/'.$labour->id)->assertOk();
    $this->assertDatabaseMissing('farm_crop_labours', ['id' => $labour->id]);
    $this->assertDatabaseMissing('farm_crop_expenses', ['id' => $labour->farm_crop_expense_id]);
    Log::shouldHaveReceived('warning')->once();
});
