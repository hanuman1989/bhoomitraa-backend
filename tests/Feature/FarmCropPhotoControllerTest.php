<?php

use App\Models\CropActivityTemplate;
use App\Models\Farm;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropPhoto;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);
function photoContext(): array
{
    $user = User::factory()->create();
    $farm = Farm::factory()->for($user)->create();
    $cycle = FarmCropCycle::factory()->for($farm)->create(['status' => 'active']);
    $template = CropActivityTemplate::factory()->create(['allow_attachments' => true]);
    $activity = FarmCropActivity::query()->create(['farm_crop_cycle_id' => $cycle->id, 'crop_activity_template_id' => $template->id, 'planned_start_date' => '2020-01-01', 'planned_end_date' => '2020-01-02', 'start_date' => '2020-01-01', 'end_date' => '2020-01-02']);

    return [$user, $user->createToken('photos', ['frontend'])->plainTextToken, $cycle, $activity];
}
test('uploads lists views updates and deletes individual private photographs', function (int $count) {
    Storage::fake('expense-attachments');
    [$user,$token,$cycle,$activity] = photoContext();
    $items = [];
    for ($i = 0; $i < $count; $i++) {
        $items[] = ['image' => UploadedFile::fake()->image('original.jpg'), 'photo_date' => '2020-01-0'.($i + 1), 'notes' => $i === 0 ? 'Growth' : null];
    }
    $response = $this->withToken($token)->post('/api/account/farm-crop-photos', ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'photos' => $items], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount($count, 'data')->assertJsonPath('pagination', null);
    $id = $response->json('data.0.id');
    $photo = FarmCropPhoto::query()->findOrFail($id);
    $path = $photo->image;
    expect($path)->not->toContain('original.jpg')->and($response->json('data.0.image'))->toBe(route('account.farm-crop-photos.image', ['photo' => $id]));
    Storage::disk('expense-attachments')->assertExists($path);
    $this->getJson('/api/account/farm-crop-photos?farm_crop_cycle_id='.$cycle->id.'&activity_id='.$activity->id)->assertOk()->assertJsonPath('pagination.total', $count);
    $this->getJson('/api/account/farm-crop-photos/'.$id)->assertOk();
    $this->get('/api/account/farm-crop-photos/'.$id.'/image')->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->patchJson('/api/account/farm-crop-photos/'.$id, ['photo_date' => '2020-02-01', 'notes' => null])->assertOk()->assertJsonPath('data.notes', null)->assertJsonPath('data.photo_date', '2020-02-01');
    $this->patchJson('/api/account/farm-crop-photos/'.$id, ['image' => 'other.jpg'])->assertUnprocessable();
    $this->patchJson('/api/account/farm-crop-photos/'.$id, ['activity_id' => $activity->id])->assertUnprocessable();
    $this->deleteJson('/api/account/farm-crop-photos/'.$id)->assertOk();
    Storage::disk('expense-attachments')->assertMissing($path);
    $this->assertDatabaseCount('farm_crop_photos', $count - 1);
    $this->assertDatabaseHas('farm_crop_cycles', ['id' => $cycle->id, 'status' => 'active']);
    $this->assertDatabaseHas('farm_crop_activities', ['id' => $activity->id, 'status' => 'pending']);
})->with([1, 3]);
test('rejects invalid nested uploads before storing files', function (string $scenario, string $field) {
    Storage::fake('expense-attachments');
    [, $token,$cycle,$activity] = photoContext();
    $item = ['image' => UploadedFile::fake()->image('crop.png'), 'photo_date' => '2020-01-01'];
    $items = [$item];
    switch ($scenario) {
        case 'empty':$items = [];
            break;
        case 'many':$items = array_fill(0, 6, $item);
            break;
        case 'large':$items[0]['image'] = UploadedFile::fake()->image('large.jpg')->size(5121);
            break;
        case 'pdf':$items[0]['image'] = UploadedFile::fake()->create('file.pdf', 1, 'application/pdf');
            break;
        case 'corrupt':$items[0]['image'] = UploadedFile::fake()->createWithContent('bad.jpg', 'not an image');
            break;
        case 'svg':$items[0]['image'] = UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
            break;
        case 'future':$items[0]['photo_date'] = '2099-01-01';
            break;
        case 'date':$items[0]['photo_date'] = '2020-02-30';
            break;
        case 'notes':$items[0]['notes'] = str_repeat('x', 1001);
            break;
        case 'keys':$items[0]['image_path'] = 'private.jpg';
            break;
    }
    $this->withToken($token)->post('/api/account/farm-crop-photos', ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'photos' => $items], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('farm_crop_photos', 0);
    expect(Storage::disk('expense-attachments')->allFiles())->toBe([]);
})->with([['empty', 'photos'], ['many', 'photos'], ['large', 'photos.0.image'], ['pdf', 'photos.0.image'], ['corrupt', 'photos.0.image'], ['svg', 'photos.0.image'], ['future', 'photos.0.photo_date'], ['date', 'photos.0.photo_date'], ['notes', 'photos.0.notes'], ['keys', 'photos.0']]);
test('enforces ownership activity association and record permissions', function () {
    Storage::fake('expense-attachments');
    [, $token,$cycle,$activity] = photoContext();
    [,,$otherCycle,$otherActivity] = photoContext();
    $payload = ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'photos' => [['image' => UploadedFile::fake()->image('crop.jpg'), 'photo_date' => '2020-01-01']]];
    $this->withToken($token)->post('/api/account/farm-crop-photos', array_replace($payload, ['farm_crop_cycle_id' => $otherCycle->id]), ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post('/api/account/farm-crop-photos', array_replace($payload, ['activity_id' => $otherActivity->id]), ['Accept' => 'application/json'])->assertUnprocessable();
    $activity->template->update(['allow_attachments' => false]);
    $this->post('/api/account/farm-crop-photos', $payload, ['Accept' => 'application/json'])->assertUnprocessable();
    $photo = FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $otherCycle->id, 'activity_id' => $otherActivity->id]);
    $this->getJson('/api/account/farm-crop-photos')->assertJsonCount(0, 'data');
    $this->getJson('/api/account/farm-crop-photos/'.$photo->id)->assertNotFound();
    $this->getJson('/api/account/farm-crop-photos/'.$photo->id.'/image')->assertNotFound();
    $this->patchJson('/api/account/farm-crop-photos/'.$photo->id, ['notes' => 'No'])->assertNotFound();
    $this->deleteJson('/api/account/farm-crop-photos/'.$photo->id)->assertNotFound();
});
test('rolls back an entire batch and cleans its files when persistence fails', function () {
    Storage::fake('expense-attachments');
    [, $token,$cycle,$activity] = photoContext();
    $existing = FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $cycle->id]);
    Storage::disk('expense-attachments')->put($existing->image, 'old');
    $count = 0;
    FarmCropPhoto::creating(function () use (&$count): void {
        if (++$count === 2) {
            throw new RuntimeException('Simulated failure');
        }
    });
    try {
        $this->withToken($token)->post('/api/account/farm-crop-photos', ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'photos' => [['image' => UploadedFile::fake()->image('one.jpg'), 'photo_date' => '2020-01-01'], ['image' => UploadedFile::fake()->image('two.jpg'), 'photo_date' => '2020-01-02']]], ['Accept' => 'application/json'])->assertStatus(500);
        $this->assertDatabaseCount('farm_crop_photos', 1);
        expect(Storage::disk('expense-attachments')->allFiles())->toBe([$existing->image]);
    } finally {
        FarmCropPhoto::flushEventListeners();
    }
});
test('keeps the image when database deletion fails', function () {
    Storage::fake('expense-attachments');
    [, $token,$cycle] = photoContext();
    $photo = FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $cycle->id]);
    Storage::disk('expense-attachments')->put($photo->image, 'old');
    FarmCropPhoto::deleting(function (): void {
        throw new RuntimeException('Simulated failure');
    });
    try {
        $this->withToken($token)->deleteJson('/api/account/farm-crop-photos/'.$photo->id)->assertStatus(500);
        $this->assertDatabaseHas('farm_crop_photos', ['id' => $photo->id]);
        Storage::disk('expense-attachments')->assertExists($photo->image);
    } finally {
        FarmCropPhoto::flushEventListeners();
    }
});
test('preserves photos on cancellation and cleans them during permitted permanent crop deletion', function () {
    Storage::fake('expense-attachments');
    [, $token,$cycle,$activity] = photoContext();
    $photo = FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id]);
    Storage::disk('expense-attachments')->put($photo->image, 'old');
    $this->withToken($token)->deleteJson('/api/account/farm-crops/'.$cycle->id)->assertOk();
    $this->assertDatabaseHas('farm_crop_photos', ['id' => $photo->id]);
    Storage::disk('expense-attachments')->assertExists($photo->image);
    $this->deleteJson('/api/account/farm-crops/'.$cycle->id)->assertOk();
    $this->assertDatabaseMissing('farm_crop_photos', ['id' => $photo->id]);
    Storage::disk('expense-attachments')->assertMissing($photo->image);
});
test('requires authentication and returns localized photo responses', function () {
    $this->getJson('/api/account/farm-crop-photos')->assertUnauthorized();
    [, $token] = photoContext();
    $this->withToken($token)->withHeader('X-Locale', 'hi')->getJson('/api/account/farm-crop-photos')->assertOk()->assertJsonPath('message', __('photos.list', [], 'hi'));
    $this->getJson('/api/account/farm-crop-photos?per_page=101')->assertUnprocessable();
});

