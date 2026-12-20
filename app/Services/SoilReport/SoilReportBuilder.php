<?php

namespace App\Services\SoilReport;

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTest;
use App\Models\SoilTestResult;
use App\Services\SoilAssessment\SoilAssessmentAnswerAdapter;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilAssessment\SoilAssessmentService;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The farmer Soil Report of one crop cycle, built live on every read and never saved: the latest
 * applicable completed Soil Assessment and the latest applicable Soil Test with confirmed results
 * (both, either or neither), the lab values rated against approved standards, the problems the
 * verified rules find with their treatments, fertilizer guidance and a "what to do" list.
 *
 * The full report (build) and the timeline summary (summary) come from one build per crop cycle, so
 * a timeline with several soil activities builds the report once.
 */
class SoilReportBuilder
{
    /** Activities with one of these smart actions show the report. */
    public const ACTIONS = [SoilAssessmentContextResolver::ACTION, SoilTestService::ACTION];

    public const ROUTE = 'account.crop-activities.soil-report';

    /** Problems sort by their stored priority first. */
    private const PRIORITY_ORDER = ['critical', 'high', 'medium', 'low'];

    /** @var array<string, array<string, mixed>> the report per crop cycle and locale, built once */
    private array $reports = [];

    public function __construct(
        private SoilAssessmentContextResolver $contexts,
        private SoilAssessmentService $assessments,
        private SoilTestService $soilTests,
        private SoilAssessmentAnswerAdapter $answers,
        private SoilProblemRuleEvaluator $evaluator,
        private SoilTestRating $rating,
        private FertilizerGuidance $fertilizer,
    ) {}

    /** @param list<string>|null $smartActions */
    public static function showsReport(?array $smartActions): bool
    {
        return array_intersect(self::ACTIONS, $smartActions ?? []) !== [];
    }

    /** @return array<string, mixed> */
    public function build(FarmCropCycle $cycle): array
    {
        return $this->reports[$cycle->id.':'.app()->getLocale()] ??= $this->make($cycle);
    }

    /**
     * The timeline card, or null when the report has nothing to show (basis `none`: no completed
     * Soil Assessment and no Soil Test with confirmed results). The full report is always built.
     *
     * @return array<string, mixed>|null
     */
    public function summary(FarmCropCycle $cycle): ?array
    {
        $report = $this->build($cycle);
        if ($report['basis']['code'] === 'none') {
            return null;
        }
        $problems = array_values(array_filter($report['problems'], fn (array $problem): bool => ! $problem['ruled_out']));
        $noAssessment = $report['assessment'] === null;

        return [
            'basis' => $report['basis']['code'],
            'basis_label' => $report['basis']['label'],
            'sentence' => __('soil_report.summary_basis.'.$report['basis']['code']),
            'evidence' => $report['evidence'],
            'counts' => [
                'problems' => $noAssessment && $problems === [] ? null : count($problems),
                'treatments' => $noAssessment && $problems === [] ? null : array_sum(array_map(fn (array $problem): int => count($problem['treatments']), $problems)),
                'nutrients' => $report['fertilizer']['status'] === 'ok' ? count($report['fertilizer']['nutrients']) : null,
                'test_values' => $report['soil_test'] === null ? null
                    : count(array_filter($report['soil_test']['parameters'], fn (array $parameter): bool => $parameter['state'] !== 'not_tested')),
            ],
            'first_action' => $report['todo'][0] ?? null,
            'updated_at' => $report['updated_at'],
            'report_route' => self::ROUTE,
        ];
    }

