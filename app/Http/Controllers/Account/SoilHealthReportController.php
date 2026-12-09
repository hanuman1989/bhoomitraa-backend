<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\RegenerateSoilReportRequest;
use App\Http\Resources\Account\SoilReportResource;
use App\Models\FarmCropCycle;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilReport\SoilReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Soil Health Report of a crop or a whole farm: one complete report with or without a soil
 * test. Reading never writes; "Update report" stores a new version only for a report with its own
 * assessment (SoilReportService). Another farmer's crop or farm, and a draft crop, are 404.
 */
class SoilHealthReportController extends Controller
{
    public function __construct(private SoilAssessmentContextResolver $contexts, private SoilReportService $reports) {}

    public function showForCrop(Request $request, string $id): JsonResponse
    {
        return $this->show($request, $this->cropContext($request, $id));
    }

    public function updateForCrop(RegenerateSoilReportRequest $request, string $id): JsonResponse
    {
        return $this->update($request, $this->cropContext($request, $id));
    }

    public function showForFarm(Request $request, string $farm): JsonResponse
    {
        return $this->show($request, $this->contexts->forFarm($this->userId($request), $farm));
    }

    public function updateForFarm(RegenerateSoilReportRequest $request, string $farm): JsonResponse
    {
        return $this->update($request, $this->contexts->forFarm($this->userId($request), $farm));
    }

    private function show(Request $request, SoilAssessmentContext $context): JsonResponse
    {
        return response()->json(['status' => true, 'data' => (new SoilReportResource($this->reports->forContext($context), $context))->resolve($request),
            'pagination' => null, 'message' => __('soil_report.messages.retrieved')]);
    }

    /**
     * 201 with a new stored version; 200 when nothing changed. A report built on read is never
     * stored or revised: it is returned as built now, with a message that says so.
     */
    private function update(Request $request, SoilAssessmentContext $context): JsonResponse
    {
        ['report' => $report, 'changed' => $changed] = $this->reports->updateForContext($context);
        $message = match (true) {
            ! $report->exists => 'soil_report.regenerate.live',
            ! $changed => 'soil_report.regenerate.unchanged',
            $report->revision === 1 => 'soil_report.messages.generated',
            default => 'soil_report.regenerate.updated',
        };

        return response()->json(['status' => true, 'data' => (new SoilReportResource($report, $context))->resolve($request),
            'pagination' => null, 'message' => __($message)], $changed ? 201 : 200);
    }

    private function cropContext(Request $request, string $id): SoilAssessmentContext
    {
        $cycle = FarmCropCycle::query()->ownedBy($this->userId($request))->where('status', '!=', 'draft')->findOrFail($id);

        return $this->contexts->forCycle($cycle);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user('user')->id;
    }
}
