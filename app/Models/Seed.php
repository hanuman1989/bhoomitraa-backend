<?php

namespace App\Models;

use App\Services\SeedOptions;
use Database\Factories\SeedFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\JoinClause;

class Seed extends Model
{
    /** @use HasFactory<SeedFactory> */
    use HasFactory;

    public const MATERIAL_TYPES = SeedOptions::MATERIALS;

    public const TREATMENT_STATUSES = SeedOptions::TREATMENTS;

    public const UNIT_CODES = SeedOptions::UNITS;

    public const MAX_IMAGES = 8;

    protected $fillable = ['crop_id', 'crop_variety_id', 'producer_name', 'brand_name', 'material_type',
        'treatment_status', 'default_unit_code', 'thousand_unit_weight_g', 'germination_reference_pct', 'sort_order', 'is_active'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $attributes = ['is_active' => false, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['crop_id' => 'integer', 'crop_variety_id' => 'integer', 'is_active' => 'boolean', 'sort_order' => 'integer',
            'thousand_unit_weight_g' => 'decimal:3', 'germination_reference_pct' => 'decimal:2'];
    }

    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class);
    }

    public function cropVariety(): BelongsTo
    {
        return $this->belongsTo(CropVariety::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(SeedTranslation::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(SeedImage::class)->orderBy('sort_order')->orderBy('id');
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(SeedImage::class)->ofMany(['sort_order' => 'min', 'id' => 'min']);
    }

    public function translation(): ?SeedTranslation
    {
        return $this->translations->firstWhere('locale', app()->getLocale())
            ?? $this->translations->firstWhere('locale', config('languages.default'));
    }

    public function scopeWithLocalizedName(Builder $query): void
    {
        $query->leftJoin('seed_translations as requested_translation', function (JoinClause $join): void {
            $join->on('requested_translation.seed_id', '=', 'seeds.id')->where('requested_translation.locale', app()->getLocale());
        })->leftJoin('seed_translations as default_translation', function (JoinClause $join): void {
            $join->on('default_translation.seed_id', '=', 'seeds.id')->where('default_translation.locale', config('languages.default'));
        })->select('seeds.*')->selectRaw('COALESCE(requested_translation.name, default_translation.name) as localized_name');
    }

    /** Active seeds whose crop, crop category and (when set) variety farmers can see. */
    public function scopePublished(Builder $query): void
    {
        $query->where('seeds.is_active', true)->withPublishedCrop();
    }

    /** The crop half of the published rule, so an inactive seed can still report its crop state. */
    public function scopeWithPublishedCrop(Builder $query): void
    {
        $query->whereHas('crop', fn (Builder $crop): Builder => $crop->where('is_active', true)->whereHas('category', fn (Builder $category): Builder => $category->where('is_active', true)))
            ->where(fn (Builder $query): Builder => $query->whereNull('crop_variety_id')->orWhereHas('cropVariety',
                fn (Builder $variety): Builder => $variety->where('is_active', true)->whereColumn('crop_varieties.crop_id', 'seeds.crop_id')));
    }

    /** @return list<string> */
    public function compatibleUnits(): array
    {
        return SeedOptions::units($this->material_type);
    }
}
