<?php

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilReport;
use App\Models\Fertilizer;
use App\Models\FertilizerImage;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use App\Models\User;
use App\Services\SoilAssessment\SoilAssessmentAnswerAdapter;
use App\Services\SoilReport\SoilReportBuilder;
use App\Services\SoilReport\SoilReportService;
use App\Services\SoilReport\SoilTreatmentRecommender;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/../SoilAssessmentFixtures.php';
require_once __DIR__.'/../SoilProblemRuleFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    // 24 Nov 2026 in India; crops are sown on 1 Nov 2026.
    $this->travelTo('2026-11-24 06:00:00');
    Storage::fake('private');
    Storage::fake('public');
});

function soilReportOption(string $category, string $slug): SoilAssessmentType
{
    return SoilAssessmentType::query()->where('assessment_type', $category)->where('slug', $slug)->firstOrFail();
}

function soilReportProblem(string $english, string $hindi, string $priority, ?string $image = null): SoilProblem
{
    return SoilProblem::factory()->withTranslations($english, $hindi)->active()->create(['default_priority' => $priority, 'image' => $image]);
}

/**
 * A rule that matches when any of the given seeded options of one question is chosen.
 *
 * @param  list<string>  $slugs
 * @param  array<string, mixed>  $state
 */
function soilReportRule(SoilProblem $problem, string $category, array $slugs, string $evidence = 'reported', array $state = []): SoilProblemRule
{
    $options = array_map(fn (string $slug): SoilAssessmentType => soilReportOption($category, $slug), $slugs);

    return ruleRecord($problem, ruleConditions('all', [['any', $options]]),
        ['verification_status' => 'verified', 'is_active' => true, 'evidence_status' => $evidence, ...$state]);
}

/**
 * Problems and rules for the standard answers (soilAssessmentFull): Waterlogging (high) is reported and
 * also suspected from "retains moisture"; Soil Compaction (medium) is reported; Salinity (critical)
 * needs a white crust, which the standard answers do not have.
 *
 * @return array{waterlogging: SoilProblem, compaction: SoilProblem, salinity: SoilProblem, rules: array<string, SoilProblemRule>}
 */
function soilReportKnowledge(): array
{
    $waterlogging = soilReportProblem('Waterlogging', 'जलभराव', 'high', 'soil-problems/waterlogging.jpg');
    $compaction = soilReportProblem('Soil Compaction', 'मिट्टी का संघनन', 'medium', 'soil-problems/compaction.jpg');
    $salinity = soilReportProblem('Salinity', 'लवणता', 'critical');
    Storage::disk('public')->put('soil-problems/compaction.jpg', 'image');

    return ['waterlogging' => $waterlogging, 'compaction' => $compaction, 'salinity' => $salinity, 'rules' => [
        'waterlogging' => soilReportRule($waterlogging, 'soil_problems', ['waterlogging']),
        'wet' => soilReportRule($waterlogging, 'water_behavior', ['retains_moisture'], 'suspected'),
        'compaction' => soilReportRule($compaction, 'soil_problems', ['soil_compaction']),
        'salinity' => soilReportRule($salinity, 'soil_problems', ['surface_white_crust'], 'suspected'),
    ]];
}

/** @param  array<string, mixed>  $state */
function soilReportTreatment(string $english, string $hindi, array $state = []): SoilTreatment
{
    $treatment = SoilTreatment::factory()->published()->create($state);
    foreach (['en' => $english, 'hi' => $hindi] as $locale => $name) {
        $treatment->translations()->where('locale', $locale)
            ->update(['name' => $name, 'short_description' => "$name summary", 'application_guidance' => "$name guidance"]);
    }

    return $treatment;
}

/**
 * @param  list<string>  $evidence
 * @param  array<string, mixed>  $state
 */
function soilReportLink(SoilProblem $problem, SoilTreatment $treatment, string $type, array $evidence = ['reported', 'suspected', 'lab_supported'], array $state = []): void
{
    (new SoilProblemTreatment)->forceFill(['soil_problem_id' => $problem->id, 'soil_treatment_id' => $treatment->id, 'recommendation_type' => $type,
        'allowed_evidence' => $evidence, 'verification_status' => 'verified', 'is_active' => true, ...$state])->save();
}

function soilReportFertilizer(string $english, string $hindi, bool $published): Fertilizer
{
    $state = $published ? ['setup_status' => 'completed', 'completed_step' => 5, 'verification_status' => 'verified', 'is_active' => true] : [];

    return Fertilizer::factory()->withTranslations($english, $hindi)->create(['fertilizer_type' => 'organic', ...$state]);
}

/**
 * Waterlogging: confirm with Gypsum test (needs a soil test, so information only), then Field drainage (allowed
 * for suspected evidence only), also Deep ploughing. Soil Compaction: Deep ploughing again, and Add
 * organic matter with one eligible product. Four more links that must never be used.
 *
 * @param  array{waterlogging: SoilProblem, compaction: SoilProblem}  $knowledge
 * @return array<string, SoilTreatment>
 */
function soilReportTreatments(array $knowledge): array
{
    Storage::disk('public')->put('soil-treatments/drainage.jpg', 'image');
    Storage::disk('public')->put('fertilizers/compost.jpg', 'image');
    $treatments = [
        'gypsum' => soilReportTreatment('Gypsum test', 'जिप्सम जांच', ['application_timing' => 'immediate', 'requires_soil_test' => true]),
        'drainage' => soilReportTreatment('Field drainage', 'खेत से पानी की निकासी', ['application_timing' => 'before_sowing', 'application_days' => 10]),
        'ploughing' => soilReportTreatment('Deep ploughing', 'गहरी जुताई', ['application_timing' => 'between_seasons', 'requires_expert_review' => true]),
        'organic' => soilReportTreatment('Add organic matter', 'जैविक पदार्थ डालें', ['application_timing' => 'at_harvest']),
    ];
    $treatments['drainage']->images()->createMany([['image' => 'soil-treatments/drainage.jpg', 'sort_order' => 1], ['image' => 'soil-treatments/gone.jpg', 'sort_order' => 2]]);
    $treatments['gypsum']->images()->create(['image' => 'soil-treatments/drainage.jpg', 'sort_order' => 1]);
    $compost = soilReportFertilizer('Compost', 'कम्पोस्ट', true);
    FertilizerImage::factory()->create(['fertilizer_id' => $compost->id, 'image_path' => 'fertilizers/compost.jpg']);
    $treatments['organic']->fertilizers()->attach([$compost->id, soilReportFertilizer('Draft mix', 'अधूरा मिश्रण', false)->id]);
    $treatments['gypsum']->fertilizers()->attach($compost->id);

    soilReportLink($knowledge['waterlogging'], $treatments['drainage'], 'primary', ['suspected']);
    soilReportLink($knowledge['waterlogging'], $treatments['gypsum'], 'confirmation');
    soilReportLink($knowledge['waterlogging'], $treatments['ploughing'], 'supportive');
    soilReportLink($knowledge['compaction'], $treatments['ploughing'], 'primary');
    soilReportLink($knowledge['compaction'], $treatments['organic'], 'preventive');
    soilReportLink($knowledge['compaction'], soilReportTreatment('Inactive link', 'निष्क्रिय', []), 'primary', state: ['is_active' => false]);
    soilReportLink($knowledge['compaction'], soilReportTreatment('Pending link', 'लंबित', []), 'primary', state: ['verification_status' => 'pending']);
    soilReportLink($knowledge['compaction'], soilReportTreatment('Lab only', 'केवल जांच', []), 'primary', ['lab_supported']);
    soilReportLink($knowledge['compaction'], SoilTreatment::factory()->completed()->create(), 'primary');

    return $treatments;
}

