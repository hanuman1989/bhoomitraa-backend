<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Resources\Account\CropDetailsSmartActionResource;
use App\Models\FarmCropActivity;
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
}
