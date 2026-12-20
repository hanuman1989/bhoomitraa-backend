<?php

use App\Models\ActivityCategory;
use App\Models\Crop;
use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\KnowledgeSource;
use App\Models\SowingMethod;
use App\Models\SowingMethodImage;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/../FarmCropFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('public', ['url' => 'https://media.example.test/storage']);
});

/** A published method that applies to all crops, with English and Hindi text. */
function sowingMethod(string $code, string $title, string $hindi, array $attributes = []): SowingMethod
{
    $method = SowingMethod::factory()->create(['code' => $code, 'slug' => str_replace('_', '-', $code), 'is_active' => true, ...$attributes]);
    $method->translations()->createMany([
        ['locale' => 'en', 'title' => $title, 'short_description' => "$title in short.", 'description' => "All about $title."],
        ['locale' => 'hi', 'title' => $hindi, 'short_description' => "$hindi संक्षेप में।", 'description' => "$hindi का पूरा विवरण।"],
    ]);

    return $method;
}

/** An active crop with a generated timeline whose "Crop and Sowing Plan" activity offers the given actions. */
function sowingMethodSetup(TestCase $test, array $smartActions = ['sowing_planting_method', 'field_layout_spacing']): array
{
    // Each setup signs in its own new farmer.
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $category = ActivityCategory::factory()->withNames('Sowing', 'बुवाई')->create(['is_active' => true, 'icon' => 'SeedIcon']);
    $template = CropActivityTemplate::factory()->for($context['crop'], 'crop')->for($category, 'category')
        ->withTitles('Crop and Sowing Plan', 'फसल और बुवाई योजना')
        ->create(['season_scope' => 'all', 'is_active' => true, 'schedule_type' => 'before_sowing',
            'start_offset_days' => 2, 'end_offset_days' => 10, 'smart_actions' => $smartActions]);
    $template->knowledgeSources()->sync([KnowledgeSource::factory()->active()->create()->id]);
    $ready = cropManagerReady($test, $context);
    $test->postJson('/api/account/farm-crops/'.$ready['id'].'/finalize', ['revision' => 2])->assertOk();
    $test->postJson("/api/account/farm-crops/{$ready['id']}/timeline/generate")->assertOk();
    $activity = FarmCropActivity::query()->where('farm_crop_cycle_id', $ready['id'])
        ->where('crop_activity_template_id', $template->id)->firstOrFail();

    return [...$context, 'cycle_id' => $ready['id'], 'activity' => $activity,
        'url' => "/api/account/crop-activities/{$activity->id}/smart-actions/sowing-planting-method"];
}

function savedSowingMethod(array $setup): ?string
{
    return FarmCropCycle::query()->findOrFail($setup['cycle_id'])->sowing_method;
}

