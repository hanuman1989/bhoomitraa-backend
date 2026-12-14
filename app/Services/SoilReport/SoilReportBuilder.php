<?php

namespace App\Services\SoilReport;

use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilAssessmentResult;
use App\Models\Fertilizer;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilTest;
use App\Models\SoilTestResult;
use App\Models\SoilTreatment;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use App\Services\SoilTest\SoilTestClassifier;
use App\Services\SoilTest\SoilTestParameters;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Assembles the report snapshot from the evidence (an assessment and/or a soil test), the findings,
 * their treatments and the fertilizer guidance. Pure assembly: every text is copied in both
 * languages so later admin edits never change a saved version. Images are stored as paths and
 * turned into URLs when the report is read.
 */
class SoilReportBuilder
{
    /**
     * 4: treatments carry an expert `alert` instead of `advisory`; only the texts the report shows are kept.
     * 3: the evidence context, the soil test, findings' sources and lab evidence, and fertilizer guidance.
     * 2: every treatment has `advisory` and its full content; version 1 stored `locked` and only a summary for it.
     */
    public const SNAPSHOT_VERSION = 4;

    /** A lab result the farmer has not confirmed yet: shown, never used. */
    public const PENDING = 'pending';

    /** Cache key of the daily check that the configured precaution slugs exist. */
    public const PRECAUTION_SLUGS_CACHE_KEY = 'soil_report.precaution_slugs_check';

    private const PRIORITY_ORDER = ['critical', 'high', 'medium', 'low'];

    private const EVIDENCE_ORDER = ['lab_supported', 'reported', 'suspected', SoilProblemRuleEvaluator::REQUIRES_CONFIRMATION];

    private const PROBLEM_CONTENT = ['short_description', 'possible_causes', 'crop_impact', 'identification_signs', 'confirmation_guidance'];

    private const TREATMENT_CONTENT = ['short_description', 'application_guidance', 'precautions'];

    /**
     * Display order: priority (critical first), then evidence (lab supported, reported, suspected,
     * requires confirmation), then name.
     *
     * @template TFinding of array{soil_problem_id: int, evidence: string}
     *
     * @param  list<TFinding>  $findings
     * @param  Collection<int, SoilProblem>  $problems  keyed by id, with translations
     * @return list<TFinding>
     */
    public function orderFindings(array $findings, Collection $problems): array
    {
        $key = function (array $finding) use ($problems): array {
            $problem = $problems->get($finding['soil_problem_id']);

            return [$this->rank(self::PRIORITY_ORDER, $problem?->default_priority), $this->rank(self::EVIDENCE_ORDER, $finding['evidence']),
                mb_strtolower((string) SoilReportText::field($problem?->translations ?? collect(), 'name')[config('languages.default')]),
                $finding['soil_problem_id']];
        };
        usort($findings, fn (array $first, array $second): int => $key($first) <=> $key($second));

        return $findings;
    }

    /**
     * @param  array<string, mixed>|null  $lab  from lab(); null without a soil test
     * @param  array{findings: list<array<string, mixed>>, not_evaluated: list<array{missing_categories: list<string>}>}  $evaluation  findings in display order
     * @param  Collection<int, SoilProblem>  $problems  keyed by id, with translations
     * @param  array{available: bool, groups: list<list<array<string, mixed>>>, treatments: array<int, array<string, mixed>>}  $recommendations
     * @param  array<string, mixed>  $fertilizer  from SoilFertilizerGuidance
     * @return array<string, mixed>
     */
    public function build(SoilAssessmentContext $context, ?FarmerSoilAssessment $assessment, ?array $lab, array $evaluation,
        Collection $problems, array $recommendations, array $fertilizer): array
    {
        $catalog = SoilAssessmentOptions::catalog();
        $options = $catalog->keyBy('id');
        $missing = $assessment === null ? [] : array_merge([], ...array_column($evaluation['not_evaluated'], 'missing_categories'));
        $findings = $evaluation['findings'];
        $this->warnMissingPrecautionSlugs();

        return [
            'version' => self::SNAPSHOT_VERSION,
            'context' => [
                'farm_id' => $context->farm->id,
                'farm_crop_cycle_id' => $context->cycle?->id,
                'area_scope' => $context->areaScope,
                'cultivated_area' => $context->areaSnapshot['cultivated_area'],
                'area_unit' => $context->areaSnapshot['area_unit'],
            ],
            'assessment' => $assessment === null ? null : [
                'id' => $assessment->id,
                'assessed_at' => $assessment->assessed_at->toIso8601String(),
                'area_scope' => $assessment->area_scope,
                'area_label' => SoilReportText::lang("soil_assessment.areas.{$assessment->area_scope}"),
                'answers' => array_map(fn (string $category): array => $this->answer($assessment, $category, $catalog), SoilAssessmentType::CATEGORIES),
            ],
            'lab' => $lab,
            'findings' => array_map(fn (array $finding, int $index): array => $this->finding($finding, $problems->get($finding['soil_problem_id']),
                $options, $recommendations['groups'][$index] ?? []), $findings, array_keys($findings)),
            'treatments' => array_map(fn (array $entry): array => $this->treatment($entry), $recommendations['treatments']),
            'missing_categories' => array_values(array_intersect(SoilAssessmentType::CATEGORIES, $missing)),
            'treatments_available' => $recommendations['available'],
            'fertilizer' => $fertilizer,
        ];
    }

