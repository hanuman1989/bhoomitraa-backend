<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Throwable;

class FarmCropPhoto extends Model
{
    use HasFactory;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['farm_crop_cycle_id', 'activity_id', 'image', 'photo_date', 'notes'];

    protected function casts(): array
    {
        return ['photo_date' => 'immutable_date:Y-m-d'];
    }

    public function cropCycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(FarmCropActivity::class, 'activity_id');
    }

    public function scopeOwnedBy(Builder $query, int $userId): void
    {
        $query->whereHas('cropCycle', fn (Builder $cycle): Builder => $cycle->ownedBy($userId));
    }

    /** @param list<string> $paths */
    public static function cleanupImages(FilesystemAdapter $disk, array $paths, int $userId): void
    {
        foreach (array_unique($paths) as $path) {
            try {
                if (! $disk->delete($path)) {
                    Log::warning('Farm crop photo cleanup failed.', ['farmer_id' => $userId, 'path' => $path]);
                }
            } catch (Throwable $exception) {
                Log::warning('Farm crop photo cleanup failed.', ['farmer_id' => $userId, 'path' => $path, 'exception_type' => $exception::class]);
            }
        }
    }
}
