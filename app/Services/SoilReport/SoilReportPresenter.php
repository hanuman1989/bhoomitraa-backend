<?php

namespace App\Services\SoilReport;

use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilReport;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentTypeManager;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

/**
 * Display-ready Soil Report payloads. The snapshot supplies the content; what depends on the day it
 * is read is added here: image URLs (a flag when a file is gone), plan dates, the comparison with
 * the previous report and whether newer evidence exists. The full report also carries its 8
 * sections (SoilReportSections) and the "What to do?" summary (SoilReportSummary). Every text is
 * {"en", "hi"}.
 */
class SoilReportPresenter
{
    private const TOP_FINDINGS = 3;

    /** @var array<string, bool> file checks, once per request */
    private array $files = [];

    public function __construct(private SoilReportService $reports, private SoilReportTiming $timing,
        private SoilAssessmentTypeManager $optionImages, private SoilReportSections $sections, private SoilReportSummary $summary) {}

    /**
     * The short summary used by the timeline panel, the saved-assessment banner, history rows and the
     * finalize response. `changes` (since the previous report of the same area) only when asked for.
     *
     * @return array<string, mixed>
     */
    public function summary(FarmerSoilAssessment $assessment, bool $withChanges = false): array
    {
        $report = $assessment->relationLoaded('report') ? $assessment->report : $assessment->report()->first();
        $findings = $report?->snapshot['findings'] ?? [];
        $summary = [
            'assessment_id' => $assessment->id,
            'report_id' => $report?->id,
            'revision' => $report?->revision,
            'status' => $report === null ? 'missing' : 'ready',
            'assessed_at' => $assessment->assessed_at->toIso8601String(),
            'assessed_at_label' => SoilReportText::date($assessment->assessed_at),
            'area_scope' => $assessment->area_scope,
            'area_label' => SoilReportText::lang("soil_assessment.areas.{$assessment->area_scope}"),
            'generated_at' => $report?->generated_at->toIso8601String(),
            'generated_at_label' => $report === null ? null : SoilReportText::date($report->generated_at),
            'findings_count' => $report?->findings_count,
            'treatments_count' => $report?->treatments_count,
            'locked_count' => $report?->locked_count,
            'locked_label' => SoilReportText::lang('soil_report.locked_label'),
            'summary_label' => $this->countLabel($report),
            'top_findings' => array_map(fn (array $finding): array => [
                'soil_problem_id' => $finding['soil_problem_id'],
                'name' => $finding['name'],
                'evidence' => $finding['evidence'],
                'evidence_label' => SoilReportText::lang("soil_report.evidence.{$finding['evidence']}"),
                ...$this->image($finding['image'], config('soil_problems.images.disk')),
            ], array_slice($findings, 0, self::TOP_FINDINGS)),
            'more_count' => max(0, count($findings) - self::TOP_FINDINGS),
            'can_create' => $report === null,
        ];
        if ($withChanges) {
            $summary['changes'] = $report === null ? null : $this->changes($report->setRelation('assessment', $assessment));
        }

        return $summary;
    }

