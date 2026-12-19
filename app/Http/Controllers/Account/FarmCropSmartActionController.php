<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Resources\Account\CropDetailsSmartActionResource;
use App\Http\Resources\Account\SoilReportResource;
use App\Models\FarmCropActivity;
use App\Services\SoilReport\SoilReportBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Farmer smart action reads for one crop activity. Lookups are scoped to the signed-in farmer's
 * farms (404 for another farmer), and an action opens only when the activity's template offers it.
 * Actions with several endpoints, such as Soil Assessment, have their own controller.
 */
class FarmCropSmartActionController extends Controller
{
    /** Reads are allowed for any crop status; historical timelines stay viewable. */
    public function cropDetails(Request $request, string $activity): JsonResponse
    {
        $record = FarmCropActivity::offering((int) $request->user('user')->id, $activity, 'crop_details');

        return response()->json(['status' => true, 'data' => (new CropDetailsSmartActionResource($record))->resolve($request),
            'pagination' => null, 'message' => __('crop_timeline.messages.crop_details_retrieved')]);
    }

    /**
     * The crop cycle's Soil Report, built from the current data on every read. Only an activity with
     * the Soil Assessment or Soil Test smart action shows it: 404 otherwise, and for another farmer.
     */
    public function soilReport(Request $request, string $activity): JsonResponse
    {
        $record = FarmCropActivity::query()->ownedBy((int) $request->user('user')->id)->with(['template', 'cycle'])->findOrFail($activity);
        abort_unless(SoilReportBuilder::showsReport($record->template->smart_actions), 404);

        return response()->json(['status' => true, 'data' => (new SoilReportResource($record))->resolve($request),
            'pagination' => null, 'message' => __('soil_report.messages.retrieved')]);
    }
}