/** A crop with the knowledge base in place and the given answers saved. */
function soilReportSaved(TestCase $test, array $answers = []): array
{
    $setup = soilAssessmentSetup($test);
    $knowledge = soilReportKnowledge();
    $treatments = soilReportTreatments($knowledge);
    $id = soilAssessmentFinalize($test, $setup['url'], soilAssessmentAnswer($test, $setup['url'], array_replace(soilAssessmentFull(), $answers)));

    return [...$setup, ...$knowledge, 'treatments' => $treatments, 'assessment_id' => $id, 'report_url' => "{$setup['url']}/history/$id/report"];
}

function soilReportFarm(TestCase $test): array
{
    $test->seed(SoilAssessmentTypeSeeder::class);
    app('auth')->forgetGuards();
    $context = cropManagerContext();
    $test->withToken($context['user']->createToken('farm-manager', ['frontend'])->plainTextToken);

    return [...$context, 'url' => "/api/account/farms/{$context['farm']->id}/soil-assessment"];
}

/** The Soil report panel of the crop's Soil Assessment action on the timeline. */
function soilReportTimelineSummary(TestCase $test, array $setup): ?array
{
    $data = $test->getJson("/api/account/farm-crops/{$setup['cycle_id']}/timeline")->assertOk()->json('data');
    $activity = collect($data['sections'])->pluck('activities')->flatten(1)->firstWhere('id', $setup['activity']->id);
    $action = collect($activity['smart_actions'])->firstWhere('key', 'soil_assessment');
    expect($action)->toHaveKey('soil_report_summary');

    return $action['soil_report_summary'];
}

/** @return array{en: string, hi: string} */
function soilReportLang(string $key, array $replace = []): array
{
    return ['en' => __($key, $replace, 'en'), 'hi' => __($key, $replace, 'hi')];
}

function soilReportQueries(callable $callback, string $table): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $count = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], $table))->count();
    DB::disableQueryLog();

    return $count;
}

/**
 * Every array key anywhere in the payload.
 *
 * @return list<string>
 */
function soilReportKeys(array $data): array
{
    $keys = [];
    $walk = function (array $value) use (&$walk, &$keys): void {
        foreach ($value as $key => $item) {
            $keys[] = (string) $key;
            if (is_array($item)) {
                $walk($item);
            }
        }
    };
    $walk($data);

    return array_values(array_unique($keys));
}

test('saving an assessment creates its report and returns the shared summary', function () {
    $setup = soilAssessmentSetup($this);
    $knowledge = soilReportKnowledge();
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());
    $data = $this->postJson("{$setup['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()->json('data');

    // The existing activity mutation fields and soil_assessment stay; report is added last.
    expect(array_keys($data))->toBe(['activity', 'stats', 'current_stage_id', 'section', 'soil_assessment', 'report']);
    $report = FarmerSoilReport::query()->sole();
    expect($data['report'])->toMatchArray(['status' => 'ready', 'id' => $report->id, 'message' => null]);
    expect(array_keys($data['report']))->toBe(['status', 'id', 'message', 'summary']);
    $summary = $data['report']['summary'];
    // The same summary shape as the timeline, the dialog and the history rows.
    expect(array_keys($summary))->toBe(['status', 'basis', 'basis_line', 'counts', 'counts_labels', 'top_problems', 'version_label',
        'newer_evidence_available', 'report_route', 'can_create', 'assessment_id', 'report_id']);
    expect($summary)->toMatchArray(['assessment_id' => $draft['id'], 'report_id' => $report->id, 'status' => 'ready', 'basis' => 'assessment',
        'counts' => ['problems' => 2, 'treatments' => 0, 'fertilizers' => 0], 'version_label' => 'saved', 'can_create' => false,
        'basis_line' => ['en' => 'Made from your soil assessment', 'hi' => 'आपके मिट्टी आकलन से बनी'],
        'report_route' => ['crop_cycle_id' => $setup['cycle_id'], 'farm_id' => $setup['farm']->id]]);
    expect($summary['counts_labels']['problems'])->toBe(['en' => 'Problems found', 'hi' => 'समस्याएँ मिलीं']);
    expect($summary['top_problems'])->toBe([
        ['soil_problem_id' => $knowledge['waterlogging']->id, 'name' => ['en' => 'Waterlogging', 'hi' => 'जलभराव'], 'colour' => 'red', 'evidence' => 'reported'],
        ['soil_problem_id' => $knowledge['compaction']->id, 'name' => ['en' => 'Soil Compaction', 'hi' => 'मिट्टी का संघनन'], 'colour' => 'amber', 'evidence' => 'reported'],
    ]);
    expect($report->only(['farmer_soil_assessment_id', 'farm_id', 'farm_crop_cycle_id', 'revision', 'current_slot', 'superseded_at', 'basis', 'engine_version', 'problem_ids']))->toBe([
        'farmer_soil_assessment_id' => $draft['id'], 'farm_id' => $setup['farm']->id, 'farm_crop_cycle_id' => $setup['cycle_id'],
        'revision' => 1, 'current_slot' => FarmerSoilReport::CURRENT, 'superseded_at' => null,
        'basis' => 'assessment', 'engine_version' => SoilReportService::ENGINE_VERSION,
        'problem_ids' => [$knowledge['waterlogging']->id, $knowledge['compaction']->id]]);
    expect($report->snapshot['version'])->toBe(SoilReportBuilder::SNAPSHOT_VERSION)
        ->and($report->content_hash)->toBe(app(SoilReportBuilder::class)->canonicalHash($report->snapshot));
    // Saving still records the activity usage exactly once; the report adds nothing to the timeline.
    $this->assertDatabaseCount('farm_crop_activity_smart_actions', 1);
});

test('a report that fails to build leaves the assessment saved and can be created later, once', function () {
    $setup = soilAssessmentSetup($this);
    soilReportKnowledge();
    Event::listen('eloquent.creating: '.FarmerSoilReport::class, fn () => throw new RuntimeException('Simulated failure.'));
    Log::spy();
    $draft = soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull());

    $data = $this->postJson("{$setup['url']}/drafts/{$draft['id']}/finalize", ['revision' => $draft['revision']])->assertOk()->json('data');
    expect($data['report'])->toMatchArray(['status' => 'failed', 'id' => null, 'message' => soilReportLang('soil_report.messages.failed')]);
    expect($data['report']['summary'])->toMatchArray(['status' => 'missing', 'report_id' => null, 'assessment_id' => $draft['id'],
        'counts' => null, 'top_problems' => [], 'can_create' => true]);
    $this->assertDatabaseHas('farmer_soil_assessments', ['id' => $draft['id'], 'setup_status' => 'completed']);
    $this->assertDatabaseCount('farmer_soil_reports', 0);
    Log::shouldHaveReceived('warning')
        ->with('Soil report generation failed.', ['farmer_soil_assessment_id' => $draft['id'], 'exception_type' => RuntimeException::class])->once();
    Event::forget('eloquent.creating: '.FarmerSoilReport::class);

    $url = "{$setup['url']}/history/{$draft['id']}/report";
    $this->getJson($url)->assertNotFound()
        ->assertExactJson(['status' => false, 'data' => null, 'pagination' => null, 'message' => __('soil_report.messages.not_found')]);
    $created = $this->postJson($url)->assertCreated()->assertJsonPath('message', __('soil_report.messages.generated'))
        ->assertJsonPath('pagination', null)->json('data');
    expect($created['counts'])->toBe(['problems' => 2, 'treatments' => 0, 'fertilizers' => 0]);
    $this->postJson($url)->assertOk()->assertJsonPath('data.id', $created['id'])->assertJsonPath('message', __('soil_report.messages.existing'));
    $this->getJson($url)->assertOk()->assertJsonPath('data.id', $created['id']);
    $this->assertDatabaseCount('farmer_soil_reports', 1);
});

