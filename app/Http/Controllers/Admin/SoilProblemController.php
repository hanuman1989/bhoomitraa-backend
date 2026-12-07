<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListSoilProblemRequest;
use App\Http\Requests\Admin\SaveSoilProblemImageRequest;
use App\Http\Requests\Admin\StoreSoilProblemRequest;
use App\Http\Requests\Admin\UpdateSoilProblemRequest;
use App\Http\Requests\Admin\UpdateSoilProblemStatusRequest;
use App\Http\Requests\Admin\UpdateSoilProblemVerificationRequest;
use App\Http\Resources\Admin\SoilProblemResource;
use App\Models\SoilProblem;
use App\Services\SoilProblemManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SoilProblemController extends Controller
{
    public function __construct(private SoilProblemManager $problems) {}

    public function index(ListSoilProblemRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = SoilProblem::query()->with(['translations' => fn ($query) => $query
            ->whereIn('locale', array_keys(config('languages.supported')))->select(['id', 'soil_problem_id', 'locale', 'name'])]);
        foreach (['problem_type', 'verification_status', 'is_active'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn (Builder $query): Builder => $query->whereRaw("slug LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('translations', fn (Builder $translations): Builder => $translations
                    ->whereIn('locale', array_keys(config('languages.supported')))
                    ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])));
        }
        $items = $query->orderBy('sort_order')->orderBy('id')->paginate($filters['per_page'] ?? 15)->appends($filters);

        return response()->json([
            'status' => true, 'data' => SoilProblemResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(), 'total' => $items->total(), 'from' => $items->firstItem(),
                'to' => $items->lastItem(), 'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('soil_problems.messages.listed'),
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        $options = static fn (array $values, string $group): array => array_map(
            static fn (string $value): array => ['value' => $value, 'label' => __('soil_problems.'.$group.'.'.$value)], $values);

        return response()->json([
            'status' => true,
            'data' => [
                'problem_types' => $options(SoilProblem::TYPES, 'problem_types'),
                'default_priorities' => $options(SoilProblem::PRIORITIES, 'priorities'),
                'verification_statuses' => $options(SoilProblem::VERIFICATION_STATUSES, 'verification_statuses'),
                'active_statuses' => [['value' => true, 'label' => __('soil_problems.active_statuses.1')],
                    ['value' => false, 'label' => __('soil_problems.active_statuses.0')]],
                'languages' => collect(config('languages.supported'))->map(fn (string $label, string $locale): array => [
                    'value' => $locale, 'label' => $label, 'required' => true,
                ])->values()->all(),
                'default_locale' => config('languages.default'),
                'can_verify' => $request->user()->can('verify-soil-problems'),
                'image' => ['max_files' => 1, 'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
                    'max_kb' => config('soil_problems.images.max_kb'), 'max_pixels' => config('soil_problems.images.max_pixels')],
            ],
            'pagination' => null, 'message' => __('soil_problems.messages.options'),
        ]);
    }

    public function store(StoreSoilProblemRequest $request): JsonResponse
    {
        $problem = $this->problems->save(null, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilProblemResource($problem),
            'pagination' => null, 'message' => __('soil_problems.messages.created')], 201);
    }

    public function show(SoilProblem $soilProblem): JsonResponse
    {
        return response()->json(['status' => true, 'data' => new SoilProblemResource($soilProblem->load('translations')),
            'pagination' => null, 'message' => __('soil_problems.messages.retrieved')]);
    }

    public function update(UpdateSoilProblemRequest $request, SoilProblem $soilProblem): JsonResponse
    {
        $problem = $this->problems->save($soilProblem, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilProblemResource($problem),
            'pagination' => null, 'message' => __('soil_problems.messages.updated')]);
    }

    public function updateStatus(UpdateSoilProblemStatusRequest $request, SoilProblem $soilProblem): JsonResponse
    {
        $problem = $this->problems->setActive($soilProblem, $request->boolean('is_active'));

        return response()->json(['status' => true, 'data' => new SoilProblemResource($problem),
            'pagination' => null, 'message' => __('soil_problems.messages.status')]);
    }

    public function updateVerification(UpdateSoilProblemVerificationRequest $request, SoilProblem $soilProblem): JsonResponse
    {
        $problem = $this->problems->setVerification($soilProblem, $request->validated('verification_status'));

        return response()->json(['status' => true, 'data' => new SoilProblemResource($problem),
            'pagination' => null, 'message' => __('soil_problems.messages.verification')]);
    }

    public function saveImage(SaveSoilProblemImageRequest $request, SoilProblem $soilProblem): JsonResponse
    {
        $problem = $this->problems->save($soilProblem, ['image' => $request->file('image')]);

        return response()->json(['status' => true, 'data' => new SoilProblemResource($problem),
            'pagination' => null, 'message' => __('soil_problems.messages.image_saved')]);
    }

    public function removeImage(SoilProblem $soilProblem): JsonResponse
    {
        $problem = $this->problems->save($soilProblem, ['remove_image' => true]);

        return response()->json(['status' => true, 'data' => new SoilProblemResource($problem),
            'pagination' => null, 'message' => __('soil_problems.messages.image_removed')]);
    }

    public function destroy(SoilProblem $soilProblem): JsonResponse
    {
        try {
            $deleted = $this->problems->delete($soilProblem);
        } catch (QueryException $exception) {
            if (! in_array($exception->errorInfo[1] ?? null, [1451, 787, 19], true)) {
                throw $exception;
            }
            $deleted = false;
        }

        return response()->json(['status' => $deleted, 'data' => null, 'pagination' => null,
            'message' => $deleted ? __('soil_problems.messages.deleted') : __('soil_problems.messages.delete_conflict')], $deleted ? 200 : 409);
    }
}
