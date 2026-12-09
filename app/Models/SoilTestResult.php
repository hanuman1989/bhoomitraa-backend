<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One measured parameter of a soil test, as the report states it. `reported_value` is the text
 * written in the report ("7.4", "< 0.1", "Trace"); `numeric_value` and `qualifier` are derived from
 * it by the backend (NULL for a qualitative result, never 0). `unit_code` NULL = unit not known.
 * `entry_source` says where the value came from (`manual`, `ocr_extracted`, `ocr_corrected`,
 * `ai_extracted`, `ai_corrected`, `legacy_unknown`); `confirmed_at` is set when the farmer saves typed values or
 * uses Verify & Save. Values saved earlier without it wait for the farmer's confirmation.
 */
class SoilTestResult extends Model
{
    protected $fillable = ['parameter_code', 'reported_value', 'numeric_value', 'qualifier', 'unit_code', 'reporting_basis', 'test_method',
        'entry_source', 'source_reference', 'confirmed_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['numeric_value' => 'decimal:6', 'source_reference' => 'array', 'confirmed_at' => 'immutable_datetime'];
    }

    public function soilTest(): BelongsTo
    {
        return $this->belongsTo(SoilTest::class);
    }
}
