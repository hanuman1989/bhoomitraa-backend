<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FertilizerRecommendationRequest;
use App\Http\Resources\Admin\FertilizerRecommendationListResource;
use App\Http\Resources\Admin\FertilizerRecommendationResource;
use App\Models\Crop;
use App\Models\FarmCropCycle;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use App\Models\KnowledgeSource;
use App\Models\Region;
use App\Models\Season;
use App\Services\Fertilizer\FertilizerRecommendationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class FertilizerRecommendationController extends Controller
{
    private const COVERAGE_FILTERS = ['general_only', 'with_levels'];

    public function __construct(private FertilizerRecommendationService $recommendations) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'crop_id' => ['sometimes', 'integer', 'min:1'],
            'is_verified' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'coverage' => ['sometimes', Rule::in(self::COVERAGE_FILTERS)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $soilTests = $this->recommendations->soilTests();
        $query = FertilizerRecommendation::query()->with($this->displayRelations())
            ->where(Arr::only($filters, ['crop_id', 'is_verified', 'is_active']));
        if (isset($filters['coverage'])) {
            $query->whereHas('nutrients', fn (Builder $rows): Builder => $rows->currentLevels($soilTests), $filters['coverage'] === 'with_levels' ? '>=' : '<');
        }
        $items = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate($request->integer('per_page', 15))->appends(Arr::except($filters, ['page']));

        return response()->json([
            'status' => true,
            'data' => $items->getCollection()->map(fn (FertilizerRecommendation $item): FertilizerRecommendationListResource => new FertilizerRecommendationListResource($item, $soilTests)),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(),
                'total' => $items->total(), 'from' => $items->firstItem(), 'to' => $items->lastItem(),
                'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('fertilizer_recommendations.listed'),
        ]);
    }

    /** Everything the create and edit form chooses from, except the varieties of a crop (GET /admin/crop-varieties). */
    public function options(): JsonResponse
    {
        $label = fn (string $group, string $code): array => ['code' => $code, 'label' => __("fertilizer_recommendations.$group.$code")];
        $names = fn (Builder $query): array => $query->setEagerLoads([])->orderBy('localized_name')->orderBy($query->getModel()->getQualifiedKeyName())->get()
            ->map(fn (Crop|Season|Region $record): array => ['id' => $record->id, 'name' => $record->localized_name])->all();
        $soilTests = $this->recommendations->soilTests();
        $data = [
            'crops' => $names(Crop::query()->published()),
            'seasons' => $names(Season::query()->published()),
            'states' => $names(Region::query()->withLocalizedName()->where('region_type', 'state')->where('is_active', true)),
            'irrigation_conditions' => array_map(fn (string $code): array => $label('irrigation_conditions', $code), FarmCropCycle::IRRIGATION_CONDITIONS),
            'knowledge_sources' => KnowledgeSource::query()->orderBy('title')->get(['id', 'title'])->toArray(),
            'units' => array_map(fn (string $code): array => $label('units', $code), config('soil_test.fertilizers.recommendation_units')),
            'area_units' => array_map(fn (string $code): array => $label('area_units', $code), config('soil_test.fertilizers.recommendation_area_units')),
            'nutrients' => array_map(fn (array $nutrient): array => [
                'code' => $nutrient['value'],
                ...Arr::only($nutrient, ['label', 'group', 'group_label']),
                'soil_test' => $soilTests[$nutrient['value']],
            ], FertilizerNutrient::options(FertilizerNutrient::doseCodes())['nutrient_codes']),
        ];

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null, 'message' => __('fertilizer_recommendations.options')]);
    }

    public function show(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        return $this->respond($fertilizerRecommendation, 'retrieved');
    }

    public function store(FertilizerRecommendationRequest $request): JsonResponse
    {
        return $this->respond($this->recommendations->create($request->validated()), 'created', 201);
    }

    public function update(FertilizerRecommendationRequest $request, FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        return $this->respond($this->recommendations->update($fertilizerRecommendation, $request->validated()), 'updated');
    }

    public function destroy(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        $this->recommendations->delete($fertilizerRecommendation);

        return response()->json(['status' => true, 'data' => null, 'pagination' => null, 'message' => __('fertilizer_recommendations.deleted')]);
    }

    public function verify(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        return $this->respond($this->recommendations->verify($fertilizerRecommendation), 'verified');
    }

    public function unverify(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        return $this->respond($this->recommendations->unverify($fertilizerRecommendation), 'unverified');
    }

    public function activate(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        $recommendation = $this->recommendations->activate($fertilizerRecommendation);

        return $this->respond($recommendation, 'activated', warnings: $this->recommendations->overlapWarnings($recommendation));
    }

    public function deactivate(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        return $this->respond($this->recommendations->deactivate($fertilizerRecommendation), 'deactivated');
    }

    public function duplicate(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        return $this->respond($this->recommendations->duplicate($fertilizerRecommendation), 'duplicated', 201);
    }

    /** @param list<string>|null $warnings */
    private function respond(FertilizerRecommendation $recommendation, string $message, int $httpStatus = 200, ?array $warnings = null): JsonResponse
    {
        $recommendation->load([...$this->displayRelations(), 'knowledgeSource:id,title']);
        $resource = new FertilizerRecommendationResource($recommendation, $this->recommendations->soilTests(), $warnings);

        return response()->json(['status' => true, 'data' => $resource, 'pagination' => null, 'message' => __('fertilizer_recommendations.'.$message)], $httpStatus);
    }

    /** @return list<string> */
    private function displayRelations(): array
    {
        return ['crop.translations', 'varieties.translations', 'seasons.translations', 'regions.translations', 'nutrients'];
    }
}
