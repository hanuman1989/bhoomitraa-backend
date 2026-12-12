<?php

namespace App\Http\Resources\Account;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FarmCropLabourResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'farm_crop_cycle_id' => $this->farm_crop_cycle_id,
            'activity_id' => $this->activity_id,
            'labour_contact_id' => $this->labour_contact_id,
            'farm_crop_expense_id' => $this->farm_crop_expense_id,
            'labour_contact' => new LabourContactResource($this->whenLoaded('labourContact')),
            'work_date' => $this->work_date->toDateString(),
            'amount' => $this->expense->amount,
            'payment_date' => $this->expense->expense_date->toDateString(),
            'notes' => $this->notes,
            'expense' => new FarmCropExpenseResource($this->whenLoaded('expense')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
