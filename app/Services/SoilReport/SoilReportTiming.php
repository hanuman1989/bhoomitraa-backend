<?php

namespace App\Services\SoilReport;

use App\Models\SoilTreatment;

/**
 * When to apply a treatment: its time column ("Before sowing") and a label ("5 days after sowing").
 * Dates are never invented.
 */
class SoilReportTiming
{
    /** Time columns in display order and the treatment timings each one holds. */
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

    /** Columns whose day count is counted back from the event: more days happens earlier. */
    private const COUNTED_BACK = ['before_sowing', 'before_harvest'];

    /**
     * The order things happen in the field: the column; inside it, a day count before one without
     * ("5 days before sowing" before "Before sowing"); then the most days first in a column that
     * counts back to sowing or harvest, the fewest days first otherwise. Stored days are never
     * negative; the timing gives the direction.
     *
     * @param  array{application_timing: ?string, application_days: ?int}  $timing
     * @return array{int, int, int}
     */
    public function order(array $timing): array
    {
        $column = $this->column($timing['application_timing']);
        $days = (int) ($timing['application_days'] ?? 0);

        return [array_search($column, array_keys(self::COLUMNS), true), $days > 0 ? 0 : 1, in_array($column, self::COUNTED_BACK, true) ? -$days : $days];
    }

    /**
     * "5 days after sowing" for a timing with a day count, otherwise the column, e.g. "Before sowing".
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
}
