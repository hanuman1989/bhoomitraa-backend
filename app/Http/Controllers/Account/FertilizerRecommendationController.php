<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Resources\Account\RegionalRecordResource;
use App\Models\FarmCropCycle;
use App\Models\FertilizerRecommendation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FertilizerRecommendationController extends Controller
{
    public function getList(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort_by' => ['sometimes', Rule::in(['id'])],
            'sort_direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'farm_id' => ['required_without:crop_cycle_id', 'integer', 'min:1'], 'crop_cycle_id' => ['sometimes', 'integer', 'min:1'],
            'region_id' => ['sometimes', 'integer', 'min:1'],

            'crop_id' => ['required_without:crop_cycle_id', 'integer', 'min:1'],
            'crop_variety_id' => ['sometimes', 'nullable', 'integer', 'min:1'], 'season_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'irrigation_condition' => ['sometimes', Rule::in(FertilizerRecommendation::IRRIGATION_CONDITIONS)],
            'soil_condition' => ['prohibited'],
            'application_method' => ['prohibited'],
        ]);
        $context = FarmCropCycle::catalogueContext((int) $request->user('user')->id, isset($filters['farm_id']) ? (int) $filters['farm_id'] : null,
            isset($filters['crop_cycle_id']) ? (int) $filters['crop_cycle_id'] : null, isset($filters['region_id']) ? (int) $filters['region_id'] : null);
        $conditions = [];
        foreach (['crop_id', 'crop_variety_id', 'season_id', 'irrigation_condition'] as $field) {
            $conditions[$field] = $context['cycle'] !== null ? ($context['conditions'][$field] ?? null) : ($filters[$field] ?? $context['conditions'][$field] ?? null);
        }

        $query = FertilizerRecommendation::query()->where('crop_id', $conditions['crop_id'])->where('is_verified', true)->where('is_active', true)
            ->whereHas('crop', fn (Builder $crop): Builder => $crop->published())->whereHas('nutrients')
            ->withExists([
                'nutrients as has_general' => fn (Builder $nutrients): Builder => $nutrients->where('soil_status', 'general'),
                'nutrients as has_soil_test_based' => fn (Builder $nutrients): Builder => $nutrients->where('soil_status', '!=', 'general'),
            ])->with(['nutrients' => fn (HasMany $nutrients): HasMany => $nutrients->where('soil_status', 'general'),
                'varieties', 'seasons', 'regions' => fn (BelongsToMany $regions): BelongsToMany => $regions->withLocalizedName()]);
        foreach ([['variety_scope', 'varieties', 'crop_variety_id', 'crop_varieties'], ['season_scope', 'seasons', 'season_id', 'seasons']] as [$scope, $relation, $field, $table]) {
            $query->where(fn (Builder $query): Builder => $query->where($scope, 'all')->orWhere(fn (Builder $specific): Builder => $specific->where($scope, 'specific')
                ->whereHas($relation, fn (Builder $related): Builder => $related->where($table.'.id', $conditions[$field])->where($table.'.is_active', true))));
        }
        $query->where(fn (Builder $query): Builder => $query->whereNull('irrigation_condition')->orWhere('irrigation_condition', $conditions['irrigation_condition']))
            ->where(fn (Builder $query): Builder => $query->where('region_scope', 'all')->orWhere(fn (Builder $specific): Builder => $specific->where('region_scope', 'specific')
                ->whereHas('regions', fn (Builder $regions): Builder => $regions->whereIn('regions.id', $context['region_context']['region_ids'])->where('regions.is_active', true))));
        $candidates = (clone $query)->without('nutrients')->get();
        $selectedIds = $candidates->reject(fn (FertilizerRecommendation $candidate): bool => $candidates->contains(
            fn (FertilizerRecommendation $other): bool => $other->id !== $candidate->id && $other->isMoreSpecificThan($candidate)
        ))->modelKeys();
        $query->whereKey($selectedIds);
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function (Builder $query) use ($pattern): void {
                $query->whereHas('crop.translations', fn (Builder $names): Builder => $names->whereIn('locale', array_unique([app()->getLocale(), config('languages.default')]))
                    ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
                $query->orWhereHas('nutrients', fn (Builder $nutrients): Builder => $nutrients->where('soil_status', 'general')->whereRaw("nutrient_code LIKE ? ESCAPE '!'", [$pattern]));
            });
        }
        $items = $query->orderBy($filters['sort_by'] ?? 'id', $filters['sort_direction'] ?? 'asc')->orderBy('id')
            ->paginate($request->integer('per_page', 15))->appends($filters);
        $items->each(fn ($item) => $item->setAttribute('matching_region_ids', $context['region_context']['region_ids']));

        return response()->json(['status' => true, 'data' => RegionalRecordResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(),
                'total' => $items->total(), 'from' => $items->firstItem(), 'to' => $items->lastItem(),
                'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => 'Applicable records retrieved successfully.']);
    }
}
