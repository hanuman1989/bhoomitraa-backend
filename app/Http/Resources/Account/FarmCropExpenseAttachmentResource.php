<?php

namespace App\Http\Resources\Account;

use App\Models\FarmCropExpenseAttachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FarmCropExpenseAttachmentResource extends JsonResource
{
    /** @mixin FarmCropExpenseAttachment */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'farm_crop_expense_id' => (int) $this->farm_crop_expense_id,
            'image' => route('account.farm-crop-expenses.attachments.show', [
                'expense' => $this->farm_crop_expense_id,
                'attachment' => $this->id,
            ], true),
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
