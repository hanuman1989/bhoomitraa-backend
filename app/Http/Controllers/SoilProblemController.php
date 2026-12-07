<?php

namespace App\Http\Controllers;

use App\Http\Resources\FertilizerResource;
use App\Http\Resources\SoilProblemResource;
use App\Models\Fertilizer;
use App\Models\SoilProblem;
use App\Services\SoilReport\SoilReportText;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;

class SoilProblemController extends Controller
{
    public function fertilizers(): JsonResponse
    {
        $fertilizers = Fertilizer::query()->withLocalizedName()
            ->where('fertilizers.is_active', true)->where('fertilizers.verification_status', 'verified')
            ->with([
                'translations' => fn (HasMany $translations): HasMany => $translations->whereIn('locale', SoilReportText::locales()),
                'nutrients',
                'images',
                'soilTreatments' => fn (BelongsToMany $treatments): BelongsToMany => $treatments->orderBy('soil_treatments.id'),
                'soilTreatments.translations' => fn (HasMany $translations): HasMany => $translations
                    ->whereIn('locale', SoilReportText::locales())->select(['id', 'soil_treatment_id', 'locale', 'name']),
            ])
            ->orderBy('localized_name')->orderBy('fertilizers.id')->get();

        return response()->json(FertilizerResource::collection($fertilizers));

        return response()->json(
            FertilizerResource::collection($fertilizers),
            200,
            ['Content-Disposition' => 'attachment; filename="fertilizers.json"'],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    public function index(): JsonResponse
    {
        $problems = SoilProblem::query()->select(['soil_problems.id', 'soil_problems.slug', 'soil_problems.problem_type'])
            ->leftJoin('soil_problem_translations as requested_translation', fn (JoinClause $join): JoinClause => $join
                ->on('requested_translation.soil_problem_id', '=', 'soil_problems.id')->where('requested_translation.locale', app()->getLocale()))
            ->leftJoin('soil_problem_translations as default_translation', fn (JoinClause $join): JoinClause => $join
                ->on('default_translation.soil_problem_id', '=', 'soil_problems.id')->where('default_translation.locale', config('languages.default')))
            ->where('soil_problems.is_active', true)->where('soil_problems.verification_status', 'verified')
            ->with([
                'translations' => fn (HasMany $translations): HasMany => $translations->whereIn('locale', SoilReportText::locales())
                    ->select(['id', 'soil_problem_id', 'locale', 'name']),
                'problemTreatments' => fn (HasMany $links): HasMany => $links
                    ->select(['id', 'soil_problem_id', 'soil_treatment_id', 'recommendation_type', 'sort_order'])
                    ->whereHas('soilTreatment')
                    ->orderBy('sort_order')->orderBy('id'),
                'problemTreatments.soilTreatment' => fn (BelongsTo $treatments): BelongsTo => $treatments->select(['id', 'slug', 'requires_soil_test']),
                'problemTreatments.soilTreatment.translations' => fn (HasMany $translations): HasMany => $translations
                    ->whereIn('locale', SoilReportText::locales())->select(['id', 'soil_treatment_id', 'locale', 'name']),
                'problemTreatments.soilTreatment.fertilizers' => fn (BelongsToMany $fertilizers): BelongsToMany => $fertilizers
                    ->select(['fertilizers.id', 'fertilizers.slug', 'fertilizers.fertilizer_type', 'fertilizers.grade'])->orderBy('fertilizers.id'),
                'problemTreatments.soilTreatment.fertilizers.translations' => fn (HasMany $translations): HasMany => $translations
                    ->whereIn('locale', SoilReportText::locales())->select(['id', 'fertilizer_id', 'locale', 'name']),
            ])
            ->orderByRaw('COALESCE(requested_translation.name, default_translation.name)')->orderBy('soil_problems.id')->get();

        return response()->json(SoilProblemResource::collection($problems));

        return response()->json(
            SoilProblemResource::collection($problems),
            200,
            ['Content-Disposition' => 'attachment; filename="soil-problems.json"'],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
