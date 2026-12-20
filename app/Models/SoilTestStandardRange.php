<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\SoilTestStandardRangeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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

    /** The light the farmer sees: the range's override, else its status's light (config/soil_test.php). */
    public function light(): string
    {
        return $this->light_override ?? config('soil_test.statuses.'.$this->status_code.'.light', 'grey');
    }

    /** @return array{en: string, hi: string} the status name (lang soil_test.statuses) */
    public function statusName(): array
    {
        return ['en' => __('soil_test.statuses.'.$this->status_code, [], 'en'), 'hi' => __('soil_test.statuses.'.$this->status_code, [], 'hi')];
    }

    /**
     * The range's exact values: numbers without trailing zeros ("280", not "280.0000").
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

    /** "< 280", "280–560" or "> 560". A minimum of 0 is left out, because values are never negative. */
    public function label(): string
    {
        $min = self::number($this->min_value);
        $max = self::number($this->max_value);
        if ($max === null) {
            return ($this->min_operator === '>' ? '> ' : '≥ ').$min;
        }
        if ($min === null || $min === '0') {
            return ($this->max_operator === '<' ? '< ' : '≤ ').$max;
        }

        return $min.'–'.$max;
    }

    public static function number(int|float|string|null $value): ?string
    {
        return $value === null ? null : (string) BigDecimal::of((string) $value)->strippedOfTrailingZeros();
    }
}
