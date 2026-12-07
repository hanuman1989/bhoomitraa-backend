<?php

namespace App\Services\SoilReport;

use App\Models\FarmCropCycle;
use App\Models\SoilTreatment;
use Carbon\CarbonImmutable;

/**
 * When to apply a treatment: its column in the report's plan, a label ("5 days after sowing") and,
 * only when the crop has a real anchor, a date. Dates are never invented.
 */
class SoilReportTiming
{
    /** Plan columns in display order and the treatment timings each one holds. */
    public const COLUMNS = [
        'now' => ['immediate'],
        'before_sowing' => ['before_sowing', 'pre_sowing'],
        'at_sowing' => ['at_sowing'],
        'after_sowing' => ['after_sowing'],
        'during_crop' => ['during_crop'],
        'before_harvest' => ['before_harvest'],
        'at_harvest' => ['at_harvest'],
        'after_harvest' => ['after_harvest', 'post_harvest'],
        'between_seasons' => ['between_seasons', 'between_crops'],
        'when_needed' => ['condition_based'],
    ];

    public function column(?string $timing): string
    {
        foreach (self::COLUMNS as $column => $timings) {
            if (in_array($timing, $timings, true)) {
                return $column;
            }
        }

        return 'when_needed';
    }

    /**
     * "5 days after sowing" for a timing with a day count, otherwise the plan column, e.g. "Before sowing".
     *
     * @param  array{application_timing: ?string, application_days: ?int}  $timing
     * @return array<string, string>
     */
    public function label(array $timing): array
    {
        $days = (int) ($timing['application_days'] ?? 0);
        if ($days > 0 && in_array($timing['application_timing'], SoilTreatment::RELATIVE_TIMINGS, true)) {
            return SoilReportText::lang("soil_report.relative.{$timing['application_timing']}", ['days' => $days], $days);
        }

        return SoilReportText::lang('soil_report.plan.'.$this->column($timing['application_timing']));
    }

    /**
     * A date from the crop's own anchor: its sowing date for sowing timings (marked as planned while
     * still ahead), or its expected harvest range for harvest timings. Null without an anchor and for
     * timings that are not tied to sowing or harvest.
     *
     * @param  array{application_timing: ?string, application_days: ?int}  $timing
     * @return array<string, string>|null
     */
    public function dateLabel(array $timing, ?FarmCropCycle $cycle): ?array
    {
        if ($cycle === null) {
            return null;
        }
        $days = (int) ($timing['application_days'] ?? 0);

        return match ($timing['application_timing']) {
            'before_sowing' => $days > 0 ? $this->sowing($cycle, -$days) : null,
            'at_sowing' => $this->sowing($cycle, 0),
            'after_sowing' => $days > 0 ? $this->sowing($cycle, $days) : null,
            'before_harvest' => $days > 0 ? $this->harvest($cycle, -$days) : null,
            'at_harvest' => $this->harvest($cycle, 0),
            'after_harvest' => $days > 0 ? $this->harvest($cycle, $days) : null,
            default => null,
        };
    }

    /** @return array<string, string>|null */
    private function sowing(FarmCropCycle $cycle, int $offset): ?array
    {
        if ($cycle->sowing_date === null) {
            return null;
        }
        $today = CarbonImmutable::now(config('crop_timeline.timezone'))->toDateString();
        $planned = $cycle->sowing_date->toDateString() > $today;
        $date = $cycle->sowing_date->addDays($offset);

        return SoilReportText::lang($planned ? 'soil_report.dates.around_planned' : 'soil_report.dates.around',
            fn (string $locale): array => ['date' => $date->locale($locale)->translatedFormat('j M Y')]);
    }

    /** The expected harvest range, moved by the offset; a single date only when the crop records one. */
    private function harvest(FarmCropCycle $cycle, int $offset): ?array
    {
        if ($cycle->expected_harvest_date_min === null || $cycle->expected_harvest_date_max === null) {
            return null;
        }
        $from = $cycle->expected_harvest_date_min->addDays($offset);
        $to = $cycle->expected_harvest_date_max->addDays($offset);
        if ($from->isSameDay($to)) {
            return SoilReportText::lang('soil_report.dates.around', fn (string $locale): array => ['date' => $to->locale($locale)->translatedFormat('j M Y')]);
        }
        $fromFormat = match (true) {
            $from->isSameMonth($to) => 'j',
            $from->isSameYear($to) => 'j M',
            default => 'j M Y',
        };

        return SoilReportText::lang('soil_report.dates.between', fn (string $locale): array => [
            'from' => $from->locale($locale)->translatedFormat($fromFormat), 'to' => $to->locale($locale)->translatedFormat('j M Y')]);
    }
}