    /**
     * The full report. A stored report is read in its own assessment's context unless the caller
     * gives the context it was opened from. A report built on read (`exists` false) has no id,
     * revision or version history: `version_label` is "live".
     *
     * @return array<string, mixed>
     */
    public function report(FarmerSoilReport $report, ?SoilAssessmentContext $context = null): array
    {
        $report->loadMissing(['assessment', 'cycle']);
        $context ??= $this->reports->contextFor($report->assessment);
        $snapshot = $report->snapshot;
        $assessment = $report->assessment;
        $assessedAt = $assessment?->assessed_at;
        $newer = $assessment === null ? null : $this->reports->newerComparableAssessment($assessment);
        $previous = $report->exists ? $this->reports->previousComparableReport($report) : null;
        $treatments = $this->treatments($snapshot, $report);
        $area = $snapshot['assessment'] ?? $snapshot['context'];
        $basis = ($snapshot['version'] ?? 1) < SoilReportBuilder::SNAPSHOT_VERSION ? 'assessment_only' : SoilReportBuilder::basis($snapshot);
        $newerEvidence = $this->reports->newerEvidenceAvailable($report, $context);

        $presented = [
            'id' => $report->id,
            'assessment_id' => $report->farmer_soil_assessment_id,
            'basis' => $report->basis,
            'engine_version' => $report->engine_version,
            'version_label' => $report->exists ? 'saved' : 'live',
            'title' => SoilReportText::lang('soil_report.title'),
            'generated_at' => $report->generated_at->toIso8601String(),
            'generated_at_label' => SoilReportText::date($report->generated_at),
            'revision' => $report->revision,
            'updated_label' => $this->updatedLabel($report),
            'assessed_at' => $snapshot['assessment']['assessed_at'] ?? null,
            'assessed_at_label' => $assessedAt === null ? null : SoilReportText::date($assessedAt),
            'assessed_at_time_label' => $assessedAt === null ? null : SoilReportText::date($assessedAt, 'j M Y, g:i A'),
            'area_scope' => $area['area_scope'],
            'area_label' => $area['area_label'] ?? SoilReportText::lang("soil_assessment.areas.{$area['area_scope']}"),
            'is_latest' => $newer === null,
            'latest_report' => $newer === null ? null : ['assessment_id' => $newer->id, 'report_id' => $newer->report?->id],
            'older_notice' => $newer === null ? null : SoilReportText::lang('soil_report.older_report', $this->dateReplace($assessedAt)),
            'newer_evidence_available' => $newerEvidence,
            'newer_evidence_notice' => $newerEvidence ? SoilReportText::lang('soil_report.newer_evidence') : null,
            // Owner-scoped by the caller; superseded versions are never served, so this is the current one.
            'can_regenerate' => $report->isCurrent(),
            'regenerate_texts' => [
                'button' => SoilReportText::lang('soil_report.regenerate.button'),
                'confirm_title' => SoilReportText::lang('soil_report.regenerate.confirm_title'),
                'confirm_text' => SoilReportText::lang('soil_report.regenerate.confirm_text'),
                'hint' => SoilReportText::lang('soil_report.regenerate.hint'),
            ],
            'counts' => ['findings' => $report->findings_count, 'treatments' => $report->treatments_count, 'locked' => $report->locked_count],
            'locked_label' => SoilReportText::lang('soil_report.locked_label'),
            // With nothing to go on, "No problems found" would claim more than the report knows.
            'summary_label' => $basis === 'limited' ? SoilReportText::lang('soil_report.summary.no_evidence') : $this->countLabel($report),
            'answers' => array_map(fn (array $answer): array => [...Arr::except($answer, 'image'), ...$this->optionImage($answer['image'] ?? null)],
                $snapshot['assessment']['answers'] ?? []),
            'comparison' => $previous === null ? null : $this->comparison($snapshot, $previous),
            'missing_categories' => $snapshot['missing_categories'],
            'missing_notice' => $this->missingNotice($snapshot['missing_categories']),
            'no_findings' => $snapshot['findings'] !== [] || $basis === 'limited' ? null
                : ['title' => SoilReportText::lang('soil_report.no_findings.title'), 'text' => SoilReportText::lang('soil_report.no_findings.text')],
            'findings' => array_map(fn (array $finding, int $index): array => $this->finding($finding, $index, $snapshot, $treatments),
                $snapshot['findings'], array_keys($snapshot['findings'])),
            'treatments' => $treatments,
            'plan' => $this->plan($treatments),
            'plan_note' => SoilReportText::lang('soil_report.plan_note'),
            'treatments_available' => $snapshot['treatments_available'],
            // What only a soil test can tell, and the optional invitation, while the report has no soil test.
            'not_checked' => ($snapshot['lab'] ?? null) !== null ? null
                : ['title' => SoilReportText::lang('soil_report.not_checked.title'), 'text' => SoilReportText::lang('soil_report.not_checked.text')],
            'soil_test_cta' => ($snapshot['lab'] ?? null) !== null ? null : ['text' => SoilReportText::lang('soil_report.soil_test_cta.text')],
        ];
        $sections = $this->sections->build($report, $context, $presented);

        return [
            ...$presented,
            'treatments' => (object) $treatments,
            'basis_note' => $sections['basis']['sentence'],
            'disclaimer' => SoilReportText::each(fn (string $locale): string => __("soil_report.disclaimer.$basis", [
                'date' => $presented['assessed_at_label'][$locale] ?? null, 'test_date' => $sections['header']['soil_test_date_label'][$locale],
            ], $locale).' '.__('soil_report.disclaimer.'.($report->exists ? 'saved' : 'live'), [], $locale)),
            'summary' => $this->summary->build($sections, $treatments),
            'sections' => $sections,
        ];
    }

