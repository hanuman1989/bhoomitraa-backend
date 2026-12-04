<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveSoilAssessmentTypeImageRequest;
use App\Http\Requests\Admin\StoreSoilAssessmentTypeRequest;
use App\Http\Requests\Admin\UpdateSoilAssessmentTypeRequest;
use App\Http\Resources\SoilAssessmentTypeResource;
use App\Models\SoilAssessmentType;
use App\Services\SoilAssessment\SoilAssessmentTypeManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SoilAssessmentTypeController extends Controller
{
    public function __construct(private SoilAssessmentTypeManager $options) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'keyword' => ['sometimes', 'nullable', 'string', 'max:150'],
            'assessment_type' => ['sometimes', 'string', Rule::in(SoilAssessmentType::CATEGORIES)],
            'status' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = SoilAssessmentType::query()->with('translations');
        foreach (['assessment_type', 'status'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }
        $keyword = trim($filters['keyword'] ?? '');
        if ($keyword !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword).'%';
            $query->where(fn (Builder $query): Builder => $query->whereRaw("slug LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('translations', fn (Builder $translations): Builder => $translations
                    ->whereIn('locale', array_keys(config('languages.supported')))
                    ->whereRaw("title LIKE ? ESCAPE '!'", [$pattern])));
        }
        $items = $query->ordered()->paginate($filters['per_page'] ?? 15)->appends($filters);

        return response()->json([
            'status' => true, 'data' => SoilAssessmentTypeResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(), 'total' => $items->total(), 'from' => $items->firstItem(),
                'to' => $items->lastItem(), 'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => 'Soil assessment options retrieved successfully.',
        ]);
    }

    public function store(StoreSoilAssessmentTypeRequest $request): JsonResponse
    {
        $option = $this->options->save(null, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilAssessmentTypeResource($option),
            'pagination' => null, 'message' => 'Soil assessment option created successfully.'], 201);
    }

    public function show(SoilAssessmentType $soilAssessmentType): JsonResponse
    {
        return response()->json(['status' => true, 'data' => new SoilAssessmentTypeResource($soilAssessmentType->load('translations')),
            'pagination' => null, 'message' => 'Soil assessment option retrieved successfully.']);
    }

    public function update(UpdateSoilAssessmentTypeRequest $request, SoilAssessmentType $soilAssessmentType): JsonResponse
    {
        $option = $this->options->save($soilAssessmentType, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilAssessmentTypeResource($option),
            'pagination' => null, 'message' => 'Soil assessment option updated successfully.']);
    }

    public function saveImage(SaveSoilAssessmentTypeImageRequest $request, SoilAssessmentType $soilAssessmentType): JsonResponse
    {
        $option = $this->options->saveImage($soilAssessmentType, $request->file('image'));

        return response()->json(['status' => true, 'data' => new SoilAssessmentTypeResource($option),
            'pagination' => null, 'message' => 'Soil assessment option image updated successfully.']);
    }

    public function destroy(SoilAssessmentType $soilAssessmentType): JsonResponse
    {
        try {
            $deleted = $this->options->delete($soilAssessmentType);
        } catch (QueryException $exception) {
            if (! in_array($exception->errorInfo[1] ?? null, [1451, 787], true)) {
                throw $exception;
            }
            $deleted = false;
        }

        return response()->json(['status' => $deleted, 'data' => null, 'pagination' => null,
            'message' => $deleted ? 'Soil assessment option deleted successfully.'
                : 'Referenced or reserved soil assessment options cannot be deleted.'], $deleted ? 200 : 409);
    }
}
