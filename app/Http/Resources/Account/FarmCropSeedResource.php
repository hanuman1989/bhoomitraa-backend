<?php

namespace App\Http\Resources\Account;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FarmCropSeedResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->seed?->id, 'name' => $this->seed?->translation()?->name,
            'source' => $this->seed_source,
            'source_label' => $this->seed_source === null ? null : __('seeds.sources.'.$this->seed_source),
            'quantity' => $this->seed_quantity, 'quantity_unit' => $this->seed_quantity_unit,
            'quantity_unit_label' => $this->seed_quantity_unit === null ? null : __('seeds.units.'.$this->seed_quantity_unit),
            'notes' => $this->seed_notes];
    }
}
