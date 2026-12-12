<?php

namespace App\Http\Resources\Account;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FarmCropPhotoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'farm_crop_cycle_id' => $this->farm_crop_cycle_id, 'activity_id' => $this->activity_id,
            'image' => route('account.farm-crop-photos.image', ['photo' => $this->id]),
            'photo_date' => $this->photo_date->toDateString(), 'notes' => $this->notes,
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
