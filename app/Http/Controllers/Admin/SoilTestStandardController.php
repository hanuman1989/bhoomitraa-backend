<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreSoilTestStandardRequest;
use App\Http\Requests\Admin\UpdateSoilTestStandardRequest;
use App\Http\Resources\Admin\SoilTestStandardResource;
use App\Models\FertilizerRecommendationNutrient;
use App\Models\KnowledgeSource;
use App\Models\Region;
use App\Models\SoilTestStandard;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestStandardService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class SoilTestStandardController extends Controller
{
    private const STATUS_FILTERS = ['active' => ['is_active', true], 'inactive' => ['is_active', false],
        'verified' => ['is_verified', true], 'unverified' => ['is_verified', false]];

    public function __construct(private SoilTestStandardService $standards) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'parameter_code' => ['sometimes', 'string', Rule::in(SoilTestParameters::codes())],
            'region_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(array_keys(self::STATUS_FILTERS))],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = SoilTestStandard::query()->with($this->displayRelations());
        if (isset($filters['parameter_code'])) {
            $query->where('parameter_code', $filters['parameter_code']);
        }
        if (isset($filters['region_id'])) {
            $query->whereHas('regions', fn (Builder $regions): Builder => $regions->where('regions.id', $filters['region_id']));
        }
        if (isset($filters['status'])) {
            $query->where(...self::STATUS_FILTERS[$filters['status']]);
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $query->whereRaw("code LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%']);
        }
        $items = $query->orderBy('parameter_code')->orderBy('code')->paginate($request->integer('per_page', 15))->appends(Arr::except($filters, ['page']));
        SoilTestStandard::loadNutrientCodes($items->items());

        return response()->json([
            'status' => true, 'data' => SoilTestStandardResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(),
                'total' => $items->total(), 'from' => $items->firstItem(), 'to' => $items->lastItem(),
                'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('soil_test_standards.listed'),
        ]);
    }

    /** Everything the create and edit form chooses from. */
    public function options(): JsonResponse
    {
        $label = fn (string $group, string $code): array => ['code' => $code, 'label' => __("soil_test.$group.$code")];
        $data = [
            'parameters' => array_map(fn (string $code): array => [
                'code' => $code,
                'label' => __("soil_test.parameters.$code.label"),
                'units' => array_map(fn (string $unit): array => $label('units', $unit), config("soil_test.parameters.$code.units")),
                'bases' => array_map(fn (string $basis): array => $label('basis', $basis), config("soil_test.parameters.$code.standard_bases")),
                'methods' => config("soil_test.parameters.$code.methods"),
                'statuses' => config("soil_test.parameters.$code.statuses"),
                'nutrient_code' => config("soil_test.parameters.$code.nutrient_code"),
            ], SoilTestParameters::codes()),
            'methods' => collect(config('soil_test.methods'))->map(fn (array $method, string $code): array => ['code' => $code, 'label' => $method['label']])->values()->all(),
            'statuses' => collect(config('soil_test.statuses'))->sortBy('order')->map(fn (array $status, string $code): array => ['code' => $code,
                'name' => ['en' => __("soil_test.statuses.$code", [], 'en'), 'hi' => __("soil_test.statuses.$code", [], 'hi')],
                'light' => $status['light'], 'order' => $status['order']])->values()->all(),
            'lights' => config('soil_test.lights'),
            'region_scopes' => SoilTestStandard::REGION_SCOPES,
            'states' => Region::query()->withLocalizedName()->where('region_type', 'state')->where('is_active', true)
                ->orderBy('localized_name')->get()->map(fn (Region $region): array => ['id' => $region->id, 'name' => $region->localized_name])->all(),
            'nutrients' => array_map(fn (string $code): array => ['code' => $code, 'label' => __("fertilizers.nutrient_codes.$code")], FertilizerRecommendationNutrient::doseCodes()),
            'knowledge_sources' => KnowledgeSource::query()->orderBy('title')->get(['id', 'title'])->toArray(),
        ];

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null, 'message' => __('soil_test_standards.options')]);
    }

    public function show(SoilTestStandard $soilTestStandard): JsonResponse
    {
        return $this->respond($soilTestStandard, 'retrieved');
    }

    public function store(StoreSoilTestStandardRequest $request): JsonResponse
    {
        $standard = $this->standards->create($request->validated());

        return $this->respond($standard, 'created', 201, warnings: $this->standards->warnings($standard));
    }

    /** Warns, never blocks, when the change leaves recommendation rows on levels the ranges no longer have. */
    public function update(UpdateSoilTestStandardRequest $request, SoilTestStandard $soilTestStandard): JsonResponse
    {
        $levelUsage = $this->standards->levelUsage($soilTestStandard);
        $standard = $this->standards->update($soilTestStandard, $request->validated());

        return $this->respond($standard, 'updated', warnings: $this->standards->warnings($standard, $levelUsage), withImpact: true);
    }

    public function destroy(SoilTestStandard $soilTestStandard): JsonResponse
    {
        $impact = $this->standards->impact($soilTestStandard);
        $this->standards->delete($soilTestStandard);

        return response()->json(['status' => true, 'data' => ['impact' => $impact], 'pagination' => null, 'message' => __('soil_test_standards.deleted')]);
    }

    /** The fertilizer recommendations that use this standard, for the admin before changing it. */
    public function impact(SoilTestStandard $soilTestStandard): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->standards->impact($soilTestStandard), 'pagination' => null, 'message' => __('soil_test_standards.impact')]);
    }

    public function verify(SoilTestStandard $soilTestStandard): JsonResponse
    {
        return $this->respond($this->standards->verify($soilTestStandard), 'verified');
    }

    public function unverify(SoilTestStandard $soilTestStandard): JsonResponse
    {
        return $this->respond($this->standards->unverify($soilTestStandard), 'unverified', withImpact: true);
    }

    public function activate(SoilTestStandard $soilTestStandard): JsonResponse
    {
        return $this->respond($this->standards->activate($soilTestStandard), 'activated');
    }

    public function deactivate(SoilTestStandard $soilTestStandard): JsonResponse
    {
        return $this->respond($this->standards->deactivate($soilTestStandard), 'deactivated', withImpact: true);
    }

    /** @param list<string>|null $warnings */
    private function respond(SoilTestStandard $standard, string $message, int $httpStatus = 200, ?array $warnings = null, bool $withImpact = false): JsonResponse
    {
        $standard->load($this->displayRelations());
        $resource = new SoilTestStandardResource($standard);
        if ($warnings !== null) {
            $resource->withWarnings($warnings);
        }
        if ($withImpact) {
            $resource->withImpact($this->standards->impact($standard));
        }

        return response()->json(['status' => true, 'data' => $resource, 'pagination' => null, 'message' => __('soil_test_standards.'.$message)], $httpStatus);
    }

    /** @return list<string> */
    private function displayRelations(): array
    {
        return ['ranges', 'regions.translations', 'knowledgeSource:id,title'];
    }
}
