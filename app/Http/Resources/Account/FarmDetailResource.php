<?php

namespace App\Http\Resources\Account;

use App\Helpers\AreaHelper;
use App\Http\Resources\FarmResource;
use App\Models\Farm;
use App\Models\FarmCropCycle;
use App\Services\CropTimeline\FarmCropTimelinePresenter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * One farm for the Farm Details dialog: every FarmResource field unchanged, plus `details` with
 * display-ready labels in the request locale. Areas are shown in the farmer's preferred unit.
 * FarmController::show loads the farm's active crop cycles for it.
 */
class FarmDetailResource extends FarmResource
{
    /** Units that convert exactly between each other; only these get "Also equal to" areas. */
    private const EXACT_UNITS = ['hectare', 'acre', 'sqm'];

    /** Mean Earth radius in metres, the sphere Farm::boundaryMetrics uses for areas. */
    private const EARTH_RADIUS = 6371008.8;

    public function __construct($resource, private readonly ?string $preferredUnit = null)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [...parent::toArray($request), 'details' => [
            'status_label' => __('farms.statuses.'.($this->is_active ? 'active' : 'inactive')),
            'ownership_label' => in_array($this->ownership_type, Farm::OWNERSHIP_TYPES, true)
                ? __("farms.ownership_types.{$this->ownership_type}") : null,
            'area' => $this->areaDetails(),
            'boundary' => $this->boundaryDetails(),
            'crops' => $this->activeCrops(),
            'created_at_label' => $this->date($this->created_at),
            'updated_at_label' => $this->date($this->updated_at),
        ]];
    }

    /** @return array<string, mixed> */
    private function areaDetails(): array
    {
        $unit = AreaHelper::canonicalUnit($this->preferredUnit) ?? AreaHelper::canonicalUnit($this->area_unit) ?? $this->area_unit;
        $recordedSqm = AreaHelper::toSquareMeters($this->area, $this->area_unit);
        $actualSqm = $this->actual_area === null ? null : AreaHelper::toSquareMeters($this->actual_area, $this->actual_area_unit);
        $difference = null;
        $differenceInUnit = null;
        if ($recordedSqm !== null && $actualSqm !== null) {
            $difference = BigDecimal::of($actualSqm)->minus($recordedSqm);
            $differenceInUnit = AreaHelper::fromSquareMeters((string) $difference->abs(), $unit);
        }
        // The map area when there is one, otherwise the record, in the other exact units.
        $base = $actualSqm ?? $recordedSqm;
        $exact = $base !== null && in_array($unit, self::EXACT_UNITS, true)
            && in_array(AreaHelper::canonicalUnit($this->area_unit), self::EXACT_UNITS, true);

        return [
            'recorded' => $this->inUnit($this->area, $this->area_unit, $unit),
            'actual' => $this->actual_area === null ? null : $this->inUnit($this->actual_area, $this->actual_area_unit, $unit),
            'difference' => $differenceInUnit === null ? null : $this->difference($difference, $differenceInUnit, $recordedSqm, $unit),
            'equivalents' => $exact ? array_values(array_map(
                fn (string $other): string => $this->measure(AreaHelper::fromSquareMeters($base, $other), $other)['label'],
                array_diff(self::EXACT_UNITS, [$unit]),
            )) : [],
        ];
    }

    /**
     * An area in the display unit, or as stored when its unit has no conversion.
     *
     * @return array{value: string, unit: string, unit_label: string, label: string}
     */
    private function inUnit(mixed $value, ?string $from, string $to): array
    {
        $converted = AreaHelper::convert($value, $from, $to);

        return $converted === null ? $this->measure((string) $value, (string) $from) : $this->measure($converted, $to);
    }

    /** @return array{value: string, unit: string, unit_label: string, label: string} */
    private function measure(string $value, string $unit, string $sign = ''): array
    {
        $number = $sign.$this->number(BigDecimal::of($value));
        $config = config("area_units.units.{$unit}");
        $label = $config === null ? $unit : (app()->getLocale() === 'hi' ? $config['label_hi'] : $config['label']);

        return ['value' => $number, 'unit' => $unit, 'unit_label' => $label, 'label' => "{$number} {$label}"];
    }

    /** @return array<string, mixed> */
    private function difference(BigDecimal $difference, string $inUnit, string $recordedSqm, string $unit): array
    {
        $percent = $difference->multipliedBy(100)->dividedBy($recordedSqm, 1, RoundingMode::HALF_UP);
        // No sign on a difference too small to show at three decimals.
        $sign = match (true) {
            BigDecimal::of($inUnit)->toScale(3, RoundingMode::HALF_UP)->isZero() => '',
            $difference->isPositive() => '+',
            default => '−',
        };

        return [...$this->measure($inUnit, $unit, $sign),
            'percent' => (string) $percent,
            'percent_label' => __('farms.percent', ['value' => (string) $percent->abs()->stripTrailingZeros()]),
            'matches' => $percent->abs()->isLessThanOrEqualTo((string) config('farms.area_match_tolerance_percent')),
        ];
    }

    /** Three decimals with thousands separators, like the frontend's area format. */
    private function number(BigDecimal $value): string
    {
        [$whole, $fraction] = explode('.', (string) $value->abs()->toScale(3, RoundingMode::HALF_UP));

        return number_format((float) $whole).'.'.$fraction;
    }

    /** @return array{method_label: ?string, corner_count: ?int, perimeter_label: ?string} */
    private function boundaryDetails(): array
    {
        $polygons = $this->has_boundary && is_array($this->boundary_geojson) ? ($this->boundary_geojson['coordinates'] ?? []) : [];
        $corners = 0;
        $metres = 0.0;
        foreach ($polygons as $polygon) {
            $ring = $polygon[0] ?? [];
            $corners += max(0, count($ring) - 1);
            for ($index = 1; $index < count($ring); $index++) {
                $metres += $this->distance($ring[$index - 1], $ring[$index]);
            }
        }

        return [
            'method_label' => in_array($this->boundary_source, Farm::BOUNDARY_SOURCES, true)
                ? __("farms.boundary_methods.{$this->boundary_source}") : null,
            'corner_count' => $polygons === [] ? null : $corners,
            'perimeter_label' => $polygons === [] ? null : ($metres >= 1000
                ? __('farms.kilometres', ['value' => number_format($metres / 1000, 2)])
                : __('farms.metres', ['value' => number_format($metres)])),
        ];
    }

    /**
     * Great-circle distance in metres between two GeoJSON [longitude, latitude] points.
     *
     * @param  array{0: float, 1: float}  $from
     * @param  array{0: float, 1: float}  $to
     */
    private function distance(array $from, array $to): float
    {
        [$fromLng, $fromLat, $toLng, $toLat] = array_map('deg2rad', [$from[0], $from[1], $to[0], $to[1]]);
        $haversine = sin(($toLat - $fromLat) / 2) ** 2 + cos($fromLat) * cos($toLat) * sin(($toLng - $fromLng) / 2) ** 2;

        return 2 * self::EARTH_RADIUS * asin(min(1.0, sqrt($haversine)));
    }

    /**
     * The farm's active crops, latest sowing first. Completed and cancelled crops are not shown.
     *
     * @return list<array<string, mixed>>
     */
    private function activeCrops(): array
    {
        $active = $this->cropCycles->sortBy([['sowing_date', 'desc'], ['id', 'desc']])->values();
        $progress = app(FarmCropTimelinePresenter::class)->cropProgress($active);

        return $active->map(fn (FarmCropCycle $cycle): array => [
            'id' => $cycle->id, 'crop' => $cycle->crop?->translatedName(),
            'variety' => $cycle->cropVariety?->translatedName(), 'season' => $cycle->season?->translatedName(),
            'sowing_date_label' => $this->date($cycle->sowing_date, local: false),
            ...$progress[$cycle->id],
            'has_timeline' => $cycle->timeline_generated_at !== null,
        ])->all();
    }

    /** A date in the request locale; stored timestamps are shown in the farmer's timezone. */
    private function date(?CarbonInterface $date, bool $local = true): ?string
    {
        if ($date === null) {
            return null;
        }
        $date = $local ? $date->toImmutable()->setTimezone(config('crop_timeline.timezone')) : $date->toImmutable();

        return $date->locale(app()->getLocale())->translatedFormat('j M Y');
    }
}