    /** @return array<string, mixed> */
    private function make(FarmCropCycle $cycle): array
    {
        $cycle->loadMissing(['farm', 'crop.translations', 'cropVariety.translations', 'season.translations']);
        $context = $this->contexts->forCycle($cycle);
        $assessment = $this->assessments->latestApplicable($context);
        $test = $this->soilTests->displayed($context, fn (SoilTest $test): bool => $test->results->contains(fn (SoilTestResult $result): bool => $result->confirmed_at !== null));
        $results = $test?->results->whereNotNull('confirmed_at')->keyBy('parameter_code');
        $stateId = $cycle->farm->state_id;
        $ratings = [];
        foreach (SoilTestParameters::codes() as $code) {
            $ratings[$code] = $this->rating->rate($code, $results?->get($code), $stateId);
        }
        $problems = $this->problems($assessment, $ratings);
        $fertilizer = $this->fertilizer->forCycle($cycle, $results, $ratings);
        $basis = match (true) {
            $assessment !== null && $test !== null => 'both',
            $test !== null => 'test',
            $assessment !== null => 'assessment',
            default => 'none',
        };

        return [
            'context' => $this->context($cycle, $fertilizer['area']),
            'basis' => ['code' => $basis, 'label' => __("soil_report.bases.$basis"), 'sentence' => __("soil_report.basis_sentences.$basis")],
            'evidence' => [
                'assessment' => $this->evidence($assessment?->assessed_at, $assessment !== null, $assessment?->id, 'assessed'),
                'soil_test' => $test?->test_date !== null ? $this->evidence($test->test_date, true, $test->id, 'test_date', false)
                    : $this->evidence($test?->created_at, $test !== null, $test?->id, 'uploaded'),
            ],
            'todo' => $this->todo($assessment !== null, $test !== null, $problems, $fertilizer),
            'assessment' => $assessment === null ? null : $this->assessment($context, $assessment),
            'soil_test' => $test === null ? null : $this->soilTest($context, $test, $results, $ratings),
            'problems' => $problems,
            'fertilizer' => $this->fertilizerSection($fertilizer),
            'technical' => $this->technical($results, $ratings, $fertilizer),
            'updated_at' => $this->updatedAt($assessment, $results),
        ];
    }