test('lists published methods in master order with both languages, images, details and availability', function () {
    $setup = sowingMethodSetup($this);
    $line = sowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई', ['sort_order' => 2]);
    $line->translations()->where('locale', 'en')->update(['advantages' => 'Even spacing.']);
    SowingMethodImage::factory()->create(['sowing_method_id' => $line->id, 'image' => 'sowing-methods/line/second.jpg', 'sort_order' => 2]);
    SowingMethodImage::factory()->create(['sowing_method_id' => $line->id, 'image' => 'sowing-methods/line/first.jpg', 'sort_order' => 1]);
    sowingMethod('broadcasting', 'Broadcasting', 'छिटकवां बुवाई', ['sort_order' => 1]);
    $otherCrop = sowingMethod('manual_transplanting', 'Manual Transplanting', 'हाथ से रोपाई', ['sort_order' => 3, 'crop_scope' => 'specific']);
    $otherCrop->crops()->attach(Crop::factory()->published('Mustard', 'सरसों')->create());
    sowingMethod('zero_till_sowing', 'Zero-till Sowing', 'शून्य जुताई बुवाई', ['sort_order' => 0, 'is_active' => false]);

    $data = $this->getJson($setup['url'])->assertOk()->assertJsonPath('message', 'Sowing methods retrieved successfully.')->json('data');

    expect($data['selected'])->toBeNull()
        ->and($data['permissions'])->toBe(['can_edit' => true, 'read_only_message' => null])
        ->and($data['revision'])->toBeString()
        ->and(collect($data['methods'])->pluck('code')->all())->toBe(['broadcasting', 'line_sowing', 'manual_transplanting'])
        ->and($data['methods'][1])->toBe([
            'code' => 'line_sowing', 'title' => 'Line Sowing', 'other_title' => 'कतार बुवाई', 'short_description' => 'Line Sowing in short.',
            'image_url' => 'https://media.example.test/storage/sowing-methods/line/first.jpg',
            'available' => true, 'unavailable_label' => null,
            'details' => [
                'description' => 'All about Line Sowing.', 'advantages' => 'Even spacing.', 'disadvantages' => null,
                'suitable_conditions' => null, 'resource_requirements' => null, 'economic_considerations' => null,
                'important_considerations' => null,
                'images' => ['https://media.example.test/storage/sowing-methods/line/first.jpg',
                    'https://media.example.test/storage/sowing-methods/line/second.jpg'],
            ],
        ])
        ->and($data['methods'][0]['image_url'])->toBeNull()
        ->and($data['methods'][2])->toMatchArray(['available' => false, 'unavailable_label' => 'Not for this crop']);

    $this->getJson($setup['url'], ['X-Locale' => 'hi'])->assertOk()
        ->assertJsonPath('data.methods.1.title', 'कतार बुवाई')
        ->assertJsonPath('data.methods.1.other_title', 'Line Sowing')
        ->assertJsonPath('data.methods.2.unavailable_label', 'इस फसल के लिए नहीं');
});

test('saving a method stores its code, marks the action used and returns the timeline change', function () {
    $setup = sowingMethodSetup($this);
    sowingMethod('broadcasting', 'Broadcasting', 'छिटकवां बुवाई');
    sowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    $revision = $this->getJson($setup['url'])->json('data.revision');

    $data = $this->putJson($setup['url'], ['sowing_method' => 'line_sowing', 'revision' => $revision])->assertOk()
        ->assertJsonPath('message', 'Sowing method saved.')->json('data');

    // field_layout_spacing is still required, so one tool remains; the activity is started, never completed.
    expect($data['activity'])->toMatchArray(['id' => $setup['activity']->id, 'status' => 'in_progress', 'tools_remaining' => 1])
        // Used while a method is saved; no date is stored for it, so there is no label.
        ->and(collect($data['activity']['smart_actions'])->firstWhere('key', 'sowing_planting_method'))->toMatchArray(['used' => true, 'used_at_label' => null])
        ->and($data)->toHaveKeys(['stats', 'current_stage_id', 'section'])
        ->and($data['sowing_method']['selected'])->toMatchArray(['code' => 'line_sowing', 'available' => true])
        ->and($data['sowing_method']['revision'])->not->toBe($revision)
        ->and(savedSowingMethod($setup))->toBe('line_sowing');

    $this->getJson($setup['url'])->assertJsonPath('data.selected.code', 'line_sowing')
        ->assertJsonPath('data.revision', $data['sowing_method']['revision']);
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
});

test('only a published method that applies to this crop can be saved', function () {
    $setup = sowingMethodSetup($this);
    sowingMethod('zero_till_sowing', 'Zero-till Sowing', 'शून्य जुताई बुवाई', ['is_active' => false]);
    $otherCrop = sowingMethod('manual_transplanting', 'Manual Transplanting', 'हाथ से रोपाई', ['crop_scope' => 'specific']);
    $otherCrop->crops()->attach(Crop::factory()->published('Mustard', 'सरसों')->create());
    $revision = $this->getJson($setup['url'])->json('data.revision');

    foreach (['zero_till_sowing', 'manual_transplanting', 'unknown_method'] as $code) {
        $this->putJson($setup['url'], ['sowing_method' => $code, 'revision' => $revision])->assertUnprocessable()
            ->assertJsonValidationErrors(['sowing_method' => 'This sowing method is not available for this crop. Choose another method.']);
    }
    $this->putJson($setup['url'], [])->assertUnprocessable()
        ->assertJsonValidationErrors(['sowing_method' => 'Choose a sowing method.'])->assertJsonValidationErrors('revision');

    expect(savedSowingMethod($setup))->toBeNull();
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 0);
});