test('a report created meanwhile by another request is returned instead of a duplicate', function () {
    $setup = soilAssessmentSetup($this);
    $assessment = FarmerSoilAssessment::query()->findOrFail(soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull())));
    FarmerSoilReport::query()->delete();
    $competitor = null;
    // The other request inserts its report right after this one found none.
    DB::listen(function (QueryExecuted $query) use ($assessment, &$competitor): void {
        if ($competitor === null && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'farmer_soil_reports')) {
            $competitor = 0;
            $competitor = DB::table('farmer_soil_reports')->insertGetId(['farmer_soil_assessment_id' => $assessment->id, 'farm_id' => $assessment->farm_id,
                'revision' => 1, 'current_slot' => FarmerSoilReport::CURRENT, 'content_hash' => str_repeat('0', 64),
                'basis' => 'assessment', 'engine_version' => '1', 'findings_count' => 0, 'treatments_count' => 0, 'locked_count' => 0,
                'problem_ids' => '[]', 'snapshot' => '{}', 'generated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $report = app(SoilReportService::class)->generateForAssessment($assessment);
    expect($report->id)->toBe($competitor)->and($report->wasRecentlyCreated)->toBeFalse();
    $this->assertDatabaseCount('farmer_soil_reports', 1);
});

test('problems nest their treatments, each described once under its first problem, with expert alerts and nothing locked', function () {
    $saved = soilReportSaved($this);
    $treatments = $saved['treatments'];
    $report = $this->getJson($saved['report_url'])->assertOk()->assertJsonPath('message', __('soil_report.messages.retrieved'))
        ->assertJsonPath('pagination', null)->json('data');

    expect(array_keys($report))->toBe(['id', 'assessment_id', 'version_label', 'engine_version', 'snapshot_version', 'revision', 'basis', 'title',
        'generated_at', 'generated_at_label', 'updated_label', 'assessed_at', 'assessed_at_label', 'area_scope', 'area_label', 'is_latest', 'latest_report',
        'older_notice', 'newer_evidence_available', 'newer_evidence_notice', 'can_regenerate', 'regenerate_texts', 'update_notice', 'comparison',
        'basis_line', 'counts', 'counts_labels', 'context', 'soil', 'problems', 'not_confirmed', 'treatments', 'fertilizer', 'next_steps', 'actions',
        'listen_text', 'technical']);
    expect($report)->toMatchArray(['assessment_id' => $saved['assessment_id'], 'revision' => 1, 'updated_label' => null, 'can_regenerate' => true,
        'is_latest' => true, 'latest_report' => null, 'comparison' => null, 'update_notice' => null, 'not_confirmed' => [],
        'engine_version' => SoilReportService::ENGINE_VERSION, 'snapshot_version' => SoilReportBuilder::SNAPSHOT_VERSION,
        'counts' => ['problems' => 2, 'treatments' => 4, 'fertilizers' => 1],
        'actions' => ['soil_test' => 'add', 'assessment' => 'new', 'update' => 'update'],
        'regenerate_texts' => ['button' => soilReportLang('soil_report.regenerate.button'), 'confirm_title' => ['en' => 'Update this report?', 'hi' => 'यह रिपोर्ट अपडेट करें?'],
            'confirm_text' => soilReportLang('soil_report.regenerate.confirm_text'), 'hint' => soilReportLang('soil_report.regenerate.hint')]]);
    expect(array_column($report['soil']['answers'], 'category'))->toBe(SoilAssessmentType::CATEGORIES)
        ->and($report['soil']['tip'])->toBe(soilReportLang('soil_report.soil.tip'))
        ->and($report['context'])->toMatchArray(['farm' => ['id' => $saved['farm']->id, 'name' => $saved['farm']->name],
            'crop_area_label' => ['en' => '1 Hectare', 'hi' => '1 हेक्टेयर']]);

    // No locking field anywhere: every treatment is returned in full.
    expect(soilReportKeys($report))->not->toContain('locked', 'locked_notice', 'information_only', 'advisory', 'details_unavailable', 'sections', 'plan', 'summary');

    [$waterlogging, $compaction] = $report['problems'];
    expect($waterlogging)->toMatchArray(['number' => 1, 'soil_problem_id' => $saved['waterlogging']->id, 'name' => ['en' => 'Waterlogging', 'hi' => 'जलभराव'],
        'colour' => 'red', 'evidence' => 'reported', 'evidence_label' => ['en' => 'You told us', 'hi' => 'आपने बताया'], 'message' => null, 'no_treatment_text' => null]);
    expect($waterlogging['why'])->toBe([['source' => 'assessment', 'label' => ['en' => 'Waterlogging', 'hi' => 'जलभराव']],
        ['source' => 'assessment', 'label' => ['en' => 'Retains Moisture Longer', 'hi' => 'मिट्टी लंबे समय तक नमी रखती है']]]);
    expect(array_keys($waterlogging['details']))->toBe(['causes', 'crop_impact', 'signs', 'how_to_confirm']);
    // Confirm first, then the main treatment (allowed for suspected evidence only: its suspected rule matched too), then also helps.
    expect($waterlogging['treatments'])->toBe([['treatment_id' => $treatments['gypsum']->id, 'reference' => false],
        ['treatment_id' => $treatments['drainage']->id, 'reference' => false], ['treatment_id' => $treatments['ploughing']->id, 'reference' => false]]);
    // Deep ploughing is described under Waterlogging (shown first) and only referenced here.
    expect($compaction)->toMatchArray(['number' => 2, 'colour' => 'amber', 'evidence' => 'reported'])
        ->and($compaction['treatments'])->toBe([['treatment_id' => $treatments['ploughing']->id, 'reference' => true],
            ['treatment_id' => $treatments['organic']->id, 'reference' => false]]);
    expect(array_column($report['technical']['matched_rules'][0]['rules'], 'id'))->toBe([$saved['rules']['waterlogging']->id, $saved['rules']['wet']->id])
        ->and($report['technical']['matched_rules'][0]['evidence_all'])->toBe(['reported', 'suspected']);

    // Inactive, pending, lab-only and unpublished links are never used.
    expect(array_keys($report['treatments']))
        ->toBe([$treatments['gypsum']->id, $treatments['drainage']->id, $treatments['ploughing']->id, $treatments['organic']->id]);
    $compost = ['fertilizer_id' => Fertilizer::query()->whereHas('translations', fn ($query) => $query->where('name', 'Compost'))->value('id'),
        'name' => ['en' => 'Compost', 'hi' => 'कम्पोस्ट'], 'image_url' => Storage::disk('public')->url('fertilizers/compost.jpg')];
    // A treatment that needs a soil test keeps its full content, images and products, with the alert.
    expect($report['treatments'][$treatments['gypsum']->id])->toBe(['treatment_id' => $treatments['gypsum']->id, 'name' => ['en' => 'Gypsum test', 'hi' => 'जिप्सम जांच'],
        'timing_label' => ['en' => 'Now', 'hi' => 'अभी'], 'short_description' => ['en' => 'Gypsum test summary', 'hi' => 'जिप्सम जांच summary'],
        'alert' => 'needs_soil_test', 'alert_text' => ['en' => 'Get a soil test or ask an expert before doing this.', 'hi' => 'यह करने से पहले मिट्टी जांच कराएँ या विशेषज्ञ से पूछें।'],
        'fertilizers' => ['choice' => 'any_one', 'items' => [$compost]],
        'how_to' => ['guidance' => ['en' => 'Gypsum test guidance', 'hi' => 'जिप्सम जांच guidance'], 'precautions' => ['en' => null, 'hi' => null],
            'image_urls' => [Storage::disk('public')->url('soil-treatments/drainage.jpg')]]]);
    expect($report['treatments'][$treatments['ploughing']->id])->toMatchArray(['alert' => 'needs_expert',
        'alert_text' => ['en' => 'Ask an expert before doing this.', 'hi' => 'यह करने से पहले विशेषज्ञ से पूछें।']])
        ->and($report['treatments'][$treatments['drainage']->id])->toMatchArray(['alert' => null, 'alert_text' => null])
        // Only published products are listed.
        ->and($report['treatments'][$treatments['organic']->id]['fertilizers']['items'])->toBe([$compost]);
    expect(FarmerSoilReport::query()->sole()->locked_count)->toBe(1);

    // Treatment products in the fertilizer section, each "use any one", never with an amount; Compost counts once.
    expect(array_column($report['fertilizer']['treatment_products'], 'treatment_id'))->toBe([$treatments['gypsum']->id, $treatments['organic']->id])
        ->and($report['fertilizer']['treatment_products'][0])->toMatchArray(['label' => ['en' => 'For Gypsum test', 'hi' => 'जिप्सम जांच के लिए'],
            'choice' => 'any_one', 'alert' => 'needs_soil_test'])
        ->and($report['fertilizer']['treatment_products'][0]['items'][0])->toMatchArray(['amount' => null,
            'amount_label' => ['en' => 'Amount: ask expert', 'hi' => 'मात्रा: विशेषज्ञ से']])
        ->and($report['fertilizer'])->toMatchArray(['available' => false, 'reason' => soilReportLang('soil_report.fertilizer.unavailable.no_recommendation'),
            'nutrients' => [], 'crop_products' => [], 'timing' => [], 'timing_note' => null]);

    $this->getJson($saved['report_url'], ['X-Locale' => 'hi'])->assertOk()
        ->assertJsonPath('message', __('soil_report.messages.retrieved', [], 'hi'))
        ->assertJsonPath('data.problems.0.evidence_label', ['en' => 'You told us', 'hi' => 'आपने बताया']);
});

test('the expert alert asks for a soil test only without lab evidence, and a soil test alert wins over an expert one', function () {
    $knowledge = ['waterlogging' => soilReportProblem('Waterlogging', 'जलभराव', 'high'), 'compaction' => soilReportProblem('Soil Compaction', 'मिट्टी का संघनन', 'medium')];
    $treatments = soilReportTreatments($knowledge);
    soilReportLink($knowledge['compaction'], $treatments['gypsum'], 'primary');
    $treatments['gypsum']->forceFill(['requires_expert_review' => true])->save();
    $alerts = fn (array $compactionEvidence): array => array_map(fn (array $entry): ?string => $entry['alert'], app(SoilTreatmentRecommender::class)->recommend([
        ['soil_problem_id' => $knowledge['waterlogging']->id, 'evidence_all' => ['reported']],
        ['soil_problem_id' => $knowledge['compaction']->id, 'evidence_all' => $compactionEvidence],
    ])['treatments']);

    expect($alerts(['reported', 'suspected']))->toMatchArray([$treatments['gypsum']->id => 'needs_soil_test', $treatments['ploughing']->id => 'needs_expert',
        $treatments['organic']->id => null]);
    // With lab evidence the soil test is done: an expert review is still asked for.
    expect($alerts(['lab_supported']))->toMatchArray([$treatments['gypsum']->id => 'needs_expert', $treatments['ploughing']->id => 'needs_expert']);
    expect(SoilTreatmentRecommender::alert(true, true))->toBe('needs_soil_test')
        ->and(SoilTreatmentRecommender::alert(false, true))->toBe('needs_expert')
        ->and(SoilTreatmentRecommender::alert(false, false))->toBeNull();
});

test('no treatment or product in a report or its snapshot carries a quantity', function () {
    $saved = soilReportSaved($this);
    $report = $this->getJson($saved['report_url'])->assertOk()->json('data');
    $stored = FarmerSoilReport::query()->sole()->snapshot['treatments'];

    foreach ($report['treatments'] as $card) {
        expect(array_keys($card))->toBe(['treatment_id', 'name', 'timing_label', 'short_description', 'alert', 'alert_text', 'fertilizers', 'how_to']);
        foreach ($card['fertilizers']['items'] as $option) {
            expect(array_keys($option))->toBe(['fertilizer_id', 'name', 'image_url']);
        }
    }
    foreach ($stored as $treatment) {
        expect(array_keys($treatment))->toBe(['id', 'slug', 'name', 'timing', 'requires_soil_test', 'requires_expert_review', 'alert', 'content',
            'images', 'fertilizer_options', 'owner_finding_index', 'helps_problem_ids'])
            ->and(array_keys($treatment['content']))->toBe(['short_description', 'application_guidance', 'precautions']);
        foreach ($treatment['fertilizer_options'] as $option) {
            expect(array_keys($option))->toBe(['id', 'slug', 'name', 'image']);
        }
    }
    expect(json_encode([$report['treatments'], $stored]))->not->toMatch('/"[a-z_]*(quantit|dose|dosage|per_acre|per_hectare|kg)[a-z_]*":/');
    foreach ($report['fertilizer']['treatment_products'] as $group) {
        expect(array_unique(array_column($group['items'], 'amount')))->toBe([null]);
    }
});

test('next steps list every treatment once in time order, with an ask-expert flag for alerts', function () {
    $saved = soilReportSaved($this);
    $treatments = $saved['treatments'];
    $report = $this->getJson($saved['report_url'])->assertOk()->json('data');

    expect($report['next_steps'])->toBe([
        ['treatment_id' => $treatments['gypsum']->id, 'timing_label' => ['en' => 'Now', 'hi' => 'अभी'], 'name' => ['en' => 'Gypsum test', 'hi' => 'जिप्सम जांच'], 'ask_expert' => true],
        ['treatment_id' => $treatments['drainage']->id, 'timing_label' => ['en' => '10 days before sowing', 'hi' => 'बुवाई से 10 दिन पहले'],
            'name' => ['en' => 'Field drainage', 'hi' => 'खेत से पानी की निकासी'], 'ask_expert' => false],
        ['treatment_id' => $treatments['organic']->id, 'timing_label' => ['en' => 'At harvest', 'hi' => 'कटाई के समय'],
            'name' => ['en' => 'Add organic matter', 'hi' => 'जैविक पदार्थ डालें'], 'ask_expert' => false],
        ['treatment_id' => $treatments['ploughing']->id, 'timing_label' => ['en' => 'Between seasons', 'hi' => 'दो मौसमों के बीच'],
            'name' => ['en' => 'Deep ploughing', 'hi' => 'गहरी जुताई'], 'ask_expert' => true],
    ]);
    // The three counts agree with the listen text, which ends with the fertilizer expert alert.
    expect($report['listen_text']['en'])->toBe('Made from your soil assessment. 2 problems found: Waterlogging, Soil Compaction. 4 treatments. 1 fertilizer. '
        .__('soil_report.fertilizer.expert_alert.text'))
        ->and($report['listen_text']['hi'])->toBe('आपके मिट्टी आकलन से बनी। 2 समस्याएँ मिलीं: जलभराव, मिट्टी का संघनन। 4 उपचार। 1 खाद। '
            .__('soil_report.fertilizer.expert_alert.text', [], 'hi'));
});

test('treatment images that were removed are left out instead of returned as broken links', function () {
    $saved = soilReportSaved($this);
    $report = $this->getJson($saved['report_url'])->assertOk()->json('data');

    expect($report['treatments'][$saved['treatments']['drainage']->id]['how_to']['image_urls'])
        ->toBe([Storage::disk('public')->url('soil-treatments/drainage.jpg')]);

    Storage::disk('public')->delete('soil-treatments/drainage.jpg');
    $this->getJson($saved['report_url'])->assertOk()
        ->assertJsonPath("data.treatments.{$saved['treatments']['drainage']->id}.how_to.image_urls", []);
});

test('a saved report does not change when the knowledge base changes later', function () {
    $saved = soilReportSaved($this);
    $before = $this->getJson($saved['report_url'])->assertOk()->json('data');

    $saved['waterlogging']->translations()->update(['name' => 'Renamed problem']);
    $saved['treatments']['drainage']->translations()->update(['name' => 'Renamed treatment', 'application_guidance' => 'Changed']);
    SoilTreatment::query()->update(['application_timing' => 'during_crop', 'requires_soil_test' => false]);
    SoilProblemTreatment::query()->update(['is_active' => false]);
    SoilProblemRule::query()->update(['is_active' => false]);

    expect($this->getJson($saved['report_url'])->assertOk()->json('data'))->toBe($before);
    $this->postJson($saved['report_url'])->assertOk()->assertJsonPath('data.id', $before['id']);
    $this->assertDatabaseCount('farmer_soil_reports', 1);
});

/** Rewrites the stored report as version 1 stored it: `locked`, and only a short description for those treatments. */
function soilReportAsVersionOne(FarmerSoilReport $report): void
{
    $snapshot = $report->snapshot;
    $snapshot['version'] = 1;
    unset($snapshot['context'], $snapshot['lab'], $snapshot['fertilizer'], $snapshot['treatments_available']);
    $snapshot['treatments'] = array_map(function (array $treatment): array {
        $locked = $treatment['alert'] === SoilTreatmentRecommender::NEEDS_SOIL_TEST;
        unset($treatment['alert']);

        return [...$treatment, 'locked' => $locked, ...($locked
            ? ['content' => ['short_description' => $treatment['content']['short_description']], 'images' => [], 'fertilizer_options' => []] : [])];
    }, $snapshot['treatments']);
    $report->forceFill(['engine_version' => '1', 'snapshot' => $snapshot, 'content_hash' => app(SoilReportBuilder::class)->canonicalHash($snapshot)])->save();
}

/** Rewrites the stored report as version 3 stored it: `advisory` in place of `alert`. */
function soilReportAsVersionThree(FarmerSoilReport $report): void
{
    $snapshot = $report->snapshot;
    $snapshot['version'] = 3;
    $snapshot['treatments'] = array_map(function (array $treatment): array {
        $advisory = $treatment['alert'] === SoilTreatmentRecommender::NEEDS_SOIL_TEST ? 'information_only' : 'recommended';
        unset($treatment['alert']);

        return [...$treatment, 'type' => 'physical', 'advisory' => $advisory];
    }, $snapshot['treatments']);
    $report->forceFill(['engine_version' => '3', 'snapshot' => $snapshot, 'content_hash' => app(SoilReportBuilder::class)->canonicalHash($snapshot)])->save();
}

test('a version 1 report still renders with an update notice, and Update report makes an engine 4 version and keeps the old one', function () {
    $saved = soilReportSaved($this);
    $treatments = $saved['treatments'];
    $first = FarmerSoilReport::query()->sole();
    soilReportAsVersionOne($first);
    $writes = soilReportQueries(fn () => $this->getJson($saved['report_url'])->assertOk(), 'insert into');

    $report = $this->getJson($saved['report_url'])->assertOk()->json('data');
    expect($writes)->toBe(0)
        ->and($report)->toMatchArray(['engine_version' => '1', 'snapshot_version' => 1, 'revision' => 1, 'updated_label' => null, 'can_regenerate' => true,
            'update_notice' => soilReportLang('soil_report.update_notice')]);
    // Nothing is locked even in an old report: the alert comes from the old `locked` flag, the content from what was kept.
    $gypsum = $report['treatments'][$treatments['gypsum']->id];
    expect($gypsum)->toMatchArray(['alert' => 'needs_soil_test', 'short_description' => ['en' => 'Gypsum test summary', 'hi' => 'जिप्सम जांच summary']])
        ->and($gypsum['how_to'])->toBe(['guidance' => ['en' => null, 'hi' => null], 'precautions' => ['en' => null, 'hi' => null], 'image_urls' => []])
        ->and($report['treatments'][$treatments['drainage']->id]['alert'])->toBeNull()
        ->and($report['fertilizer'])->toMatchArray(['available' => false, 'reason' => soilReportLang('soil_report.fertilizer.update_needed')])
        ->and($report['counts'])->toBe(['problems' => 2, 'treatments' => 4, 'fertilizers' => 1])
        ->and(soilReportKeys($report))->not->toContain('locked', 'advisory', 'information_only', 'details_unavailable');

    $updated = $this->postJson("{$saved['report_url']}/regenerate")->assertCreated()
        ->assertJsonPath('message', __('soil_report.regenerate.updated'))->json('data');
    expect($updated)->toMatchArray(['engine_version' => SoilReportService::ENGINE_VERSION, 'snapshot_version' => 4, 'revision' => 2,
        'can_regenerate' => true, 'update_notice' => null])
        ->and($updated['treatments'][$treatments['gypsum']->id]['how_to']['guidance'])->toBe(['en' => 'Gypsum test guidance', 'hi' => 'जिप्सम जांच guidance']);
    expect($first->fresh()->only(['engine_version', 'current_slot']))->toBe(['engine_version' => '1', 'current_slot' => null]);
});

test('a version 3 report reads its advisory as the alert, and an unchanged update after it is a 200', function () {
    $saved = soilReportSaved($this);
    $treatments = $saved['treatments'];
    soilReportAsVersionThree(FarmerSoilReport::query()->sole());

    $report = $this->getJson($saved['report_url'])->assertOk()->json('data');
    expect($report)->toMatchArray(['engine_version' => '3', 'snapshot_version' => 3, 'update_notice' => soilReportLang('soil_report.update_notice')])
        ->and($report['treatments'][$treatments['gypsum']->id]['alert'])->toBe('needs_soil_test')
        // Version 3 had no stored alert for an expert review: it is read from the stored flag.
        ->and($report['treatments'][$treatments['ploughing']->id]['alert'])->toBe('needs_expert')
        ->and($report['treatments'][$treatments['gypsum']->id]['how_to']['guidance']['en'])->toBe('Gypsum test guidance');

    $this->postJson("{$saved['report_url']}/regenerate")->assertCreated()->assertJsonPath('data.revision', 2)->assertJsonPath('data.engine_version', '4');
    $this->postJson("{$saved['report_url']}/regenerate")->assertOk()->assertJsonPath('message', __('soil_report.regenerate.unchanged'))
        ->assertJsonPath('data.revision', 2);
});

test('updating a report after the knowledge base changed adds a new current version and keeps the old one', function () {
    $saved = soilReportSaved($this);
    $first = FarmerSoilReport::query()->sole();
    $this->travel(2)->days();
    $saved['treatments']['drainage']->translations()->where('locale', 'en')->update(['name' => 'Field drainage channels']);
    SoilProblemTreatment::query()->where('is_active', false)->update(['is_active' => true]);

    $data = $this->postJson("{$saved['report_url']}/regenerate")->assertCreated()->assertJsonPath('status', true)
        ->assertJsonPath('pagination', null)->assertJsonPath('message', __('soil_report.regenerate.updated'))->json('data');
    $second = FarmerSoilReport::query()->current()->sole();
    expect($data)->toMatchArray(['id' => $second->id, 'assessment_id' => $saved['assessment_id'], 'revision' => 2, 'can_regenerate' => true,
        'counts' => ['problems' => 2, 'treatments' => 5, 'fertilizers' => 1], 'engine_version' => SoilReportService::ENGINE_VERSION]);
    expect($data['updated_label'])->toBe(['en' => 'Updated on 26 Nov 2026 · version 2',
        'hi' => __('soil_report.regenerate.updated_label', ['date' => $data['generated_at_label']['hi'], 'revision' => 2], 'hi')]);
    expect($data['treatments'][$saved['treatments']['drainage']->id]['name'])->toBe(['en' => 'Field drainage channels', 'hi' => 'खेत से पानी की निकासी']);

    // The first version is kept unchanged and marked superseded.
    $kept = $first->fresh();
    expect($kept->only(['revision', 'current_slot', 'snapshot', 'content_hash']))
        ->toBe(['revision' => 1, 'current_slot' => null, 'snapshot' => $first->snapshot, 'content_hash' => $first->content_hash])
        ->and($kept->superseded_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($second->only(['revision', 'current_slot', 'treatments_count']))->toBe(['revision' => 2, 'current_slot' => FarmerSoilReport::CURRENT, 'treatments_count' => 5]);
    expect(FarmerSoilAssessment::query()->findOrFail($saved['assessment_id'])->reportVersions->pluck('id')->all())->toBe([$first->id, $second->id]);

    // Every screen shows the current version; creating returns it without building another.
    $this->getJson($saved['report_url'])->assertOk()->assertJsonPath('data.id', $second->id)->assertJsonPath('data.revision', 2);
    $this->postJson($saved['report_url'])->assertOk()->assertJsonPath('data.id', $second->id)->assertJsonPath('message', __('soil_report.messages.existing'));
    expect(soilReportTimelineSummary($this, $saved))->toMatchArray(['report_id' => $second->id, 'counts' => $data['counts']]);
    $this->getJson("{$saved['url']}/history")->assertOk()->assertJsonPath('data.0.report.report_id', $second->id)->assertJsonPath('data.0.report.counts', $data['counts']);
    $this->getJson($saved['url'])->assertOk()->assertJsonPath('data.latest_report.report_id', $second->id)->assertJsonPath('data.latest_report.counts', $data['counts']);

    // A later assessment of the same area is compared with the current version only.
    $this->travel(1)->days();
    $later = soilAssessmentFinalize($this, $saved['url'], soilAssessmentAnswer($this, $saved['url'], soilAssessmentFull()));
    $this->getJson("{$saved['url']}/history/$later/report")->assertOk()->assertJsonPath('data.comparison.report_id', $second->id)
        ->assertJsonPath('data.comparison.assessment_id', $saved['assessment_id']);
    $this->getJson($saved['report_url'])->assertOk()->assertJsonPath('data.is_latest', false)->assertJsonPath('data.can_regenerate', true);
});

test('updating a report that would not change keeps it and writes nothing', function () {
    $saved = soilReportSaved($this);
    $report = FarmerSoilReport::query()->sole();
    $this->travel(1)->hours();

    $this->postJson("{$saved['report_url']}/regenerate")->assertOk()->assertJsonPath('message', __('soil_report.regenerate.unchanged'))
        ->assertJsonPath('data.id', $report->id)->assertJsonPath('data.revision', 1)->assertJsonPath('data.updated_label', null);
    expect(FarmerSoilReport::query()->sole()->getRawOriginal())->toBe($report->getRawOriginal());
});

test('two updates at the same time make one new version and the slower one returns it', function () {
    $saved = soilReportSaved($this);
    $saved['treatments']['drainage']->translations()->update(['name' => 'Renamed treatment']);
    $service = app(SoilReportService::class);
    $competitor = null;
    // The other request saves its version while this one is still building its snapshot.
    DB::listen(function (QueryExecuted $query) use ($service, $saved, &$competitor): void {
        if ($competitor === null && str_contains($query->sql, 'soil_problem_treatments')) {
            $competitor = false;
            $competitor = $service->regenerate(FarmerSoilAssessment::query()->findOrFail($saved['assessment_id']));
        }
    });

    $result = $service->regenerate(FarmerSoilAssessment::query()->findOrFail($saved['assessment_id']));
    expect($competitor['changed'])->toBeTrue()->and($competitor['report']->revision)->toBe(2)
        ->and($result['changed'])->toBeFalse()->and($result['report']->id)->toBe($competitor['report']->id);
    expect(FarmerSoilReport::query()->orderBy('revision')->get(['revision', 'current_slot'])->toArray())
        ->toBe([['revision' => 1, 'current_slot' => null], ['revision' => 2, 'current_slot' => FarmerSoilReport::CURRENT]]);
});

test('an update whose new version cannot be saved keeps the current version and returns it', function () {
    $saved = soilReportSaved($this);
    $first = FarmerSoilReport::query()->sole();
    $saved['treatments']['drainage']->translations()->update(['name' => 'Renamed treatment']);
    $inserted = false;
    // Another current version appears between superseding this one and saving the new one.
    Event::listen('eloquent.creating: '.FarmerSoilReport::class, function () use ($first, &$inserted): void {
        if (! $inserted) {
            $inserted = true;
            DB::table('farmer_soil_reports')->insert(['farmer_soil_assessment_id' => $first->farmer_soil_assessment_id, 'farm_id' => $first->farm_id,
                'revision' => 9, 'current_slot' => FarmerSoilReport::CURRENT, 'content_hash' => str_repeat('0', 64), 'basis' => 'assessment',
                'engine_version' => '2', 'findings_count' => 0, 'treatments_count' => 0, 'locked_count' => 0, 'problem_ids' => '[]', 'snapshot' => '{}',
                'generated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $result = app(SoilReportService::class)->regenerate(FarmerSoilAssessment::query()->findOrFail($saved['assessment_id']));
    Event::forget('eloquent.creating: '.FarmerSoilReport::class);
    expect($inserted)->toBeTrue()->and($result['changed'])->toBeFalse()->and($result['report']->id)->toBe($first->id);
    // The transaction rolled back as a whole: the first version is still current and nothing else was kept.
    expect(FarmerSoilReport::query()->sole()->only(['id', 'revision', 'current_slot', 'superseded_at']))
        ->toBe(['id' => $first->id, 'revision' => 1, 'current_slot' => FarmerSoilReport::CURRENT, 'superseded_at' => null]);
});

test('creating and updating reports share one limit per farmer across both routes', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => in_array('POST', $route->methods(), true) && str_contains((string) $route->getName(), 'soil-assessment.history.report.'));
    expect($routes->map(fn ($route): string => $route->getName())->sort()->values()->all())->toBe([
        'account.crop-activities.smart-actions.soil-assessment.history.report.regenerate',
        'account.crop-activities.smart-actions.soil-assessment.history.report.store',
        'account.farms.soil-assessment.history.report.regenerate',
        'account.farms.soil-assessment.history.report.store',
    ]);
    $routes->each(fn ($route) => expect($route->gatherMiddleware())->toContain('throttle:soil-report'));

    $setup = soilAssessmentSetup($this);
    $id = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $farmUrl = "/api/account/farms/{$setup['farm']->id}/soil-assessment";
    $wholeFarm = soilAssessmentFinalize($this, $farmUrl, soilAssessmentAnswer($this, $farmUrl, soilAssessmentFull()));
    $crop = "{$setup['url']}/history/$id/report";
    $farm = "$farmUrl/history/$wholeFarm/report";
    foreach ([$crop, "$crop/regenerate", $farm, "$farm/regenerate", $crop, "$crop/regenerate"] as $url) {
        $this->postJson($url)->assertSuccessful();
    }
    $this->postJson("$farm/regenerate")->assertTooManyRequests()->assertHeader('Retry-After')
        ->assertJsonPath('status', false)->assertJsonPath('data', null)->assertJsonPath('message', 'Too many requests. Please try again later.');
    $this->postJson($crop)->assertTooManyRequests();
    // Reading is not limited, and another farmer has a budget of their own.
    $this->getJson($crop)->assertOk();
    $other = soilReportFarm($this);
    $otherId = soilAssessmentFinalize($this, $other['url'], soilAssessmentAnswer($this, $other['url'], soilAssessmentFull()));
    $this->postJson("{$other['url']}/history/$otherId/report/regenerate")->assertOk();
});

test('the versions migration marks existing reports current with their hash and refuses to roll back once a report has versions', function () {
    $saved = soilReportSaved($this);
    $report = FarmerSoilReport::query()->sole();
    $migration = require database_path('migrations/2026_12_07_043613_add_versions_to_farmer_soil_reports_table.php');
    $columns = ['revision', 'current_slot', 'superseded_at', 'content_hash'];

    $migration->down();
    expect(array_filter($columns, fn (string $column): bool => Schema::hasColumn('farmer_soil_reports', $column)))->toBe([]);
    $migration->up();

    $backfilled = FarmerSoilReport::query()->sole();
    expect($backfilled->only(['id', 'revision', 'current_slot', 'superseded_at', 'content_hash']))->toBe(['id' => $report->id, 'revision' => 1,
        'current_slot' => FarmerSoilReport::CURRENT, 'superseded_at' => null, 'content_hash' => $report->content_hash]);
    // The backfilled hash matches the builder's, so an unchanged report stays as it is.
    $this->postJson("{$saved['report_url']}/regenerate")->assertOk()->assertJsonPath('message', __('soil_report.regenerate.unchanged'));

    $saved['treatments']['drainage']->translations()->update(['name' => 'Renamed treatment']);
    $this->postJson("{$saved['report_url']}/regenerate")->assertCreated();
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot roll back farmer_soil_reports versions');
    expect(array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn('farmer_soil_reports', $column))))->toBe($columns);
    $this->assertDatabaseCount('farmer_soil_reports', 2);
});

test('only eligible rules are evaluated and unanswered questions are listed as missing', function () {
    $setup = soilAssessmentSetup($this);
    soilReportKnowledge();
    $colour = soilReportProblem('Grey soil', 'धूसर मिट्टी', 'low');
    soilReportRule($colour, 'soil_color', ['gray']);
    $texture = soilReportProblem('Loam problem', 'दोमट समस्या', 'low');
    soilReportRule($texture, 'soil_texture', ['loamy'], state: ['is_active' => false]);
    soilReportRule($texture, 'soil_texture', ['loamy'], state: ['verification_status' => 'pending']);
    $id = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'],
        [1 => 'loamy', 2 => 'unknown', 3 => null, 4 => 'good', 5 => 'moist', 6 => ['no_problem']]));

    $report = $this->getJson("{$setup['url']}/history/$id/report")->assertOk()->json('data');
    expect($report)->toMatchArray(['problems' => [], 'next_steps' => [], 'treatments' => [], 'counts' => ['problems' => 0, 'treatments' => 0, 'fertilizers' => 0]])
        ->and($report['listen_text']['en'])->toStartWith('Made from your soil assessment. No problems found. No treatments. No fertilizers.');
    expect($report['soil']['answers'][2])->toBe(['category' => 'water_behavior', 'label' => ['en' => 'Water Behaviour', 'hi' => 'मिट्टी में पानी का व्यवहार'],
        'value' => soilReportLang('soil_assessment.not_answered')]);

    $other = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'],
        [1 => 'other', 2 => 'unknown', 3 => null, 4 => 'good', 5 => 'moist', 6 => ['no_problem']]));
    $answers = app(SoilAssessmentAnswerAdapter::class)->answers(FarmerSoilAssessment::query()->findOrFail($other));
    expect($answers['soil_texture'])->toBe(['state' => 'answered', 'option_ids' => [soilReportOption('soil_texture', 'other')->id]])
        ->and($answers['soil_color'])->toBe(['state' => 'unknown', 'option_ids' => []])
        ->and($answers['water_behavior'])->toBe(['state' => 'unknown', 'option_ids' => []])
        ->and($answers['soil_problems'])->toBe(['state' => 'answered', 'option_ids' => [soilReportOption('soil_problems', 'no_problem')->id]]);
});

