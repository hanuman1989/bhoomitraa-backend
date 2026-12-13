<?php

namespace App\Services\SoilReport;

use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilReport;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilProblemRules\SoilProblemRuleEvaluator;
use App\Services\SoilTest\SoilTestClassifier;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

/**
 * The farmer Soil Report as prototype v7 shows it, and its short summary. Nothing is locked: every
 * problem, treatment and fertilizer is returned in full, with expert alerts where the farmer should
 * check first. The snapshot supplies the content (older versions through SoilReportLegacySnapshot);
 * what depends on the day it is read is added here: image URLs, the comparison with the previous
 * report and whether newer evidence exists. Every text is {"en", "hi"}.
 */
class SoilReportPresenter
{
    public const READY = 'ready';

    /** The summary of a report built from no evidence at all. */
    public const NONE = 'none';

    /** An assessment without a saved report: the farmer can create one. */
    public const MISSING = 'missing';

    private const TOP_PROBLEMS = 3;

    /** A problem of this priority is shown red; any other amber. */
    private const URGENT_PRIORITIES = ['high', 'critical'];

    /**
     * Approved lights for the low/medium/high and deficient/sufficient scales. A scale with any other
     * status (the ICAR six classes, pH, EC) has no approved severity yet, so it shows grey.
     */
    private const LIGHTS = ['low' => 'red', 'medium' => 'amber', 'high' => 'green', 'very_high' => 'amber',
        'deficient' => 'red', 'sufficient' => 'green', 'excess' => 'red'];

    private const NO_LIGHT = 'grey';

    /** Problem details: response key => snapshot content field. */
    private const DETAILS = ['causes' => 'possible_causes', 'crop_impact' => 'crop_impact', 'signs' => 'identification_signs',
        'how_to_confirm' => 'confirmation_guidance'];

    /** @var array<string, bool> file checks, once per request */
    private array $files = [];

    public function __construct(private SoilReportService $reports, private SoilReportTiming $timing, private SoilFertilizerGuidance $fertilizer) {}

    /** The light of a classified status, grey when its scale has no approved severity. A report saved before definitions were kept is judged by the status alone. */
    public static function light(string $status, ?array $definition): string
    {
        $scale = $definition === null ? [$status] : array_column($definition['classification_ranges'], 'status');

        return array_diff($scale, array_keys(self::LIGHTS)) === [] ? self::LIGHTS[$status] : self::NO_LIGHT;
    }

    /**
     * The summary of a crop's or the farm's Soil Health Report (the timeline): built from the same
     * report the farmer opens, so its numbers are the report's. Status `none` without any evidence,
     * `missing` while the context's own assessment has no saved report.
     *
     * @return array<string, mixed>
     */
    public function contextSummary(SoilAssessmentContext $context): array
    {
        $report = $this->reports->forContext($context);
        if (! $report->exists && $report->assessment !== null && $report->assessment->farm_crop_cycle_id === $context->cycle?->id) {
            return $this->missingSummary($report->assessment);
        }

        return $this->summaryOf($report, $this->snapshot($report, $context), $report->basis === 'none' ? self::NONE : self::READY,
            $this->reports->newerEvidenceAvailable($report, $context), ['crop_cycle_id' => $context->cycle?->id, 'farm_id' => $context->farm->id]);
    }

    /**
     * The summary of one saved assessment's report (history rows, the dialog, finalize), or the
     * "Create report" shell while it has none. Newer evidence is checked only when the report is opened.
     *
     * @return array<string, mixed>
     */
    public function assessmentSummary(FarmerSoilAssessment $assessment): array
    {
        $report = $assessment->relationLoaded('report') ? $assessment->report : $assessment->report()->first();
        if ($report === null) {
            return $this->missingSummary($assessment);
        }

        return $this->summaryOf($report->setRelation('assessment', $assessment), $this->snapshot($report, null), self::READY, null,
            ['crop_cycle_id' => $assessment->farm_crop_cycle_id, 'farm_id' => $assessment->farm_id]);
    }