    /**
     * @param  array<string, mixed>  $finding
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, array<string, mixed>>  $treatments
     * @return array<string, mixed>
     */
    private function finding(array $finding, int $index, array $snapshot, array $treatments): array
    {
        $groups = array_map(fn (array $group): array => [
            'recommendation_type' => $group['recommendation_type'],
            'label' => SoilReportText::lang("soil_report.groups.{$group['recommendation_type']}.label"),
            'help' => SoilReportText::lang("soil_report.groups.{$group['recommendation_type']}.help"),
            'items' => array_values(array_filter(array_map(function (int $id) use ($index, $snapshot, $treatments): ?array {
                $treatment = $treatments[$id] ?? null;

                return match (true) {
                    $treatment === null => null,
                    $treatment['owner_finding_index'] === $index => ['reference' => false, ...$treatment],
                    // Described once, under the first problem that needs it.
                    default => ['reference' => true, 'treatment_id' => $id, 'name' => $treatment['name'], 'timing_label' => $treatment['timing_label'],
                        'owner_index' => $treatment['owner_finding_index'], 'owner_name' => $snapshot['findings'][$treatment['owner_finding_index']]['name']],
                };
            }, $group['treatment_ids']))),
        ], $finding['treatment_groups']);

        return [
            'index' => $index,
            'soil_problem_id' => $finding['soil_problem_id'],
            'slug' => $finding['slug'],
            'name' => $finding['name'],
            'type' => $finding['type'],
            'type_label' => SoilReportText::lang("soil_problems.problem_types.{$finding['type']}"),
            'priority' => $finding['priority'],
            'priority_label' => SoilReportText::lang("soil_report.priorities.{$finding['priority']}"),
            'evidence' => $finding['evidence'],
            'evidence_label' => SoilReportText::lang("soil_report.evidence.{$finding['evidence']}"),
            'evidence_all' => $finding['evidence_all'],
            'light' => SoilReportSections::problemLight($finding['priority']),
            'matched_rules' => $finding['matched_rules'],
            'sources' => $finding['sources'] ?? ['assessment'],
            'supporting_options' => array_map(fn (array $option): array => [
                'id' => $option['id'], 'category' => $option['category'],
                'category_label' => SoilReportText::lang("soil_assessment.steps.{$option['category']}"),
                'name' => $option['name'], ...$this->optionImage($option['image'] ?? null),
            ], $finding['supporting_options']),
            'supporting_lab' => array_map($this->labValue(...), $finding['supporting_lab'] ?? []),
            'contradicting_lab' => array_map($this->labValue(...), $finding['contradicting_lab'] ?? []),
            'lab_note' => $this->labNote($finding, $snapshot),
            'content' => $finding['content'],
            ...$this->image($finding['image'], config('soil_problems.images.disk')),
            'treatments_count' => array_sum(array_map(fn (array $group): int => count($group['treatment_ids']), $finding['treatment_groups'])),
            'treatment_groups' => $groups,
            'no_treatments_notice' => $groups !== [] ? null
                : SoilReportText::lang($snapshot['treatments_available'] ? 'soil_report.no_treatments' : 'soil_report.treatments_unavailable'),
        ];
    }

    /**
     * @param  array{parameter_code: string, status: string}  $lab
     * @return array<string, mixed>
     */
    private function labValue(array $lab): array
    {
        return [...$lab, 'label' => SoilReportText::lang("soil_test.parameters.{$lab['parameter_code']}.label"),
            'status_label' => SoilReportText::lang("soil_report.lab_statuses.{$lab['status']}")];
    }

    /**
     * What the soil test says about a finding it does not support: it disagrees (confirm before
     * treating), or it has nothing to confirm or rule it out. Null with lab support or without a test.
     *
     * @param  array<string, mixed>  $finding
     * @param  array<string, mixed>  $snapshot
     * @return array<string, string>|null
     */
    private function labNote(array $finding, array $snapshot): ?array
    {
        return match (true) {
            $finding['evidence'] === SoilProblemRuleEvaluator::REQUIRES_CONFIRMATION => SoilReportText::lang('soil_report.problems.lab_notes.requires_confirmation'),
            $finding['evidence'] === 'lab_supported', ($snapshot['lab'] ?? null) === null => null,
            default => SoilReportText::lang('soil_report.problems.lab_notes.inconclusive'),
        };
    }