test('without the treatment tables reports still list findings and say treatments are unavailable', function () {
    $setup = soilAssessmentSetup($this);
    soilReportKnowledge();
    Schema::drop('soil_problem_treatments');
    $id = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    $report = $this->getJson("{$setup['url']}/history/$id/report")->assertOk()->json('data');
    expect($report)->toMatchArray(['treatments' => [], 'next_steps' => []])
        ->and($report['counts'])->toBe(['problems' => 2, 'treatments' => 0, 'fertilizers' => 0]);
    expect($report['problems'][0])->toMatchArray(['treatments' => [], 'no_treatment_text' => soilReportLang('soil_report.treatments_unavailable')]);
});

test('a newer report of the same area compares with the previous one and the older one points to it', function () {
    $farm = soilReportFarm($this);
    $knowledge = soilReportKnowledge();
    $first = soilAssessmentFinalize($this, $farm['url'], soilAssessmentAnswer($this, $farm['url'], soilAssessmentFull()));
    $this->travel(1)->days();
    $second = soilAssessmentFinalize($this, $farm['url'], soilAssessmentAnswer($this, $farm['url'],
        array_replace(soilAssessmentFull(), [3 => 'dries_quickly', 6 => ['soil_compaction', 'surface_white_crust']])));

    $newer = $this->getJson("{$farm['url']}/history/$second/report")->assertOk()->json('data');
    expect($newer)->toMatchArray(['is_latest' => true, 'latest_report' => null, 'older_notice' => null, 'area_scope' => 'farm']);
    expect($newer['comparison'])->toMatchArray(['assessment_id' => $first, 'report_id' => FarmerSoilReport::query()->where('farmer_soil_assessment_id', $first)->value('id'),
        'added' => [['soil_problem_id' => $knowledge['salinity']->id, 'name' => ['en' => 'Salinity', 'hi' => 'लवणता']]],
        'removed' => [['soil_problem_id' => $knowledge['waterlogging']->id, 'name' => ['en' => 'Waterlogging', 'hi' => 'जलभराव']]],
        'still' => [['soil_problem_id' => $knowledge['compaction']->id, 'name' => ['en' => 'Soil Compaction', 'hi' => 'मिट्टी का संघनन']]]]);
    expect($newer['comparison']['title']['en'])->toBe('Compared with your assessment on 24 Nov 2026');
    expect($newer['problems'][0]['no_treatment_text'])->toBe(soilReportLang('soil_report.no_treatments'));

    $older = $this->getJson("{$farm['url']}/history/$first/report")->assertOk()->json('data');
    expect($older)->toMatchArray(['is_latest' => false, 'comparison' => null,
        'latest_report' => ['assessment_id' => $second, 'report_id' => FarmerSoilReport::query()->where('farmer_soil_assessment_id', $second)->value('id')]]);
    expect($older['older_notice']['en'])->toBe('Older report from your assessment on 24 Nov 2026. Your field may have changed since then.');
});

