<?php

namespace App\Services\SoilAssessment;

use App\Models\FarmerSoilAssessment;
use App\Services\SoilReport\SoilReportPresenter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;

/** Display-ready Soil Assessment payloads in the request locale. The frontend renders them without reformatting. */
class SoilAssessmentPresenter
{
    public function __construct(private SoilAssessmentService $assessments, private SoilAssessmentDraftService $drafts,
        private SoilAssessmentContextResolver $contexts, private SoilReportPresenter $reports) {}

    /**
     * The main read payload. Resume order: the open draft, else this crop's saved assessment, else a new one at Step 1.
     *
     * @return array<string, mixed>
     */
    public function show(SoilAssessmentContext $context): array
    {
        $canWrite = $context->canWrite();
        // A completed or cancelled crop shows only its saved summary and history, never an unfinished draft.
        $draft = $canWrite ? $this->drafts->openDraft($context) : null;
        $saved = $draft === null ? $this->assessments->currentSaved($context) : null;
        // The saved-assessment banner: the Soil Report of this crop's latest saved assessment, also while a new draft is open.
        $latest = $saved ?? ($draft === null ? null : $this->assessments->currentSaved($context));
        $historyCount = $this->assessments->historyCount($context);
        $title = $context->activity?->template->loadMissing('translations')->translation()?->title;
        $view = $this->context($context);
        $farm = trim($view['farm']['name'].' '.($view['area']['size_label'] ?? ''));
        // SRS §2 header, e.g. "For Soil and Field Assessment · Wheat · North Field 9 Bigha";
        // from the Farm Manager "North Field 9 Bigha · Entire farm".
        $subtitle = $context->isFarmLevel() ? [$farm, $view['area']['label']]
            : [$title === null ? null : __('soil_assessment.subtitle_for', ['activity' => $title]), $view['crop']['name'] ?? null, $farm];
        $readOnly = $context->isFarmLevel() ? 'soil_assessment.read_only_farm' : 'soil_assessment.read_only';

        return [
            'state' => $draft !== null ? 'draft' : ($saved !== null ? 'saved' : 'new'),
            'activity' => $context->activity === null ? null : ['id' => $context->activity->id, 'title' => $title],
            'subtitle' => implode(' · ', array_filter($subtitle)),
            'context' => $view,
            'permissions' => ['can_edit' => $canWrite, 'read_only_message' => $canWrite ? null : __($readOnly)],
            'steps_total' => SoilAssessmentOptions::REVIEW_STEP,
            'review_title' => __('soil_assessment.steps.review'),
            'questions' => SoilAssessmentOptions::questions(),
            'draft' => $draft === null ? null : $this->draft($context, $draft),
            'saved' => $saved === null ? null : $this->assessment($context, $saved),
            'latest_report' => $latest === null ? null : $this->reports->assessmentSummary($latest->loadMissing('report')),
            // A draft keeps the reference it started with; otherwise the latest applicable assessment.
            'previous' => $this->previousReference($context, $draft),
            'history' => ['available' => $historyCount > 0, 'count' => $historyCount],
            'photo_rules' => [
                'max_files' => (int) config('soil_assessment.photos.max_files'),
                'max_size_kb' => (int) config('soil_assessment.photos.max_kb'),
                'extensions' => config('soil_assessment.photos.extensions'),
            ],
            'notes_max_length' => (int) config('soil_assessment.notes_max_length'),
        ];
    }