test('a change made on another screen or a finished crop is a conflict, and reads stay open', function () {
    $setup = sowingMethodSetup($this);
    sowingMethod('broadcasting', 'Broadcasting', 'छिटकवां बुवाई');
    sowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    $revision = $this->getJson($setup['url'])->json('data.revision');
    $this->putJson($setup['url'], ['sowing_method' => 'broadcasting', 'revision' => $revision])->assertOk();

    // A second screen still holds the revision it loaded before that save.
    $this->putJson($setup['url'], ['sowing_method' => 'line_sowing', 'revision' => $revision])->assertConflict()
        ->assertJsonPath('errors.reload', ['stale_revision'])
        ->assertJsonPath('message', 'The sowing method was changed on another screen.');
    expect(savedSowingMethod($setup))->toBe('broadcasting');

    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['status' => 'completed']);
    $read = $this->getJson($setup['url'])->assertOk()
        ->assertJsonPath('data.permissions.can_edit', false)
        ->assertJsonPath('data.permissions.read_only_message', 'This crop is completed or cancelled, so its sowing method can only be viewed.')
        ->assertJsonPath('data.selected.code', 'broadcasting');
    $this->putJson($setup['url'], ['sowing_method' => 'line_sowing', 'revision' => $read->json('data.revision')])->assertConflict()
        ->assertJsonPath('errors.reload', ['read_only']);
    expect(savedSowingMethod($setup))->toBe('broadcasting');
});

test('a saved method that is no longer offered stays readable but cannot be saved again', function () {
    $setup = sowingMethodSetup($this);
    $line = sowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    sowingMethod('broadcasting', 'Broadcasting', 'छिटकवां बुवाई');
    $this->putJson($setup['url'], ['sowing_method' => 'line_sowing', 'revision' => $this->getJson($setup['url'])->json('data.revision')])->assertOk();
    $line->update(['is_active' => false]);

    $data = $this->getJson($setup['url'])->assertOk()->json('data');

    expect($data['selected'])->toMatchArray(['code' => 'line_sowing', 'title' => 'Line Sowing', 'available' => false,
        'unavailable_label' => 'No longer available'])
        ->and(collect($data['methods'])->pluck('code')->all())->toBe(['broadcasting']);
    $this->putJson($setup['url'], ['sowing_method' => 'line_sowing', 'revision' => $data['revision']])
        ->assertUnprocessable()->assertJsonValidationErrors('sowing_method');
});

test('is owner-scoped and needs the action on the activity template', function () {
    $without = sowingMethodSetup($this, ['crop_details']);
    sowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    $this->getJson($without['url'])->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->putJson($without['url'], ['sowing_method' => 'line_sowing', 'revision' => md5('')])
        ->assertUnprocessable()->assertJsonValidationErrors('action');

    $setup = sowingMethodSetup($this);
    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson($setup['url'])->assertNotFound();
    $this->putJson($setup['url'], ['sowing_method' => 'line_sowing', 'revision' => md5('')])->assertNotFound();
    expect(savedSowingMethod($setup))->toBeNull();
});

test('saving a pending crop edit keeps a sowing method saved after the edit began', function () {
    $setup = sowingMethodSetup($this);
    sowingMethod('line_sowing', 'Line Sowing', 'कतार बुवाई');
    $this->putJson("/api/account/farm-crops/{$setup['cycle_id']}/step-1",
        [...cropManagerSelection($setup), 'sowing_date' => '2026-11-03', 'revision' => 3])->assertOk();

    $this->putJson($setup['url'], ['sowing_method' => 'line_sowing', 'revision' => $this->getJson($setup['url'])->json('data.revision')])->assertOk();
    $this->postJson("/api/account/farm-crops/{$setup['cycle_id']}/finalize", ['revision' => 4])->assertOk();

    $cycle = FarmCropCycle::query()->findOrFail($setup['cycle_id']);
    expect([$cycle->sowing_method, $cycle->sowing_date->toDateString()])->toBe(['line_sowing', '2026-11-03']);
});