test('reports of different or uncertain areas are never compared', function () {
    $setup = soilAssessmentSetup($this);
    soilReportKnowledge();
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->travel(1)->days();
    $second = soilAssessmentSecondCrop($this, $setup);
    $otherCrop = soilAssessmentFinalize($this, $second['url'], soilAssessmentAnswer($this, $second['url'], soilAssessmentFull()));
    $farmUrl = "/api/account/farms/{$setup['farm']->id}/soil-assessment";
    $wholeFarm = soilAssessmentFinalize($this, $farmUrl, soilAssessmentAnswer($this, $farmUrl, soilAssessmentFull()));

    // Another unmapped crop is an uncertain area; a whole-farm report is never compared with a crop-area one.
    $this->getJson("{$second['url']}/history/$otherCrop/report")->assertOk()->assertJsonPath('data.comparison', null);
    $this->getJson("$farmUrl/history/$wholeFarm/report")->assertOk()->assertJsonPath('data.comparison', null)->assertJsonPath('data.is_latest', true);
    $this->getJson("{$setup['url']}/history/$first/report")->assertOk()->assertJsonPath('data.is_latest', true);

    $this->travel(1)->days();
    $again = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->getJson("{$setup['url']}/history/$again/report")->assertOk()->assertJsonPath('data.comparison.assessment_id', $first)
        ->assertJsonPath('data.comparison.added', [])->assertJsonPath('data.comparison.removed', []);
    $this->getJson("{$setup['url']}/history/$first/report")->assertOk()->assertJsonPath('data.latest_report.assessment_id', $again);
});

