<?php

namespace App\Http\Resources\Account;

use App\Models\FarmCropActivity;
use App\Services\SoilReport\SoilReportBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The farmer Soil Report of an activity's crop cycle, built live and display-ready in the request locale. */
class SoilReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var FarmCropActivity $activity */
        $activity = $this->resource;

        return app(SoilReportBuilder::class)->build($activity->cycle);
    }
}
