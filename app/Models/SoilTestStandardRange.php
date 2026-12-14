<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\SoilTestStandardRangeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One status of a soil test standard: the values from `min_value` to `max_value`, each bound with its operator (null = no limit). */
class SoilTestStandardRange extends Model
{
    /** @use HasFactory<SoilTestStandardRangeFactory> */
    use HasFactory;

    public const MIN_OPERATORS = ['>', '>='];

    public const MAX_OPERATORS = ['<', '<='];

    protected $fillable = ['status_code', 'min_value', 'min_operator', 'max_value', 'max_operator', 'light_override', 'sort_order'];

    protected function casts(): array
    {
        return ['soil_test_standard_id' => 'integer', 'min_value' => 'decimal:4', 'max_value' => 'decimal:4', 'sort_order' => 'integer'];
    }

    public function standard(): BelongsTo
    {
        return $this->belongsTo(SoilTestStandard::class, 'soil_test_standard_id');
    }

    /** The light the farmer sees: the range's override, else its status's light (config/soil_test.php). */
    public function light(): string
    {
        return $this->light_override ?? config('soil_test.statuses.'.$this->status_code.'.light', 'grey');
    }

    /**
     * The range as a report keeps it: exact numbers without trailing zeros ("280", not "280.0000").
     *
     * @return array{status: string, min_value: ?string, min_operator: ?string, max_value: ?string, max_operator: ?string, light: string}
     */
    public function definition(): array
    {
        return [
            'status' => $this->status_code,
            'min_value' => self::number($this->min_value), 'min_operator' => $this->min_operator,
            'max_value' => self::number($this->max_value), 'max_operator' => $this->max_operator,
            'light' => $this->light(),
        ];
    }

    public static function number(int|float|string|null $value): ?string
    {
        return $value === null ? null : (string) BigDecimal::of((string) $value)->strippedOfTrailingZeros();
    }
}