test('the timeline shows the latest report summary and offers to create a missing one', function () {
    $setup = soilAssessmentSetup($this);
    $knowledge = soilReportKnowledge();
    // Before any evidence the panel is there, with nothing to show.
    expect(soilReportTimelineSummary($this, $setup))->toMatchArray(['status' => 'none', 'basis' => 'none', 'report_id' => null,
        'counts' => ['problems' => 0, 'treatments' => 0, 'fertilizers' => 0], 'top_problems' => [], 'version_label' => 'live', 'can_create' => false]);
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    expect(soilReportTimelineSummary($this, $setup))->toMatchArray(['assessment_id' => $first, 'status' => 'ready', 'version_label' => 'saved',
        'newer_evidence_available' => false]);

    $this->travel(1)->days();
    $second = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'],
        array_replace(soilAssessmentFull(), [3 => 'dries_quickly', 6 => ['soil_compaction', 'surface_white_crust']])));
    $summary = soilReportTimelineSummary($this, $setup);
    expect(array_keys($summary))->toBe(['status', 'basis', 'basis_line', 'counts', 'counts_labels', 'top_problems', 'version_label',
        'newer_evidence_available', 'report_route', 'can_create', 'assessment_id', 'report_id']);
    expect($summary)->toMatchArray(['assessment_id' => $second, 'counts' => ['problems' => 2, 'treatments' => 0, 'fertilizers' => 0], 'can_create' => false,
        'report_route' => ['crop_cycle_id' => $setup['cycle_id'], 'farm_id' => $setup['farm']->id]]);
    expect(array_column($summary['top_problems'], 'soil_problem_id'))->toBe([$knowledge['salinity']->id, $knowledge['compaction']->id])
        ->and(array_column($summary['top_problems'], 'colour'))->toBe(['red', 'amber']);

    // An assessment saved before reports existed.
    FarmerSoilReport::query()->where('farmer_soil_assessment_id', $second)->delete();
    expect(soilReportTimelineSummary($this, $setup))->toMatchArray(['assessment_id' => $second, 'report_id' => null, 'status' => 'missing',
        'counts' => null, 'top_problems' => [], 'can_create' => true]);
});

