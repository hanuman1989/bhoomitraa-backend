<?php

namespace App\Services;

use App\Models\Crop;
use App\Models\Season;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Blocks removing a season from a crop while crop-level configuration for that crop still names
 * it explicitly. "All seasons" scopes and farmer crop cycles are not blockers.
 */
class CropSeasonDependencyChecker
{
    /**
     * @param  list<int>  $removedSeasonIds
     * @return array<string, list<string>>
     */
    public function errors(Crop $crop, array $removedSeasonIds): array
    {
        if ($removedSeasonIds === []) {
            return [];
        }

        /** @var array<string, array<int, int>> $countsByLabel */
        $countsByLabel = [
            'crop activity template' => $this->countBySeason(DB::table('crop_activity_template_seasons as pivot')
                ->join('crop_activity_templates as dependent', 'dependent.id', '=', 'pivot.crop_activity_template_id')
                ->where('dependent.crop_id', $crop->id)->where('dependent.season_scope', '<>', 'all'), $removedSeasonIds),
            'growth stage timeline' => $this->countBySeason(DB::table('crop_stage_timeline_seasons as pivot')
                ->join('crop_stage_timelines as dependent', 'dependent.id', '=', 'pivot.crop_stage_timeline_id')
                ->join('crop_stages', 'crop_stages.id', '=', 'dependent.crop_stage_id')
                ->where('crop_stages.crop_id', $crop->id)->where('dependent.season_scope', '<>', 'all'), $removedSeasonIds),
            'yield benchmark' => $this->countBySeason(DB::table('crop_yield_benchmarks as pivot')
                ->where('pivot.crop_id', $crop->id), $removedSeasonIds),
            'fertilizer recommendation' => $this->countBySeason(DB::table('fertilizer_recommendation_seasons as pivot')
                ->join('fertilizer_recommendations as dependent', 'dependent.id', '=', 'pivot.fertilizer_recommendation_id')
                ->where('dependent.crop_id', $crop->id)->where('dependent.season_scope', '<>', 'all'), $removedSeasonIds),
        ];

        $blockedSeasonIds = array_unique(array_merge(...array_map('array_keys', array_values($countsByLabel))));
        if ($blockedSeasonIds === []) {
            return [];
        }
        $seasons = Season::query()->inMasterOrder()->whereIn('seasons.id', $blockedSeasonIds)->get();

        $messages = [];
        foreach ($seasons as $season) {
            $usages = [];
            foreach ($countsByLabel as $label => $counts) {
                $count = $counts[$season->id] ?? 0;
                if ($count > 0) {
                    $usages[] = $count.' '.Str::plural($label, $count);
                }
            }
            $messages[] = 'Cannot remove '.($season->getAttribute('localized_name') ?? $season->slug).': it is used by '
                .Arr::join($usages, ', ', ' and ').' for this crop. Update those first.';
        }

        return ['season_ids' => $messages];
    }

    /**
     * Count dependent rows per removed season in one grouped query. Inactive rows count too.
     *
     * @param  list<int>  $seasonIds
     * @return array<int, int>
     */
    private function countBySeason(Builder $query, array $seasonIds): array
    {
        return $query->whereIn('pivot.season_id', $seasonIds)
            ->groupBy('pivot.season_id')
            ->selectRaw('pivot.season_id as season_id, COUNT(*) as aggregate')
            ->pluck('aggregate', 'season_id')
            ->mapWithKeys(fn (mixed $count, mixed $seasonId): array => [(int) $seasonId => (int) $count])
            ->all();
    }
}
