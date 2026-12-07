<?php

use App\Models\SoilTreatment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../SoilTreatmentFixtures.php';

uses(LazilyRefreshDatabase::class);

test('treatment images preserve omitted lists and support mixed upload reorder replacement and primary selection', function () {
    Storage::fake('public');
    $treatment = SoilTreatment::factory()->create();
    $this->withToken(treatmentAdminToken());
    $first = $this->post('/api/admin/soil-treatments/'.$treatment->id.'/step-2', [
        ...treatmentWritePayload($treatment), '_method' => 'PATCH',
        'images' => ['one' => UploadedFile::fake()->image('one.jpg'), 'two' => UploadedFile::fake()->image('two.webp')],
        'image_order' => ['new:two', 'new:one'],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.images.0.is_primary', true)
        ->assertJsonPath('data.images.0.sort_order', 0)->assertJsonPath('data.images.1.sort_order', 1)->json('data.images');
    $primaryId = $first[0]['id'];
    $retainedId = $first[1]['id'];
    $oldPath = $treatment->images()->findOrFail($primaryId)->image;
    $retainedPath = $treatment->images()->findOrFail($retainedId)->image;
    $this->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-2', treatmentWritePayload($treatment))
        ->assertOk()->assertJsonCount(2, 'data.images');
    $this->post('/api/admin/soil-treatments/'.$treatment->id.'/step-2', [
        ...treatmentWritePayload($treatment), '_method' => 'PATCH', 'remove_image_ids' => [$primaryId],
        'images' => ['fresh' => UploadedFile::fake()->image('fresh.png')],
        'image_order' => ['id:'.$retainedId, 'new:fresh'],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.primary_image.id', $retainedId)
        ->assertJsonPath('data.images.1.sort_order', 1);

    Storage::disk('public')->assertMissing($oldPath);
    Storage::disk('public')->assertExists($retainedPath);
    expect(Storage::disk('public')->allFiles('soil-treatments/'.$treatment->id))->toHaveCount(2);
});

test('foreign image IDs malformed manifests duplicates and excessive total counts are rejected', function (string $mode) {
    Storage::fake('public');
    $treatment = SoilTreatment::factory()->create();
    $other = SoilTreatment::factory()->create();
    $image = $other->images()->create(['image' => 'soil-treatments/'.$other->id.'/other.jpg', 'sort_order' => 0]);
    $changes = match ($mode) {
        'foreign retain' => ['retain_image_ids' => [$image->id]],
        'foreign remove' => ['remove_image_ids' => [$image->id]],
        'foreign order' => ['image_order' => ['id:'.$image->id]],
        'duplicate order' => ['image_order' => ['new:a', 'new:a']],
        'too many' => ['images' => array_map(fn (int $i): UploadedFile => UploadedFile::fake()->image('image-'.$i.'.jpg'), range(1, 9))],
    };
    $this->withToken(treatmentAdminToken())->post('/api/admin/soil-treatments/'.$treatment->id.'/step-2', [
        ...treatmentWritePayload($treatment, $changes), '_method' => 'PATCH',
    ], ['Accept' => 'application/json'])->assertUnprocessable();

    $this->assertModelExists($image);
    expect($treatment->fresh()->completed_step)->toBe(1);
    Storage::disk('public')->assertDirectoryEmpty('soil-treatments/'.$treatment->id);
})->with(['foreign retain', 'foreign remove', 'foreign order', 'duplicate order', 'too many']);

test('invalid treatment image files cannot advance the workflow', function (string $mode) {
    Storage::fake('public');
    $treatment = SoilTreatment::factory()->create();
    $file = match ($mode) {
        'corrupt' => UploadedFile::fake()->createWithContent('broken.jpg', 'Not an image'),
        'svg' => UploadedFile::fake()->createWithContent('script.svg', '<svg><script>alert(1)</script></svg>'),
        'oversize' => UploadedFile::fake()->image('large.png')->size(5121),
        'gif' => UploadedFile::fake()->image('unsupported.gif'),
    };

    $this->withToken(treatmentAdminToken())->post('/api/admin/soil-treatments/'.$treatment->id.'/step-2', [
        ...treatmentWritePayload($treatment), '_method' => 'PATCH', 'images' => [$file],
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('images.0');

    $this->assertDatabaseCount('soil_treatment_images', 0);
    expect($treatment->fresh()->completed_step)->toBe(1);
})->with(['corrupt', 'svg', 'oversize', 'gif']);

test('failed image persistence restores the old gallery progress and files', function () {
    Storage::fake('public');
    $treatment = SoilTreatment::factory()->create();
    $path = 'soil-treatments/'.$treatment->id.'/old.jpg';
    Storage::disk('public')->put($path, 'Old content');
    $image = $treatment->images()->create(['image' => $path, 'sort_order' => 0]);
    Event::listen('eloquent.updating: '.SoilTreatment::class, function (): void {
        throw new RuntimeException('Simulated final database failure.');
    });

    $this->withToken(treatmentAdminToken())->post('/api/admin/soil-treatments/'.$treatment->id.'/step-2', [
        ...treatmentWritePayload($treatment), '_method' => 'PATCH', 'retain_image_ids' => [],
        'images' => ['new' => UploadedFile::fake()->image('new.jpg')], 'image_order' => ['new:new'],
    ], ['Accept' => 'application/json'])->assertInternalServerError();

    $this->assertModelExists($image);
    expect($treatment->fresh()->completed_step)->toBe(1);
    Storage::disk('public')->assertExists($path);
    expect(Storage::disk('public')->allFiles('soil-treatments/'.$treatment->id))->toBe([$path]);
});

test('outer rollback removes staged treatment images and preserves old media', function () {
    Storage::fake('public');
    $treatment = SoilTreatment::factory()->create();
    $path = 'soil-treatments/'.$treatment->id.'/old.jpg';
    Storage::disk('public')->put($path, 'Old content');
    $old = $treatment->images()->create(['image' => $path, 'sort_order' => 0]);
    $token = treatmentAdminToken();
    DB::beginTransaction();
    try {
        $this->withToken($token)->post('/api/admin/soil-treatments/'.$treatment->id.'/step-2', [
            ...treatmentWritePayload($treatment), '_method' => 'PATCH', 'retain_image_ids' => [],
            'images' => ['new' => UploadedFile::fake()->image('new.jpg')],
        ], ['Accept' => 'application/json'])->assertOk();
        $newPath = $treatment->images()->sole()->image;
        Storage::disk('public')->assertExists($path);
        Storage::disk('public')->assertExists($newPath);
    } finally {
        DB::rollBack();
    }

    $this->assertModelExists($old);
    Storage::disk('public')->assertExists($path);
    Storage::disk('public')->assertMissing($newPath);
});

test('image ordering edits retain approval while actual replacement requires re-verification', function () {
    Storage::fake('public');
    $treatment = SoilTreatment::factory()->published()->create();
    foreach (['first.jpg', 'second.jpg'] as $position => $name) {
        $path = 'soil-treatments/'.$treatment->id.'/'.$name;
        Storage::disk('public')->put($path, 'Content');
        $treatment->images()->create(['image' => $path, 'sort_order' => $position]);
    }
    $ids = $treatment->images()->pluck('id')->all();
    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-2', treatmentWritePayload($treatment, [
        'image_order' => ['id:'.$ids[1], 'id:'.$ids[0]],
    ]))->assertOk()->assertJsonPath('data.verification_status', 'verified')->assertJsonPath('data.requested_is_active', true)
        ->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.is_active', true);

    $this->post('/api/admin/soil-treatments/'.$treatment->id.'/step-2', [
        ...treatmentWritePayload($treatment), '_method' => 'PATCH', 'images' => ['new' => UploadedFile::fake()->image('new.jpg')],
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.verification_status', 'pending')
        ->assertJsonPath('data.requested_is_active', false)->assertJsonPath('data.setup_status', 'completed')->assertJsonPath('data.is_active', false);
});

test('invalid image requests preserve the publication state of a completed record', function () {
    Storage::fake('public');
    $treatment = SoilTreatment::factory()->published()->create();

    $this->withToken(treatmentAdminToken())->patchJson('/api/admin/soil-treatments/'.$treatment->id.'/step-2',
        treatmentWritePayload($treatment, ['image_order' => ['id:9999']]))->assertUnprocessable();

    $this->assertDatabaseHas('soil_treatments', ['id' => $treatment->id, 'setup_status' => 'completed', 'is_active' => true, 'completed_step' => 5]);
});
