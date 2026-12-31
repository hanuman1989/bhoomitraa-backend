<?php

namespace App\Services\CropTimeline;

use App\Http\Resources\Account\FarmCropExpenseResource;
use App\Http\Resources\Account\FarmCropLabourResource;
use App\Http\Resources\Account\FarmCropPhotoResource;
use App\Models\CropActivityTemplate;
use App\Models\CropStage;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropExpense;
use App\Models\FarmCropLabour;
use App\Models\FarmCropPhoto;
use App\Models\Season;
use App\Services\SoilReport\SoilReportBuilder;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the display-ready farmer crop timeline: ordered sections, derived time states,
 * counts and labels in the request locale. The frontend renders this without reformatting.
 */
class FarmCropTimelinePresenter
{
    /** Record types and the template flag that enables each. */
    private const RECORD_FLAGS = ['notes' => 'allow_notes', 'expenses' => 'allow_expenses', 'labour' => 'allow_labour', 'photos' => 'allow_attachments'];

    private const FLAGS = ['allow_status_update', 'allow_notes', 'allow_expenses', 'allow_labour', 'allow_attachments', 'allow_rescheduling'];

    private string $today;

    private string $locale;

    private string $otherLocale;

    /** @var array<string, CarbonImmutable|null> the cycle's used record-saving actions (SmartActionUsage), set by timeline() */
    private array $usedActions = [];

    public function __construct(private SoilReportBuilder $soilReports, private SmartActionUsage $usage)
    {
        $this->today = CarbonImmutable::now(config('crop_timeline.timezone'))->toDateString();
        $this->locale = app()->getLocale();
        $this->otherLocale = collect(array_keys(config('languages.supported')))->first(fn (string $locale): bool => $locale !== $this->locale) ?? $this->locale;
    }

    /** One query per relation, regardless of the number of activities. */
    public function load(FarmCropCycle $cycle): FarmCropCycle
    {
        $cycle->load([
            'farm' => fn ($farm) => $farm->forApi(), 'crop.translations', 'cropVariety.translations', 'season.translations',
            'activities.template.translations', 'activities.template.category.translations',
            'activities.notes' => fn (HasMany $notes): HasMany => $notes->orderByDesc('note_date')->orderByDesc('id'),
            'activities.expenses' => fn (HasMany $expenses): HasMany => $expenses->with('attachments')
                ->orderByDesc('expense_date')->orderByDesc('id'),
            'activities.labours' => fn (HasMany $labours): HasMany => $labours->where('farm_crop_cycle_id', $cycle->id)
                ->with(['labourContact', 'expense.attachments'])->orderByDesc('work_date')->orderByDesc('id'),
            'activities.photos' => fn (HasMany $photos): HasMany => $photos->where('farm_crop_cycle_id', $cycle->id)
                ->orderByDesc('photo_date')->orderByDesc('id'),
        ]);

        return $cycle;
    }

    /** @return array<string, mixed> */
    public function timeline(FarmCropCycle $cycle): array
    {
        $this->load($cycle);
        $generated = $cycle->timeline_generated_at !== null;
        $activities = $cycle->activities;
        $stages = $this->stages($cycle, $activities);
        $sowingDay = $cycle->sowing_date === null ? null : $this->days($cycle->sowing_date, $this->today);
        $current = $sowingDay === null || $sowingDay < 0 ? null
            : $stages->first(fn (array $stage): bool => $stage['start_day'] !== null && $stage['start_day'] <= $sowingDay && $stage['end_day'] >= $sowingDay);
        // Once per crop cycle: only the actions some activity offers are looked up.
        $this->usedActions = $this->usage->forCycle($cycle, $activities->flatMap(fn (FarmCropActivity $activity): array => $activity->template->smart_actions ?? [])->unique());

        $sections = [];
        foreach ($activities as $activity) {
            $section = $this->sectionFor($cycle, $activity, $stages);
            $sections[$section['key']] ??= $section;
            $sections[$section['key']]['items'][] = $activity;
        }
        $sections = collect($sections)->map(fn (array $section): array => $this->section($cycle, $section, $sowingDay, $current))
            ->sortBy(fn (array $section): array => $section['sort'])->values()
            ->map(fn (array $section): array => collect($section)->except('sort')->all())->all();

        return [
            'id' => $cycle->id, 'status' => $cycle->status, 'generated' => $generated,
            'can_generate' => ! $generated && $cycle->status === 'active', 'editable' => $cycle->status === 'active',
            'crop' => $this->crop($cycle, $sowingDay),
            'alert' => ['show' => $generated && $cycle->timeline_alert_seen_at === null],
            'stats' => $this->stats($cycle, $activities, $sections),
            'current_stage_id' => $current['crop_stage_id'] ?? null,
            'sections' => $sections,
        ];
    }

