<?php

namespace App\Http\Resources\Account;

use App\Models\Crop;
use App\Models\SoilTest;
use App\Models\SoilTestResult;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One soil test report as a summary, for the report shown in the dialog and for history items:
 * where it came from, its dates, area, lab, files and primary results, seen from the current crop.
 * Labels are in the request language, with the other language beside the source and area.
 * A history item (`$sharedWith` given, from SoilTestService::sharedWith()) also says whether this
 * crop can delete it, why not, and how many other crops of the farm show it.
 *
 * @property SoilTest $resource
 */
class SoilTestResource extends JsonResource
{
    /** @param  array<int, int>|null  $sharedWith  report id → other crops showing it; null leaves out the delete fields */
    public function __construct(SoilTest $resource, protected SoilAssessmentContext $context, protected ?int $displayedId = null,
        protected ?array $sharedWith = null)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $test = $this->resource;
        $origin = SoilTestService::origin($this->context, $test);
        $match = SoilTestService::areaMatch($this->context, $test);
        $other = SoilAssessmentOptions::otherLocale();
        $results = $this->results();
        $primary = $results->filter(fn (SoilTestResult $result): bool => SoilTestParameters::isPrimary($result->parameter_code));

        return [
            'id' => $test->id,
            'source_key' => $origin,
            'source_label' => __("soil_test.sources.$origin"),
            'other_source_label' => __("soil_test.sources.$origin", [], $other),
            'crop_label' => $this->cropLabel(),
            'test_date' => $test->test_date?->toDateString(),
            'test_date_label' => $test->test_date?->locale(app()->getLocale())->translatedFormat('j M Y'),
            'date_known' => $test->test_date !== null,
            'saved_date_label' => __('soil_test.saved_on', ['date' => CarbonImmutable::instance($test->created_at)
                ->setTimezone(config('crop_timeline.timezone'))->locale(app()->getLocale())->translatedFormat('j M Y')]),
            'area_scope' => $test->area_scope,
            'area_label' => __("soil_test.areas.{$test->area_scope}"),
            'other_area_label' => __("soil_test.areas.{$test->area_scope}", [], $other),
            'laboratory_name' => $test->laboratory_name,
            'applicability' => $match === 'applicable' ? 'applicable' : 'uncertain',
            'applicability_note' => __("soil_test.applicability.$match"),
            'is_shared' => $origin !== 'current_crop',
            'is_displayed' => $test->id === $this->displayedId,
            'files' => array_map(fn (array $ref): array => [
                'id' => $ref['id'],
                'name' => $ref['name'],
                'mime_type' => $ref['mime_type'],
                'size' => $ref['size'],
                'kind' => match (true) {
                    $ref['mime_type'] === 'application/pdf' => 'pdf',
                    str_starts_with((string) $ref['mime_type'], 'image/') => 'image',
                    default => 'other',
                },
            ], $test->fileRefs()),
            'files_count' => count($test->fileRefs()),
            'results_count' => $results->count(),
            'primary_results' => $primary->map(fn (SoilTestResult $result): array => SoilTestParameters::present($result))->values()->all(),
            'has_more_results' => $results->count() > $primary->count(),
            ...($this->sharedWith === null ? [] : $this->deletion()),
        ];
    }

    /**
     * `updated_at` is the version a delete sends back as `expected_updated_at`, as in the full report.
     *
     * @return array{updated_at: string, can_delete: bool, delete_blocker: ?string, delete_blocker_label: ?string, delete_warning: ?string}
     */
    private function deletion(): array
    {
        $blocker = SoilTestService::deleteBlocker($this->context, $this->resource);
        $sharedWith = $blocker === null ? $this->sharedWith[$this->resource->id] ?? 0 : 0;

        return [
            'updated_at' => SoilTestService::version($this->resource),
            'can_delete' => $blocker === null,
            'delete_blocker' => $blocker,
            'delete_blocker_label' => $blocker === null ? null : __("soil_test.delete_blockers.$blocker"),
            'delete_warning' => $sharedWith > 0 ? trans_choice('soil_test.delete_warning', $sharedWith, ['count' => $sharedWith]) : null,
        ];
    }

    /** @return Collection<int, SoilTestResult> the results in registry order */
    protected function results(): Collection
    {
        $order = array_flip(SoilTestParameters::codes());

        return $this->resource->results->sortBy(fn (SoilTestResult $result): int => $order[$result->parameter_code] ?? PHP_INT_MAX)->values();
    }

    /** The crop the report was saved on, also after that crop was deleted (from the area snapshot). */
    private function cropLabel(): ?string
    {
        $cycle = $this->resource->farmCropCycle;
        if ($cycle !== null) {
            return $cycle->crop?->translatedName();
        }
        $cropId = $this->resource->area_snapshot['crop_id'] ?? null;

        return $cropId === null ? null : Crop::query()->with('translations')->find($cropId)?->translatedName();
    }
}
