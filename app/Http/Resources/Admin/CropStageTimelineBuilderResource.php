<?php

namespace App\Http\Resources\Admin;

use App\Models\CropStage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CropStageTimelineBuilderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'crop' => [
                'id' => $this->id,
                'name' => $this->resource->translatedName(),
                'is_active' => $this->is_active,
            ],
            'growth_stages' => $this->stages->map(fn (CropStage $stage): array => [
                'id' => $stage->id,
                'crop_id' => $stage->crop_id,
                'code' => $stage->code,
                'name' => $stage->translatedName(),
                'sequence' => $stage->sequence,
                'is_active' => $stage->is_active,
                'timelines' => CropStageTimelineResource::collection($stage->timelines),
            ])->all(),
        ];
    }
}
