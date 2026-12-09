<?php

namespace App\Services\SoilReport;

use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilReport;
use App\Models\SoilProblem;
use App\Services\SoilAssessment\SoilAssessmentAnswerAdapter;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilAssessment\SoilAssessmentService;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use App\Services\SoilTest\SoilTestClassifier;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Creates, updates and finds Soil Reports. A report is built from a saved assessment's own answers
 * and the area's newest applicable soil test (only its confirmed values count), with the knowledge
 * base of the day it is built; a built version never changes. "Update report" adds a new version
 * and keeps the previous one, marked superseded.
 *
 * Reports with an assessment are stored and versioned. Without one (a soil test only, or no
 * evidence yet) the report is built each time it is read and never stored. Knows nothing about
 * HTTP or the crop timeline, so other screens can reuse it.
 */
class SoilReportService
{
    /**
     * Bump when the way reports are built changes. 3: soil test results, soil-test rules and fertilizer
     * guidance. 2: information-only treatments keep their full content.
     */
    public const ENGINE_VERSION = '3';

    /** The stored `basis` column per report basis (SoilReportBuilder::basis); the last two are never stored. */
    private const COLUMN_BASIS = ['assessment_only' => 'assessment', 'combined' => 'combined', 'lab_only' => 'soil_test', 'limited' => 'none'];

    /** What makes two soil tests the same evidence: the confirmed values as written. */
    private const LAB_EVIDENCE = ['parameter_code', 'reported_value', 'unit_code', 'reporting_basis', 'test_method'];

    public function __construct(private SoilAssessmentAnswerAdapter $answers, private SoilProblemRuleEvaluator $evaluator,
        private SoilTreatmentRecommender $recommender, private SoilReportBuilder $builder, private SoilFertilizerGuidance $fertilizers,
        private SoilAssessmentContextResolver $contexts, private SoilAssessmentService $assessments, private SoilTestService $soilTests) {}

    /**
     * The Soil Health Report of a crop or the farm. Never writes:
     * - the current stored report of the area's latest applicable assessment, when that assessment
     *   was saved for this same crop (or for the farm itself);
     * - otherwise a report built now and not stored (`exists` false): from a soil test only, from
     *   another crop's or the farm's assessment, from an assessment whose report is missing, or
     *   from no evidence at all.
     */
    public function forContext(SoilAssessmentContext $context): FarmerSoilReport
    {
        $assessment = $this->assessments->latestApplicable($context);
        $stored = $this->ownsAssessment($context, $assessment) ? $this->existing($assessment) : null;

        return $stored?->setRelation('assessment', $assessment) ?? $this->live($context, $assessment);
    }

    /**
     * "Update report" from a crop or the farm: regenerates its own assessment's report (a new
     * version only when something changed); otherwise returns the report built now, unchanged.
     *
     * @return array{report: FarmerSoilReport, changed: bool}
     */
    public function updateForContext(SoilAssessmentContext $context): array
    {
        $assessment = $this->assessments->latestApplicable($context);

        return $this->ownsAssessment($context, $assessment) ? $this->regenerate($assessment, $context)
            : ['report' => $this->live($context, $assessment), 'changed' => false];
    }

    /**
     * Whether evidence newer than a stored report's exists: another latest applicable assessment, or
     * a soil test with other confirmed values. A report built on read always uses the latest.
     */
    public function newerEvidenceAvailable(FarmerSoilReport $report, SoilAssessmentContext $context): bool
    {
        if (! $report->exists) {
            return false;
        }
        $assessment = $this->assessments->latestApplicable($context);
        if ($assessment !== null && $assessment->id !== $report->farmer_soil_assessment_id) {
            return true;
        }
        $test = $this->soilTests->latestApplicable($context);

        return $this->labEvidence($test === null ? null : $this->builder->lab($test, $context->areaScope, []))
            !== $this->labEvidence($report->snapshot['lab'] ?? null);
    }

    /** The context a stored report belongs to: its assessment's crop, or the farm when it has none (or the crop is gone). */
    public function contextFor(FarmerSoilAssessment $assessment): SoilAssessmentContext
    {
        $cycle = $assessment->farm_crop_cycle_id === null ? null : FarmCropCycle::query()->find($assessment->farm_crop_cycle_id);

        return $cycle === null ? $this->contexts->forFarm($assessment->user_id, (string) $assessment->farm_id) : $this->contexts->forCycle($cycle);
    }

    /** The assessment's current report, created when it has none. Safe to repeat, also concurrently (one current version per assessment). */
    public function generateForAssessment(FarmerSoilAssessment $assessment): FarmerSoilReport
    {
        $this->ensureSaved($assessment);
        $report = $this->existing($assessment);
        if ($report === null) {
            $attributes = $this->attributes($this->contextFor($assessment), $assessment);
            try {
                $report = DB::transaction(fn (): FarmerSoilReport => FarmerSoilReport::query()->create($attributes));
            } catch (UniqueConstraintViolationException $exception) {
                // Another request created it first: return that one.
                $report = $this->existing($assessment) ?? throw $exception;
            }
        }
        $assessment->setRelation('report', $report);

        return $report;
    }

