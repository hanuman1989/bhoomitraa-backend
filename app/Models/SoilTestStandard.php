<?php

namespace App\Models;

use Database\Factories\SoilTestStandardFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A soil test classification standard: the ranges that turn a lab value of one parameter into a
 * status, for All India (`region_scope = all`) or for the listed states. Its `code` is set once on
 * create and never changes, because reports and fertilizer recommendation rows keep it.
 */
class SoilTestStandard extends Model
{
    /** @use HasFactory<SoilTestStandardFactory> */
    use HasFactory;

    public const REGION_SCOPES = ['all', 'specific'];

    /** @var list<string>|null nutrient codes loaded by loadNutrientCodes() */
    private ?array $loadedNutrientCodes = null;

    protected $fillable = ['parameter_code', 'unit_code', 'reporting_basis', 'test_method', 'region_scope', 'knowledge_source_id', 'review_notes'];

    protected $attributes = ['region_scope' => 'all', 'is_verified' => false, 'is_active' => false];

    protected function casts(): array
    {
        return ['knowledge_source_id' => 'integer', 'is_verified' => 'boolean', 'is_active' => 'boolean'];
    }

    public function ranges(): HasMany
    {
        return $this->hasMany(SoilTestStandardRange::class)->orderBy('sort_order')->orderBy('id');
    }

    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class, 'soil_test_standard_regions');
    }

    public function knowledgeSource(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSource::class);
    }

    /** @return list<string> the fertilizer nutrient codes this standard rates, sorted */
    public function nutrientCodes(): array
    {
        if ($this->loadedNutrientCodes === null) {
            self::loadNutrientCodes([$this]);
        }

        return $this->loadedNutrientCodes;
    }

    /** @param list<string> $codes */
    public function syncNutrientCodes(array $codes): void
    {
        DB::table('soil_test_standard_nutrients')->where('soil_test_standard_id', $this->id)->delete();
        DB::table('soil_test_standard_nutrients')->insert(array_map(fn (string $code): array => ['soil_test_standard_id' => $this->id, 'nutrient_code' => $code], $codes));
        $this->loadedNutrientCodes = null;
    }

    /**
     * Loads the nutrient codes of many standards in one query.
     *
     * @param  iterable<int, self>  $standards
     */
    public static function loadNutrientCodes(iterable $standards): void
    {
        $byId = collect($standards)->keyBy('id');
        $codes = DB::table('soil_test_standard_nutrients')->whereIn('soil_test_standard_id', $byId->keys())
            ->orderBy('nutrient_code')->get()->groupBy('soil_test_standard_id');
        foreach ($byId as $id => $standard) {
            $standard->loadedNutrientCodes = $codes->get($id, collect())->pluck('nutrient_code')->all();
        }
    }

    /** Why the standard cannot classify yet: `not_verified`, `inactive`, or null when it can. */
    public function unavailableReason(): ?string
    {
        return match (true) {
            ! $this->is_verified => 'not_verified',
            ! $this->is_active => 'inactive',
            default => null,
        };
    }

    /**
     * The standard's levels in range order, as the fertilizer recommendation form shows them.
     *
     * @return list<array{status_code: string, name: array{en: string, hi: string}, light: string, range_label: string}>
     */
    public function levels(): array
    {
        return $this->ranges->map(fn (SoilTestStandardRange $range): array => $range->level())->values()->all();
    }

    /** "Nitrogen (N) — 2011 Manual": the parameter with its knowledge source, else with its code. */
    public function label(): string
    {
        return __('fertilizer_recommendations.standard_label', [
            'parameter' => __('soil_test.parameters.'.$this->parameter_code.'.label'),
            'reference' => $this->knowledgeSource?->title ?? $this->code,
        ]);
    }
}