    /**
     * The "Create report" shell of a saved assessment without a report: nothing is counted yet.
     *
     * @return array<string, mixed>
     */
    private function missingSummary(FarmerSoilAssessment $assessment): array
    {
        return ['status' => self::MISSING, 'basis' => null, 'basis_line' => null, 'counts' => null, 'counts_labels' => $this->countsLabels(),
            'top_problems' => [], 'version_label' => null, 'newer_evidence_available' => null,
            'report_route' => ['crop_cycle_id' => $assessment->farm_crop_cycle_id, 'farm_id' => $assessment->farm_id], 'can_create' => true,
            'assessment_id' => $assessment->id, 'report_id' => null];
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
        $snapshot = $this->snapshot($report, $context);
        $treatments = $this->treatments($snapshot);
        $problems = $this->problems($snapshot);
        $counts = $this->counts($snapshot);
        $fertilizer = $this->fertilizer->section($snapshot['fertilizer'], $snapshot['lab']['standards'] ?? [], $treatments, array_values($snapshot['treatments']),
            fn (?string $path): ?string => $this->imageUrl($path, config('filesystems.fertilizer_images_disk')));

        return [
            ...$this->identity($report, $snapshot, $context),
            'basis_line' => $this->basisLine($report->basis, $snapshot['lab']),
            'counts' => $counts,
            'counts_labels' => $this->countsLabels(),
            'context' => $this->context($snapshot, $context),
            'soil' => $this->soil($snapshot),
            'problems' => $problems,
            'not_confirmed' => $this->notConfirmed($problems),
            'treatments' => (object) $treatments,
            'fertilizer' => $fertilizer,
            'next_steps' => $this->nextSteps($snapshot, $treatments),
            'actions' => [
                'soil_test' => $snapshot['lab'] === null ? 'add' : 'view',
                'assessment' => $report->assessment === null ? 'do' : 'new',
                'update' => $report->exists ? 'update' : 'refresh',
            ],
            'listen_text' => $this->listenText($report->basis, $counts, $problems, $fertilizer['crop_products']),
            'technical' => $this->technical($report, $snapshot),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot  version 4 shape
     * @param  array{crop_cycle_id: ?int, farm_id: int}  $route
     * @return array<string, mixed>
     */
    private function summaryOf(FarmerSoilReport $report, array $snapshot, string $status, ?bool $newerEvidence, array $route): array
    {
        return [
            'status' => $status,
            'basis' => $report->basis,
            'basis_line' => $this->basisLine($report->basis, $snapshot['lab']),
            'counts' => $this->counts($snapshot),
            'counts_labels' => $this->countsLabels(),
            'top_problems' => array_map(fn (array $finding): array => ['soil_problem_id' => $finding['soil_problem_id'], 'name' => $finding['name'],
                'colour' => $this->colour($finding['priority']), 'evidence' => $finding['evidence']], array_slice($snapshot['findings'], 0, self::TOP_PROBLEMS)),
            'version_label' => $report->exists ? 'saved' : 'live',
            'newer_evidence_available' => $newerEvidence,
            'report_route' => $route,
            'can_create' => $status === self::MISSING,
            'assessment_id' => $report->farmer_soil_assessment_id,
            'report_id' => $report->id,
        ];
    }

    /**
     * The snapshot in the version 4 shape.
     *
     * @return array<string, mixed>
     */
    private function snapshot(FarmerSoilReport $report, ?SoilAssessmentContext $context): array
    {
        $snapshot = $report->snapshot;

        return (int) ($snapshot['version'] ?? 1) < SoilReportBuilder::SNAPSHOT_VERSION ? SoilReportLegacySnapshot::upgrade($snapshot, $context) : $snapshot;
    }

    /**
     * Problems shown, unique treatments and unique fertilizers (crop and treatment products together).
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{problems: int, treatments: int, fertilizers: int}
     */
    private function counts(array $snapshot): array
    {
        return ['problems' => count($snapshot['findings']), 'treatments' => count($snapshot['treatments']),
            'fertilizers' => count(SoilFertilizerGuidance::fertilizerIds($snapshot['fertilizer'], array_values($snapshot['treatments'])))];
    }

    /** @return array<string, array<string, string>> */
    private function countsLabels(): array
    {
        return array_map(fn (string $key): array => SoilReportText::lang("soil_report.counts_labels.$key"),
            ['problems' => 'problems', 'treatments' => 'treatments', 'fertilizers' => 'fertilizers']);
    }

    /**
     * "Made from your soil assessment and soil test · test: 3 Dec 2026"; the date only when the soil test was used.
     *
     * @param  array<string, mixed>|null  $lab
     * @return array<string, string>
     */
    private function basisLine(string $basis, ?array $lab): array
    {
        $line = SoilReportText::lang("soil_report.basis_line.$basis");
        $testDate = $lab['test_date'] ?? null;
        if ($testDate === null || ! in_array($basis, ['soil_test', 'combined'], true)) {
            return $line;
        }
        $date = SoilReportText::date(CarbonImmutable::parse($testDate, config('crop_timeline.timezone')));

        return SoilReportText::lang('soil_report.basis_line.with_test_date', fn (string $locale): array => ['basis' => $line[$locale], 'date' => $date[$locale]]);
    }

    /**
     * The report's identity and version fields.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function identity(FarmerSoilReport $report, array $snapshot, SoilAssessmentContext $context): array
    {
        $assessment = $report->assessment;
        $assessedAt = $assessment?->assessed_at;
        $newer = $assessment === null ? null : $this->reports->newerComparableAssessment($assessment);
        $previous = $report->exists ? $this->reports->previousComparableReport($report) : null;
        $newerEvidence = $this->reports->newerEvidenceAvailable($report, $context);
        $area = $snapshot['assessment'] ?? $snapshot['context'];
        $snapshotVersion = (int) ($report->snapshot['version'] ?? 1);

        return [
            'id' => $report->id,
            'assessment_id' => $report->farmer_soil_assessment_id,
            'version_label' => $report->exists ? 'saved' : 'live',
            'engine_version' => $report->engine_version,
            'snapshot_version' => $snapshotVersion,
            'revision' => $report->revision,
            'basis' => $report->basis,
            'title' => SoilReportText::lang('soil_report.title'),
            'generated_at' => $report->generated_at->toIso8601String(),
            'generated_at_label' => SoilReportText::date($report->generated_at),
            'updated_label' => $this->updatedLabel($report),
            'assessed_at' => $assessedAt?->toIso8601String(),
            'assessed_at_label' => $assessedAt === null ? null : SoilReportText::date($assessedAt),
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
            'update_notice' => $snapshotVersion < SoilReportBuilder::SNAPSHOT_VERSION ? SoilReportText::lang('soil_report.update_notice') : null,
            'comparison' => $previous === null ? null : $this->comparison($snapshot, $previous),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function context(array $snapshot, SoilAssessmentContext $context): array
    {
        $crop = $context->cycle?->loadMissing('crop.translations')->crop;
        $area = $snapshot['context'];

        return [
            'crop' => $crop === null ? null : ['id' => $crop->id, 'name' => SoilReportText::field($crop->translations, 'name')],
            'farm' => ['id' => $context->farm->id, 'name' => $context->farm->name],
            'crop_area_label' => SoilReportText::area($area['cultivated_area'] === null ? null : (string) $area['cultivated_area'], $area['area_unit']),
        ];
    }

    /**
     * "Your soil": a tile per lab parameter, the six assessment answers, and the soil-test tip while
     * no soil test value could be used.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function soil(array $snapshot): array
    {
        $lab = $snapshot['lab'];
        $results = collect($lab['results'] ?? []);
        $untested = $lab === null ? [] : array_values(array_diff(array_keys(SoilTestClassifier::ruleStatuses()), $results->pluck('parameter_code')->all()));

        return [
            'lab' => [...$results->map(fn (array $result): array => $this->labTile($result, $lab['standards'] ?? []))->all(),
                ...array_map(fn (string $code): array => $this->labTile(['parameter_code' => $code, 'state' => 'not_tested'], []), $untested)],
            'answers' => array_map(fn (array $answer): array => Arr::only($answer, ['category', 'label', 'value']), $snapshot['assessment']['answers'] ?? []),
            'tip' => $results->contains('state', SoilTestClassifier::CLASSIFIED) ? null : SoilReportText::lang('soil_report.soil.tip'),
            'old_test_note' => $this->oldTestNote($lab['test_date'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, array<string, mixed>>  $definitions  the snapshot's standards (SoilReportBuilder::lab())
     * @return array<string, mixed>
     */
    private function labTile(array $result, array $definitions): array
    {
        $state = $result['state'];
        $classified = $state === SoilTestClassifier::CLASSIFIED;
        $unit = $result['unit_code'] ?? null;

        return [
            'parameter_code' => $result['parameter_code'],
            'label' => SoilReportText::lang("soil_test.parameters.{$result['parameter_code']}.label"),
            'value_label' => ! isset($result['reported_value']) ? null : SoilReportText::each(fn (string $locale): string => trim($result['reported_value'].' '
                .($unit === null || $unit === 'unitless' ? '' : __("soil_test.units.$unit", [], $locale)))),
            'state' => $state,
            'light' => $classified ? self::light($result['status'], $definitions[$result['standard_code']] ?? null) : self::NO_LIGHT,
            'level' => SoilReportText::lang($classified ? "soil_report.lab_statuses.{$result['status']}" : 'soil_report.soil.ask_expert'),
            'reason' => match (true) {
                $classified => null,
                $state === 'unclassified' => self::reasonLabel($result['reason'] ?? 'no_standard'),
                default => SoilReportText::lang("soil_report.soil_condition.states.$state"),
            },
        ];
    }

    /**
     * Old means older than `soil_report.old_test_warning_months`: a warning line only; the test is still used.
     *
     * @return array<string, string>|null
     */
    private function oldTestNote(?string $testDate): ?array
    {
        if ($testDate === null) {
            return null;
        }
        $date = CarbonImmutable::parse($testDate, config('crop_timeline.timezone'));
        $months = (int) $date->diffInMonths(CarbonImmutable::now(config('crop_timeline.timezone')));
        if ($months < (int) config('soil_report.old_test_warning_months')) {
            return null;
        }
        $age = SoilReportText::lang('soil_report.age.years', ['count' => intdiv($months, 12)], intdiv($months, 12));
        $dates = SoilReportText::date($date);

        return SoilReportText::lang('soil_report.soil.old_test', fn (string $locale): array => ['date' => $dates[$locale], 'age' => $age[$locale]]);
    }

    /** @return array<string, string> e.g. "Could not compare: test method not known" */
    private static function reasonLabel(string $reason): array
    {
        return SoilReportText::lang('soil_report.soil_condition.could_not_compare', fn (string $locale): array => [
            'reason' => __("soil_report.soil_condition.reasons.$reason", [], $locale)]);
    }

    /**
     * Every problem in display order, with its own treatments nested: a treatment is a full card
     * under its first problem and a reference under the others.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    private function problems(array $snapshot): array
    {
        return array_map(function (array $finding, int $index) use ($snapshot): array {
            $treatments = $this->nestedTreatments($finding, $index, $snapshot['treatments']);

            return [
                'number' => $index + 1,
                'soil_problem_id' => $finding['soil_problem_id'],
                'name' => $finding['name'],
                'meaning' => $this->text($finding['content'], 'short_description'),
                'colour' => $this->colour($finding['priority']),
                'evidence' => $finding['evidence'],
                'evidence_label' => SoilReportText::lang("soil_report.evidence.{$finding['evidence']}"),
                'why' => $this->why($finding),
                'message' => $this->problemMessage($finding, $snapshot['lab'] !== null),
                'treatments' => $treatments,
                'no_treatment_text' => $treatments !== [] ? null
                    : SoilReportText::lang($snapshot['treatments_available'] ? 'soil_report.no_treatments' : 'soil_report.treatments_unavailable'),
                'details' => array_map(fn (string $field): array => $this->text($finding['content'], $field), self::DETAILS),
            ];
        }, $snapshot['findings'], array_keys($snapshot['findings']));
    }

    /**
     * Why the problem is shown: the lab values that support it, then the answers that point to it.
     *
     * @param  array<string, mixed>  $finding
     * @return list<array{source: string, label: array<string, ?string>}>
     */
    private function why(array $finding): array
    {
        $lab = array_map(fn (array $value): array => ['source' => 'lab', 'label' => SoilReportText::lang('soil_report.why_lab', fn (string $locale): array => [
            'parameter' => __("soil_test.parameters.{$value['parameter_code']}.label", [], $locale),
            'level' => __("soil_report.lab_statuses.{$value['status']}", [], $locale)])], $finding['supporting_lab']);

        return [...$lab, ...array_map(fn (array $option): array => ['source' => 'assessment', 'label' => $option['name']], $finding['supporting_options'])];
    }

    /**
     * What the soil test says about a finding it does not support: it disagrees (confirm before
     * treating), or it has nothing to confirm or rule it out. Null with lab support or without a test.
     *
     * @param  array<string, mixed>  $finding
     * @return array<string, string>|null
     */
    private function problemMessage(array $finding, bool $hasSoilTest): ?array
    {
        return match (true) {
            $finding['evidence'] === SoilProblemRuleEvaluator::REQUIRES_CONFIRMATION => SoilReportText::lang('soil_report.problems.lab_notes.requires_confirmation'),
            $finding['evidence'] === 'lab_supported', ! $hasSoilTest => null,
            default => SoilReportText::lang('soil_report.problems.lab_notes.inconclusive'),
        };
    }

    /**
     * The finding's treatments in group order (confirm first, main, also helps, instead, prevent).
     *
     * @param  array<string, mixed>  $finding
     * @param  array<int|string, array<string, mixed>>  $treatments  the snapshot's treatments keyed by id
     * @return list<array{treatment_id: int, reference: bool}>
     */
    private function nestedTreatments(array $finding, int $index, array $treatments): array
    {
        $ids = array_values(array_unique(array_merge([], ...array_column($finding['treatment_groups'], 'treatment_ids'))));

        return array_values(array_map(fn (int $id): array => ['treatment_id' => $id, 'reference' => (int) $treatments[$id]['owner_finding_index'] !== $index],
            array_filter($ids, fn (int $id): bool => isset($treatments[$id]))));
    }

    /**
     * The problems the soil test disagrees with. A soil test never removes a finding, so they stay
     * in `problems` (and in the count) too.
     *
     * @param  list<array<string, mixed>>  $problems
     * @return list<array<string, mixed>>
     */
    private function notConfirmed(array $problems): array
    {
        return array_values(array_map(fn (array $problem): array => Arr::only($problem, ['soil_problem_id', 'number', 'name', 'message']),
            array_filter($problems, fn (array $problem): bool => $problem['evidence'] === SoilProblemRuleEvaluator::REQUIRES_CONFIRMATION)));
    }

    /** @return 'red'|'amber' */
    private function colour(?string $priority): string
    {
        return in_array($priority, self::URGENT_PRIORITIES, true) ? 'red' : 'amber';
    }

    /**
     * Full treatment cards keyed by id, in the order they first appear.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<int, array<string, mixed>>
     */
    private function treatments(array $snapshot): array
    {
        $cards = [];
        foreach ($snapshot['treatments'] as $treatment) {
            $alert = $treatment['alert'];
            $cards[(int) $treatment['id']] = [
                'treatment_id' => (int) $treatment['id'],
                'name' => $treatment['name'],
                'timing_label' => $this->timing->label($treatment['timing']),
                'short_description' => $this->text($treatment['content'], 'short_description'),
                'alert' => $alert,
                'alert_text' => $alert === null ? null : SoilReportText::lang("soil_report.alerts.$alert"),
                'fertilizers' => ['choice' => SoilFertilizerGuidance::ANY_ONE, 'items' => array_map(fn (array $option): array => [
                    'fertilizer_id' => $option['id'], 'name' => $option['name'],
                    'image_url' => $this->imageUrl($option['image'], config('filesystems.fertilizer_images_disk')),
                ], $treatment['fertilizer_options'])],
                'how_to' => [
                    'guidance' => $this->text($treatment['content'], 'application_guidance'),
                    'precautions' => $this->text($treatment['content'], 'precautions'),
                    'image_urls' => array_values(array_filter(array_map(fn (string $path): ?string => $this->imageUrl($path, config('soil_treatments.images.disk')),
                        $treatment['images']))),
                ],
            ];
        }

        return $cards;
    }

    /**
     * Every treatment once, in time order: time column, day count, then the order of its first problem.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    private function nextSteps(array $snapshot, array $cards): array
    {
        $treatments = array_values($snapshot['treatments']);
        usort($treatments, fn (array $first, array $second): int => [...$this->timing->order($first['timing']), $first['owner_finding_index']]
            <=> [...$this->timing->order($second['timing']), $second['owner_finding_index']]);

        return array_map(fn (array $treatment): array => ['treatment_id' => (int) $treatment['id'], 'timing_label' => $cards[(int) $treatment['id']]['timing_label'],
            'name' => $treatment['name'], 'ask_expert' => $treatment['alert'] !== null], $treatments);
    }

    /**
     * The report read aloud: what it is made from, the three counts with the problem names, per
     * nutrient the products shown first (then how many more), and the fertilizer expert alert.
     * Each sentence ends with the language's own full stop.
     *
     * @param  array{problems: int, treatments: int, fertilizers: int}  $counts
     * @param  list<array<string, mixed>>  $problems
     * @param  list<array<string, mixed>>  $cropProducts  the fertilizer section's groups
     * @return array<string, string>
     */
    private function listenText(string $basis, array $counts, array $problems, array $cropProducts): array
    {
        $names = SoilReportText::join(array_column($problems, 'name'));

        return SoilReportText::each(function (string $locale) use ($basis, $counts, $names, $cropProducts): string {
            $stop = __('soil_report.full_stop', [], $locale);
            $count = fn (string $key): string => trans_choice("soil_report.listen.$key", $counts[$key], ['count' => $counts[$key], 'names' => $names[$locale]], $locale).$stop;

            return implode(' ', [__("soil_report.basis_line.$basis", [], $locale).$stop, $count('problems'), $count('treatments'), $count('fertilizers'),
                ...array_map(fn (array $group): string => $this->spokenProducts($group, $locale, $stop), $cropProducts),
                __('soil_report.fertilizer.expert_alert.text', [], $locale)]);
        });
    }

    /**
     * "For Nitrogen (N): Urea, DAP, Ammonium sulphate. See 2 more options." Only the products the
     * screen shows first are read, so the audio stays short.
     *
     * @param  array<string, mixed>  $group  one crop products group
     */
    private function spokenProducts(array $group, string $locale, string $stop): string
    {
        $visible = array_slice($group['items'], 0, $group['visible_count']);
        $sentence = __('soil_report.listen.crop_products', ['label' => $group['label'][$locale],
            'names' => SoilReportText::join(array_column($visible, 'name'))[$locale]], $locale).$stop;

        return $group['more_label'] === null ? $sentence : $sentence.' '.$group['more_label'][$locale].$stop;
    }

    /**
     * The measurements, rules, standards and recommendation behind the report; the screen keeps it collapsed.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function technical(FarmerSoilReport $report, array $snapshot): array
    {
        $lab = $snapshot['lab'];
        $guidance = $snapshot['fertilizer'];
        $nutrients = $guidance['nutrients'] ?? [];
        $codes = array_filter(array_unique([...array_column($lab['results'] ?? [], 'standard_code'),
            ...array_column(array_filter(array_column($nutrients, 'row')), 'soil_test_standard_code')]));

        return [
            'measurements' => $lab['results'] ?? [],
            'standards' => array_values(array_map(fn (string $code): array => $this->standardReference($code, $lab['standards'] ?? []), $codes)),
            'matched_rules' => array_map(fn (array $finding): array => ['soil_problem_id' => $finding['soil_problem_id'], 'evidence' => $finding['evidence'],
                'evidence_all' => $finding['evidence_all'], 'sources' => $finding['sources'], 'rules' => $finding['matched_rules'],
                'supporting_lab' => $finding['supporting_lab'], 'contradicting_lab' => $finding['contradicting_lab']], $snapshot['findings']),
            'recommendation' => ($guidance['recommendation_id'] ?? null) === null ? null : ['id' => $guidance['recommendation_id'],
                'nutrients' => array_map(fn (array $nutrient): array => $this->recommendationRow($nutrient), $nutrients)],
            'engine_version' => $report->engine_version,
            'snapshot_version' => (int) ($report->snapshot['version'] ?? 1),
        ];
    }

    /**
     * @param  array<string, mixed>  $nutrient
     * @return array<string, mixed>
     */
    private function recommendationRow(array $nutrient): array
    {
        $row = $nutrient['row'];

        return [
            'nutrient_code' => $nutrient['nutrient_code'],
            'basis' => $nutrient['basis'],
            'row_id' => $row['id'] ?? null,
            'soil_status' => $row['soil_status'] ?? null,
            'standard_code' => $row['soil_test_standard_code'] ?? null,
            // The standard the lab value was compared with, also when its row could not be used.
            'compared_standard_code' => $nutrient['standard_code'] ?? null,
            'recommended_quantity' => $row['recommended_quantity'] ?? null,
            'unit_code' => $row['unit_code'] ?? null,
            'area_unit_code' => $row['area_unit_code'] ?? null,
            'reason' => $nutrient['reason'],
            // The unclassified reason (e.g. basis_mismatch) or the level without a row (e.g. low).
            'reason_detail' => $nutrient['reason_detail'],
            'reason_label' => $nutrient['reason'] === null ? null : match ($nutrient['reason']) {
                'unclassified' => self::reasonLabel((string) $nutrient['reason_detail']),
                'no_status_row' => SoilReportText::lang('soil_report.fertilizer.reasons.no_status_row',
                    fn (string $locale): array => ['status' => __("soil_report.lab_statuses.{$nutrient['reason_detail']}", [], $locale)]),
                default => SoilReportText::lang("soil_report.fertilizer.reasons.{$nutrient['reason']}"),
            },
        ];
    }

    /**
     * A standard the report used or named, always with the same keys: from the report's own snapshot
     * when it kept the definition (the meaning at the time); else from the retired configuration,
     * which never changes; else only the citation of the current standard, whose definition may have
     * changed since the report was made (definition fields null).
     *
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array<string, mixed>
     */
    private function standardReference(string $code, array $definitions): array
    {
        $fields = ['unit_code', 'reporting_basis', 'test_method', 'classification_ranges'];
        $definition = $definitions[$code] ?? null;
        if ($definition !== null) {
            return ['code' => $code, 'source' => $definition['source_title'], 'source_reference' => $definition['source_reference'],
                ...Arr::only($definition, [...$fields, 'fingerprint']), 'retired' => false];
        }
        $standard = SoilTestClassifier::standard($code);
        $retired = $standard === null ? SoilTestClassifier::retiredStandard($code) : null;
        $sources = $retired === null ? 'soil_test_standards.sources.' : 'soil_test_standards_archive.sources.';
        $frozen = $retired === null ? [] : [...Arr::only($retired, $fields), 'fingerprint' => SoilTestClassifier::fingerprint($retired)];

        return ['code' => $code, 'source' => config($sources.(($standard ?? $retired)['source'] ?? '').'.title'),
            'source_reference' => ($standard ?? $retired)['source_reference'] ?? null,
            ...array_fill_keys([...$fields, 'fingerprint'], null), ...$frozen, 'retired' => $retired !== null];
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
        $names = fn (array $findings): array => collect($findings)
            ->mapWithKeys(fn (array $finding): array => [$finding['soil_problem_id'] => ['soil_problem_id' => $finding['soil_problem_id'], 'name' => $finding['name']]])->all();
        $now = $names($snapshot['findings']);
        $before = $names($previous->snapshot['findings'] ?? []);

        return [
            'report_id' => $previous->id,
            'assessment_id' => $previous->farmer_soil_assessment_id,
            'since' => $since->toIso8601String(),
            'since_label' => SoilReportText::date($since),
            'title' => SoilReportText::lang('soil_report.comparison.title', $this->dateReplace($since)),
            'labels' => ['added' => SoilReportText::lang('soil_report.comparison.added'), 'removed' => SoilReportText::lang('soil_report.comparison.removed'),
                'still' => SoilReportText::lang('soil_report.comparison.still')],
            'added' => array_values(array_diff_key($now, $before)),
            'removed' => array_values(array_diff_key($before, $now)),
            'still' => array_values(array_intersect_key($now, $before)),
        ];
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
     * A snapshot text in every language; null in each when an older snapshot did not keep it.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, ?string>
     */
    private function text(array $content, string $field): array
    {
        return $content[$field] ?? SoilReportText::each(fn (): ?string => null);
    }

    /** A stored image path as a URL; null when there is none or the file is gone (the report keeps the path). */
    private function imageUrl(?string $path, string $disk): ?string
    {
        if ($path === null) {
            return null;
        }

        return ($this->files["$disk:$path"] ??= Storage::disk($disk)->exists($path)) ? Storage::disk($disk)->url($path) : null;
    }
}
