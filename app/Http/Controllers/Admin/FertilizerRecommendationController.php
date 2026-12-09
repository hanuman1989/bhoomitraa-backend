<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreFertilizerRecommendationRequest;
use App\Http\Requests\Admin\UpdateFertilizerRecommendationRequest;
use App\Http\Requests\Admin\UpdateFertilizerRecommendationStatusRequest;
use App\Http\Resources\Admin\FertilizerRecommendationResource;
use App\Models\Crop;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Services\SoilTest\SoilTestClassifier;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FertilizerRecommendationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:150'],
            'crop_id' => ['sometimes', 'integer', 'min:1', Rule::exists('crops', 'id')],
            'coverage' => ['sometimes', Rule::in(['all', 'general_only', 'soil_test_based_only', 'both'])],
            'irrigation_condition' => ['sometimes', 'nullable', Rule::in(FertilizerRecommendation::IRRIGATION_CONDITIONS)],
            'is_verified' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], FertilizerRecommendation::validationMessages());
        $query = FertilizerRecommendation::query()->with($this->displayRelations());
        foreach (['crop_id', 'irrigation_condition', 'is_verified', 'is_active'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }
        if (in_array($filters['coverage'] ?? 'all', ['general_only', 'both'], true)) {
            $query->whereHas('nutrients', fn (Builder $nutrients): Builder => $nutrients->where('soil_status', 'general'));
        }
        if (in_array($filters['coverage'] ?? 'all', ['soil_test_based_only', 'both'], true)) {
            $query->whereHas('nutrients', fn (Builder $nutrients): Builder => $nutrients->where('soil_status', '!=', 'general'));
        }
        if (($filters['coverage'] ?? null) === 'general_only') {
            $query->whereDoesntHave('nutrients', fn (Builder $nutrients): Builder => $nutrients->where('soil_status', '!=', 'general'));
        } elseif (($filters['coverage'] ?? null) === 'soil_test_based_only') {
            $query->whereDoesntHave('nutrients', fn (Builder $nutrients): Builder => $nutrients->where('soil_status', 'general'));
        }
        $search = trim($filters['search'] ?? $filters['keyword'] ?? '');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn (Builder $query): Builder => $query
                ->whereHas('crop', fn (Builder $crop): Builder => $crop->whereRaw("slug LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('translations', fn (Builder $names): Builder => $names->whereIn('locale', array_unique([app()->getLocale(), config('languages.default')]))
                        ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])))
                ->orWhereHas('nutrients', fn (Builder $nutrients): Builder => $nutrients->whereRaw("nutrient_code LIKE ? ESCAPE '!'", [$pattern])));
        }
        $items = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($request->integer('per_page', 15))->appends(Arr::except($filters, ['page']));

        return response()->json([
            'status' => true, 'data' => FertilizerRecommendationResource::collection($items),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(),
                'total' => $items->total(), 'from' => $items->firstItem(), 'to' => $items->lastItem(),
                'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('fertilizer_recommendations.listed'),
        ]);
    }

    public function statistics(): JsonResponse
    {
        $coverage = FertilizerRecommendation::query()->select(['is_verified', 'is_active'])->withExists([
            'nutrients as has_general' => fn (Builder $nutrients): Builder => $nutrients->where('soil_status', 'general'),
            'nutrients as has_soil_test_based' => fn (Builder $nutrients): Builder => $nutrients->where('soil_status', '!=', 'general'),
        ]);
        $counts = DB::query()->fromSub($coverage, 'recommendations')->selectRaw('COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN has_general THEN 1 ELSE 0 END), 0) AS general_coverage,
            COALESCE(SUM(CASE WHEN has_soil_test_based THEN 1 ELSE 0 END), 0) AS soil_test_based_coverage,
            COALESCE(SUM(CASE WHEN is_verified = 1 THEN 1 ELSE 0 END), 0) AS verified,
            COALESCE(SUM(CASE WHEN is_verified = 0 THEN 1 ELSE 0 END), 0) AS pending_verification,
            COALESCE(SUM(CASE WHEN is_verified = 1 AND is_active = 1 THEN 1 ELSE 0 END), 0) AS active')->first();
        $data = array_map('intval', (array) $counts);

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null, 'message' => __('fertilizer_recommendations.statistics')]);
    }

    /** @return array<string, mixed> */
    private function configurationData(): array
    {
        $standards = $this->standardOptions();
        $data = [];
        foreach ([
            'coverage_options' => ['all', 'general_only', 'soil_test_based_only', 'both'],
            'variety_scopes' => FertilizerRecommendation::VARIETY_SCOPES,
            'season_scopes' => FertilizerRecommendation::SEASON_SCOPES,
            'region_scopes' => FertilizerRecommendation::REGION_SCOPES,
            'irrigation_conditions' => FertilizerRecommendation::IRRIGATION_CONDITIONS,
            'unit_codes' => FertilizerRecommendationNutrient::unitCodes(),
            'area_unit_codes' => FertilizerRecommendationNutrient::areaUnitCodes(),
        ] as $key => $values) {
            $data[$key] = array_map(static fn (string $value): array => ['value' => $value, 'label' => __('fertilizer_recommendations.labels.'.$value)], $values);
        }
        $data['soil_test_standards'] = $standards;
        if (app()->environment(['local', 'testing'])) {
            $data['soil_test_standards_catalog'] = $this->standardOptions(includeUnavailable: true);
        }
        // Each nutrient's one current standard, resolved from the standards' own compatible_nutrient_codes:
        // there is no standard to choose. The list, default and statuses per nutrient follow from it.
        $general = ['value' => 'general', 'label' => __('fertilizer_recommendations.labels.general')];
        foreach (FertilizerRecommendationNutrient::doseCodes() as $nutrientCode) {
            ['code' => $code, 'reason' => $reason] = FertilizerRecommendationNutrient::standardFor($nutrientCode);
            $standard = $code === null ? null : SoilTestClassifier::standard($code);
            $option = $standard === null ? null : $this->standardOption($code, $standard, $reason === null);
            $data['resolved_standard_by_nutrient'][$nutrientCode] = ['nutrient_code' => $nutrientCode, 'standard_code' => $code, 'available' => $reason === null,
                'unavailable_reason_code' => $reason, 'unavailable_reason' => $reason === null ? null : __('fertilizer_recommendations.standard_unavailable.'.$reason),
                'standard' => $option];
            $data['soil_test_standards_by_nutrient'][$nutrientCode] = $reason === null ? [$option] : [];
            $data['default_standard_code_by_nutrient'][$nutrientCode] = $reason === null ? $code : null;
            $data['soil_statuses_by_nutrient'][$nutrientCode] = [$general, ...($reason === null ? $option['soil_statuses'] : [])];
        }
        $data['soil_test_nutrient_codes'] = FertilizerNutrient::options(array_keys(array_filter($data['default_standard_code_by_nutrient'])))['nutrient_codes'];
        $data['soil_test_based_available'] = array_filter($data['default_standard_code_by_nutrient']) !== [];
        $data['soil_test_based_unavailable_reason'] = $data['soil_test_based_available'] ? null : __('fertilizer_recommendations.standards_unavailable');

        return [...$data, ...FertilizerNutrient::options(FertilizerRecommendationNutrient::doseCodes())];
    }

    /** @return list<array<string, mixed>> */
    private function standardOptions(bool $includeUnavailable = false): array
    {
        $available = FertilizerRecommendationNutrient::availableStandards();
        $options = [];
        foreach ($includeUnavailable ? config('soil_test_standards.standards', []) : $available as $code => $standard) {
            $options[] = $this->standardOption($code, $standard, isset($available[$code]));
        }

        return $options;
    }

    /**
     * One standard for the admin screens; `parameter_code` is its key.
     *
     * @param  array<string, mixed>  $standard
     * @return array<string, mixed>
     */
    private function standardOption(string $code, array $standard, bool $isAvailable): array
    {
        $ranges = json_encode($standard['classification_ranges'] ?? []) === false ? null : $standard['classification_ranges'] ?? [];
        $reason = $isAvailable ? null : (SoilTestClassifier::unavailableReason($code) ?? 'no_association');

        return [
            'code' => $code,
            'label' => $standard['labels'][app()->getLocale()] ?? $standard['labels']['en'] ?? __('fertilizer_recommendations.standard_label', [
                'parameter' => __('soil_test.parameters.'.$code.'.label'),
                'reference' => __('fertilizer_recommendations.references.'.($standard['source'] ?? '')),
            ]),
            'parameter_code' => $code,
            ...Arr::only($standard, ['compatible_nutrient_codes', 'unit_code', 'reporting_basis', 'test_method', 'source', 'source_reference', 'review_notes', 'is_verified', 'is_active']),
            'classification_ranges' => $ranges,
            'nutrient_code' => $standard['compatible_nutrient_codes'][0] ?? null,
            'measurement_unit' => $standard['unit_code'] ?? null,
            'reference' => config('soil_test_standards.sources.'.($standard['source'] ?? '').'.url'),
            'is_available' => $isAvailable,
            'unavailable_reason' => $reason === null ? null : __('fertilizer_recommendations.standard_unavailable.'.$reason),
            'applicability' => (object) ($standard['applicability'] ?? []),
            'soil_statuses' => array_map(static fn (string $status): array => ['value' => $status, 'label' => __('fertilizer_recommendations.labels.'.$status)],
                array_column($standard['classification_ranges'] ?? [], 'status')),
            'unit_codes' => $isAvailable ? FertilizerRecommendationNutrient::unitCodes() : [],
            'area_unit_codes' => $isAvailable ? FertilizerRecommendationNutrient::areaUnitCodes() : [],
        ];
    }

    public function configuration(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->configurationData(), 'pagination' => null, 'message' => __('fertilizer_recommendations.configuration')]);
    }

    public function options(): JsonResponse
    {
        /** The fertilizer composition editor also consumes this existing endpoint. */
        $data = array_replace($this->configurationData(), FertilizerNutrient::options());

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null, 'message' => __('fertilizer_recommendations.configuration')]);
    }

    public function store(StoreFertilizerRecommendationRequest $request): JsonResponse
    {
        $recommendation = $this->persistRecommendation(new FertilizerRecommendation, $request->validated());

        return response()->json(['status' => true, 'data' => new FertilizerRecommendationResource($recommendation), 'pagination' => null, 'message' => __('fertilizer_recommendations.created')], 201);
    }

    public function show(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        $fertilizerRecommendation->load($this->displayRelations());

        return response()->json(['status' => true, 'data' => new FertilizerRecommendationResource($fertilizerRecommendation), 'pagination' => null, 'message' => __('fertilizer_recommendations.retrieved')]);
    }

    public function update(UpdateFertilizerRecommendationRequest $request, FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        $recommendation = $this->persistRecommendation($fertilizerRecommendation, $request->validated());

        return response()->json(['status' => true, 'data' => new FertilizerRecommendationResource($recommendation), 'pagination' => null, 'message' => __('fertilizer_recommendations.updated')]);
    }

    /** @param array<string, mixed> $input */
    private function persistRecommendation(FertilizerRecommendation $existing, array $input): FertilizerRecommendation
    {
        return DB::transaction(function () use ($existing, $input): FertilizerRecommendation {
            $recommendation = $existing->exists ? FertilizerRecommendation::query()->lockForUpdate()->findOrFail($existing->id) : new FertilizerRecommendation;
            Crop::query()->whereIn('id', array_filter([$recommendation->crop_id, $input['crop_id']]))->orderBy('id')->lockForUpdate()->get(['id']);
            $before = $recommendation->exists ? $this->formData($recommendation) : null;
            // Before the change check, so a saved row whose code the form left out is not seen as changed.
            $input['nutrients'] = $recommendation->withResolvedStandards($input['nutrients']);
            foreach (['is_verified', 'is_active'] as $field) {
                if (($input[$field] ?? false) && ! $recommendation->{$field}) {
                    throw ValidationException::withMessages([$field => [__('fertilizer_recommendations.use_status_endpoint')]]);
                }
            }
            $recommendation->fill(Arr::only($input, $recommendation->getFillable()));
            $errors = $recommendation->validationErrors($input, lock: true);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $changed = $before !== null && $this->scientificData($before) !== $this->scientificData($input);
            abort_if($changed && $recommendation->hasExternalReferences(), 409, __('fertilizer_recommendations.history_protected'));
            if ($before === null || $changed || ! $recommendation->is_verified) {
                $recommendation->is_verified = false;
                $recommendation->is_active = false;
            }
            $recommendation->save();
            $this->saveRelationships($recommendation, $input);
            if ($recommendation->is_active) {
                $this->ensurePublicationEligible($recommendation);
            }

            return $recommendation->load($this->displayRelations());
        }, attempts: 3);
    }

    /** @param array<string, mixed> $input */
    private function saveRelationships(FertilizerRecommendation $recommendation, array $input): void
    {
        foreach (['varieties' => 'crop_variety_ids', 'seasons' => 'season_ids', 'regions' => 'region_ids'] as $relation => $field) {
            $recommendation->{$relation}()->sync($input[$field] ?? []);
        }
        $ids = [];
        foreach ($input['nutrients'] as $row) {
            $ids[] = $recommendation->nutrients()->updateOrCreate(Arr::only($row, ['nutrient_code', 'soil_status']), $row)->id;
        }
        $recommendation->nutrients()->whereNotIn('id', $ids)->delete();
    }

    public function updateStatus(UpdateFertilizerRecommendationStatusRequest $request, FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        $recommendation = DB::transaction(function () use ($request, $fertilizerRecommendation): FertilizerRecommendation {
            $record = FertilizerRecommendation::query()->lockForUpdate()->findOrFail($fertilizerRecommendation->id);
            Crop::query()->whereKey($record->crop_id)->lockForUpdate()->firstOrFail();
            if ($request->boolean('is_active')) {
                if (! $record->is_verified) {
                    throw ValidationException::withMessages(['is_active' => [__('fertilizer_recommendations.verification_required')]]);
                }
                $this->ensurePublicationEligible($record);
            }
            $record->update(['is_active' => $request->boolean('is_active')]);

            return $record->load($this->displayRelations());
        }, attempts: 3);

        return response()->json(['status' => true, 'data' => new FertilizerRecommendationResource($recommendation), 'pagination' => null, 'message' => __('fertilizer_recommendations.status_updated')]);
    }

    public function updateVerificationStatus(Request $request, FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        Gate::authorize('verify-fertilizer-recommendations');
        $input = $request->validate(['is_verified' => ['required', 'boolean']], FertilizerRecommendation::validationMessages());
        foreach (array_diff(array_keys($request->all()), ['is_verified', '_method']) as $field) {
            throw ValidationException::withMessages([$field => [__('fertilizer_recommendations.unexpected_field')]]);
        }
        $recommendation = DB::transaction(function () use ($input, $fertilizerRecommendation): FertilizerRecommendation {
            $record = FertilizerRecommendation::query()->lockForUpdate()->findOrFail($fertilizerRecommendation->id);
            Crop::query()->whereKey($record->crop_id)->lockForUpdate()->firstOrFail();
            if ($input['is_verified']) {
                $errors = $record->validationErrors($this->formData($record), lock: true, publication: true);
                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            } else {
                $record->is_active = false;
            }
            $record->is_verified = $input['is_verified'];
            $record->save();

            return $record->load($this->displayRelations());
        }, attempts: 3);

        return response()->json(['status' => true, 'data' => new FertilizerRecommendationResource($recommendation), 'pagination' => null, 'message' => __('fertilizer_recommendations.verification_updated')]);
    }

    private function ensurePublicationEligible(FertilizerRecommendation $record): void
    {
        $errors = $record->validationErrors($this->formData($record), lock: true, publication: true);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $conflict = $record->overlappingActiveRecommendation();
        if ($conflict !== null) {
            throw ValidationException::withMessages(['is_active' => [__('fertilizer_recommendations.overlap', ['id' => $conflict->id])]]);
        }
    }

    public function duplicate(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        $copy = DB::transaction(function () use ($fertilizerRecommendation): FertilizerRecommendation {
            $original = FertilizerRecommendation::query()->lockForUpdate()->findOrFail($fertilizerRecommendation->id);
            $input = $this->formData($original);
            $copy = $original->replicate();
            $copy->is_verified = false;
            $copy->is_active = false;
            $copy->save();
            $this->saveRelationships($copy, $input);

            return $copy->load($this->displayRelations());
        }, attempts: 3);

        return response()->json(['status' => true, 'data' => new FertilizerRecommendationResource($copy), 'pagination' => null, 'message' => __('fertilizer_recommendations.duplicated')], 201);
    }

    public function destroy(FertilizerRecommendation $fertilizerRecommendation): JsonResponse
    {
        DB::transaction(function () use ($fertilizerRecommendation): void {
            $record = FertilizerRecommendation::query()->lockForUpdate()->findOrFail($fertilizerRecommendation->id);
            abort_if($record->is_active || $record->hasExternalReferences(), 409, __('fertilizer_recommendations.history_protected'));
            $record->delete();
        }, attempts: 3);

        return response()->json(['status' => true, 'data' => null, 'pagination' => null, 'message' => __('fertilizer_recommendations.deleted')]);
    }

    /** @return array<string, mixed> */
    private function formData(FertilizerRecommendation $record): array
    {
        return [...$record->only($record->getFillable()),
            'crop_variety_ids' => $record->varieties()->allRelatedIds()->all(),
            'season_ids' => $record->seasons()->allRelatedIds()->all(),
            'region_ids' => $record->regions()->allRelatedIds()->all(),
            'nutrients' => $record->nutrients()->lockForUpdate()->get()->map(fn (FertilizerRecommendationNutrient $row): array => $row->only($row->getFillable()))->all()];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function scientificData(array $input): array
    {
        $data = Arr::only($input, ['variety_scope', 'season_scope', 'region_scope', 'irrigation_condition']);
        $data['crop_id'] = (int) $input['crop_id'];
        foreach (['crop_variety_ids', 'season_ids', 'region_ids'] as $field) {
            $data[$field] = array_map('intval', $input[$field] ?? []);
            sort($data[$field]);
        }
        $data['nutrients'] = collect($input['nutrients'])->mapWithKeys(static fn (array $row): array => [
            $row['nutrient_code'].':'.$row['soil_status'] => [$row['soil_test_standard_code'] ?? null,
                (string) BigDecimal::of($row['recommended_quantity'])->toScale(4), $row['unit_code'], $row['area_unit_code']],
        ])->sortKeys()->all();
        ksort($data);

        return $data;
    }

    /** @return array<int|string, mixed> */
    private function displayRelations(): array
    {
        $locales = array_unique([app()->getLocale(), config('languages.default')]);
        $names = static fn (HasMany $translations): HasMany => $translations->whereIn('locale', $locales)
            ->select(['id', $translations->getForeignKeyName(), 'locale', 'name']);

        return ['nutrients', 'crop:id,crop_color,image', 'crop.translations' => $names,
            'varieties' => static fn (BelongsToMany $varieties): BelongsToMany => $varieties->select('crop_varieties.id', 'crop_id', 'is_active')->orderBy('crop_varieties.id'),
            'varieties.translations' => $names,
            'seasons' => static fn (BelongsToMany $seasons): BelongsToMany => $seasons->select('seasons.id', 'slug', 'is_active', 'start_month', 'end_month', 'icon')->orderBy('seasons.id'),
            'seasons.translations' => $names,
            'regions' => static fn (BelongsToMany $regions): BelongsToMany => $regions->select('regions.id', 'parent_id', 'region_type', 'is_active')->orderBy('regions.id'),
            'regions.translations' => $names, 'regions.parent:id,is_active', 'regions.parent.translations' => $names];
    }
}
