<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\PreviewFieldLayoutRequest;
use App\Http\Requests\Account\SaveFieldLayoutRequest;
use App\Http\Resources\Account\FarmCropActivityResource;
use App\Services\FieldLayout\FieldLayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Field Layout & Spacing for a Crop Timeline activity: read, preview an estimate, save the plan.
 * Lookups are owner-scoped (404) and need the action on the activity's template (422). Reads and
 * previews work for any crop status; saving needs an active crop (409).
 */
class FieldLayoutSmartActionController extends Controller
{
    public function __construct(private FieldLayoutService $layouts) {}

    public function show(Request $request, string $activity): JsonResponse
    {
        $record = $this->layouts->activity($this->userId($request), $activity);

        return $this->respond($this->layouts->payload($record), 'retrieved');
    }

    public function preview(PreviewFieldLayoutRequest $request, string $activity): JsonResponse
    {
        $record = $this->layouts->activity($this->userId($request), $activity);

        return $this->respond($this->layouts->preview($record, (int) $request->validated('crop_field_layout_id'),
            $request->validated('configuration')), 'previewed');
    }

    /** The activity change for the timeline plus the refreshed dialog payload as `field_layout`. */
    public function update(SaveFieldLayoutRequest $request, string $activity): JsonResponse
    {
        $record = $this->layouts->save($this->userId($request), $activity, $request->validated());

        return $this->respond([...(new FarmCropActivityResource($record))->resolve($request),
            'field_layout' => $this->layouts->payload($record)], 'saved');
    }

    private function respond(array $data, string $message): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $data, 'pagination' => null,
            'message' => __("field_layout.messages.$message")]);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user('user')->id;
    }
}
