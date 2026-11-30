<?php

namespace App\Services\SoilAssessment;

use App\Models\Crop;
use App\Models\FarmSoilAssessment;
use App\Models\FarmSoilAssessmentDraft;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;

/** Display-ready Soil Assessment payloads in the request locale. The frontend renders them without reformatting. */
class SoilAssessmentPresenter
{
    /** @var array<int, ?string> */
    private array $cropNames = [];

    public function __construct(private SoilAssessmentService $assessments, private SoilAssessmentDraftService $drafts,
        private SoilAssessmentContextResolver $contexts) {}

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
            // A draft keeps the reference it started with; otherwise the latest applicable assessment.
            'previous' => $draft !== null ? $this->fixedReference($context, $draft) : $this->reference($context, $this->assessments->previous($context)),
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
    public function draft(SoilAssessmentContext $context, FarmSoilAssessmentDraft $draft): array
    {
        $payload = $draft->payload;
        $changed = $draft->isOpen() && ! $this->contexts->matches($context, $draft);
        $settled = SoilAssessmentDraftService::allSettled($payload);

        return [
            'id' => $draft->id,
            'state' => $draft->state,
            'revision' => $draft->revision,
            'current_step' => $draft->current_step,
            'step_label' => __('soil_assessment.step_progress', ['step' => $draft->current_step, 'total' => SoilAssessmentOptions::REVIEW_STEP]),
            'started_on_label' => __('soil_assessment.dates.started_on', ['date' => $this->date($draft->created_at)]),
            'context_changed' => $changed,
            'context_changed_message' => $changed ? __('soil_assessment.context_changed') : null,
            'steps' => array_map(function (string $field) use ($payload): array {
                $step = $payload['steps'][$field];

                return [
                    'step' => SoilAssessmentOptions::stepFor($field), 'field' => $field, 'title' => __("soil_assessment.steps.$field"),
                    'state' => $step['state'], 'state_label' => __("soil_assessment.step_states.{$step['state']}"),
                    'answer' => $step['state'] === 'answered' ? SoilAssessmentOptions::answer($field, $payload['answers'][$field]) : null,
                    'reused_previous' => $step['reused_previous'], 'condition_confirmed' => $step['condition_confirmed'],
                ];
            }, SoilAssessmentOptions::fields()),
            'selection' => $payload['selection'],
            'notes' => $payload['notes'],
            'photos' => $this->photos($draft->photoRefs()),
            'can_review' => $settled,
            'can_finalize' => $context->canWrite() && $draft->isOpen() && ! $changed && $settled && ! SoilAssessmentDraftService::isEmpty($payload),
        ];
    }

    /**
     * One finalized assessment: all six answers through its originally linked profile.
     *
     * @return array<string, mixed>
     */
    public function assessment(SoilAssessmentContext $context, FarmSoilAssessment $assessment): array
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
    public function historyItem(SoilAssessmentContext $context, FarmSoilAssessment $assessment, ?string $question): array
    {
        if ($question === null) {
            return $this->assessment($context, $assessment);
        }

        // Skipped answers stay in the list as "Not answered" (SRS §6.1).
        return [...$this->summary($context, $assessment), 'question' => $question, 'question_title' => __("soil_assessment.steps.$question"),
            'answer' => SoilAssessmentOptions::answer($question, $assessment->answers()[$question])];
    }

    /** @return array<string, mixed> */
    private function summary(SoilAssessmentContext $context, FarmSoilAssessment $assessment): array
    {
        $applicability = $context->applicability($assessment->area_scope, $assessment->area_snapshot);

        return [
            'id' => $assessment->id,
            'profile_id' => $assessment->farm_soil_profile_id,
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
    private function reference(SoilAssessmentContext $context, ?FarmSoilAssessment $assessment, ?array $answers = null): ?array
    {
        if ($assessment === null) {
            return null;
        }

        return [
            ...Arr::only($this->summary($context, $assessment), ['assessed_at', 'assessed_on_label', 'origin', 'source_label', 'area_scope', 'area_label']),
            'assessment_id' => $assessment->id,
            'profile_id' => $assessment->farm_soil_profile_id,
            'answers' => SoilAssessmentOptions::answers($answers ?? $assessment->answers()),
        ];
    }

    /** @return array<string, mixed>|null */
    private function fixedReference(SoilAssessmentContext $context, FarmSoilAssessmentDraft $draft): ?array
    {
        $fixed = $draft->payload['previous'] ?? null;
        if ($fixed === null) {
            return null;
        }

        return $this->reference($context, $this->assessments->find($context, $fixed['assessment_id']), $fixed['answers']);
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

    private function sourceLabel(FarmSoilAssessment $assessment): string
    {
        if ($assessment->area_scope === 'farm') {
            return __('soil_assessment.sources.farm');
        }
        $crop = $assessment->cycle?->crop?->translatedName() ?? $this->cropName($assessment->area_snapshot['crop_id'] ?? null);

        return $crop === null ? __('soil_assessment.sources.crop_removed') : __('soil_assessment.sources.crop', ['crop' => $crop]);
    }

    /** The historical crop's name from the snapshot once its crop cycle was deleted (SRS §6.1). */
    private function cropName(?int $cropId): ?string
    {
        if ($cropId === null) {
            return null;
        }
        if (! array_key_exists($cropId, $this->cropNames)) {
            $this->cropNames[$cropId] = Crop::query()->with('translations')->find($cropId)?->translatedName();
        }

        return $this->cropNames[$cropId];
    }

    private function areaLabel(SoilAssessmentContext $context, FarmSoilAssessment $assessment): string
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