    /** @return array<string, mixed> */
    public function draft(SoilAssessmentContext $context, FarmerSoilAssessment $draft): array
    {
        $answers = $draft->answers();
        $changed = $draft->isOpen() && ! $this->contexts->matches($context, $draft);
        $settled = $draft->completed_step === 6;
        $resume = min(7, $draft->completed_step + 1);

        return [
            'id' => $draft->id,
            ...$this->header($draft),
            'state' => $draft->isOpen() ? 'in_progress' : 'finalized',
            'revision' => $draft->version(),
            'expected_updated_at' => $draft->updated_at->toISOString(),
            'current_step' => $resume,
            'step_label' => __('soil_assessment.step_progress', ['step' => $resume, 'total' => SoilAssessmentOptions::REVIEW_STEP]),
            'started_on_label' => __('soil_assessment.dates.started_on', ['date' => $this->date($draft->created_at)]),
            'context_changed' => $changed,
            'context_changed_message' => $changed ? __('soil_assessment.context_changed') : null,
            'steps' => array_map(function (string $field) use ($answers, $draft): array {
                $state = $answers[$field] !== null ? 'answered'
                    : (SoilAssessmentOptions::stepFor($field) <= $draft->completed_step ? 'skipped' : 'not_visited');

                return [
                    'step' => SoilAssessmentOptions::stepFor($field), 'field' => $field, 'title' => __("soil_assessment.steps.$field"),
                    'state' => $state, 'state_label' => __("soil_assessment.step_states.$state"),
                    'answer' => $state === 'answered' ? SoilAssessmentOptions::answer($field, $answers[$field]) : null,
                    'reused_previous' => false, 'condition_confirmed' => null,
                ];
            }, SoilAssessmentOptions::fields()),
            'selection' => null,
            'notes' => $draft->notes,
            'photos' => $this->photos($draft->photoRefs()),
            'can_review' => $settled,
            'can_finalize' => $context->canWrite() && $draft->isOpen() && ! $changed && $settled
                && ($draft->results->isNotEmpty() || filled($draft->notes) || $draft->photoRefs() !== []),
        ];
    }

    private function header(FarmerSoilAssessment $assessment): array
    {
        return [
            'user_id' => $assessment->user_id, 'farm_id' => $assessment->farm_id,
            'crop_id' => $assessment->crop_id, 'farm_crop_cycle_id' => $assessment->farm_crop_cycle_id,
            'setup_status' => $assessment->setup_status, 'completed_step' => $assessment->completed_step,
            'source' => $assessment->source, 'area_scope' => $assessment->area_scope, 'area_snapshot' => $assessment->area_snapshot,
            'updated_at' => $assessment->updated_at->toISOString(),
            'results' => $assessment->results->map(fn ($row): array => [
                'id' => $row->id, 'assessment_type' => $row->assessment_type,
                'soil_assessment_type_id' => $row->soil_assessment_type_id, 'other_type' => $row->other_type,
            ])->all(),
        ];
    }

    /**
     * One finalized assessment: all six answers from its normalized results.
     *
     * @return array<string, mixed>
     */
    public function assessment(SoilAssessmentContext $context, FarmerSoilAssessment $assessment): array
    {
        return [
            ...$this->summary($context, $assessment),
            'answers' => SoilAssessmentOptions::answers($assessment->answers()),
            'notes' => $assessment->notes,
            'photos' => $this->photos($assessment->photoRefs()),
        ];
    }

    /**
     * A history row. With a question, only that answer is returned.
     *
     * @return array<string, mixed>
     */
    public function historyItem(SoilAssessmentContext $context, FarmerSoilAssessment $assessment, ?string $question): array
    {
        if ($question === null) {
            return $this->assessment($context, $assessment);
        }

        // Skipped answers stay in the list as "Not answered" (SRS §6.1).
        return [...$this->summary($context, $assessment), 'question' => $question, 'question_title' => __("soil_assessment.steps.$question"),
            'answer' => SoilAssessmentOptions::answer($question, $assessment->answers()[$question])];
    }

    /** @return array<string, mixed> */
    private function summary(SoilAssessmentContext $context, FarmerSoilAssessment $assessment): array
    {
        $applicability = $context->applicability($assessment->area_scope, $assessment->area_snapshot);

        return [
            'id' => $assessment->id,
            ...$this->header($assessment),
            'profile_id' => null,
            'assessed_at' => $assessment->assessed_at->toIso8601String(),
            'assessed_on_label' => __('soil_assessment.dates.assessed_on', ['date' => $this->date($assessment->assessed_at)]),
            'origin' => $context->origin($assessment),
            'source_label' => $this->sourceLabel($assessment),
            'area_scope' => $assessment->area_scope,
            'area_label' => $this->areaLabel($context, $assessment),
            'applicability' => $applicability,
            'applicability_label' => __("soil_assessment.applicability.$applicability"),
            'is_applicable' => $applicability === 'applicable',
            'photo_count' => count($assessment->photoRefs()),
        ];
    }