    /**
     * Writes one warning when a urea or lime slug configured for the fertilizer precautions
     * (config soil_report) is not in the database: the precautions would then miss that product
     * or treatment. The check runs at most once a day (cached), and the warning is written only
     * when the check runs. What the farmer sees does not change.
     */
    private function warnMissingPrecautionSlugs(): void
    {
        Cache::remember(self::PRECAUTION_SLUGS_CACHE_KEY, now()->addDay(), function (): array {
            $missing = array_filter([
                'urea_fertilizer_slugs' => $this->missingSlugs(Fertilizer::query(), config('soil_report.urea_fertilizer_slugs')),
                'lime_treatment_slugs' => $this->missingSlugs(SoilTreatment::query(), config('soil_report.lime_treatment_slugs')),
            ]);
            if ($missing !== []) {
                Log::warning('Soil report precaution slugs are missing from the database.', $missing);
            }

            return $missing;
        });
    }

    /**
     * @param  Builder<Fertilizer|SoilTreatment>  $query
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function missingSlugs(Builder $query, array $slugs): array
    {
        return array_values(array_diff($slugs, $query->whereIn('slug', $slugs)->pluck('slug')->all()));
    }

    /**
     * The soil test as the report shows it: each result as written; confirmed ones rated against
     * the standard for the farm's state or All India (SoilTestClassifier), unconfirmed ones
     * pending. A sample of unknown area saved on this crop stands for the report's own area.
     *
     * Each rated result keeps its matched `range`, and `standards` keeps the definition of every
     * standard a value was compared with, so a saved report keeps its meaning after an admin edits
     * the standard.
     *
     * @param  list<int>  $regionIds  the farm's region chain (village up to country)
     * @return array<string, mixed>
     */
    public function lab(SoilTest $test, string $areaScope, array $regionIds): array
    {
        $order = array_flip(SoilTestParameters::codes());
        $sample = $test->results->sortBy(fn (SoilTestResult $result): int => $order[$result->parameter_code] ?? PHP_INT_MAX)->values()
            ->map(fn (SoilTestResult $result): array => $this->measured($result))->all();
        $results = array_map(fn (array $measured): array => [...$measured, ...($measured['confirmed']
            ? SoilTestClassifier::classify($measured, ['region_ids' => $regionIds])
            : ['state' => self::PENDING, 'status' => null, 'standard_code' => null, 'reason' => null, 'range' => null])], $sample);
        $codes = array_values(array_unique(array_filter(array_column($results, 'standard_code'))));

        return [
            'soil_test_id' => $test->id,
            'test_date' => $test->test_date?->toDateString(),
            'area_scope' => $test->area_scope === 'unknown' ? $areaScope : $test->area_scope,
            'results' => $results,
            'standards' => array_combine($codes, array_map(SoilTestClassifier::definition(...), $codes)),
        ];
    }

    /**
     * The report basis, as stored in `farmer_soil_reports.basis`: what evidence was used. A soil test
     * counts only when at least one of its confirmed values could be rated.
     *
     * @param  array<string, mixed>  $snapshot
     * @return 'combined'|'assessment'|'soil_test'|'none'
     */
    public static function basis(array $snapshot): string
    {
        $assessed = ($snapshot['assessment'] ?? null) !== null;
        $tested = collect($snapshot['lab']['results'] ?? [])->contains('state', SoilTestClassifier::CLASSIFIED);

        return match (true) {
            $assessed && $tested => 'combined',
            $assessed => 'assessment',
            $tested => 'soil_test',
            default => 'none',
        };
    }

    /**
     * One question and the farmer's answer, e.g. Soil Problems: "Hard Soil, Subsoil Hardpan".
     *
     * @param  Collection<int, SoilAssessmentType>  $catalog
     * @return array<string, mixed>
     */
    private function answer(FarmerSoilAssessment $assessment, string $category, Collection $catalog): array
    {
        $chosen = $assessment->results->where('assessment_type', $category)
            ->map(fn (FarmerSoilAssessmentResult $row): ?SoilAssessmentType => $catalog->first(fn (SoilAssessmentType $option): bool => $row->soil_assessment_type_id !== null
                ? $option->id === $row->soil_assessment_type_id
                : $option->assessment_type === $category && $option->slug === $row->other_type))
            ->filter()->values();

        return [
            'category' => $category,
            'label' => SoilReportText::lang("soil_assessment.steps.$category"),
            'value' => $chosen->isEmpty() ? SoilReportText::lang('soil_assessment.not_answered')
                : SoilReportText::join($chosen->map(fn (SoilAssessmentType $option): array => SoilReportText::field($option->translations, 'title'))->all()),
            'option_ids' => $chosen->pluck('id')->all(),
        ];
    }