    /**
     * Treatment cards keyed by id, in the order they first appear.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<int, array<string, mixed>>
     */
    private function treatments(array $snapshot, FarmerSoilReport $report): array
    {
        $names = array_column($snapshot['findings'], 'name', 'soil_problem_id');
        $version = (int) ($snapshot['version'] ?? 1);
        $cards = [];
        foreach ($snapshot['treatments'] as $treatment) {
            $images = array_map(fn (string $path): array => $this->image($path, config('soil_treatments.images.disk')), $treatment['images']);
            $helps = array_values(array_filter(array_map(fn (int $id): ?array => $names[$id] ?? null, $treatment['helps_problem_ids'])));
            // Version 1 stored `locked` instead of `advisory`, and only a short description for those treatments.
            $advisory = $treatment['advisory'] ?? (($treatment['locked'] ?? false) ? SoilTreatmentRecommender::INFORMATION_ONLY : SoilTreatmentRecommender::RECOMMENDED);
            $informationOnly = $advisory === SoilTreatmentRecommender::INFORMATION_ONLY;
            $detailsUnavailable = $informationOnly && $version < 2;
            $warning = $informationOnly ? SoilReportText::lang('soil_report.warning.information_only') : null;
            $cards[(int) $treatment['id']] = [
                'treatment_id' => $treatment['id'],
                'slug' => $treatment['slug'],
                'name' => $treatment['name'],
                'type' => $treatment['type'],
                'type_label' => SoilReportText::lang("soil_treatments.types.{$treatment['type']}"),
                'timing' => $treatment['timing'],
                'plan_key' => $this->timing->column($treatment['timing']['application_timing']),
                'timing_label' => $this->timing->label($treatment['timing']),
                'timing_date_label' => $this->timing->dateLabel($treatment['timing'], $report->cycle),
                'requires_soil_test' => $treatment['requires_soil_test'],
                'requires_expert_review' => $treatment['requires_expert_review'],
                'expert_review_label' => $treatment['requires_expert_review'] ? SoilReportText::lang('soil_report.expert_review') : null,
                'advisory' => $advisory,
                'advisory_label' => SoilReportText::lang("soil_report.advisory.$advisory"),
                // Kept visible, but not a task: do it only after a soil test confirms the problem.
                'conditional' => $informationOnly,
                'conditional_label' => $informationOnly ? SoilReportText::lang('soil_report.treatments.conditional') : null,
                'warning' => $warning,
                'details_title' => $informationOnly && ! $detailsUnavailable ? SoilReportText::lang('soil_report.details_title') : null,
                'details_unavailable' => $detailsUnavailable,
                // Deprecated aliases, kept for one release: use `advisory` and `warning`.
                'locked' => $informationOnly,
                'locked_notice' => $warning,
                'content' => $treatment['content'],
                'image_urls' => array_values(array_filter(array_column($images, 'image_url'))),
                'missing_images_count' => count(array_filter(array_column($images, 'image_missing'))),
                'fertilizer_title' => $informationOnly && $treatment['fertilizer_options'] !== [] ? SoilReportText::lang('soil_report.fertilizer_title') : null,
                'fertilizer_options' => array_map(fn (array $option): array => [
                    'id' => $option['id'], 'name' => $option['name'], ...$this->image($option['image'], config('filesystems.fertilizer_images_disk')),
                ], $treatment['fertilizer_options']),
                'products_note' => $treatment['fertilizer_options'] === [] ? null : SoilReportText::lang('soil_report.products_note'),
                'owner_finding_index' => $treatment['owner_finding_index'],
                'helps_problem_ids' => $treatment['helps_problem_ids'],
                'for_problems_label' => SoilReportText::lang('soil_report.for_problems', fn (string $locale): array => [
                    'problems' => SoilReportText::join($helps)[$locale]]),
            ];
        }

        return $cards;
    }

    /**
     * Each treatment once, in its timing column; information-only treatments wait for a soil test and are left out.
     *
     * @param  array<int, array<string, mixed>>  $treatments
     * @return list<array<string, mixed>>
     */
    private function plan(array $treatments): array
    {
        $plan = [];
        foreach (array_keys(SoilReportTiming::COLUMNS) as $column) {
            $items = array_values(array_map(fn (array $treatment): array => [
                'treatment_id' => $treatment['treatment_id'], 'name' => $treatment['name'], 'timing_label' => $treatment['timing_label'],
                'timing_date_label' => $treatment['timing_date_label'], 'for_problems_label' => $treatment['for_problems_label'],
            ], array_filter($treatments, fn (array $treatment): bool => $treatment['advisory'] === SoilTreatmentRecommender::RECOMMENDED
                && $treatment['plan_key'] === $column)));
            if ($items !== []) {
                $plan[] = ['key' => $column, 'label' => SoilReportText::lang("soil_report.plan.$column"), 'items' => $items];
            }
        }

        return $plan;
    }

