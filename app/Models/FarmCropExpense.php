<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Throwable;

class FarmCropExpense extends Model
{
    protected $fillable = [
        'farm_crop_cycle_id',
        'activity_id',
        'expense_category',
        'amount',
        'expense_date',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expense_date' => 'immutable_date:Y-m-d',
        ];
    }

    public function cropCycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(FarmCropActivity::class, 'activity_id');
    }

    public function labour(): HasOne
    {
        return $this->hasOne(FarmCropLabour::class, 'farm_crop_expense_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(FarmCropExpenseAttachment::class)->orderBy('sort_order')->orderBy('id');
    }

    public function scopeOwnedBy(Builder $query, int $userId): void
    {
        $query->whereHas('cropCycle', fn (Builder $cycle): Builder => $cycle->ownedBy($userId));
    }

    /** @param list<string> $paths */
    public static function cleanupAttachmentPaths(FilesystemAdapter $disk, array $paths, int $userId): void
    {
        foreach (array_unique($paths) as $path) {
            try {
                if (! $disk->delete($path)) {
                    Log::warning('Farm crop expense attachment cleanup failed.', [
                        'farmer_id' => $userId,
                        'path' => $path,
                    ]);
                }
            } catch (Throwable $exception) {
                Log::warning('Farm crop expense attachment cleanup failed.', [
                    'farmer_id' => $userId,
                    'path' => $path,
                    'exception_type' => $exception::class,
                ]);
            }
        }
    }
}
