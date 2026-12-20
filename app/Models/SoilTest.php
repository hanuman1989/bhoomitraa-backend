<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One farmer-reported soil test sample: lab and sample details, report files and its results
 * (`soil_test_results`). It belongs to the farm; `farm_crop_cycle_id` records the crop it was
 * saved on and `area_snapshot` that crop's area. `area_scope` is where the sample came from
 * (`farm`, `crop_area` or `unknown`). Admin review metadata remains separate.
 *
 * `extraction_*` is the report's reading (SoilTestExtractor): `extraction_status` is
 * `not_requested`, `review_required` (candidates wait for the farmer), `failed` or `completed`
 * (the farmer saved the results). `extraction_result` holds the candidates with their
 * `attempt_id` and the `file_id` they were read from.
 */
class SoilTest extends Model
{
    protected $fillable = ['test_date', 'sample_collected_at', 'laboratory_name', 'report_number', 'notes'];

    protected $hidden = ['report_files', 'verification_status', 'reviewed_by', 'reviewed_at', 'review_note',
        'extraction_status', 'extraction_result', 'extraction_model', 'extraction_error', 'extracted_at', 'extraction_attempts'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'test_date' => 'immutable_date:Y-m-d',
            'sample_collected_at' => 'immutable_date:Y-m-d',
            'area_snapshot' => 'array',
            'report_files' => 'array',
            'sample_depth_from_cm' => 'decimal:2',
            'sample_depth_to_cm' => 'decimal:2',
            'reviewed_at' => 'immutable_datetime',
            'extraction_result' => 'array',
            'extracted_at' => 'immutable_datetime',
            'extraction_attempts' => 'integer',
        ];
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function farmCropCycle(): BelongsTo
    {
        return $this->belongsTo(FarmCropCycle::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(SoilTestResult::class);
    }

    /** @return list<array{id: string, storage_key: string, mime_type: ?string, size: ?int, name: string}> */
    public function fileRefs(): array
    {
        return $this->report_files ?? [];
    }

    /** Whether any report still lists this stored file, so it must not be deleted. */
    public static function referencesFile(string $storageKey): bool
    {
        return self::query()->whereNotNull('report_files')->lazyById()
            ->contains(fn (self $test): bool => in_array($storageKey, array_column($test->fileRefs(), 'storage_key'), true));
    }
}