    /**
     * New, no longer found and still found problems against the previous report of the same area.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function comparison(array $snapshot, FarmerSoilReport $previous): array
    {
        $since = $previous->assessment->assessed_at;

        return [
            'report_id' => $previous->id,
            'assessment_id' => $previous->farmer_soil_assessment_id,
            'since' => $since->toIso8601String(),
            'since_label' => SoilReportText::date($since),
            'title' => SoilReportText::lang('soil_report.comparison.title', $this->dateReplace($since)),
            'labels' => ['added' => SoilReportText::lang('soil_report.comparison.added'), 'removed' => SoilReportText::lang('soil_report.comparison.removed'),
                'still' => SoilReportText::lang('soil_report.comparison.still')],
            ...$this->difference($snapshot['findings'], $previous->snapshot['findings'] ?? []),
        ];
    }

    /**
     * The timeline panel's short form of the comparison.
     *
     * @return array<string, mixed>|null
     */
    private function changes(FarmerSoilReport $report): ?array
    {
        $previous = $this->reports->previousComparableReport($report);
        if ($previous === null) {
            return null;
        }
        $difference = $this->difference($report->snapshot['findings'], $previous->snapshot['findings'] ?? []);

        return ['since' => $previous->assessment->assessed_at->toIso8601String(), 'since_label' => SoilReportText::date($previous->assessment->assessed_at),
            'added' => $difference['added'], 'removed' => $difference['removed']];
    }

    /**
     * @param  list<array<string, mixed>>  $current
     * @param  list<array<string, mixed>>  $previous
     * @return array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, still: list<array<string, mixed>>}
     */
    private function difference(array $current, array $previous): array
    {
        $problems = fn (array $findings): array => collect($findings)
            ->mapWithKeys(fn (array $finding): array => [$finding['soil_problem_id'] => ['soil_problem_id' => $finding['soil_problem_id'], 'name' => $finding['name']]])->all();
        $now = $problems($current);
        $before = $problems($previous);

        return ['added' => array_values(array_diff_key($now, $before)), 'removed' => array_values(array_diff_key($before, $now)),
            'still' => array_values(array_intersect_key($now, $before))];
    }

    /**
     * @param  list<string>  $categories
     * @return array<string, string>|null
     */
    private function missingNotice(array $categories): ?array
    {
        if ($categories === []) {
            return null;
        }

        return SoilReportText::lang('soil_report.missing_notice', fn (string $locale): array => ['categories' => implode(__('soil_report.and', [], $locale),
            array_map(fn (string $category): string => __("soil_assessment.steps.$category", [], $locale), $categories))]);
    }

    /** @return array<string, string> "2 problems found", "No problems found" or "No report yet" */
    private function countLabel(?FarmerSoilReport $report): array
    {
        return $report === null ? SoilReportText::lang('soil_report.summary.missing')
            : SoilReportText::lang('soil_report.summary.found', ['count' => $report->findings_count], $report->findings_count);
    }

    /** @return array<string, string>|null "Updated on 7 Dec 2026 · version 2"; null for the first version and a report built on read */
    private function updatedLabel(FarmerSoilReport $report): ?array
    {
        if ($report->revision === null || $report->revision <= 1) {
            return null;
        }
        $dates = SoilReportText::date($report->generated_at);

        return SoilReportText::lang('soil_report.regenerate.updated_label',
            fn (string $locale): array => ['date' => $dates[$locale], 'revision' => $report->revision]);
    }

    /** @return callable(string): array{date: string} */
    private function dateReplace(CarbonInterface $moment): callable
    {
        $dates = SoilReportText::date($moment);

        return fn (string $locale): array => ['date' => $dates[$locale]];
    }

    /**
     * A stored image path as a URL; `image_missing` when the file is gone (the report keeps the path).
     *
     * @return array{image_url: ?string, image_missing: bool}
     */
    private function image(?string $path, string $disk): array
    {
        if ($path === null) {
            return ['image_url' => null, 'image_missing' => false];
        }
        $exists = $this->files["$disk:$path"] ??= Storage::disk($disk)->exists($path);

        return ['image_url' => $exists ? Storage::disk($disk)->url($path) : null, 'image_missing' => ! $exists];
    }

    /**
     * Assessment option images are either bundled frontend paths or uploaded files.
     *
     * @return array{image_url: ?string, image_missing: bool}
     */
    private function optionImage(?string $path): array
    {
        if ($path !== null && str_starts_with($path, 'soil-assessment-types/')) {
            return $this->image($path, config('soil_assessment.images.disk'));
        }

        return ['image_url' => $this->optionImages->imageUrl($path), 'image_missing' => false];
    }
}
