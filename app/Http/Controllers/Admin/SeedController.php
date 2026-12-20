<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveSeedMediaRequest;
use App\Http\Requests\Admin\StoreSeedRequest;
use App\Http\Requests\Admin\UpdateSeedRequest;
use App\Http\Requests\Admin\UpdateSeedStatusRequest;
use App\Http\Resources\Admin\SeedResource;
use App\Models\Seed;
use App\Services\SeedManager;
use App\Services\SeedOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use PDOException;

class SeedController extends Controller
{
    public function __construct(private SeedManager $manager) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'keyword' => ['sometimes', 'nullable', 'string', 'max:150'],
            'crop_id' => ['sometimes', 'integer', 'min:1', Rule::exists('crops', 'id')],
            'crop_variety_id' => ['sometimes', 'nullable', 'integer', 'min:1', Rule::exists('crop_varieties', 'id')],
            'material_type' => ['sometimes', Rule::in(SeedOptions::MATERIALS)],
            'is_active' => ['sometimes', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        try {
            $query = Seed::query()->withLocalizedName()->with(['translations' => fn (HasMany $query): HasMany => $query
                ->whereIn('locale', array_unique([app()->getLocale(), config('languages.default')])),
                'crop.translations', 'cropVariety.translations', 'primaryImage']);
            foreach (['crop_id', 'crop_variety_id', 'material_type', 'is_active'] as $field) {
                if (array_key_exists($field, $filters)) {
                    $query->where('seeds.'.$field, $filters[$field]);
                }
            }
            $keyword = trim($filters['keyword'] ?? '');
            if ($keyword !== '') {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword).'%';
                $query->where(function (Builder $query) use ($pattern): void {
                    $query->whereRaw("COALESCE(requested_translation.name, default_translation.name) LIKE ? ESCAPE '!'", [$pattern]);
                    foreach (['brand_name', 'producer_name'] as $field) {
                        $query->orWhereRaw("seeds.$field LIKE ? ESCAPE '!'", [$pattern]);
                    }
                });
            }
            $seeds = $query->orderBy('seeds.sort_order')->orderBy('localized_name')->orderBy('seeds.id')
                ->paginate($request->integer('per_page', 15))->appends(Arr::except($filters, ['page']));
            // One query for the whole page: which rows have a crop (and variety) that farmers can see.
            $published = Seed::query()->withPublishedCrop()->whereKey($seeds->getCollection()->modelKeys())->pluck('id')->all();
            foreach ($seeds as $seed) {
                $seed->setAttribute('crop_published', in_array($seed->id, $published, true));
            }
        } catch (QueryException|PDOException $exception) {
            return $this->databaseFailure($exception, 'Unable to retrieve seeds. Please try again later.');
        }

        return response()->json(['status' => true, 'data' => SeedResource::collection($seeds),
            'pagination' => ['current_page' => $seeds->currentPage(), 'last_page' => $seeds->lastPage(), 'per_page' => $seeds->perPage(),
                'total' => $seeds->total(), 'from' => $seeds->firstItem(), 'to' => $seeds->lastItem(),
                'next_page_url' => $seeds->nextPageUrl(), 'prev_page_url' => $seeds->previousPageUrl()],
            'message' => 'Seeds retrieved successfully.']);
    }

    public function options(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => SeedOptions::options(), 'pagination' => null, 'message' => 'Seed options retrieved successfully.']);
    }

    public function show(Seed $seed): JsonResponse
    {
        $seed->load(['translations', 'images', 'primaryImage', 'crop.translations', 'cropVariety.translations']);

        return response()->json(['status' => true, 'data' => new SeedResource($seed), 'pagination' => null, 'message' => 'Seed retrieved successfully.']);
    }

    public function store(StoreSeedRequest $request): JsonResponse
    {
        $seed = $this->manager->save($request->validated(), files: $request->file('images', []));

        return response()->json(['status' => true, 'data' => new SeedResource($seed), 'pagination' => null, 'message' => 'Seed created successfully.'], 201);
    }

    public function update(UpdateSeedRequest $request, Seed $seed): JsonResponse
    {
        $seed = $this->manager->save($request->validated(), $seed, $request->file('images', []));

        return response()->json(['status' => true, 'data' => new SeedResource($seed), 'pagination' => null, 'message' => 'Seed updated successfully.']);
    }

    public function saveImages(SaveSeedMediaRequest $request, Seed $seed): JsonResponse
    {
        $seed = $this->manager->save($request->validated(), $seed, $request->file('images', []));

        return response()->json(['status' => true, 'data' => new SeedResource($seed), 'pagination' => null, 'message' => 'Seed images saved successfully.']);
    }

    public function updateStatus(UpdateSeedStatusRequest $request, Seed $seed): JsonResponse
    {
        $seed = $this->manager->save($request->validated(), $seed);

        return response()->json(['status' => true, 'data' => new SeedResource($seed), 'pagination' => null, 'message' => 'Seed status updated successfully.']);
    }

    public function destroy(Seed $seed): JsonResponse
    {
        $this->manager->delete($seed);

        return response()->json(['status' => true, 'data' => null, 'pagination' => null, 'message' => 'Seed deleted successfully.']);
    }
}
