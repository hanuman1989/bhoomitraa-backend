<?php

namespace App\Services\CropTimeline;

use App\Models\CropActivityTemplate;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Services\FarmerSmartTimelineGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Saves a farmer's crop timeline from the existing template resolver. Idempotent: a cycle that
 * already has a timeline is returned unchanged. Templates without usable timing are skipped, never guessed.
 */
class FarmCropTimelineGenerator
{
    /** Resolver warnings that mean a matching template was left out of the timeline. */
    private const SKIP_CODES = [
        'ACTIVITY_TEMPLATE_INELIGIBLE', 'INVALID_ACTIVITY_DAY_RANGE', 'HARVEST_DATE_NOT_AVAILABLE',
        'UNSUPPORTED_SCHEDULE_TYPE', 'DATE_RANGE_UNSUPPORTED', 'STAGE_WINDOW_NOT_AVAILABLE',
    ];

    public function __construct(private FarmerSmartTimelineGenerator $resolver, private SmartActionUsage $usage) {}

    /** @return array{cycle: FarmCropCycle, created: bool, skipped: int} */
    public function generate(int $userId, int $cycleId): array
    {
        return DB::transaction(function () use ($userId, $cycleId): array {
            $cycle = FarmCropCycle::query()->ownedBy($userId)->with('farm')->lockForUpdate()->findOrFail($cycleId);
            if ($cycle->timeline_generated_at !== null) {
                return ['cycle' => $cycle, 'created' => false, 'skipped' => (int) ($cycle->planning_snapshot['timeline']['skipped'] ?? 0)];
            }
            if ($cycle->status !== 'active' || $cycle->sowing_date === null) {
                throw ValidationException::withMessages(['timeline' => [__('crop_timeline.errors.not_active')]]);
            }
            $district = collect($cycle->farm->regionContext()['applicable_regions'])->firstWhere('region_type', 'district');
            if ($district === null) {
                throw ValidationException::withMessages(['timeline' => [__('crop_timeline.errors.no_district')]]);
            }

            $result = $this->resolver->generate([
                'crop_id' => $cycle->crop_id, 'crop_variety_id' => $cycle->crop_variety_id, 'season_id' => $cycle->season_id,
                'sowing_date' => $cycle->sowing_date->toDateString(), 'district_id' => (int) $district['id'],
                'expected_harvest_date' => $cycle->expected_harvest_date_min?->toDateString(),
            ]);

            foreach ($result['activities'] as $activity) {
                FarmCropActivity::query()->create([
                    'farm_crop_cycle_id' => $cycle->id, 'crop_activity_template_id' => $activity['template_id'],
                    'planned_start_date' => $activity['start_date'], 'planned_end_date' => $activity['end_date'],
                    'start_date' => $activity['start_date'], 'end_date' => $activity['end_date'], 'status' => 'pending',
                ]);
            }
            $skippedIds = collect($result['warnings'])
                ->filter(fn (array $warning): bool => in_array($warning['code'], self::SKIP_CODES, true) && isset($warning['context']->template_id))
                ->map(fn (array $warning): int => (int) $warning['context']->template_id)->unique()->values()->all();

            $snapshot = $cycle->planning_snapshot ?? [];
            // Stage windows are kept as days after sowing so a sowing-date change moves them automatically.
            $snapshot['timeline'] = [
                'stages' => array_map(fn (array $stage): array => [
                    'crop_stage_id' => $stage['crop_stage_id'], 'sequence' => $stage['sequence'],
                    'start_day' => $stage['start_day'], 'end_day' => $stage['end_day'],
                ], $result['growth_stages']),
                'skipped' => count($skippedIds),
            ];
            $cycle->forceFill(['planning_snapshot' => $snapshot, 'timeline_generated_at' => now()])->save();

            if ($skippedIds !== []) {
                Log::info('Crop timeline templates skipped', [
                    'farm_crop_cycle_id' => $cycle->id, 'skipped_template_ids' => $skippedIds,
                ]);
            }

            return ['cycle' => $cycle, 'created' => true, 'skipped' => count($skippedIds)];
        }, attempts: 3);
    }