test('cleans partial storage when a later file cannot be written', function () {
    Storage::fake('expense-attachments');
    [, $token,$cycle,$activity] = photoContext();
    $real = Storage::disk('expense-attachments');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $writes = 0;
    $disk->shouldReceive('putFileAs')->twice()->andReturnUsing(function ($directory, $file, $filename, $options) use ($real, &$writes) {
        if (++$writes === 2) {
            throw new RuntimeException('Storage failure');
        }

        return $real->putFileAs($directory, $file, $filename, $options);
    });
    $disk->shouldReceive('delete')->andReturnUsing(fn ($path) => $real->delete($path));
    Storage::shouldReceive('disk')->with(config('filesystems.expense_attachments_disk'))->andReturn($disk);
    $this->withToken($token)->post('/api/account/farm-crop-photos', ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'photos' => [['image' => UploadedFile::fake()->image('one.jpg'), 'photo_date' => '2020-01-01'], ['image' => UploadedFile::fake()->image('two.jpg'), 'photo_date' => '2020-01-02']]], ['Accept' => 'application/json'])->assertStatus(500);
    $this->assertDatabaseCount('farm_crop_photos', 0);
    expect($real->allFiles())->toBe([]);
});
test('existing photos remain readable when creation is disabled and historical crops reject new photos', function () {
    Storage::fake('expense-attachments');
    [, $token,$cycle,$activity] = photoContext();
    $photo = FarmCropPhoto::factory()->create(['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id]);
    $activity->template->update(['allow_attachments' => false]);
    $this->withToken($token)->getJson('/api/account/farm-crop-photos/'.$photo->id)->assertOk();
    $this->getJson('/api/account/farm-crop-photos/'.$photo->id.'/image')->assertNotFound();
    $this->patchJson('/api/account/farm-crop-photos/'.$photo->id, ['notes' => 'Existing'])->assertOk();
    $activity->template->update(['allow_attachments' => true]);
    $cycle->forceFill(['status' => 'completed'])->save();
    $this->post('/api/account/farm-crop-photos', ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'photos' => [['image' => UploadedFile::fake()->image('one.jpg'), 'photo_date' => '2020-01-01']]], ['Accept' => 'application/json'])->assertConflict();
    $this->deleteJson('/api/account/farm-crops/'.$cycle->id)->assertConflict();
    $this->assertDatabaseHas('farm_crop_photos', ['id' => $photo->id]);
});
test('photo dates use the configured timeline timezone at midnight', function () {
    Storage::fake('expense-attachments');
    [, $token,$cycle,$activity] = photoContext();
    $this->travelTo('2026-12-11 20:00:00');
    $this->withToken($token)->post('/api/account/farm-crop-photos', ['farm_crop_cycle_id' => $cycle->id, 'activity_id' => $activity->id, 'photos' => [['image' => UploadedFile::fake()->image('one.jpg'), 'photo_date' => '2026-12-12']]], ['Accept' => 'application/json'])->assertCreated();
});
