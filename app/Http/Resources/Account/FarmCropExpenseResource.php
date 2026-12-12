<?php

namespace App\Http\Resources\Account;

use App\Models\FarmCropExpense;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\App;

class FarmCropExpenseResource extends JsonResource
{
    /** @mixin FarmCropExpense */
    public function toArray(Request $request): array
    {
        $category = config('expense_categories.'.$this->expense_category);
        $locale = App::getLocale();
        $label = $category['label'][$locale] ?? $category['label']['en'] ?? $this->expense_category;

        return [
            'id' => (int) $this->id,
            'farm_crop_cycle_id' => (int) $this->farm_crop_cycle_id,
            'activity_id' => $this->activity_id === null ? null : (int) $this->activity_id,
            'expense_category' => $this->expense_category,
            'category' => [
                'key' => $this->expense_category,
                'label' => $label,
                'translations' => $category['label'],
                'icon' => $category['icon'],
                'color' => $category['color'],
                'sort_order' => $category['sort_order'],
            ],
            'amount' => number_format((float) $this->amount, 2, '.', ''),
            'expense_date' => $this->expense_date->toDateString(),
            'notes' => $this->notes,
            'attachments' => FarmCropExpenseAttachmentResource::collection($this->whenLoaded('attachments')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
