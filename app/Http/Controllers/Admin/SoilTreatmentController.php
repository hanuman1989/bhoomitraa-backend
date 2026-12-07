<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CompleteSoilTreatmentRequest;
use App\Http\Requests\Admin\ListSoilTreatmentRequest;
use App\Http\Requests\Admin\SoilTreatmentBasicDetailsRequest;
use App\Http\Requests\Admin\SoilTreatmentImagesRequest;
use App\Http\Requests\Admin\SoilTreatmentRelationsRequest;
use App\Http\Requests\Admin\SoilTreatmentTranslationsRequest;
use App\Http\Requests\Admin\UpdateSoilTreatmentStatusRequest;
use App\Http\Requests\Admin\UpdateSoilTreatmentVerificationRequest;
use App\Http\Resources\Admin\SoilTreatmentFertilizerResource;
use App\Http\Resources\Admin\SoilTreatmentResource;
use App\Models\Fertilizer;
use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use App\Services\SoilTreatmentManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SoilTreatmentController extends Controller
{
    public function __construct(private SoilTreatmentManager $treatments) {}

    public function index(ListSoilTreatmentRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = SoilTreatment::query()->with(['translations' => fn ($query) => $query
            ->whereIn('locale', array_keys(config('languages.supported')))->select(['id', 'soil_treatment_id', 'locale', 'name']), 'primaryImage']);
        foreach (['treatment_type', 'application_timing', 'verification_status', 'is_active', 'setup_status'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn (Builder $query): Builder => $query->whereRaw("slug LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('translations', fn (Builder $translations): Builder => $translations
                    ->whereIn('locale', array_keys(config('languages.supported')))->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])));
        }
        $items = $query->orderBy('sort_order')->orderBy('id')->paginate($filters['per_page'] ?? 15)->appends($filters);

        return response()->json(['status' => true, 'data' => SoilTreatmentResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(),
                'total' => $items->total(), 'from' => $items->firstItem(), 'to' => $items->lastItem(),
                'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('soil_treatments.messages.listed')]);
    }

    public function statistics(): JsonResponse
    {
        $counts = SoilTreatment::query()->selectRaw("COUNT(*) AS total,
            SUM(CASE WHEN verification_status = 'verified' THEN 1 ELSE 0 END) AS verified,
            SUM(CASE WHEN verification_status = 'pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN verification_status = 'rejected' THEN 1 ELSE 0 END) AS rejected,
            SUM(CASE WHEN verification_status = 'outdated' THEN 1 ELSE 0 END) AS outdated,
            SUM(CASE WHEN setup_status = 'draft' THEN 1 ELSE 0 END) AS draft,
            SUM(CASE WHEN setup_status = 'completed' THEN 1 ELSE 0 END) AS completed,
            SUM(CASE WHEN setup_status = 'completed' AND completed_step = 5 AND verification_status = 'verified' AND is_active = 1 THEN 1 ELSE 0 END) AS active")->first();
        $data = collect(['total', 'verified', 'pending', 'rejected', 'outdated', 'draft', 'completed', 'active'])
            ->mapWithKeys(fn (string $key): array => [$key => (int) $counts->$key])->all();

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null, 'message' => __('soil_treatments.messages.statistics')]);
    }

    public function configuration(Request $request): JsonResponse
    {
        $options = static fn (array $values, string $group): array => array_map(
            static fn (string $value): array => ['value' => $value, 'label' => __('soil_treatments.'.$group.'.'.$value)], $values);

        return response()->json(['status' => true, 'data' => [
            'treatment_types' => $options(SoilTreatment::TYPES, 'types'),
            'application_timings' => array_map(static fn (string $value): array => [
                'value' => $value, 'label' => __('soil_treatments.timings.'.$value), 'requires_days' => in_array($value, SoilTreatment::RELATIVE_TIMINGS, true),
            ], SoilTreatment::TIMINGS),
            'verification_statuses' => $options(SoilProblem::VERIFICATION_STATUSES, 'verification'),
            'setup_statuses' => $options(SoilTreatment::SETUP_STATUSES, 'setup'),
            'recommendation_types' => $options(SoilProblemTreatment::RECOMMENDATION_TYPES, 'recommendation'),
            'evidence_statuses' => $options(SoilProblemTreatment::EVIDENCE, 'evidence'),
            'active_statuses' => [['value' => true, 'label' => __('soil_treatments.active.1')], ['value' => false, 'label' => __('soil_treatments.active.0')]],
            'languages' => collect(config('languages.supported'))->map(fn (string $label, string $locale): array => [
                'value' => $locale, 'label' => $label, 'required' => true,
            ])->values()->all(),
            'default_locale' => config('languages.default'), 'can_verify' => $request->user()->can('verify-soil-treatments'),
            'applicability_fields' => config('soil_treatments.applicability_fields'),
            'applicability_operators' => config('soil_treatments.applicability_operators'),
            'applicability_enabled' => false, 'applicability_notice' => __('soil_treatments.validation.applicability'),
            'images' => ['max_files' => config('soil_treatments.images.max_files'), 'max_kb' => config('soil_treatments.images.max_kb'),
                'max_pixels' => config('soil_treatments.images.max_pixels'), 'extensions' => ['jpg', 'jpeg', 'png', 'webp']],
            'selection_endpoints' => ['soil_problems' => '/api/admin/soil-problems', 'fertilizers' => '/api/admin/soil-treatments/fertilizer-options'],
        ], 'pagination' => null, 'message' => __('soil_treatments.messages.configuration')]);
    }

    public function show(SoilTreatment $soilTreatment): JsonResponse
    {
        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($soilTreatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.retrieved')]);
    }

    public function fertilizerOptions(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = Fertilizer::query()->published()->with(['translations' => fn ($query) => $query->select(['id', 'fertilizer_id', 'locale', 'name']), 'primaryImage']);
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn (Builder $query): Builder => $query->whereRaw("slug LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('translations', fn (Builder $translations): Builder => $translations
                    ->whereIn('locale', array_keys(config('languages.supported')))->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])));
        }
        $items = $query->orderBy('id')->paginate($filters['per_page'] ?? 15)->appends($filters);

        return response()->json(['status' => true, 'data' => SoilTreatmentFertilizerResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(),
                'total' => $items->total(), 'from' => $items->firstItem(), 'to' => $items->lastItem(),
                'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('soil_treatments.messages.fertilizers')]);
    }

    public function storeBasicDetails(SoilTreatmentBasicDetailsRequest $request): JsonResponse
    {
        $treatment = $this->treatments->saveBasic(null, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.created')], 201);
    }

    public function updateBasicDetails(SoilTreatmentBasicDetailsRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        $treatment = $this->treatments->saveBasic($soilTreatment, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.basic')]);
    }

    public function updateImages(SoilTreatmentImagesRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        $treatment = $this->treatments->saveImages($soilTreatment, $request->validated(), $request->file('images', []));

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.images')]);
    }

    public function updateTranslations(SoilTreatmentTranslationsRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        $treatment = $this->treatments->saveTranslations($soilTreatment, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.translations')]);
    }

    public function updateRelations(SoilTreatmentRelationsRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        $treatment = $this->treatments->saveRelations($soilTreatment, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.relations')]);
    }

    public function complete(CompleteSoilTreatmentRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        $treatment = $this->treatments->complete($soilTreatment, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.completed')]);
    }

    public function updateStatus(UpdateSoilTreatmentStatusRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        $treatment = $this->treatments->setActive($soilTreatment, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.status')]);
    }

    public function updateVerificationStatus(UpdateSoilTreatmentVerificationRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        $treatment = $this->treatments->setVerification($soilTreatment, $request->validated());

        return response()->json(['status' => true, 'data' => new SoilTreatmentResource($treatment->load($this->treatments->relations())),
            'pagination' => null, 'message' => __('soil_treatments.messages.verification')]);
    }

    public function destroy(CompleteSoilTreatmentRequest $request, SoilTreatment $soilTreatment): JsonResponse
    {
        try {
            $deleted = $this->treatments->delete($soilTreatment, $request->validated());
        } catch (QueryException $exception) {
            if (! in_array($exception->errorInfo[1] ?? null, [1451, 787, 19], true)) {
                throw $exception;
            }
            $deleted = false;
        }

        return response()->json(['status' => $deleted, 'data' => null, 'pagination' => null,
            'message' => $deleted ? __('soil_treatments.messages.deleted') : __('soil_treatments.messages.delete_conflict')], $deleted ? 200 : 409);
    }
}
