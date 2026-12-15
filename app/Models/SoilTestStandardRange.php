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

    private const OPERATOR_SYMBOLS = ['>' => '>', '>=' => '≥', '<' => '<', '<=' => '≤'];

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

    /** @return array{en: string, hi: string} the status name (lang soil_test.statuses) */
    public function statusName(): array
    {
        return ['en' => __('soil_test.statuses.'.$this->status_code, [], 'en'), 'hi' => __('soil_test.statuses.'.$this->status_code, [], 'hi')];
    }

    /** "> 0.3 and ≤ 0.6", "> 1.8": the range's bounds with their operators. */
    public function rangeLabel(): string
    {
        $bound = fn (?string $operator, mixed $value): ?string => $value === null ? null : (self::OPERATOR_SYMBOLS[$operator] ?? $operator).' '.self::number($value);
        $min = $bound($this->min_operator, $this->min_value);
        $max = $bound($this->max_operator, $this->max_value);

        return $min !== null && $max !== null ? __('soil_test_standards.range_label', ['min' => $min, 'max' => $max]) : (string) ($min ?? $max);
    }

    /** @return array{status_code: string, name: array{en: string, hi: string}, light: string, range_label: string} */
    public function level(): array
    {
        return ['status_code' => $this->status_code, 'name' => $this->statusName(), 'light' => $this->light(), 'range_label' => $this->rangeLabel()];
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