    /**
     * A result as written, without any rating.
     *
     * @return array<string, mixed>
     */
    private function measured(SoilTestResult $result): array
    {
        return [
            'parameter_code' => $result->parameter_code,
            'reported_value' => $result->reported_value,
            'numeric_value' => $result->numeric_value === null ? null : (string) BigDecimal::of($result->numeric_value)->stripTrailingZeros(),
            'qualifier' => $result->qualifier,
            'unit_code' => $result->unit_code,
            'reporting_basis' => $result->reporting_basis,
            'test_method' => $result->test_method,
            'confirmed' => $result->confirmed_at !== null,
        ];
    }

    /**
     * @param  array{soil_problem_id: int, evidence: string, evidence_all: list<string>, matched_rules: list<array<string, mixed>>, supporting_option_ids: list<int>, supporting_lab: list<array<string, string>>, contradicting_lab: list<array<string, mixed>>, sources: list<string>}  $finding
     * @param  Collection<int, SoilAssessmentType>  $options  keyed by id
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>
     */
    private function finding(array $finding, SoilProblem $problem, Collection $options, array $groups): array
    {
        return [
            'soil_problem_id' => $problem->id,
            'slug' => $problem->slug,
            'name' => SoilReportText::field($problem->translations, 'name'),
            'type' => $problem->problem_type,
            'priority' => $problem->default_priority,
            'evidence' => $finding['evidence'],
            'evidence_all' => $finding['evidence_all'],
            'matched_rules' => $finding['matched_rules'],
            'supporting_options' => collect($finding['supporting_option_ids'])->map(fn (int $id): ?SoilAssessmentType => $options->get($id))->filter()
                ->map(fn (SoilAssessmentType $option): array => ['id' => $option->id, 'category' => $option->assessment_type,
                    'name' => SoilReportText::field($option->translations, 'title')])->values()->all(),
            'supporting_lab' => $finding['supporting_lab'],
            // Classified values that disagree with every soil-test rule of the problem (evidence `requires_confirmation`).
            'contradicting_lab' => $finding['contradicting_lab'],
            'sources' => $finding['sources'],
            'content' => $this->texts($problem->translations, self::PROBLEM_CONTENT),
            'treatment_groups' => $groups,
        ];
    }

    /**
     * SHA-256 of the snapshot with associative keys sorted at every level and list order kept. The
     * snapshot holds no build time, so the same answers and knowledge give the same hash.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function canonicalHash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonical($snapshot), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * Full content, images and products for every treatment; one to check first carries its `alert`.
     *
     * @param  array{treatment: SoilTreatment, alert: ?string, owner_finding_index: int, helps_problem_ids: list<int>}  $entry
     * @return array<string, mixed>
     */
    private function treatment(array $entry): array
    {
        $treatment = $entry['treatment'];

        return [
            'id' => $treatment->id,
            'slug' => $treatment->slug,
            'name' => SoilReportText::field($treatment->translations, 'name'),
            'timing' => ['application_timing' => $treatment->application_timing, 'application_days' => $treatment->application_days],
            'requires_soil_test' => $treatment->requires_soil_test,
            'requires_expert_review' => $treatment->requires_expert_review,
            'alert' => $entry['alert'],
            'content' => $this->texts($treatment->translations, self::TREATMENT_CONTENT),
            'images' => $treatment->images->pluck('image')->values()->all(),
            // Product options only, never quantities.
            'fertilizer_options' => $treatment->fertilizers->map(fn (Fertilizer $fertilizer): array => ['id' => $fertilizer->id, 'slug' => $fertilizer->slug,
                'name' => SoilReportText::field($fertilizer->translations, 'name'), 'image' => $fertilizer->primaryImage?->image_path])->values()->all(),
            'owner_finding_index' => $entry['owner_finding_index'],
            'helps_problem_ids' => $entry['helps_problem_ids'],
        ];
    }

    /**
     * @param  Collection<int, mixed>  $translations
     * @param  list<string>  $fields
     * @return array<string, array<string, ?string>>
     */
    private function texts(Collection $translations, array $fields): array
    {
        $texts = [];
        foreach ($fields as $field) {
            $texts[$field] = SoilReportText::field($translations, $field);
        }

        return $texts;
    }

    /** @param  list<string>  $order */
    private function rank(array $order, ?string $value): int
    {
        $position = array_search($value, $order, true);

        return $position === false ? count($order) : $position;
    }
}