    /**
     * Moves every timeline date by the sowing-date change. Activities the farmer rescheduled keep
     * their own dates; their planned dates still move so "Back to planned dates" stays correct.
     */
    public function shiftForSowingChange(FarmCropCycle $cycle, int $days): void
    {
        if ($days === 0 || $cycle->timeline_generated_at === null) {
            return;
        }
        foreach ($cycle->activities()->lockForUpdate()->get() as $activity) {
            $rescheduled = $activity->isRescheduled();
            $activity->planned_start_date = $activity->planned_start_date->addDays($days);
            $activity->planned_end_date = $activity->planned_end_date->addDays($days);
            if (! $rescheduled) {
                $activity->start_date = $activity->planned_start_date;
                $activity->end_date = $activity->planned_end_date;
            }
            $activity->save();
        }
    }

    /**
     * Moves the activities generated from a template to its new timing after an admin changed it
     * (offsets, schedule type or basis, or stage). Runs inside the template save's transaction.
     * Planned and current dates both follow, with the generator's own calculation, but only for an
     * activity nobody has touched: its crop is active, it is pending and never started, it was not
     * rescheduled (current dates equal planned dates), it has no notes, expenses, labour or photos,
     * and none of its smart actions is used. Every other activity keeps its dates. An activity
     * rescheduled and later put back on exactly its planned dates counts as untouched.
     * The section follows the template's stage on its own (FarmCropTimelinePresenter).
     *
     * @return int the number of activities moved
     */
    public function followTemplateSchedule(CropActivityTemplate $template): int
    {
        $moved = 0;
        FarmCropActivity::query()->where('crop_activity_template_id', $template->id)
            ->where('status', 'pending')->whereNull('started_at')
            ->whereColumn('start_date', 'planned_start_date')->whereColumn('end_date', 'planned_end_date')
            ->whereHas('cycle', fn (Builder $cycle): Builder => $cycle->where('status', 'active')->whereNotNull('sowing_date')->whereNotNull('timeline_generated_at'))
            ->whereDoesntHave('notes')->whereDoesntHave('expenses')->whereDoesntHave('labours')->whereDoesntHave('photos')
            ->with('cycle')->lockForUpdate()
            ->chunkById(200, function (Collection $activities) use ($template, &$moved): void {
                foreach ($activities as $activity) {
                    $dates = $this->templateDates($template, $activity->cycle);
                    if ($dates === null || ($template->smart_actions ?? []) !== [] && $this->usage->forCycle($activity->cycle, $template->smart_actions) !== []) {
                        continue;
                    }
                    $activity->forceFill(['planned_start_date' => $dates['start_date'], 'planned_end_date' => $dates['end_date'],
                        'start_date' => $dates['start_date'], 'end_date' => $dates['end_date']]);
                    if ($activity->isDirty()) {
                        $activity->save();
                        $moved++;
                    }
                }
            });

        return $moved;
    }

    /**
     * A template's dates on one crop: its sowing date, expected harvest date and the stage windows
     * saved with its timeline. Null when they cannot be computed; the activity then keeps its dates.
     *
     * @return array{start_date: string, end_date: string}|null
     */
    private function templateDates(CropActivityTemplate $template, FarmCropCycle $cycle): ?array
    {
        $day = fn (?CarbonImmutable $date): ?CarbonImmutable => $date === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $date->toDateString(), 'UTC');
        $windows = collect($cycle->planning_snapshot['timeline']['stages'] ?? [])->keyBy('crop_stage_id');

        return $this->resolver->dates($template, $day($cycle->sowing_date), $day($cycle->expected_harvest_date_min), $windows);
    }
}