    /**
     * "Update report": rebuilds the report from the same saved answers with today's verified knowledge.
     * A different result becomes the new current version and the previous one is kept, superseded; the
     * same result writes nothing. Without a report it creates the first one. The snapshot is built
     * before the current row is locked, so the lock only covers the comparison and the writes.
     *
     * @return array{report: FarmerSoilReport, changed: bool}
     */
    public function regenerate(FarmerSoilAssessment $assessment, ?SoilAssessmentContext $context = null): array
    {
        $this->ensureSaved($assessment);
        $attributes = $this->attributes($context ?? $this->contextFor($assessment), $assessment);
        try {
            $result = DB::transaction(function () use ($assessment, $attributes): array {
                $current = FarmerSoilReport::query()->current()->where('farmer_soil_assessment_id', $assessment->id)->lockForUpdate()->first();
                if ($current?->content_hash === $attributes['content_hash']) {
                    return ['report' => $current, 'changed' => false];
                }
                $current?->forceFill(['current_slot' => null, 'superseded_at' => now()])->save();

                return ['report' => FarmerSoilReport::query()->create([...$attributes, 'revision' => ($current?->revision ?? 0) + 1]), 'changed' => true];
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A parallel request saved its version first; that one is current now.
            $result = ['report' => $this->existing($assessment) ?? throw $exception, 'changed' => false];
        }
        $assessment->setRelation('report', $result['report']);

        return $result;
    }

    /**
     * Used right after an assessment is saved: a failure is logged (ids only, never answers) and
     * returns null, so the saved assessment is never affected. The farmer can retry later.
     */
    public function generateSafely(FarmerSoilAssessment $assessment): ?FarmerSoilReport
    {
        try {
            return $this->generateForAssessment($assessment);
        } catch (Throwable $exception) {
            Log::warning('Soil report generation failed.', ['farmer_soil_assessment_id' => $assessment->id, 'exception_type' => $exception::class]);
            $assessment->setRelation('report', null);

            return null;
        }
    }

    /** The current report of the most recent earlier assessment of the same area on the same farm, if any. */
    public function previousComparableReport(FarmerSoilReport $report): ?FarmerSoilReport
    {
        $assessment = $report->assessment;

        return FarmerSoilReport::query()->current()->select('farmer_soil_reports.*')
            ->join('farmer_soil_assessments', 'farmer_soil_assessments.id', '=', 'farmer_soil_reports.farmer_soil_assessment_id')
            ->where('farmer_soil_reports.farm_id', $report->farm_id)->where('farmer_soil_assessments.area_scope', $assessment->area_scope)
            ->where(fn (Builder $query): Builder => $this->before($query, $assessment))
            ->orderByDesc('farmer_soil_assessments.assessed_at')->orderByDesc('farmer_soil_assessments.id')
            ->with('assessment')->get()
            ->first(fn (FarmerSoilReport $earlier): bool => $this->sameArea($earlier->assessment, $assessment));
    }

    /** The newest saved assessment of the same area that came after this one; null when this one is the latest. */
    public function newerComparableAssessment(FarmerSoilAssessment $assessment): ?FarmerSoilAssessment
    {
        return FarmerSoilAssessment::query()->completed()->where('user_id', $assessment->user_id)->where('farm_id', $assessment->farm_id)
            ->where('area_scope', $assessment->area_scope)->whereNot(fn (Builder $query): Builder => $this->before($query, $assessment))
            ->whereKeyNot($assessment->id)->with('report:id,farmer_soil_assessment_id')->orderByDesc('assessed_at')->orderByDesc('id')->get()
            ->first(fn (FarmerSoilAssessment $later): bool => $this->sameArea($assessment, $later));
    }

    /**
     * Whether an earlier assessment describes the later one's area, by the history applicability
     * rules: whole farm only with whole farm, a mapped crop area by boundary, an unmapped crop area
     * only within its own unchanged crop. Uncertain areas are not compared.
     */
    public function sameArea(FarmerSoilAssessment $earlier, FarmerSoilAssessment $later): bool
    {
        if ($earlier->area_scope !== $later->area_scope || $earlier->farm_id !== $later->farm_id) {
            return false;
        }
        $target = $later->area_snapshot ?? [];
        $farmHash = $later->area_scope === 'farm' ? ($target['boundary_hash'] ?? null) : null;

        return SoilAssessmentContext::areaApplicability($earlier->area_scope, $earlier->area_snapshot, $later->area_scope, $target,
            $farmHash, $target['source_crop_cycle_id'] ?? null) === 'applicable';
    }

    private function ensureSaved(FarmerSoilAssessment $assessment): void
    {
        if ($assessment->setup_status !== 'completed') {
            throw new InvalidArgumentException('Only a saved assessment can have a soil report.');
        }
    }

    private function existing(FarmerSoilAssessment $assessment): ?FarmerSoilReport
    {
        return FarmerSoilReport::query()->current()->where('farmer_soil_assessment_id', $assessment->id)->first();
    }

    /** A stored report belongs to its assessment's own crop, or to the farm when the assessment has no crop. */
    private function ownsAssessment(SoilAssessmentContext $context, ?FarmerSoilAssessment $assessment): bool
    {
        return $assessment !== null && $assessment->farm_crop_cycle_id === $context->cycle?->id;
    }

    /** A report built now from the context's latest evidence and never stored. */
    private function live(SoilAssessmentContext $context, ?FarmerSoilAssessment $assessment): FarmerSoilReport
    {
        $report = new FarmerSoilReport([...$this->attributes($context, $assessment), 'revision' => null, 'current_slot' => null]);

        return $report->setRelation('assessment', $assessment)->setRelation('cycle', $context->cycle);
    }

    /**
     * The columns of a new current version (revision 1 unless the caller sets it): the assessment's
     * answers (none for a soil-test-only report) and the context's newest applicable soil test.
     *
     * @return array<string, mixed>
     */
    private function attributes(SoilAssessmentContext $context, ?FarmerSoilAssessment $assessment): array
    {
        $cycle = $context->cycle;
        $crop = $cycle === null ? [] : [...$cycle->recommendationConditions(), 'region_ids' => $cycle->farm->regionContext()['region_ids']];
        $test = $this->soilTests->latestApplicable($context);
        $lab = $test === null ? null : $this->builder->lab($test, $context->areaScope, $crop);
        $evaluation = $this->evaluator->evaluate($assessment === null ? [] : $this->answers->answers($assessment), $this->labStatuses($lab));
        $problems = SoilProblem::query()->with('translations')
            ->findMany(array_column($evaluation['findings'], 'soil_problem_id'))->keyBy('id');
        $evaluation['findings'] = $this->builder->orderFindings($evaluation['findings'], $problems);
        $recommendations = $this->recommender->recommend($evaluation['findings']);
        $snapshot = $this->builder->build($context, $assessment?->loadMissing('results'), $lab, $evaluation, $problems, $recommendations,
            $this->fertilizers->forContext($context, $crop, $lab['results'] ?? null));
        $problemIds = array_column($snapshot['findings'], 'soil_problem_id');
        sort($problemIds);

        return [
            'farmer_soil_assessment_id' => $assessment?->id,
            'farm_id' => $context->farm->id,
            'farm_crop_cycle_id' => $assessment === null ? $cycle?->id : $assessment->farm_crop_cycle_id,
            'revision' => 1,
            'current_slot' => FarmerSoilReport::CURRENT,
            'basis' => self::COLUMN_BASIS[SoilReportBuilder::basis($snapshot)],
            'engine_version' => self::ENGINE_VERSION,
            'findings_count' => count($snapshot['findings']),
            'treatments_count' => count($snapshot['treatments']),
            // Still named "locked": the treatments that need a soil test first.
            'locked_count' => count(array_filter($snapshot['treatments'],
                fn (array $treatment): bool => $treatment['advisory'] === SoilTreatmentRecommender::INFORMATION_ONLY)),
            'problem_ids' => $problemIds,
            'snapshot' => $snapshot,
            'content_hash' => $this->builder->canonicalHash($snapshot),
            'generated_at' => now(),
        ];
    }

    /**
     * The rated lab statuses the soil-test rules read, by parameter.
     *
     * @param  array<string, mixed>|null  $lab
     * @return array<string, array{status: string, standard_code: string}>
     */
    private function labStatuses(?array $lab): array
    {
        $statuses = [];
        foreach ($lab['results'] ?? [] as $result) {
            if ($result['state'] === SoilTestClassifier::CLASSIFIED) {
                $statuses[$result['parameter_code']] = ['status' => $result['status'], 'standard_code' => $result['standard_code']];
            }
        }

        return $statuses;
    }

    /**
     * The soil test and its confirmed values as written; null when nothing is confirmed.
     *
     * @param  array<string, mixed>|null  $lab
     * @return array{soil_test_id: int, results: list<array<string, mixed>>}|null
     */
    private function labEvidence(?array $lab): ?array
    {
        $confirmed = array_values(array_filter($lab['results'] ?? [], fn (array $result): bool => $result['confirmed']));

        return $confirmed === [] ? null
            : ['soil_test_id' => $lab['soil_test_id'], 'results' => array_map(fn (array $result): array => Arr::only($result, self::LAB_EVIDENCE), $confirmed)];
    }

    /** Saved before the given assessment (by assessment time, then id). */
    private function before(Builder $query, FarmerSoilAssessment $assessment): Builder
    {
        $at = $assessment->assessed_at->format('Y-m-d H:i:s.u');

        return $query->where('farmer_soil_assessments.assessed_at', '<', $at)->orWhere(fn (Builder $same): Builder => $same
            ->where('farmer_soil_assessments.assessed_at', $at)->where('farmer_soil_assessments.id', '<', $assessment->id));
    }
}