    /**
     * The response for an activity change: the activity, the refreshed totals and its section progress.
     *
     * @return array<string, mixed>
     */
    public function mutation(FarmCropCycle $cycle, int $activityId): array
    {
        $timeline = $this->timeline($cycle);
        foreach ($timeline['sections'] as $section) {
            foreach ($section['activities'] as $activity) {
                if ($activity['id'] === $activityId) {
                    return ['activity' => $activity, 'stats' => $timeline['stats'], 'current_stage_id' => $timeline['current_stage_id'],
                        'section' => ['key' => $section['key'], 'done_count' => $section['done_count'], 'total_count' => $section['total_count']]];
                }
            }
        }

        abort(404);
    }

    /**
     * The Crop Details smart action for one activity: the crop, its dates, current stage and the
     * timeline's progress. Built from the timeline itself, so stage and counts follow the same rules.
     *
     * @return array<string, mixed>
     */
    public function cropDetails(FarmCropCycle $cycle, FarmCropActivity $activity): array
    {
        $timeline = $this->timeline($cycle);
        $crop = $timeline['crop'];
        $stats = $timeline['stats'];
        $sowingDay = $cycle->sowing_date === null ? null : $this->days($cycle->sowing_date, $this->today);
        $harvestMin = $cycle->expected_harvest_date_min;
        $harvestMax = $cycle->expected_harvest_date_max ?? $harvestMin;
        $currentId = $timeline['current_stage_id'];
        $section = $currentId === null ? null
            : collect($timeline['sections'])->first(fn (array $section): bool => ($section['stage']['id'] ?? null) === $currentId);
        $window = collect($cycle->planning_snapshot['timeline']['stages'] ?? [])->firstWhere('crop_stage_id', $currentId);
        $title = collect($timeline['sections'])->pluck('activities')->flatten(1)->firstWhere('id', $activity->id)['title'] ?? null;
        $description = $cycle->cropVariety?->translatedDescription();
        $done = $stats['completed'];
        $total = $stats['total_tasks'];

        return [
            'activity' => ['id' => $activity->id, 'title' => $title],
            'crop' => ['name' => $crop['name'], 'other_name' => $crop['other_name'], 'image' => $crop['image']],
            'cycle' => ['id' => $cycle->id, 'status' => $cycle->status, 'status_label' => __("crop_timeline.cycle_statuses.{$cycle->status}"),
                'can_edit' => in_array($cycle->status, ['draft', 'active'], true)],
            'variety' => $cycle->cropVariety === null ? null : ['name' => $crop['variety'], 'description' => $description,
                'description_source_label' => $description === null ? null : __('crop_timeline.crop_details.variety_source')],
            'season' => $cycle->season === null ? null : ['name' => $crop['season'], 'month_range_label' => $this->seasonMonthsLabel($cycle->season)],
            'farm' => ['name' => $crop['farm'], 'area_label' => $crop['area_label'], 'location_label' => $crop['location']],
            'dates' => [
                'sowing' => $sowingDay === null ? null : ['date' => $cycle->sowing_date->toDateString(),
                    'label' => $crop['sowing_date_label'], 'day_label' => $this->sowingDayLabel($sowingDay)],
                'expected_harvest' => $harvestMin === null ? null : ['start' => $harvestMin->toDateString(), 'end' => $harvestMax->toDateString(),
                    'label' => $crop['expected_harvest_label'], 'in_label' => $this->harvestInLabel($harvestMin, $harvestMax)],
                'duration_label' => $this->durationLabel($cycle),
            ],
            'stage' => $section === null ? null : ['id' => $currentId, 'name' => $section['title'], 'other_name' => $section['other_title'],
                'sequence_label' => $section['stage']['sequence_label'], 'day_range_label' => $this->stageDaysLabel($window)],
            'phase_label' => $section === null ? $this->phaseLabel($sowingDay, $harvestMax) : null,
            'progress' => [
                'done' => $done, 'total' => $total, 'percent' => $total === 0 ? 0 : (int) round($done * 100 / $total),
                'label' => trans_choice('crop_timeline.crop_details.progress', $total, ['done' => $done, 'total' => $total]),
                'due_now' => $stats['due_now'], 'late' => $stats['late'],
                'due_late_label' => $this->dueLateLabel($stats['due_now'], $stats['late']),
            ],
        ];
    }

