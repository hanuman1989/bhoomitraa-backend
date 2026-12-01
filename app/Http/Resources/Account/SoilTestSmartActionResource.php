<?php

namespace App\Http\Resources\Account;

use App\Models\FarmCropActivity;
use App\Models\SoilTest;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Soil Test dialog payload: the header context, permissions, the report shown now (or null)
 * with its banner, whether history exists, the parameter registry and the upload limits.
 * The frontend keeps no parameter or unit list of its own.
 *
 * `ocr` says whether uploaded reports are read automatically, and `resumable_report_id` is the
 * report whose reading the dialog resumes when it opens (opening never starts one).
 *
 * @property FarmCropActivity $resource
 */
class SoilTestSmartActionResource extends JsonResource
{
    public function __construct(FarmCropActivity $resource, private SoilAssessmentContext $context, private ?SoilTest $displayed, private bool $hasReports)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $title = $this->resource->template->loadMissing('translations')->translation()?->title;
        $crop = $this->context->cycle?->crop?->translatedName();
        $farm = trim($this->context->farm->name.' '.($this->areaLabel() ?? ''));
        $canWrite = $this->context->canWrite();

        return [
            'activity' => ['id' => $this->resource->id, 'title' => $title],
            // e.g. "For Soil and Field Assessment · Indian Mustard · Aadi Likha 1.81 Kaccha Bigha"
            'subtitle' => implode(' · ', array_filter([$title === null ? null : __('soil_test.subtitle_for', ['activity' => $title]), $crop, $farm])),
            'context' => [
                'activity_title' => $title,
                'crop_label' => $crop,
                'farm_label' => $this->context->farm->name,
                'area_label' => $this->areaLabel(),
            ],
            'permissions' => [
                'can_add_report' => $canWrite,
                'can_edit_results' => $canWrite,
                'read_only_reason' => $canWrite ? null : __('soil_test.read_only'),
            ],
            'has_reports' => $this->hasReports,
            'history_available' => $this->hasReports,
            'displayed_report' => $this->displayed === null ? null
                : (new SoilTestResource($this->displayed, $this->context, $this->displayed->id))->resolve($request),
            'banner' => $this->banner(),
            'parameters' => SoilTestParameters::definitions(),
            'upload_limits' => [
                'mime_types' => config('soil_test.files.mime_types'),
                'extensions' => config('soil_test.files.extensions'),
                'max_files' => (int) config('soil_test.files.max_files'),
                'max_file_kb' => (int) config('soil_test.files.max_kb'),
            ],
            'ocr' => $this->ocr(),
            'resumable_report_id' => SoilTestExtractionService::resumableReportId($this->context),
        ];
    }

    /**
     * Automatic reading of uploaded reports: whether it is on, which uploads it reads, and the notice
     * for the upload screen. The provider is never named.
     *
     * @return array{enabled: bool, max_pages: int, max_images: int, max_file_size_mb: int, supported_mime_types: list<string>, notice: ?string}
     */
    private function ocr(): array
    {
        $enabled = (bool) config('soil_test_extraction.enabled');

        return [
            'enabled' => $enabled,
            'max_pages' => (int) config('soil_test_extraction.limits.max_pages'),
            'max_images' => (int) config('soil_test_extraction.limits.max_images'),
            'max_file_size_mb' => (int) config('soil_test_extraction.limits.max_file_size_mb'),
            'supported_mime_types' => config('soil_test_extraction.supported_mime_types'),
            'notice' => $enabled ? __('soil_test_extraction.notice') : null,
        ];
    }

    /** The crop's area, rounded to two decimals, e.g. "1.81 Kaccha Bigha". */
    private function areaLabel(): ?string
    {
        $cycle = $this->context->cycle;
        if ($cycle?->cultivated_area === null) {
            return null;
        }
        $unit = config("area_units.units.{$cycle->area_unit}");
        $name = $unit === null ? $cycle->area_unit : (app()->getLocale() === 'hi' ? $unit['label_hi'] : $unit['label']);

        return rtrim(rtrim(number_format((float) $cycle->cultivated_area, 2, '.', ''), '0'), '.').' '.$name;
    }

    /**
     * A notice above the shown report: this crop's own report, or the farm's report shared with
     * this crop. It never claims the report suits calculations.
     *
     * @return array{tone: string, text: string, other_text: string}|null
     */
    private function banner(): ?array
    {
        if ($this->displayed === null) {
            return null;
        }
        $key = SoilTestService::origin($this->context, $this->displayed) === 'current_crop' ? 'current_crop' : 'shared';

        return ['tone' => 'success', 'text' => __("soil_test.banners.$key"),
            'other_text' => __("soil_test.banners.$key", [], SoilAssessmentOptions::otherLocale())];
    }
}
