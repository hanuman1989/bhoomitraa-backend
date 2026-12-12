<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * A farmer's dated copy of one crop activity template. Status is stored; the time state
 * (upcoming, due, late, done, passed) is derived from the dates and status and never stored.
 */
class FarmCropActivity extends Model
{
    public const STATUSES = ['pending', 'in_progress', 'completed'];

    protected $fillable = [
        'farm_crop_cycle_id', 'crop_activity_template_id', 'planned_start_date', 'planned_end_date',
        'start_date', 'end_date', 'status', 'started_at', 'completed_at',
    ];

    protected $attributes = ['status' => 'pending'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['farm_crop_cycle_id' => 'integer', 'crop_activity_template_id' => 'integer',
            'planned_start_date' => 'immutable_date:Y-m-d', 'planned_end_date' => 'immutable_date:Y-m-d',
            'start_date' => 'immutable_date:Y-m-d', 'end_date' => 'immutable_date:Y-m-d',
            'started_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime'];
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class, 'farm_crop_cycle_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(CropActivityTemplate::class, 'crop_activity_template_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(FarmCropActivityNote::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(FarmCropPhoto::class, 'activity_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(FarmCropExpense::class, 'activity_id');
    }

    public function labours(): HasMany
    {
        return $this->hasMany(FarmCropLabour::class, 'activity_id');
    }

    public function smartActionUses(): HasMany
    {
        return $this->hasMany(FarmCropActivitySmartAction::class);
    }

    public function scopeOwnedBy(Builder $query, int $userId): void
    {
        $query->whereHas('cycle', fn (Builder $cycle): Builder => $cycle->ownedBy($userId));
    }

    /**
     * The signed-in farmer's activity whose template offers the smart action, with its template and
     * cycle. Another farmer's activity is 404; a template without the action is 422 on `action`.
     */
    public static function offering(int $userId, string $id, string $action, bool $lock = false): self
    {
        $record = self::query()->ownedBy($userId)->with(['template', 'cycle'])
            ->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->findOrFail($id);
        if (! in_array($action, $record->template->smart_actions ?? [], true)) {
            throw ValidationException::withMessages(['action' => [__('crop_timeline.errors.smart_action_unavailable')]]);
        }

        return $record;
    }

    /**
     * A smart action saved a record: a required action is marked used. Call inside the saving
     * transaction; information-only actions are never recorded.
     */
    public function recordSmartActionUse(string $action): void
    {
        if (config("crop_timeline.smart_actions.$action.required") === true) {
            $this->smartActionUses()->updateOrCreate(['action' => $action], ['used_at' => now()]);
        }
    }

    /** Information activities have no status: they are never late and never counted as tasks. */
    public function tracksStatus(): bool
    {
        return (bool) $this->template->allow_status_update;
    }

    public function isRescheduled(): bool
    {
        return ! $this->start_date->equalTo($this->planned_start_date) || ! $this->end_date->equalTo($this->planned_end_date);
    }

    /** @param  string  $today  Y-m-d in the timeline timezone */
    public function timeState(string $today): string
    {
        $start = $this->start_date->toDateString();
        $end = $this->end_date->toDateString();
        if (! $this->tracksStatus()) {
            return $today < $start ? 'upcoming' : ($today > $end ? 'passed' : 'due');
        }
        if ($this->status === 'completed') {
            return 'done';
        }

        return $today > $end ? 'late' : ($today >= $start ? 'due' : 'upcoming');
    }

    /** The first record of any kind starts a pending activity. Deleting records never reverts it. */
    public function markRecordAdded(): void
    {
        if ($this->tracksStatus() && $this->status === 'pending') {
            $this->forceFill(['status' => 'in_progress', 'started_at' => now()])->save();
        }
    }
}
