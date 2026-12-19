<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\CropStageTimelineBuilderResource;
use App\Models\Crop;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;

class CropStageTimelineBuilderController extends Controller
{
    public function show(Crop $crop): JsonResponse
    {
        $locales = array_unique([app()->getLocale(), config('languages.default')]);
        $names = static fn (HasMany $translations): HasMany => $translations->whereIn('locale', $locales);

        $crop->load([
            'translations' => $names,
            'stages' => fn (HasMany $stages): HasMany => $stages->where('is_active', true)->orderBy('sequence')->orderBy('id'),
            'stages.translations' => $names,
            'stages.timelines' => fn (HasMany $timelines): HasMany => $timelines->orderBy('days_after_sowing_min')->latest()->orderByDesc('id'),
            'stages.timelines.varieties:id,is_active',
            'stages.timelines.varieties.translations' => $names,
            'stages.timelines.seasons:id,slug,start_month,end_month,icon,is_active',
            'stages.timelines.seasons.translations' => $names,
            'stages.timelines.regions' => fn (BelongsToMany $regions): BelongsToMany => $regions->orderBy('regions.id'),
            'stages.timelines.regions.translations' => $names,
            'stages.timelines.regions.parent:id,region_type',
            'stages.timelines.regions.parent.translations' => $names,
            'stages.timelines.knowledgeSources:id,title,publisher,source_type,source_url,language,reference_identifier,is_active,verification_status',
            'stages.timelines.knowledgeSources.translations' => fn (HasMany $translations): HasMany => $names($translations)
                ->select(['id', 'knowledge_source_id', 'locale', 'title']),
        ]);

        return response()->json([
            'status' => true,
            'data' => new CropStageTimelineBuilderResource($crop),
            'pagination' => null,
            'message' => 'Stage timeline builder retrieved successfully.',
        ]);
    }
}