    /**
     * The previous answers offered for reuse.
     *
     * @param  array<string, mixed>|null  $answers  the draft's fixed snapshot; the assessment's own answers when null
     * @return array<string, mixed>|null
     */
    private function reference(SoilAssessmentContext $context, ?FarmerSoilAssessment $assessment, ?array $answers = null): ?array
    {
        if ($assessment === null) {
            return null;
        }

        return [
            ...Arr::only($this->summary($context, $assessment), ['assessed_at', 'assessed_on_label', 'origin', 'source_label', 'area_scope', 'area_label']),
            'assessment_id' => $assessment->id,
            'profile_id' => null,
            'answers' => SoilAssessmentOptions::answers($answers ?? $assessment->answers()),
        ];
    }

    /** @return array<string, mixed>|null */
    private function previousReference(SoilAssessmentContext $context, ?FarmerSoilAssessment $draft): ?array
    {
        $previous = $this->assessments->previousAnswers($context, $draft);
        if ($previous === []) {
            return null;
        }

        $answers = array_fill_keys(SoilAssessmentOptions::fields(), null);
        foreach ($previous as $field => $entry) {
            $answers[$field] = $entry['answer'];
        }
        $reference = $this->reference($context, reset($previous)['assessment'], $answers);
        foreach ($previous as $field => $entry) {
            $source = $entry['assessment'];
            $reference['answers'][$field]['source'] = [
                'assessment_id' => $source->id, 'assessed_at' => $source->assessed_at->toISOString(),
                'source' => $source->source, 'area_scope' => $source->area_scope,
                'farm_id' => $source->farm_id, 'crop_id' => $source->crop_id, 'farm_crop_cycle_id' => $source->farm_crop_cycle_id,
            ];
        }

        return $reference;
    }

    /**
     * The farm, the crop (null from the Farm Manager) and the assessed area: the crop's
     * cultivated area, or the farm's recorded area for a whole-farm assessment.
     *
     * @return array<string, mixed>
     */
    private function context(SoilAssessmentContext $context): array
    {
        $cycle = $context->cycle;
        [$area, $unitCode] = $cycle === null ? [$context->farm->area, $context->farm->area_unit] : [$cycle->cultivated_area, $cycle->area_unit];
        $unit = config("area_units.units.$unitCode");

        return [
            'farm' => ['id' => $context->farm->id, 'name' => $context->farm->name],
            'crop' => $cycle === null ? null : ['cycle_id' => $cycle->id, 'name' => $cycle->crop?->translatedName(),
                'variety' => $cycle->cropVariety?->translatedName(), 'status' => $cycle->status,
                'status_label' => __("crop_timeline.cycle_statuses.{$cycle->status}")],
            'area' => [
                'scope' => $context->areaScope,
                'label' => __("soil_assessment.areas.{$context->areaScope}"),
                'size_label' => $area === null ? null : rtrim(rtrim((string) $area, '0'), '.').' '
                    .($unit === null ? $unitCode : (app()->getLocale() === 'hi' ? $unit['label_hi'] : $unit['label'])),
            ],
        ];
    }

    private function sourceLabel(FarmerSoilAssessment $assessment): string
    {
        if ($assessment->area_scope === 'farm') {
            return __('soil_assessment.sources.farm');
        }
        $crop = $assessment->historicalCrop?->translatedName();

        return $crop === null ? __('soil_assessment.sources.crop_removed') : __('soil_assessment.sources.crop', ['crop' => $crop]);
    }

    private function areaLabel(SoilAssessmentContext $context, FarmerSoilAssessment $assessment): string
    {
        return __(match (true) {
            $assessment->area_scope === 'farm' => 'soil_assessment.areas.farm',
            // Other crops' areas are "previous" on a crop's timeline; the Farm Manager just says "Crop area".
            $context->cycle !== null && ($assessment->area_snapshot['source_crop_cycle_id'] ?? null) !== $context->cycle->id => 'soil_assessment.areas.previous_crop_area',
            default => 'soil_assessment.areas.crop_area',
        });
    }

    /**
     * Photo references without storage paths; files are read through the authenticated photo endpoints.
     *
     * @param  list<array<string, mixed>>  $refs
     * @return list<array{id: string, mime_type: string, size: int}>
     */
    private function photos(array $refs): array
    {
        return array_map(fn (array $ref): array => Arr::only($ref, ['id', 'mime_type', 'size']), $refs);
    }

    /** A stored UTC moment as a date in the timeline timezone, e.g. "24 Nov 2026". */
    private function date(CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(config('crop_timeline.timezone'))->locale(app()->getLocale())->translatedFormat('j M Y');
    }
}
