<?php

namespace App\Http\Resources\Account;

use App\Models\FarmCropActivity;
use App\Services\CropTimeline\FarmCropTimelinePresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The Crop Details smart action for one activity, display-ready in the request locale. */
class CropDetailsSmartActionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var FarmCropActivity $activity */
        $activity = $this->resource;

        return app(FarmCropTimelinePresenter::class)->cropDetails($activity->cycle, $activity);
    }
}
