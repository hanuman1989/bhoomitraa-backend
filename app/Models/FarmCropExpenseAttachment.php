<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FarmCropExpenseAttachment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'farm_crop_expense_id',
        'image',
        'sort_order',
    ];

    public function expense(): BelongsTo
    {
        return $this->belongsTo(FarmCropExpense::class, 'farm_crop_expense_id');
    }
}
