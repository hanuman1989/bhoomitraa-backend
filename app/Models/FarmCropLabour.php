<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FarmCropLabour extends Model
{
    use HasFactory;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['farm_crop_cycle_id', 'activity_id', 'labour_contact_id', 'farm_crop_expense_id', 'work_date', 'notes'];

    public function cropCycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(FarmCropActivity::class, 'activity_id');
    }

    public function labourContact(): BelongsTo
    {
        return $this->belongsTo(LabourContact::class, 'labour_contact_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(FarmCropExpense::class, 'farm_crop_expense_id');
    }

    protected function casts(): array
    {
        return ['work_date' => 'immutable_date:Y-m-d'];
    }

    public function scopeOwnedBy(Builder $query, int $userId): void
    {
        $query->whereHas('cropCycle', fn (Builder $cycle): Builder => $cycle->ownedBy($userId));
    }
}
