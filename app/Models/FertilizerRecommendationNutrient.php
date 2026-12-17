<?php

namespace App\Models;

use Database\Factories\FertilizerRecommendationNutrientFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One quantity of a recommended nutrient: General, or for one level (`soil_status`) of the
 * nutrient's soil test standard.
 */
class FertilizerRecommendationNutrient extends Model
{
    /** @use HasFactory<FertilizerRecommendationNutrientFactory> */
    use HasFactory;

    public const GENERAL = 'general';

    protected $fillable = ['nutrient_code', 'soil_status', 'soil_test_standard_code', 'recommended_quantity', 'unit_code', 'area_unit_code'];

    protected $attributes = ['soil_status' => self::GENERAL];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['fertilizer_recommendation_id' => 'integer', 'recommended_quantity' => 'decimal:4'];
    }

    public function fertilizerRecommendation(): BelongsTo
    {
        return $this->belongsTo(FertilizerRecommendation::class);
    }

    /**
     * Whether a level row no longer fits the nutrient's current standard: another standard, or a removed level.
     *
     * @param  array<string, mixed>  $soilTest  the nutrient's entry of FertilizerRecommendationService::soilTests()
     */
    public function isStale(array $soilTest): bool
    {
        return $this->soil_status !== self::GENERAL
            && ($this->soil_test_standard_code !== ($soilTest['standard']['code'] ?? null)
                || ! in_array($this->soil_status, array_column($soilTest['levels'], 'status_code'), true));
    }

    /**
     * Only the level rows that are not stale: the query form of isStale().
     *
     * @param  array<string, array<string, mixed>>  $soilTests
     */
    public function scopeCurrentLevels(Builder $query, array $soilTests): void
    {
        $query->where(function (Builder $rows) use ($soilTests): void {
            $rows->whereRaw('0 = 1');
            foreach (array_filter($soilTests, fn (array $soilTest): bool => $soilTest['available']) as $code => $soilTest) {
                $rows->orWhere(fn (Builder $row): Builder => $row->where('nutrient_code', $code)
                    ->where('soil_test_standard_code', $soilTest['standard']['code'])
                    ->whereIn('soil_status', array_column($soilTest['levels'], 'status_code')));
            }
        });
    }
}
