<?php

namespace App\Models;

use Database\Factories\FertilizerRecommendationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** How much of each nutrient to apply to one crop, for the varieties, seasons, states and irrigation it names. */
class FertilizerRecommendation extends Model
{
    /** @use HasFactory<FertilizerRecommendationFactory> */
    use HasFactory;

    public const SCOPES = ['all', 'specific'];

    protected $fillable = ['crop_id', 'variety_scope', 'season_scope', 'region_scope', 'irrigation_condition', 'knowledge_source_id'];

    protected $attributes = ['variety_scope' => 'all', 'season_scope' => 'all', 'is_verified' => false, 'is_active' => false];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['crop_id' => 'integer', 'knowledge_source_id' => 'integer', 'is_verified' => 'boolean', 'is_active' => 'boolean'];
    }

    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class);
    }

    public function varieties(): BelongsToMany
    {
        return $this->belongsToMany(CropVariety::class, 'fertilizer_recommendation_varieties')->orderBy('crop_varieties.id');
    }

    public function seasons(): BelongsToMany
    {
        return $this->belongsToMany(Season::class, 'fertilizer_recommendation_seasons')->orderBy('seasons.id');
    }

    /** States only. */
    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class, 'fertilizer_recommendation_regions')->orderBy('regions.id');
    }

    public function knowledgeSource(): BelongsTo
    {
        return $this->belongsTo(KnowledgeSource::class);
    }

    public function nutrients(): HasMany
    {
        return $this->hasMany(FertilizerRecommendationNutrient::class)->orderBy('id');
    }
}
