<?php

namespace App\Services\CropTimeline;

use App\Models\FarmCropCycle;
use App\Models\FarmCropLayout;
use App\Models\SoilTest;
use App\Models\SowingMethod;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilAssessment\SoilAssessmentService;
use App\Services\SoilTest\SoilTestService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Whether a record-saving smart action is used on a crop cycle, derived from its own data; nothing
 * is stored. An action is used while its data exists, with the date of that data when one is known:
 *
 * - `sowing_planting_method`: the crop has a saved method with a master row (no date is stored).
 * - `field_layout_spacing`: the crop has a plan (the date it was last saved).
 * - `soil_assessment`: the crop has a completed applicable assessment, as the Soil Report uses it
 *   (its assessment date). A draft is not used.
 * - `soil_test`: the crop has a report to show, as the Soil Test dialog opens it, also a farm
 *   report saved on an earlier crop (its test date, else the day it was saved).
 *
 * Any other record-saving action is not built yet and is never used. Dates are calendar dates in
 * the timeline timezone.
 */
class SmartActionUsage
{
    /** @var list<string> the record-saving actions whose data can be looked up */
    public const RESOLVED = ['sowing_planting_method', 'field_layout_spacing', 'soil_assessment', 'soil_test'];

    public function __construct(
        private SoilAssessmentContextResolver $contexts,
        private SoilAssessmentService $assessments,
        private SoilTestService $soilTests,
    ) {}

    /**
     * The used actions among `$actions`, each with the date of its data (null when none is known).
     * Only the listed actions are looked up, with a few queries per crop cycle.
     *
     * @param  iterable<mixed>  $actions
     * @return array<string, CarbonImmutable|null>
     */
    public function forCycle(FarmCropCycle $cycle, iterable $actions): array
    {
        $wanted = array_values(array_intersect(self::RESOLVED, is_array($actions) ? $actions : iterator_to_array($actions, false)));
        $context = null;
        $soilContext = function () use ($cycle, &$context): SoilAssessmentContext {
            return $context ??= $this->contexts->forCycle($cycle);
        };

        $used = [];
        foreach ($wanted as $action) {
            [$isUsed, $date] = match ($action) {
                'sowing_planting_method' => [$cycle->sowing_method !== null && SowingMethod::query()->where('code', $cycle->sowing_method)->exists(), null],
                'field_layout_spacing' => self::moment(FarmCropLayout::query()->where('farm_crop_cycle_id', $cycle->id)->first(['updated_at'])?->updated_at),
                'soil_assessment' => self::moment($this->assessments->latestApplicable($soilContext())?->assessed_at),
                'soil_test' => self::soilTest($this->soilTests->displayed($soilContext())),
            };
            if ($isUsed) {
                $used[$action] = $date;
            }
        }

        return $used;
    }

    /** @return array{0: bool, 1: ?CarbonImmutable} */
    private static function moment(?CarbonInterface $moment): array
    {
        return [$moment !== null, $moment === null ? null : self::localDate($moment)];
    }

    /** @return array{0: bool, 1: ?CarbonImmutable} */
    private static function soilTest(?SoilTest $test): array
    {
        if ($test === null) {
            return [false, null];
        }

        return [true, $test->test_date !== null ? CarbonImmutable::parse($test->test_date->toDateString()) : self::localDate($test->created_at)];
    }

    /** A stored UTC timestamp as its calendar date in the timeline timezone. */
    private static function localDate(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::instance($moment)->setTimezone(config('crop_timeline.timezone'))->toDateString());
    }
}