    /**
     * The problems the verified rules find from the answers and the rated lab values, in priority
     * order; a problem the soil test rules out stays last, without treatments.
     *
     * @param  array<string, array<string, mixed>>  $ratings
     * @return list<array<string, mixed>>
     */
    private function problems(?FarmerSoilAssessment $assessment, array $ratings): array
    {
        $labStatuses = collect($ratings)->where('state', 'rated')
            ->map(fn (array $rating): array => ['status' => $rating['level']['code'], 'standard_code' => $rating['standard_code']])->all();
        $findings = $this->evaluator->evaluate($assessment === null ? [] : $this->answers->answers($assessment), $labStatuses)['findings'];
        if ($findings === []) {
            return [];
        }
        $problemIds = array_column($findings, 'soil_problem_id');
        $problems = SoilProblem::query()->with('translations')->findMany($problemIds)->keyBy('id');
        $links = SoilProblemTreatment::query()->whereIn('soil_problem_id', $problemIds)
            ->where('verification_status', 'verified')->where('is_active', true)
            ->whereHas('soilTreatment', fn (Builder $treatments): Builder => $treatments->published())
            ->with(['soilTreatment.translations', 'soilTreatment' => fn ($query) => $query->withExists('fertilizers')])
            ->orderBy('sort_order')->orderBy('id')->get()->groupBy('soil_problem_id');
        $options = SoilAssessmentOptions::catalog()->keyBy('id');

        return collect($findings)
            ->map(fn (array $finding): array => $this->problem($finding, $problems[$finding['soil_problem_id']], $links->get($finding['soil_problem_id'], collect()), $options))
            ->sortBy([
                fn (array $a, array $b): int => $a['ruled_out'] <=> $b['ruled_out'],
                fn (array $a, array $b): int => self::rank(self::PRIORITY_ORDER, $a['priority']) <=> self::rank(self::PRIORITY_ORDER, $b['priority']),
                fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order'],
                fn (array $a, array $b): int => $a['id'] <=> $b['id'],
            ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $finding
     * @param  Collection<int, SoilProblemTreatment>  $links
     * @param  Collection<int, SoilAssessmentType>  $options
     * @return array<string, mixed>
     */
    private function problem(array $finding, SoilProblem $problem, Collection $links, Collection $options): array
    {
        $ruledOut = $finding['evidence'] === SoilProblemRuleEvaluator::REQUIRES_CONFIRMATION;
        $evidence = array_values(array_filter([
            in_array('assessment', $finding['sources'], true) ? 'from_assessment' : null,
            ! $ruledOut && $finding['evidence'] === 'suspected' ? 'needs_check' : null,
            ! $ruledOut && $finding['evidence'] === 'lab_supported' ? 'confirmed_by_test' : null,
            $ruledOut ? 'ruled_out_by_test' : null,
        ]));
        $said = collect($finding['supporting_option_ids'])->map(fn (int $id): ?string => $options->get($id)?->translation()?->title)->filter()->implode(', ');
        $treatments = $ruledOut ? [] : $links
            ->filter(fn (SoilProblemTreatment $link): bool => array_intersect($link->allowed_evidence ?? [], $finding['evidence_all']) !== [])
            ->map(fn (SoilProblemTreatment $link): array => $this->treatment($link))->values()->all();

        return [
            'id' => $problem->id,
            'name' => $problem->translation()?->name,
            'priority' => $problem->default_priority,
            'sort_order' => $problem->sort_order,
            'from' => $said === '' ? null : __('soil_report.problem_from', ['answers' => $said]),
            'evidence' => $evidence,
            'evidence_labels' => array_map(fn (string $code): string => __("soil_report.evidence.$code"), $evidence),
            'ruled_out' => $ruledOut,
            'reason' => match (true) {
                $ruledOut => __('soil_report.problem_reasons.ruled_out', ['values' => self::labValues($finding['contradicting_lab'])]),
                in_array('confirmed_by_test', $evidence, true) => __('soil_report.problem_reasons.confirmed', ['values' => self::labValues($finding['supporting_lab'])]),
                in_array('needs_check', $evidence, true) => __('soil_report.problem_reasons.needs_check'),
                default => null,
            },
            'treatments' => $treatments,
        ];
    }

    /** @return array<string, mixed> */
    private function treatment(SoilProblemTreatment $link): array
    {
        $treatment = $link->soilTreatment;
        $material = in_array($treatment->treatment_type, config('soil_test.report.material_treatment_types'), true) || $treatment->fertilizers_exists;

        return [
            'id' => $treatment->id,
            'name' => $treatment->translation()?->name,
            'short_description' => $treatment->translation()?->short_description,
            'type' => $treatment->treatment_type,
            'role' => $link->recommendation_type,
            'role_label' => __("soil_report.treatment_roles.{$link->recommendation_type}"),
            'timing' => $treatment->application_timing,
            'timing_label' => __("soil_treatments.timings.{$treatment->application_timing}"),
            'timing_days' => $treatment->application_days,
            'requires_soil_test' => (bool) $treatment->requires_soil_test,
            'requires_expert_review' => (bool) $treatment->requires_expert_review,
            'amount_note' => $material ? 'ask_expert' : null,
            'amount_note_label' => $material ? __('soil_report.ask_expert_amount') : null,
        ];
    }

    /**
     * Missing evidence, the first treatment of each certain problem, then the fertilizer steps (D5).
     *
     * @param  list<array<string, mixed>>  $problems
     * @param  array<string, mixed>  $fertilizer
     * @return list<array{code: string, title: string, subtitle: string}>
     */
    private function todo(bool $hasAssessment, bool $hasTest, array $problems, array $fertilizer): array
    {
        $item = fn (string $code, string $title, string $subtitle): array => ['code' => $code, 'title' => $title, 'subtitle' => $subtitle];
        $todo = [];
        if (! $hasAssessment) {
            $todo[] = $item('assessment', __('soil_report.todo.assessment.title'), __('soil_report.todo.assessment.subtitle'));
        }
        if (! $hasTest) {
            $todo[] = $item('soil_test', __('soil_report.todo.soil_test.title'), __('soil_report.todo.soil_test.subtitle'));
        }
        foreach ($problems as $problem) {
            if (! $problem['ruled_out'] && ! in_array('needs_check', $problem['evidence'], true) && $problem['treatments'] !== []) {
                $todo[] = $item('treatment', (string) $problem['treatments'][0]['name'], (string) $problem['name']);
            }
        }
        if ($fertilizer['status'] === 'no_recommendation') {
            $todo[] = $item('no_recommendation', __('soil_report.todo.no_recommendation.title'), __('soil_report.todo.no_recommendation.subtitle'));
        }
        $withProducts = array_filter($fertilizer['nutrients'], fn (array $nutrient): bool => $nutrient['state'] === 'ok');
        if ($withProducts !== []) {
            $todo[] = $item('apply', __('soil_report.todo.apply.title', ['nutrients' => implode(', ', array_column($withProducts, 'short_label'))]),
                __('soil_report.todo.apply.subtitle'));
        }
        foreach ($fertilizer['nutrients'] as $nutrient) {
            if ($nutrient['state'] === 'no_product') {
                $todo[] = $item('no_product', __('soil_report.todo.no_product.title', ['nutrient' => $nutrient['short_label']]),
                    __('soil_report.todo.no_product.subtitle'));
            }
        }

        return $todo;
    }

    /**
     * @param  array<string, mixed>  $area
     * @return array<string, mixed>
     */
    private function context(FarmCropCycle $cycle, array $area): array
    {
        return [
            'crop_cycle_id' => $cycle->id,
            'crop' => $cycle->crop?->translatedName(),
            'variety' => $cycle->cropVariety?->translatedName(),
            'season' => $cycle->season?->translatedName(),
            'farm' => $cycle->farm->name,
            'place' => collect([$cycle->farm->village, ...collect($cycle->farm->regionContext()['applicable_regions'] ?? [])
                ->reject(fn (array $region): bool => $region['region_type'] === 'country')->pluck('name')])->filter()->unique()->implode(', ') ?: null,
            'area' => $area['value'],
            'area_unit' => $area['unit'],
            'area_unit_label' => $area['unit_label'],
            'area_hectares' => $area['hectares'] === null ? null : (string) round((float) $area['hectares'], 4),
            'area_reason' => $area['reason'],
        ];
    }

    /**
     * One evidence chip. `date_source`: `assessed`, `test_date` (printed on the report) or `uploaded`
     * (a report without a test date shows when it was added); null while the evidence is missing.
     *
     * @return array{done: bool, id: ?int, date: ?string, label: ?string, date_source: ?string}
     */
    private function evidence(?CarbonInterface $date, bool $done, ?int $id, string $source, bool $moment = true): array
    {
        $day = $date === null ? null : ($moment ? $this->local($date) : CarbonImmutable::instance($date));

        return ['done' => $done, 'id' => $id, 'date' => $day?->toDateString(), 'label' => $day === null ? null : $this->date($day, false),
            'date_source' => $done ? $source : null];
    }

    /** @return array<string, mixed> */
    private function assessment(SoilAssessmentContext $context, FarmerSoilAssessment $assessment): array
    {
        $stored = $assessment->answers();

        return [
            'id' => $assessment->id,
            'date' => $this->local($assessment->assessed_at)->toDateString(),
            'date_label' => $this->date($assessment->assessed_at),
            'origin' => $context->origin($assessment),
            'answers' => array_map(fn (string $field): array => ['field' => $field, 'question' => __("soil_assessment.steps.$field"),
                'answer' => SoilAssessmentOptions::answer($field, $stored[$field])['label']], SoilAssessmentOptions::fields()),
        ];
    }

    /**
     * @param  Collection<string, SoilTestResult>  $results
     * @param  array<string, array<string, mixed>>  $ratings
     * @return array<string, mixed>
     */
    private function soilTest(SoilAssessmentContext $context, SoilTest $test, Collection $results, array $ratings): array
    {
        return [
            'id' => $test->id,
            'test_date' => $test->test_date?->toDateString(),
            'date_label' => $test->test_date === null ? null : $this->date($test->test_date, false),
            'laboratory_name' => $test->laboratory_name,
            'origin' => SoilTestService::origin($context, $test),
            'parameters' => array_map(function (string $code) use ($results, $ratings): array {
                $result = $results->get($code);
                $rating = $ratings[$code];

                return [
                    'code' => $code,
                    'label' => __("soil_test.parameters.$code.label"),
                    'short_label' => __("soil_test.parameters.$code.short"),
                    'value' => $result?->reported_value,
                    'unit_code' => $result?->unit_code,
                    'unit_label' => $result === null || $result->unit_code === null || $result->unit_code === 'unitless' ? null : __("soil_test.units.{$result->unit_code}"),
                    'reporting_basis' => $result?->reporting_basis,
                    'test_method' => $result?->test_method,
                    'state' => $rating['state'],
                    'state_label' => __("soil_report.states.{$rating['state']}"),
                    'reason' => $rating['reason'],
                    'reason_label' => $rating['reason'] === null ? null : __("soil_report.reasons.{$rating['reason']}"),
                    'level' => $rating['level'],
                    'standard_code' => $rating['standard_code'],
                ];
            }, SoilTestParameters::codes()),
        ];
    }

    /**
     * @param  array<string, mixed>  $fertilizer
     * @return array<string, mixed>
     */
    private function fertilizerSection(array $fertilizer): array
    {
        return [
            'status' => $fertilizer['status'],
            'message' => $fertilizer['status'] === 'ok' ? null : __('soil_report.no_recommendation'),
            'recommendation_id' => $fertilizer['recommendation_id'],
            'area_reason' => $fertilizer['area']['reason'],
            'area_reason_label' => $fertilizer['area']['reason'] === null ? null : __("soil_report.area_reasons.{$fertilizer['area']['reason']}"),
            'nutrients' => $fertilizer['nutrients'],
        ];
    }

    /**
     * Per tested parameter: its method, the standard of the soil test section, and for a nutrient
     * parameter the standard, level and quantity the fertilizer amount used (both when they differ).
     *
     * @param  Collection<string, SoilTestResult>|null  $results
     * @param  array<string, array<string, mixed>>  $ratings
     * @param  array<string, mixed>  $fertilizer
     * @return list<array<string, mixed>>
     */
    private function technical(?Collection $results, array $ratings, array $fertilizer): array
    {
        if ($results === null) {
            return [];
        }
        $quantities = collect($fertilizer['nutrients'])->filter(fn (array $nutrient): bool => $nutrient['basis']['parameter_code'] !== null)
            ->groupBy(fn (array $nutrient): string => $nutrient['basis']['parameter_code']);

        return collect(SoilTestParameters::codes())->filter(fn (string $code): bool => $results->has($code))
            ->map(fn (string $code): array => [
                'code' => $code,
                'label' => __("soil_test.parameters.$code.label"),
                'value' => $results[$code]->reported_value,
                'unit_label' => in_array($results[$code]->unit_code, [null, 'unitless'], true) ? null : __("soil_test.units.{$results[$code]->unit_code}"),
                'method' => $results[$code]->test_method,
                'standard_code' => $ratings[$code]['standard_code'],
                'level' => $ratings[$code]['level']['code'] ?? null,
                'quantity_basis' => $quantities->get($code, collect())->map(fn (array $nutrient): array => [
                    'nutrient_code' => $nutrient['code'],
                    'basis' => $nutrient['basis']['code'],
                    'standard_code' => $nutrient['basis']['standard_code'],
                    'level' => $nutrient['basis']['level']['code'] ?? null,
                    'same_standard_as_soil_test' => $nutrient['basis']['same_standard_as_soil_test'],
                    'per_ha' => $nutrient['per_ha'],
                    'unit' => $nutrient['unit'],
                    'unit_label' => $nutrient['unit_label'],
                    'area_unit' => $nutrient['area_unit'],
                    'area_unit_label' => $nutrient['area_unit_label'],
                ])->values()->all(),
            ])->values()->all();
    }

    /**
     * The newest evidence: the assessment date or the latest confirmation of a lab value.
     *
     * @param  Collection<string, SoilTestResult>|null  $results
     * @return array{date: string, label: string}|null
     */
    private function updatedAt(?FarmerSoilAssessment $assessment, ?Collection $results): ?array
    {
        $dates = array_filter([$assessment?->assessed_at, $results?->max('confirmed_at')]);
        if ($dates === []) {
            return null;
        }
        $newest = collect($dates)->map(fn (CarbonInterface $date): CarbonImmutable => CarbonImmutable::instance($date))->max();

        return ['date' => $this->local($newest)->toDateString(), 'label' => $this->date($newest)];
    }

    /** @param list<array{parameter_code: string, status: string}> $values */
    private static function labValues(array $values): string
    {
        return collect($values)->map(fn (array $value): string => __("soil_test.parameters.{$value['parameter_code']}.short")
            .': '.__("soil_test.statuses.{$value['status']}"))->implode(', ');
    }

    /** "2 Dec 2026"; a date without a time (`$moment` false) is never moved to another day. */
    private function date(CarbonInterface $date, bool $moment = true): string
    {
        return ($moment ? $this->local($date) : CarbonImmutable::instance($date))->locale(app()->getLocale())->translatedFormat('j M Y');
    }

    private function local(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->setTimezone(config('crop_timeline.timezone'));
    }

    /** @param list<string> $order */
    private static function rank(array $order, ?string $value): int
    {
        $index = array_search($value, $order, true);

        return $index === false ? count($order) : $index;
    }
}