    /**
     * The sowing day and current growth stage of each crop, for a crop card such as Farm Details.
     * Uses the saved stage windows the way timeline() does, without loading activities, and reads
     * every stage name in one query.
     *
     * @param  Collection<int, FarmCropCycle>  $cycles
     * @return array<int, array{day_label: ?string, stage_label: ?string}>
     */
    public function cropProgress(Collection $cycles): array
    {
        $windows = $cycles->mapWithKeys(fn (FarmCropCycle $cycle): array => [$cycle->id => collect($cycle->planning_snapshot['timeline']['stages'] ?? [])]);
        $ids = $windows->flatten(1)->pluck('crop_stage_id')->filter()->unique()->values();
        $models = $ids->isEmpty() ? collect() : CropStage::query()->whereIn('id', $ids)->with('translations')->get()->keyBy('id');

        return $cycles->mapWithKeys(function (FarmCropCycle $cycle) use ($windows, $models): array {
            $day = $cycle->sowing_date === null ? null : $this->days($cycle->sowing_date, $this->today);
            $current = $day === null || $day < 0 ? null : $windows[$cycle->id]
                ->map(fn (array $window): array => [...$window,
                    'sequence' => (int) ($window['sequence'] ?? $models->get($window['crop_stage_id'])?->sequence ?? PHP_INT_MAX)])
                ->sortBy([['sequence', 'asc'], ['crop_stage_id', 'asc']])
                ->first(fn (array $window): bool => ($window['start_day'] ?? null) !== null
                    && $window['start_day'] <= $day && ($window['end_day'] ?? -1) >= $day);

            return [$cycle->id => [
                'day_label' => match (true) {
                    $day === null => null,
                    $day < 0 => trans_choice('crop_timeline.crop.days_until_sowing', -$day),
                    $day === 0 => __('crop_timeline.crop.sowing_day'),
                    default => __('crop_timeline.crop.day_number', ['day' => $day]),
                },
                'stage_label' => $current === null ? null : $models->get($current['crop_stage_id'])?->translatedName(),
            ]];
        })->all();
    }

    /** @return Collection<int, array{crop_stage_id: int, sequence: int, start_day: ?int, end_day: ?int, stage: ?CropStage}> */
    private function stages(FarmCropCycle $cycle, Collection $activities): Collection
    {
        $windows = collect($cycle->planning_snapshot['timeline']['stages'] ?? [])->keyBy('crop_stage_id');
        $ids = $windows->keys()->merge($activities->pluck('template.crop_stage_id')->filter())->unique()->values();
        $models = $ids->isEmpty() ? collect() : CropStage::query()->whereIn('id', $ids)->with('translations')->get()->keyBy('id');

        return $ids->map(fn (int $id): array => [
            'crop_stage_id' => $id, 'sequence' => (int) ($windows[$id]['sequence'] ?? $models->get($id)?->sequence ?? PHP_INT_MAX),
            'start_day' => $windows[$id]['start_day'] ?? null, 'end_day' => $windows[$id]['end_day'] ?? null, 'stage' => $models->get($id),
        ])->sortBy([['sequence', 'asc'], ['crop_stage_id', 'asc']])->values();
    }

    /**
     * All before-sowing activities form one section, as do all after-harvest ones; after-sowing
     * activities group by their template's growth stage (stage-less ones by their planned start).
     */
    private function sectionFor(FarmCropCycle $cycle, FarmCropActivity $activity, Collection $stages): array
    {
        $type = $activity->template->schedule_type;
        if ($type === 'before_sowing' || $type === 'after_harvesting') {
            $kind = $type === 'before_sowing' ? 'before_sowing' : 'after_harvest';

            return ['key' => $kind, 'type' => $kind, 'stage' => null, 'items' => []];
        }
        $stageId = $activity->template->crop_stage_id;
        if ($stageId === null && $cycle->sowing_date !== null) {
            // Stage-less after-sowing activities join the growth stage whose window holds their planned start.
            $day = $this->days($cycle->sowing_date, $activity->planned_start_date);
            $stageId = ($stages->first(fn (array $stage): bool => $stage['start_day'] !== null && $stage['start_day'] <= $day && $stage['end_day'] >= $day)
                ?? $stages->filter(fn (array $stage): bool => $stage['start_day'] !== null && $stage['start_day'] <= $day)->last()
                ?? $stages->first())['crop_stage_id'] ?? null;
        }

        return ['key' => 'growth_stage:'.($stageId ?? 'none'), 'type' => 'growth_stage',
            'stage' => $stageId === null ? null : $stages->firstWhere('crop_stage_id', $stageId), 'items' => []];
    }