test('the timeline summary costs the same queries however many activities offer Soil Assessment', function () {
    $setup = soilAssessmentSetup($this);
    soilReportKnowledge();
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->travel(1)->days();
    soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $one = soilReportQueries(fn () => soilReportTimelineSummary($this, $setup), 'farmer_soil');

    $another = $setup['activity']->replicate();
    $another->forceFill(['crop_activity_template_id' => soilAssessmentTemplate($setup)->id])->save();
    expect(soilReportQueries(fn () => soilReportTimelineSummary($this, $setup), 'farmer_soil'))->toBe($one);
});

test('history rows carry each assessment report summary with one report query', function () {
    $setup = soilAssessmentSetup($this);
    soilReportKnowledge();
    $first = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $this->travel(1)->days();
    $second = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    FarmerSoilReport::query()->where('farmer_soil_assessment_id', $first)->delete();

    $rows = null;
    $queries = soilReportQueries(function () use ($setup, &$rows): void {
        $rows = $this->getJson("{$setup['url']}/history")->assertOk()->json('data');
    }, 'farmer_soil_reports');
    expect($queries)->toBe(1);
    expect($rows[0]['report'])->toMatchArray(['assessment_id' => $second, 'status' => 'ready', 'counts' => ['problems' => 2, 'treatments' => 0, 'fertilizers' => 0],
        'can_create' => false]);
    expect($rows[1]['report'])->toMatchArray(['assessment_id' => $first, 'status' => 'missing', 'report_id' => null, 'can_create' => true]);
});

