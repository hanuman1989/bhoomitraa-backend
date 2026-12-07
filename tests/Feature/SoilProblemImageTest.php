<?php

use App\Models\AdminUser;
use App\Models\SoilProblem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

function soilProblemImageToken(): string
{
    return AdminUser::factory()->create()->createToken('media-test', ['admin'])->plainTextToken;
}

test('soil problem images use one generated public file and replace remove and delete after commit', function () {
    Storage::fake('public', ['url' => 'https://media.example.test']);
    $problem = SoilProblem::factory()->withTranslations()->create();
    $this->withToken(soilProblemImageToken());
    $first = $this->post('/api/admin/soil-problems/'.$problem->id.'/image', ['image' => UploadedFile::fake()->image('first.jpg')], ['Accept' => 'application/json'])
        ->assertOk()->json('data.image');
    $second = $this->post('/api/admin/soil-problems/'.$problem->id.'/image', ['image' => UploadedFile::fake()->image('second.png')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.image_url', 'https://media.example.test/'.$problem->fresh()->image)->json('data.image');

    expect($first)->toStartWith('soil-problems/')->not->toContain('first.jpg');
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);
    $this->deleteJson('/api/admin/soil-problems/'.$problem->id.'/image')->assertOk()->assertJsonPath('data.image_url', null);
    Storage::disk('public')->assertMissing($second);

    $third = $this->post('/api/admin/soil-problems/'.$problem->id.'/image', ['image' => UploadedFile::fake()->image('third.jpg')], ['Accept' => 'application/json'])
        ->assertOk()->json('data.image');
    $this->deleteJson('/api/admin/soil-problems/'.$problem->id)->assertOk();

    Storage::disk('public')->assertMissing($third);
    $this->assertModelMissing($problem);
});

test('invalid soil problem images fail before persistence and preserve the saved image', function (string $kind) {
    Storage::fake('public');
    $problem = SoilProblem::factory()->withTranslations()->create(['image' => 'soil-problems/existing.jpg']);
    Storage::disk('public')->put($problem->image, 'Existing bytes');
    $file = match ($kind) {
        'svg' => UploadedFile::fake()->createWithContent('unsafe.svg', '<svg><script>alert(1)</script></svg>'),
        'corrupt' => UploadedFile::fake()->createWithContent('broken.jpg', 'Not an image.'),
        'wrong extension' => UploadedFile::fake()->image('image.gif'),
        'oversized' => UploadedFile::fake()->image('large.png')->size(5121),
    };

    $this->withToken(soilProblemImageToken())->post('/api/admin/soil-problems/'.$problem->id.'/image', ['image' => $file], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('image');

    expect($problem->fresh()->image)->toBe('soil-problems/existing.jpg');
    Storage::disk('public')->assertExists('soil-problems/existing.jpg');
    expect(Storage::disk('public')->allFiles('soil-problems'))->toHaveCount(1);
})->with(['svg', 'corrupt', 'wrong extension', 'oversized']);

test('a failed database update rolls back content and cleans the newly written image', function () {
    Storage::fake('public');
    $problem = SoilProblem::factory()->withTranslations()->create(['image' => 'soil-problems/existing.jpg']);
    Storage::disk('public')->put($problem->image, 'Existing bytes');
    Event::listen('eloquent.updating: '.SoilProblem::class, function (SoilProblem $row): void {
        if ($row->isDirty('image')) {
            throw new RuntimeException('Simulated persistence failure.');
        }
    });

    $this->withToken(soilProblemImageToken())->post('/api/admin/soil-problems/'.$problem->id, [
        '_method' => 'PATCH', 'image' => UploadedFile::fake()->image('new.jpg'),
        'translations' => ['en' => ['name' => 'Do not keep']],
    ], ['Accept' => 'application/json'])->assertInternalServerError()->assertJsonPath('message', 'An unexpected error occurred.');

    $this->assertDatabaseHas('soil_problem_translations', ['soil_problem_id' => $problem->id, 'locale' => 'en', 'name' => 'Example problem']);
    expect($problem->fresh()->image)->toBe('soil-problems/existing.jpg');
    Storage::disk('public')->assertExists('soil-problems/existing.jpg');
    expect(Storage::disk('public')->allFiles('soil-problems'))->toHaveCount(1);
});

test('outer rollback preserves the old image and removes replacement uploads', function () {
    Storage::fake('public');
    $problem = SoilProblem::factory()->withTranslations()->create(['image' => 'soil-problems/existing.jpg']);
    Storage::disk('public')->put($problem->image, 'Existing bytes');
    $token = soilProblemImageToken();
    DB::beginTransaction();
    try {
        $path = $this->withToken($token)->post('/api/admin/soil-problems/'.$problem->id.'/image', [
            'image' => UploadedFile::fake()->image('new.jpg'),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.image');

        Storage::disk('public')->assertExists('soil-problems/existing.jpg');
        Storage::disk('public')->assertExists($path);
    } finally {
        DB::rollBack();
    }

    expect($problem->fresh()->image)->toBe('soil-problems/existing.jpg');
    Storage::disk('public')->assertExists('soil-problems/existing.jpg');
    Storage::disk('public')->assertMissing($path);
});

test('scientific image changes remove verification while metadata-only edits preserve media', function () {
    Storage::fake('public');
    $problem = SoilProblem::factory()->withTranslations()->active()->create();

    $this->withToken(soilProblemImageToken())->post('/api/admin/soil-problems/'.$problem->id.'/image', [
        'image' => UploadedFile::fake()->image('new.webp'),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.is_active', false);
    $path = $problem->fresh()->image;
    $this->patchJson('/api/admin/soil-problems/'.$problem->id, ['sort_order' => 10])->assertOk()->assertJsonPath('data.image', $path);

    Storage::disk('public')->assertExists($path);
});

test('a multipart create stores one problem and image and an oversized pixel image is rejected', function () {
    Storage::fake('public');
    $this->withToken(soilProblemImageToken());
    $payload = ['slug' => 'example-with-image', 'problem_type' => 'physical',
        'translations' => ['en' => ['name' => 'Example', 'description' => 'Example content.'],
            'hi' => ['name' => 'उदाहरण', 'description' => 'उदाहरण विवरण।']],
        'image' => UploadedFile::fake()->image('example.jpg')];

    $path = $this->post('/api/admin/soil-problems', $payload, ['Accept' => 'application/json'])->assertCreated()->json('data.image');

    $this->assertDatabaseCount('soil_problems', 1);
    $this->assertDatabaseCount('soil_problem_translations', 2);
    Storage::disk('public')->assertExists($path);
    config(['soil_problems.images.max_pixels' => 1]);
    $problem = SoilProblem::query()->sole();
    $this->post('/api/admin/soil-problems/'.$problem->id.'/image', ['image' => UploadedFile::fake()->image('too-many-pixels.jpg')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('image');
    expect($problem->fresh()->image)->toBe($path);
});

test('failed multipart creation leaves no partial master translations or images', function () {
    Storage::fake('public');
    Event::listen('eloquent.updating: '.SoilProblem::class, function (SoilProblem $row): void {
        if ($row->isDirty('image')) {
            throw new RuntimeException('Simulated image persistence failure.');
        }
    });

    $this->withToken(soilProblemImageToken())->post('/api/admin/soil-problems', [
        'slug' => 'failed-upload', 'problem_type' => 'physical', 'image' => UploadedFile::fake()->image('new.jpg'),
        'translations' => ['en' => ['name' => 'Example', 'description' => 'Example content.'],
            'hi' => ['name' => 'उदाहरण', 'description' => 'उदाहरण विवरण।']],
    ], ['Accept' => 'application/json'])->assertInternalServerError();

    $this->assertDatabaseCount('soil_problems', 0);
    $this->assertDatabaseCount('soil_problem_translations', 0);
    Storage::disk('public')->assertDirectoryEmpty('soil-problems');
});

test('a real restricting foreign key prevents deletion and preserves the image and translations', function () {
    Storage::fake('public');
    Schema::create('test_soil_problem_references', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('soil_problem_id')->constrained('soil_problems')->restrictOnDelete();
    });
    $problem = SoilProblem::factory()->withTranslations()->create(['image' => 'soil-problems/referenced.jpg']);
    Storage::disk('public')->put($problem->image, 'Existing bytes');
    DB::table('test_soil_problem_references')->insert(['soil_problem_id' => $problem->id]);

    $this->withToken(soilProblemImageToken())->deleteJson('/api/admin/soil-problems/'.$problem->id)->assertConflict();

    $this->assertModelExists($problem);
    $this->assertDatabaseCount('soil_problem_translations', 2);
    Storage::disk('public')->assertExists($problem->image);
    Schema::drop('test_soil_problem_references');
});