    /** @return array<string, mixed> */
    private function section(FarmCropCycle $cycle, array $section, ?int $sowingDay, ?array $current): array
    {
        $items = collect($section['items'])->sortBy([
            fn (FarmCropActivity $a, FarmCropActivity $b): int => $a->start_date->toDateString() <=> $b->start_date->toDateString(),
            fn (FarmCropActivity $a, FarmCropActivity $b): int => $a->end_date->toDateString() <=> $b->end_date->toDateString(),
            fn (FarmCropActivity $a, FarmCropActivity $b): int => $a->id <=> $b->id,
        ])->values();
        $tasks = $items->filter(fn (FarmCropActivity $activity): bool => $activity->tracksStatus());
        $icons = $items->map(fn (FarmCropActivity $activity): string => $this->categoryIcon($activity->template))->unique()->values();
        $stage = $section['stage'];
        $first = $items->first();
        $order = match ($section['type']) {
            'before_sowing' => [0, $first->start_date->toDateString(), 0],
            'growth_stage' => [1, str_pad((string) ($stage['sequence'] ?? PHP_INT_MAX), 20, '0', STR_PAD_LEFT), $stage['crop_stage_id'] ?? 0],
            default => [2, $first->start_date->toDateString(), 0],
        };

        return [
            'sort' => [...$order, $first->id],
            'key' => $section['key'], 'type' => $section['type'],
            'title' => match ($section['type']) {
                'before_sowing' => __('crop_timeline.sections.before_sowing'),
                'after_harvest' => __('crop_timeline.sections.after_harvest'),
                default => ($stage['stage'] ?? null)?->translatedName() ?? __('crop_timeline.sections.after_sowing'),
            },
            'other_title' => match ($section['type']) {
                'before_sowing' => __('crop_timeline.sections.before_sowing', [], $this->otherLocale),
                'after_harvest' => __('crop_timeline.sections.after_harvest', [], $this->otherLocale),
                default => $this->otherName($stage['stage'] ?? null) ?? __('crop_timeline.sections.after_sowing', [], $this->otherLocale),
            },
            'stage' => $stage === null ? null : $this->stage($cycle, $stage, $sowingDay, $current),
            'marker' => ['icon' => $icons->count() === 1 ? $icons->first() : 'MapLayersIcon',
                'icons' => $icons->count() > 1 ? $icons->take(3)->all() : [], 'more' => max(0, $icons->count() - 3)],
            'activity_count' => $items->count(),
            'done_count' => $tasks->where('status', 'completed')->count(), 'total_count' => $tasks->count(),
            'activities' => $items->map(fn (FarmCropActivity $activity): array => $this->activity($cycle, $activity, $section['key']))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function stage(FarmCropCycle $cycle, array $stage, ?int $sowingDay, ?array $current): array
    {
        $hasWindow = $stage['start_day'] !== null && $cycle->sowing_date !== null;
        $range = null;
        if ($hasWindow) {
            $dates = $this->dateRange($cycle->sowing_date->addDays($stage['start_day']), $cycle->sowing_date->addDays($stage['end_day']));
            $range = $stage['start_day'] === $stage['end_day']
                ? __('crop_timeline.stage_single', ['day' => $stage['start_day'], 'dates' => $dates])
                : __('crop_timeline.stage_range', ['from' => $stage['start_day'], 'to' => $stage['end_day'], 'dates' => $dates]);
        }

        return [
            'id' => $stage['crop_stage_id'], 'sequence' => $stage['sequence'] === PHP_INT_MAX ? null : $stage['sequence'],
            'sequence_label' => $stage['sequence'] === PHP_INT_MAX ? null : __('crop_timeline.sections.growth_stage', ['number' => str_pad((string) $stage['sequence'], 2, '0', STR_PAD_LEFT)]),
            'range_label' => $range,
            'state' => ($current['crop_stage_id'] ?? null) === $stage['crop_stage_id'] ? 'current'
                : ($hasWindow && $sowingDay !== null && $stage['end_day'] < $sowingDay ? 'past' : 'future'),
        ];
    }

    /** @return array<string, mixed> */
    private function activity(FarmCropCycle $cycle, FarmCropActivity $activity, string $sectionKey): array
    {
        $template = $activity->template;
        $translation = $template->translation($this->locale);
        $other = $template->translations->firstWhere('locale', $this->otherLocale);
        $state = $activity->timeState($this->today);
        $tracks = $activity->tracksStatus();
        $flags = collect(self::FLAGS)->mapWithKeys(fn (string $flag): array => [$flag => (bool) $template->{$flag}])->all();
        $records = ['notes' => $activity->notes->count(), 'expenses' => $activity->expenses->count(), 'labour' => $activity->labours->count(), 'photos' => $activity->photos->count()];
        // A record-saving action is used while its data exists for the crop (SmartActionUsage), with
        // that data's date when one is known. Information-only actions are never used.
        $smartActions = collect(CropActivityTemplate::sortSmartActions($template->smart_actions ?? []))
            ->filter(fn (mixed $key): bool => is_string($key) && array_key_exists($key, config('crop_timeline.smart_actions')))
            ->values()->map(function (string $key): array {
                $required = (bool) config("crop_timeline.smart_actions.$key.required");
                $used = $required && array_key_exists($key, $this->usedActions);

                return [
                    'key' => $key, 'label' => __("crop_timeline.smart_actions.$key.label"),
                    'description' => __("crop_timeline.smart_actions.$key.description"),
                    'icon' => config("crop_timeline.smart_actions.$key.icon"), 'tone' => config("crop_timeline.smart_actions.$key.tone"),
                    'required' => $required,
                    'used' => $used,
                    'used_at_label' => $used && $this->usedActions[$key] !== null ? $this->date($this->usedActions[$key], false) : null,
                ];
            });
        // The activity's own record-saving actions that are not used, also those not built yet.
        $remaining = $smartActions->filter(fn (array $action): bool => $action['required'] && ! $action['used'])->count();
        $category = $template->category;
        $categoryIcon = $this->categoryIcon($template);

        return [
            'id' => $activity->id, 'section_key' => $sectionKey,
            'title' => $translation?->title, 'other_title' => $other?->title !== $translation?->title ? $other?->title : null,
            'description' => $translation?->description, 'instructions' => $translation?->instructions,
            'category' => $category === null ? null : ['id' => $category->id, 'name' => $category->translatedName(),
                'icon' => $categoryIcon, 'tone' => config("crop_timeline.icon_tones.$categoryIcon", config('crop_timeline.default_tone'))],
            'type' => $template->activity_type, 'type_label' => __('crop_timeline.types.'.$template->activity_type),
            'priority' => $template->priority, 'priority_label' => __('crop_timeline.priorities.'.$template->priority),
            'schedule_type' => $template->schedule_type, 'schedule_label' => $this->scheduleLabel($cycle, $activity),
            'when_label' => $this->whenLabel($cycle, $activity, $state),
            'when_tone' => in_array($state, ['due', 'late'], true) ? $state : null,
            'time_state' => $state,
            'start_date' => $activity->start_date->toDateString(), 'start_date_label' => $this->date($activity->start_date),
            'end_date' => $activity->end_date->toDateString(), 'end_date_label' => $this->date($activity->end_date),
            // Calendar list grouping: the month the activity starts in.
            'month_key' => $activity->start_date->format('Y-m'),
            'month_label' => $this->asDate($activity->start_date)->locale($this->locale)->translatedFormat('F Y'),
            'planned_start_date' => $activity->planned_start_date->toDateString(), 'planned_end_date' => $activity->planned_end_date->toDateString(),
            'planned_range_label' => $this->dateRange($activity->planned_start_date, $activity->planned_end_date),
            'is_rescheduled' => $activity->isRescheduled(),
            'last_tile' => $this->lastTile($activity, $state),
            'status' => $tracks ? $activity->status : null,
            'status_label' => $tracks ? __('crop_timeline.statuses.'.$activity->status) : null,
            'status_line' => $tracks ? $this->statusLine($activity) : null,
            'started_at_label' => $activity->started_at === null ? null : $this->date($this->local($activity->started_at), false),
            'completed_at_label' => $activity->completed_at === null ? null : $this->date($this->local($activity->completed_at)),
            'flags' => $flags,
            'records' => $records, 'records_total' => array_sum($records),
            'record_types_remaining' => collect(self::RECORD_FLAGS)->filter(fn (string $flag, string $type): bool => $flags[$flag] && $records[$type] === 0)->count(),
            'notes' => $activity->notes->map(fn ($note): array => ['id' => $note->id, 'date' => $note->note_date->toDateString(),
                'date_label' => $this->date($note->note_date, false), 'text' => $note->note])->values()->all(),
            'expenses' => $activity->expenses
                ->map(fn (FarmCropExpense $expense): array => (new FarmCropExpenseResource($expense))->resolve())
                ->all(),
            'labours' => $activity->labours
                ->map(fn (FarmCropLabour $labour): array => (new FarmCropLabourResource($labour))->resolve())
                ->all(),
            'photos' => $activity->photos
                ->map(fn (FarmCropPhoto $photo): array => (new FarmCropPhotoResource($photo))->resolve())
                ->all(),
            'smart_actions' => $smartActions->all(),
            'tools_remaining' => $remaining,
            // Only under Soil Assessment or Soil Test, and only once there is an assessment or a
            // confirmed soil test; the builder builds it once per crop cycle.
            ...$this->soilReportSummary($template->smart_actions, $cycle),
        ];
    }

    /**
     * `soil_report_summary` for an activity under Soil Assessment or Soil Test, or nothing when the
     * activity has neither action or the report has no basis yet.
     *
     * @param  list<string>|null  $smartActions
     * @return array{soil_report_summary?: array<string, mixed>}
     */
    private function soilReportSummary(?array $smartActions, FarmCropCycle $cycle): array
    {
        $summary = SoilReportBuilder::showsReport($smartActions) ? $this->soilReports->summary($cycle) : null;

        return $summary === null ? [] : ['soil_report_summary' => $summary];
    }

    /** @return array<string, mixed> */
    private function crop(FarmCropCycle $cycle, ?int $sowingDay): array
    {
        $farm = $cycle->farm;
        $unit = config("area_units.units.{$cycle->area_unit}");
        $location = collect($farm?->regionContext()['applicable_regions'] ?? [])
            ->reject(fn (array $region): bool => $region['region_type'] === 'country')->pluck('name');
        $harvestMin = $cycle->expected_harvest_date_min;
        $harvestMax = $cycle->expected_harvest_date_max;

        return [
            'name' => $cycle->crop?->translatedName(), 'other_name' => $this->otherName($cycle->crop),
            'image' => $cycle->crop?->image === null ? null : Storage::disk(config('filesystems.crop_images_disk'))->url($cycle->crop->image),
            'variety' => $cycle->cropVariety?->translatedName(), 'season' => $cycle->season?->translatedName(),
            'farm' => $farm?->name, 'state_id' => $farm?->state_id,
            'area_label' => $cycle->cultivated_area === null ? null
                : rtrim(rtrim((string) $cycle->cultivated_area, '0'), '.').' '.($unit === null ? $cycle->area_unit : ($this->locale === 'hi' ? $unit['label_hi'] : $unit['label'])),
            'location' => collect([$farm?->village, ...$location])->filter()->unique()->implode(', ') ?: null,
            'sowing_date' => $cycle->sowing_date?->toDateString(),
            'sowing_date_label' => $cycle->sowing_date === null ? null : $this->date($cycle->sowing_date),
            'expected_harvest_label' => $harvestMin === null ? null : $this->dateRange($harvestMin, $harvestMax ?? $harvestMin),
            'days' => $sowingDay === null ? null : [
                'label' => __($sowingDay < 0 ? 'crop_timeline.crop.days_to_sowing' : 'crop_timeline.crop.days_after_sowing'),
                'value' => match (true) {
                    $sowingDay < 0 => (string) -$sowingDay,
                    $sowingDay === 0 => __('crop_timeline.crop.sowing_day'),
                    default => __('crop_timeline.crop.day_number', ['day' => $sowingDay]),
                },
            ],
        ];
    }

    /** "in about 143 days" before the expected harvest, then whether its window is open or over. */
    private function harvestInLabel(?CarbonInterface $from, ?CarbonInterface $to): ?string
    {
        if ($from === null || $to === null) {
            return null;
        }
        $until = $this->days($this->today, $from);
        if ($until > 0) {
            return trans_choice('crop_timeline.crop.harvest_in', $until);
        }

        return __($this->days($this->today, $to) >= 0 ? 'crop_timeline.crop.harvest_open' : 'crop_timeline.crop.harvest_passed');
    }

    /**
     * The expected variety maturity days saved with the crop (the ones its stored harvest dates came
     * from), e.g. "148–153 days". Null when the variety had no expected maturity values.
     */
    private function durationLabel(FarmCropCycle $cycle): ?string
    {
        $maturity = $cycle->planning_snapshot['maturity'] ?? null;
        $min = $maturity['maturity_days_min'] ?? $maturity['maturity_days_max'] ?? null;
        $max = $maturity['maturity_days_max'] ?? $min;
        if (($maturity['maturity_status'] ?? null) !== 'available' || $min === null) {
            if (! $cycle->cropVariety?->hasExpectedMaturity()) {
                return null;
            }

            $min = $cycle->cropVariety->maturity_days_min ?? $cycle->cropVariety->maturity_days_max;
            $max = $cycle->cropVariety->maturity_days_max ?? $min;
        }

        return (int) $min === (int) $max ? trans_choice('crop_timeline.crop.duration_single', (int) $min)
            : __('crop_timeline.crop.duration_range', ['min' => (int) $min, 'max' => (int) $max]);
    }

    /** "Day 5 after sowing", "Sowing day" or "12 days to sowing". */
    private function sowingDayLabel(int $sowingDay): string
    {
        return match (true) {
            $sowingDay < 0 => trans_choice('crop_timeline.crop.days_until_sowing', -$sowingDay),
            $sowingDay === 0 => __('crop_timeline.crop.sowing_day'),
            default => __('crop_timeline.crop.day_after_sowing', ['day' => $sowingDay]),
        };
    }

    /**
     * A stage window in days after sowing, e.g. "0–7 days after sowing".
     *
     * @param  array<string, mixed>|null  $window
     */
    private function stageDaysLabel(?array $window): ?string
    {
        if (($window['start_day'] ?? null) === null || ($window['end_day'] ?? null) === null) {
            return null;
        }
        [$from, $to] = [(int) $window['start_day'], (int) $window['end_day']];
        if ($from === 0 && $to === 0) {
            return __('crop_timeline.when.sowing_day');
        }

        return $from === $to ? trans_choice('crop_timeline.when.after_single', $from)
            : __('crop_timeline.when.after_range', ['from' => $from, 'to' => $to]);
    }

    /** Shown in place of the current stage when no growth stage window holds today. */
    private function phaseLabel(?int $sowingDay, ?CarbonInterface $harvestEnd): ?string
    {
        if ($sowingDay === null) {
            return null;
        }
        if ($sowingDay < 0) {
            return __('crop_timeline.crop_details.phases.before_sowing');
        }
        if ($harvestEnd !== null && $this->days($this->today, $harvestEnd) < 0) {
            return __('crop_timeline.crop_details.phases.after_harvest');
        }

        return __('crop_timeline.crop_details.phases.between_stages');
    }

    private function dueLateLabel(int $due, int $late): ?string
    {
        return match (true) {
            $due > 0 && $late > 0 => __('crop_timeline.crop_details.due_late', ['due' => $due, 'late' => $late]),
            $due > 0 => __('crop_timeline.crop_details.due_only', ['due' => $due]),
            $late > 0 => __('crop_timeline.crop_details.late_only', ['late' => $late]),
            default => null,
        };
    }

    /** e.g. "Oct – Mar" in the request locale, when the season has its months set. */
    private function seasonMonthsLabel(?Season $season): ?string
    {
        if ($season?->start_month === null || $season->end_month === null) {
            return null;
        }
        $month = fn (int $number): string => CarbonImmutable::create(2000, $number, 1, 0, 0, 0, 'UTC')->locale($this->locale)->translatedFormat('M');

        return $season->start_month === $season->end_month ? $month($season->start_month)
            : $month($season->start_month).' – '.$month($season->end_month);
    }

    /** @param  list<array<string, mixed>>  $sections @return array<string, int|string> */
    private function stats(FarmCropCycle $cycle, Collection $activities, array $sections): array
    {
        $tasks = $activities->filter(fn (FarmCropActivity $activity): bool => $activity->tracksStatus());

        return [
            'growth_stages' => collect($sections)->where('type', 'growth_stage')->whereNotNull('stage')->count(),
            'activities' => $activities->count(),
            'due_now' => $tasks->filter(fn (FarmCropActivity $activity): bool => $activity->timeState($this->today) === 'due')->count(),
            'late' => $tasks->filter(fn (FarmCropActivity $activity): bool => $activity->timeState($this->today) === 'late')->count(),
            'completed' => $tasks->where('status', 'completed')->count(),
            'total_tasks' => $tasks->count(),
            'total_expenses' => (string) BigDecimal::of($cycle->expenses()->sum('amount'))->toScale(2, RoundingMode::HalfUp),
        ];
    }

    private function scheduleLabel(FarmCropCycle $cycle, FarmCropActivity $activity): string
    {
        $type = $activity->template->schedule_type;
        if ($type === 'after_sowing' && $cycle->sowing_date !== null
            && $activity->planned_start_date->equalTo($cycle->sowing_date) && $activity->planned_end_date->equalTo($cycle->sowing_date)) {
            return __('crop_timeline.schedule.sowing_day');
        }

        return __('crop_timeline.schedule.'.($type ?? 'after_sowing'));
    }

    /** e.g. "10–2 days before sowing · 18 – 26 Nov 2026 · 2 days left". */
    private function whenLabel(FarmCropCycle $cycle, FarmCropActivity $activity, string $state): string
    {
        $parts = [$this->offsetLabel($cycle, $activity), $this->dateRange($activity->start_date, $activity->end_date)];
        $start = $activity->start_date->toDateString();
        $end = $activity->end_date->toDateString();
        if ($state === 'due') {
            $left = $this->days($this->today, $end);
            $parts[] = $left === 0 ? __('crop_timeline.when.last_day') : trans_choice('crop_timeline.when.days_left', $left);
        } elseif ($state === 'upcoming') {
            $in = $this->days($this->today, $start);
            if ($in <= 7) {
                $parts[] = $in === 1 ? __('crop_timeline.when.starts_tomorrow') : __('crop_timeline.when.starts_in', ['count' => $in]);
            }
        } elseif ($state === 'late') {
            $parts[] = trans_choice('crop_timeline.when.ended_ago', $this->days($end, $this->today));
        }

        return implode(' · ', $parts);
    }

    private function offsetLabel(FarmCropCycle $cycle, FarmCropActivity $activity): string
    {
        if ($activity->isRescheduled()) {
            return __('crop_timeline.when.rescheduled');
        }
        $type = $activity->template->schedule_type;
        $anchor = $type === 'after_harvesting' && $cycle->expected_harvest_date_min !== null ? $cycle->expected_harvest_date_min : $cycle->sowing_date;
        if ($anchor === null) {
            return __('crop_timeline.schedule.'.$type);
        }
        if ($type === 'before_sowing') {
            [$from, $to] = [$this->days($activity->planned_start_date, $anchor), $this->days($activity->planned_end_date, $anchor)];
            $prefix = 'before';
        } else {
            [$from, $to] = [$this->days($anchor, $activity->planned_start_date), $this->days($anchor, $activity->planned_end_date)];
            $prefix = $type === 'after_harvesting' && $cycle->expected_harvest_date_min !== null ? 'harvest' : 'after';
        }
        if ($from === 0 && $to === 0) {
            return __($prefix === 'harvest' ? 'crop_timeline.when.harvest_day' : 'crop_timeline.when.sowing_day');
        }

        return $from === $to ? trans_choice("crop_timeline.when.{$prefix}_single", $from)
            : __("crop_timeline.when.{$prefix}_range", ['from' => $from, 'to' => $to]);
    }

    /** @return array{key: string, label: string, value: string} */
    private function lastTile(FarmCropActivity $activity, string $state): array
    {
        $end = $activity->end_date->toDateString();

        return match ($state) {
            'done' => ['key' => 'completed_on', 'label' => __('crop_timeline.tiles.completed_on'),
                'value' => $activity->completed_at === null ? '' : $this->date($this->local($activity->completed_at))],
            'due' => ['key' => 'time_left', 'label' => __('crop_timeline.tiles.time_left'),
                'value' => ($left = $this->days($this->today, $end)) === 0 ? __('crop_timeline.tiles.last_day') : trans_choice('crop_timeline.tiles.days', $left)],
            'late' => ['key' => 'window_ended', 'label' => __('crop_timeline.tiles.window_ended'),
                'value' => trans_choice('crop_timeline.tiles.days_ago', $this->days($end, $this->today))],
            'upcoming' => ['key' => 'starts_in', 'label' => __('crop_timeline.tiles.starts_in'),
                'value' => trans_choice('crop_timeline.tiles.days', $this->days($this->today, $activity->start_date->toDateString()))],
            default => ['key' => 'window', 'label' => __('crop_timeline.tiles.window'), 'value' => __('crop_timeline.tiles.ended')],
        };
    }

    private function statusLine(FarmCropActivity $activity): string
    {
        return match ($activity->status) {
            'completed' => __('crop_timeline.status_lines.completed', ['date' => $activity->completed_at === null ? '' : $this->date($this->local($activity->completed_at))]),
            'in_progress' => $activity->started_at === null ? __('crop_timeline.status_lines.in_progress')
                : __('crop_timeline.status_lines.in_progress_since', ['date' => $this->date($this->local($activity->started_at), false)]),
            default => __('crop_timeline.status_lines.pending'),
        };
    }

    private function categoryIcon(CropActivityTemplate $template): string
    {
        return $template->category?->icon ?: 'SproutIcon';
    }

    private function otherName(mixed $model): ?string
    {
        if ($model === null || ! $model->relationLoaded('translations') || $this->otherLocale === $this->locale) {
            return null;
        }
        $name = $model->translations->firstWhere('locale', $this->otherLocale)?->name;

        return $name !== null && $name !== $model->translatedName() ? $name : null;
    }

    /** Signed whole days from $from to $to (date-only). */
    private function days(CarbonInterface|string $from, CarbonInterface|string $to): int
    {
        return (int) round($this->asDate($from)->diffInDays($this->asDate($to), false));
    }

    private function asDate(CarbonInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date instanceof CarbonInterface ? $date->toDateString() : $date, 'UTC');
    }

    /** A stored UTC timestamp as a date in the timeline timezone. */
    private function local(CarbonInterface $moment): CarbonImmutable
    {
        return $this->asDate(CarbonImmutable::instance($moment)->setTimezone(config('crop_timeline.timezone'))->toDateString());
    }

    private function date(CarbonInterface $date, bool $year = true): string
    {
        return $this->asDate($date)->locale($this->locale)->translatedFormat($year ? 'j M Y' : 'j M');
    }

    private function dateRange(CarbonInterface $start, CarbonInterface $end): string
    {
        if ($start->toDateString() === $end->toDateString()) {
            return $this->date($start);
        }

        return ($start->year === $end->year ? $this->date($start, false) : $this->date($start)).' – '.$this->date($end);
    }
}