test('the dialog shows the latest saved report summary also while a new draft is open', function () {
    $setup = soilAssessmentSetup($this);
    soilReportKnowledge();
    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.latest_report', null);
    $id = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));

    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.state', 'saved')
        ->assertJsonPath('data.latest_report.assessment_id', $id)->assertJsonPath('data.latest_report.status', 'ready');
    $this->postJson("{$setup['url']}/drafts")->assertCreated();
    $this->getJson($setup['url'])->assertOk()->assertJsonPath('data.state', 'draft')
        ->assertJsonPath('data.latest_report.assessment_id', $id)->assertJsonPath('data.latest_report.counts.problems', 2);
});

test('reports are owner scoped and drafts have none', function () {
    $setup = soilAssessmentSetup($this);
    $id = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $draft = $this->postJson("{$setup['url']}/drafts")->assertCreated()->json('data');
    $this->getJson("{$setup['url']}/history/{$draft['id']}/report")->assertNotFound();
    $this->postJson("{$setup['url']}/history/{$draft['id']}/report")->assertNotFound();
    $this->postJson("{$setup['url']}/history/{$draft['id']}/report/regenerate")->assertNotFound();

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('other', ['frontend'])->plainTextToken);
    $this->getJson("{$setup['url']}/history/$id/report")->assertNotFound();
    $this->postJson("{$setup['url']}/history/$id/report")->assertNotFound();
    $this->postJson("{$setup['url']}/history/$id/report/regenerate")->assertNotFound()->assertJsonPath('status', false);
    $this->getJson("/api/account/farms/{$setup['farm']->id}/soil-assessment/history/$id/report")->assertNotFound();
    $this->postJson("/api/account/farms/{$setup['farm']->id}/soil-assessment/history/$id/report/regenerate")->assertNotFound();
    $this->assertDatabaseCount('farmer_soil_reports', 1);
});

test('read-only crops and inactive farms can read, create and update reports without writing farm data', function () {
    $setup = soilAssessmentSetup($this);
    $knowledge = soilReportKnowledge();
    $id = soilAssessmentFinalize($this, $setup['url'], soilAssessmentAnswer($this, $setup['url'], soilAssessmentFull()));
    $farmUrl = "/api/account/farms/{$setup['farm']->id}/soil-assessment";
    $wholeFarm = soilAssessmentFinalize($this, $farmUrl, soilAssessmentAnswer($this, $farmUrl, soilAssessmentFull()));
    FarmerSoilReport::query()->delete();
    FarmCropCycle::query()->whereKey($setup['cycle_id'])->update(['status' => 'completed']);
    DB::table('farms')->where('id', $setup['farm']->id)->update(['is_active' => false]);
    $activity = $setup['activity']->fresh()->only(['status', 'updated_at']);
    $assessment = FarmerSoilAssessment::query()->findOrFail($id)->only(['setup_status', 'updated_at']);
    $uses = DB::table('farm_crop_activity_smart_actions')->count();

    $this->postJson("{$setup['url']}/history/$id/report")->assertCreated()->assertJsonPath('data.assessment_id', $id);
    $this->getJson("{$setup['url']}/history/$id/report")->assertOk();
    $this->postJson("{$setup['url']}/history/$id/report/regenerate")->assertOk()->assertJsonPath('message', __('soil_report.regenerate.unchanged'));
    // Update report creates a missing report as its first version.
    $this->postJson("$farmUrl/history/$wholeFarm/report/regenerate")->assertCreated()->assertJsonPath('data.area_scope', 'farm')
        ->assertJsonPath('data.revision', 1)->assertJsonPath('message', __('soil_report.messages.generated'));
    $knowledge['compaction']->translations()->where('locale', 'en')->update(['name' => 'Hard soil']);
    $this->postJson("{$setup['url']}/history/$id/report/regenerate")->assertCreated()->assertJsonPath('data.revision', 2)
        ->assertJsonPath('data.problems.1.name.en', 'Hard soil');

    expect($setup['activity']->fresh()->only(['status', 'updated_at']))->toEqual($activity)
        ->and(FarmerSoilAssessment::query()->findOrFail($id)->only(['setup_status', 'updated_at']))->toEqual($assessment)
        ->and(DB::table('farm_crop_activity_smart_actions')->count())->toBe($uses);
    $this->postJson("{$setup['url']}/drafts")->assertConflict();
    $this->postJson("$farmUrl/drafts")->assertConflict();
});
