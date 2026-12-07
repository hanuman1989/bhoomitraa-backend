<?php

namespace App\Services\SoilReport;

use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilReport;
use App\Models\SoilProblem;
use App\Services\SoilAssessment\SoilAssessmentAnswerAdapter;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Creates, updates and finds Soil Reports. A report is built from its saved assessment's own answers
 * with the knowledge base of the day it is built; a built version never changes. "Update report"
 * adds a new version and keeps the previous one, marked superseded. Knows nothing about HTTP or the
 * crop timeline, so other screens can reuse it.
 */
class SoilReportService
{
    /** Bump when the way reports are built changes. 2: information-only treatments keep their full content. */
    public const ENGINE_VERSION = '2';

    public const BASIS = 'assessment';

    public function __construct(private SoilAssessmentAnswerAdapter $answers, private SoilProblemRuleEvaluator $evaluator,
        private SoilTreatmentRecommender $recommender, private SoilReportBuilder $builder) {}

    /** The assessment's current report, created when it has none. Safe to repeat, also concurrently (one current version per assessment). */
    public function generateForAssessment(FarmerSoilAssessment $assessment): FarmerSoilReport
    {
        $this->ensureSaved($assessment);
        $report = $this->existing($assessment);
        if ($report === null) {
            $attributes = $this->attributes($assessment);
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
    public function regenerate(FarmerSoilAssessment $assessment): array
    {
        $this->ensureSaved($assessment);
        $attributes = $this->attributes($assessment);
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

    /** @return array<string, mixed> the columns of a new current version (revision 1 unless the caller sets it) */
    private function attributes(FarmerSoilAssessment $assessment): array
    {
        $evaluation = $this->evaluator->evaluate($this->answers->answers($assessment));
        $problemIds = array_column($evaluation['findings'], 'soil_problem_id');
        $problems = SoilProblem::query()->with('translations')->findMany($problemIds)->keyBy('id');
        $findings = $this->builder->orderFindings($evaluation['findings'], $problems);
        $recommendations = $this->recommender->recommend($findings);
        $snapshot = $this->builder->build($assessment->loadMissing('results'), SoilAssessmentOptions::catalog(), $findings, $problems,
            $recommendations, $evaluation['not_evaluated']);
        sort($problemIds);

        return [
            'farmer_soil_assessment_id' => $assessment->id,
            'farm_id' => $assessment->farm_id,
            'farm_crop_cycle_id' => $assessment->farm_crop_cycle_id,
            'revision' => 1,
            'current_slot' => FarmerSoilReport::CURRENT,
            'basis' => self::BASIS,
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

    /** Saved before the given assessment (by assessment time, then id). */
    private function before(Builder $query, FarmerSoilAssessment $assessment): Builder
    {
        $at = $assessment->assessed_at->format('Y-m-d H:i:s.u');

        return $query->where('farmer_soil_assessments.assessed_at', '<', $at)->orWhere(fn (Builder $same): Builder => $same
            ->where('farmer_soil_assessments.assessed_at', $at)->where('farmer_soil_assessments.id', '<', $assessment->id));
    }
}
