<?php

namespace App\Services\FieldLayout;

use App\Exceptions\SmartActionConflictException;
use App\Http\Controllers\Account\SowingMethodSmartActionController;
use App\Http\Resources\Account\FarmCropLayoutResource;
use App\Http\Resources\Account\FieldLayoutOptionResource;
use App\Models\CropFieldLayout;
use App\Models\FarmCropActivity;
use App\Models\FarmCropActivitySmartAction;
use App\Models\FarmCropCycle;
use App\Models\FarmCropLayout;
use App\Models\SowingMethod;
use App\Services\CropFieldLayoutOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Field Layout & Spacing for a crop: the layouts that fit its crop, variety and saved sowing method,
 * a preview estimate, and one saved plan per crop cycle. The sowing method is only read here; it is
 * chosen in the Sowing / Planting Method action.
 */
class FieldLayoutService
{
    public const ACTION = 'field_layout_spacing';

    public function __construct(private FieldLayoutCalculator $calculator, private FieldLayoutLabels $labels) {}

    /** The farmer's activity offering this action, with its crop and boundary: 404 for others, 422 when not offered. */
    public function activity(int $userId, string $activityId, bool $lock = false): FarmCropActivity
    {
        $activity = FarmCropActivity::offering($userId, $activityId, self::ACTION, $lock);
        $cycle = FarmCropCycle::query()->withBoundary()->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())
            ->findOrFail($activity->farm_crop_cycle_id);

        return $activity->setRelation('cycle', $cycle);
    }

    /** The dialog payload. Labels are display-ready in the request locale. */
    public function payload(FarmCropActivity $activity): array
    {
        $cycle = $activity->cycle;
        $canEdit = $cycle->status === 'active';
        $method = $this->sowingMethod($cycle);
        $layouts = $method === null ? new Collection : $this->eligibleLayouts($cycle, $method);
        $plan = FarmCropLayout::query()->with('layout.translations')->firstWhere('farm_crop_cycle_id', $cycle->id);
        $options = $layouts->map(fn (CropFieldLayout $layout): array => (new FieldLayoutOptionResource($layout, establishmentType: $method->establishment_type))->resolve());
        // The saved plan's layout stays visible, read-only, when it no longer fits.
        if ($plan?->layout !== null && ! $layouts->contains('id', $plan->layout->id)) {
            $options->push((new FieldLayoutOptionResource($plan->layout, available: false, establishmentType: $method?->establishment_type))->resolve());
        }

        return [
            'permissions' => ['can_edit' => $canEdit, 'read_only_message' => $canEdit ? null : __('field_layout.read_only')],
            'requires_sowing_method' => $method === null,
            'sowing_method' => $method === null ? null : $this->method($cycle, $method),
            'sowing_method_activity_id' => $this->sowingMethodActivityId($activity),
            'layouts' => $options->all(),
            'plan' => $plan === null ? null : (new FarmCropLayoutResource($plan, $cycle))->resolve(),
            'empty_reason' => $method === null || $layouts->isNotEmpty() ? null
                : __($method->supports_field_layout === false ? 'field_layout.empty.method_without_layout' : 'field_layout.empty.no_layouts'),
            'notes_max_length' => 1000,
        ];
    }

    /**
     * The estimate for values the farmer is editing. Nothing is saved.
     *
     * @return array{calculation_result: array, summary_label: string, estimate_label: string, estimate_note: ?string}
     */
    public function preview(FarmCropActivity $activity, int $layoutId, array $configuration): array
    {
        $layout = $this->eligibleLayout($activity->cycle, $layoutId);
        $plan = FarmCropLayout::query()->firstWhere('farm_crop_cycle_id', $activity->cycle->id);
        $configuration = $this->validConfiguration($layout, $configuration, $plan);
        $result = $this->calculator->calculate($layout->layout_type, $configuration, $activity->cycle->squareMetres());

        return $this->estimate($layout->layout_type, $configuration, $result, $this->sowingMethod($activity->cycle)?->establishment_type);
    }

    /** @return array{calculation_result: array, summary_label: string, estimate_label: string, estimate_note: ?string} */
    public function estimate(string $layoutType, array $configuration, array $result, ?string $establishmentType = null): array
    {
        return ['calculation_result' => $result, 'summary_label' => $this->labels->summary($layoutType, $configuration, $establishmentType),
            'estimate_label' => $this->calculator->estimateLabel($result, $establishmentType), 'estimate_note' => $this->calculator->estimateNote($result),
            'warning_labels' => array_map(fn (string $warning): string => __('field_layout.warnings.'.$warning), $result['warnings'] ?? [])];
    }

    /**
     * Saves the crop's plan in one transaction: checks, calculation, the context copy, usage. The
     * activity may start; it is never completed and the timeline is never regenerated.
     *
     * @param  array{crop_field_layout_id: int, configuration: array, notes?: ?string, revision: int}  $input
     */
    public function save(int $userId, string $activityId, array $input): FarmCropActivity
    {
        return DB::transaction(function () use ($userId, $activityId, $input): FarmCropActivity {
            $activity = $this->activity($userId, $activityId, lock: true);
            $cycle = $activity->cycle;
            if ($cycle->status !== 'active') {
                throw new SmartActionConflictException('read_only', __('field_layout.conflicts.read_only'));
            }
            $plan = FarmCropLayout::query()->lockForUpdate()->firstWhere('farm_crop_cycle_id', $cycle->id);
            // 0 means "no plan yet".
            if ((int) $input['revision'] !== ($plan?->revision ?? 0)) {
                throw new SmartActionConflictException('stale_revision', __('field_layout.conflicts.stale_revision'));
            }
            $layout = $this->eligibleLayout($cycle, (int) $input['crop_field_layout_id']);
            $configuration = $this->validConfiguration($layout, $input['configuration'], $plan);
            $recommended = CropFieldLayoutOptions::normalize($layout->layout_type, $layout->configuration ?? []);

            $plan ??= new FarmCropLayout(['farm_crop_cycle_id' => $cycle->id, 'revision' => 0]);
            $plan->fill([
                'crop_field_layout_id' => $layout->id, 'layout_type' => $layout->layout_type,
                'farming_type' => $layout->farming_type, 'growing_system' => $layout->growing_system,
                'configuration_version' => CropFieldLayoutOptions::VERSION, 'configuration' => $configuration,
                'calculation_result' => $this->calculator->calculate($layout->layout_type, $configuration, $cycle->squareMetres()),
                'context_snapshot' => [
                    'farm_id' => $cycle->farm_id, 'farm_crop_cycle_id' => $cycle->id, 'crop_id' => $cycle->crop_id,
                    ...$this->context($cycle),
                    'cultivated_area' => $cycle->cultivated_area === null ? null : (string) $cycle->cultivated_area,
                    'area_unit' => $cycle->area_unit, 'crop_cycle_revision' => $cycle->revision,
                    'establishment_type' => $this->sowingMethod($cycle)?->establishment_type,
                    'layout_id' => $layout->id, 'layout_title' => $layout->translation()?->title,
                    'layout_configuration' => $this->acceptedMasterConfiguration($layout, $configuration), 'is_customized' => $configuration != $recommended,
                    'calculated_at' => now()->toISOString(),
                ],
                'notes' => $input['notes'] ?? null, 'revision' => $plan->revision + 1,
            ])->save();

            $activity->recordSmartActionUse(self::ACTION);
            $activity->markRecordAdded();

            return $activity;
        }, attempts: 3);
    }

    /**
     * The saved plans that depend on the crop's sowing method, as action labels ("Field Layout &
     * Spacing"); empty when there are none. Changing the method removes them.
     *
     * @return list<string>
     */
    public function dependentPlans(FarmCropCycle $cycle): array
    {
        return FarmCropLayout::query()->where('farm_crop_cycle_id', $cycle->id)->exists()
            ? [__('crop_timeline.smart_actions.'.self::ACTION.'.label')] : [];
    }

    /**
     * Removes the crop's plan because its sowing method changed: the plan was made for the old
     * method, so the farmer saves a new one. The action's "used" mark goes too, so it counts as
     * remaining again. Call inside the sowing method's saving transaction.
     *
     * @return list<string> the labels of the removed plans
     */
    public function removeDependentPlans(FarmCropCycle $cycle): array
    {
        $removed = $this->dependentPlans($cycle);
        if ($removed !== []) {
            FarmCropLayout::query()->where('farm_crop_cycle_id', $cycle->id)->delete();
            FarmCropActivitySmartAction::query()->where('action', self::ACTION)
                ->whereIn('farm_crop_activity_id', FarmCropActivity::query()->where('farm_crop_cycle_id', $cycle->id)->select('id'))
                ->delete();
        }

        return $removed;
    }

    /**
     * Why a saved plan needs a review: what it was calculated for has changed since. Derived on
     * every read; the plan itself is not changed here.
     *
     * @return list<string>
     */
    public function staleReasons(FarmCropLayout $plan, FarmCropCycle $cycle): array
    {
        $saved = $plan->context_snapshot;

        return collect($this->context($cycle))
            ->filter(fn (mixed $value, string $key): bool => ($saved[$key] ?? null) !== $value)
            ->keys()->map(fn (string $key): string => __("field_layout.stale.$key"))->values()->all();
    }

    /** The admin changed or retired the layout since it was saved. For information only. */
    public function layoutChanged(FarmCropLayout $plan): bool
    {
        $layout = $plan->layout;

        return $layout === null || ! $layout->is_active
            || CropFieldLayoutOptions::normalize($layout->layout_type, $layout->configuration ?? []) != ($plan->context_snapshot['layout_configuration'] ?? null);
    }

    /**
     * Active layouts that fit the crop, its variety and the saved method, method-specific ones
     * first, then variety-specific ones, then by sort order. A method that never uses a fixed
     * layout gets none; a retired method keeps only the layouts for any method.
     */
    public function eligibleLayouts(FarmCropCycle $cycle, SowingMethod $method): Collection
    {
        if ($method->supports_field_layout === false) {
            return new Collection;
        }

        return CropFieldLayout::query()->where('is_active', true)
            ->whereIn('layout_type', array_keys(CropFieldLayoutOptions::layouts()))
            ->where(fn (Builder $query): Builder => $query->where('crop_scope', 'all')
                ->orWhereHas('crops', fn (Builder $crop): Builder => $crop->whereKey($cycle->crop_id)))
            ->where(fn (Builder $query): Builder => $query->whereNull('crop_variety_id')->orWhere('crop_variety_id', $cycle->crop_variety_id))
            ->where(fn (Builder $query): Builder => $query->whereNull('sowing_method_id')
                ->when($method->is_active, fn (Builder $any): Builder => $any->orWhere('sowing_method_id', $method->id)))
            ->with('translations')
            ->orderByRaw('sowing_method_id IS NULL')->orderByRaw('crop_variety_id IS NULL')->orderBy('sort_order')->orderBy('id')
            ->get();
    }

    /** The crop's saved method; null when none is saved or its code has no master. */
    private function sowingMethod(FarmCropCycle $cycle): ?SowingMethod
    {
        return $cycle->sowing_method === null ? null
            : SowingMethod::query()->with('translations')->firstWhere('code', $cycle->sowing_method);
    }

    /** The method bar: titles in both languages, and whether the method can still be chosen for this crop. */
    private function method(FarmCropCycle $cycle, SowingMethod $method): array
    {
        $title = $method->translation()?->title;
        $other = $method->translations->firstWhere('locale', FieldLayoutLabels::otherLocale())?->title;

        return ['code' => $method->code, 'establishment_type' => $method->establishment_type, 'title' => $title, 'title_alt' => $other !== $title ? $other : null,
            'is_available' => SowingMethod::query()->published()->applicableToCrop($cycle->crop_id)->whereKey($method->id)->exists()];
    }

    /** The activity of this crop's timeline that opens Sowing / Planting Method: this one first, else the earliest. */
    private function sowingMethodActivityId(FarmCropActivity $activity): ?int
    {
        $offers = fn (FarmCropActivity $candidate): bool => in_array(SowingMethodSmartActionController::ACTION,
            $candidate->template->smart_actions ?? [], true);
        if ($offers($activity)) {
            return $activity->id;
        }

        return FarmCropActivity::query()->where('farm_crop_cycle_id', $activity->farm_crop_cycle_id)->with('template')
            ->orderBy('start_date')->orderBy('id')->get()->first($offers)?->id;
    }

    /** A layout that fits this crop now; 422 when no method is saved or the layout does not fit. */
    private function eligibleLayout(FarmCropCycle $cycle, int $layoutId): CropFieldLayout
    {
        $method = $this->sowingMethod($cycle);
        if ($method === null) {
            throw ValidationException::withMessages(['sowing_method' => [__('field_layout.validation.sowing_method_required')]]);
        }

        return $this->eligibleLayouts($cycle, $method)->firstWhere('id', $layoutId)
            ?? throw ValidationException::withMessages(['crop_field_layout_id' => [__('field_layout.validation.layout_unavailable')]]);
    }

    /** The registry's validation (keys, required fields, limits, bed rows), then its normalized values. */
    private function validConfiguration(CropFieldLayout $layout, array $configuration, ?FarmCropLayout $plan = null): array
    {
        $type = $layout->layout_type;
        $master = CropFieldLayoutOptions::normalize($type, $layout->configuration ?? []);
        $samePlan = $plan?->crop_field_layout_id === $layout->id && $plan?->layout_type === $type;
        $base = $samePlan ? $plan->configuration : $master;
        $accepted = $samePlan ? ($plan->context_snapshot['layout_configuration'] ?? []) : $master;
        $errors = [];
        foreach (CropFieldLayoutOptions::definition($type)['fields'] as $field) {
            $key = $field['key'];
            if ($field['farmer_editable'] || ! array_key_exists($key, $configuration)) {
                continue;
            }
            $value = $configuration[$key];
            $saved = $accepted[$key] ?? null;
            $current = $master[$key] ?? null;
            if (! $this->sameValue($value, $saved) && ! $this->sameValue($value, $current)) {
                $errors['configuration.'.$key] = [__('field_layout.validation.read_only_density')];
            }
        }
        $requiredKeys = collect(CropFieldLayoutOptions::definition($type)['fields'])
            ->filter(fn (array $field): bool => $field['farmer_editable'] && ($field['required'] || isset($field['required_when'])))
            ->pluck('key')->all();
        $configuration = array_replace(Arr::except($base, $requiredKeys), $configuration);
        $errors = [...$errors, ...CropFieldLayoutOptions::configurationErrors($type, $configuration, 'farmer')];
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return CropFieldLayoutOptions::normalize($type, $configuration, 'farmer');
    }

    private function sameValue(mixed $left, mixed $right): bool
    {
        return $left === null || $right === null ? $left === $right
            : is_numeric($left) && is_numeric($right) && (float) $left === (float) $right;
    }

    /** Keep provenance for accepted read-only values, including historical master values. */
    private function acceptedMasterConfiguration(CropFieldLayout $layout, array $configuration): array
    {
        $master = CropFieldLayoutOptions::normalize($layout->layout_type, $layout->configuration ?? []);
        foreach (CropFieldLayoutOptions::definition($layout->layout_type)['fields'] as $field) {
            if (! $field['farmer_editable']) {
                if (array_key_exists($field['key'], $configuration)) {
                    $master[$field['key']] = $configuration[$field['key']];
                } else {
                    unset($master[$field['key']]);
                }
            }
        }

        return $master;
    }

    /** What a plan depends on; a change to any of these flags the plan for review. */
    private function context(FarmCropCycle $cycle): array
    {
        $coordinates = $cycle->boundary_geojson['coordinates'] ?? null;

        return ['sowing_method' => $cycle->sowing_method, 'crop_variety_id' => $cycle->crop_variety_id,
            'area_sqm' => $cycle->squareMetres(),
            'boundary_hash' => $coordinates === null ? null : hash('sha256', json_encode($coordinates, JSON_THROW_ON_ERROR))];
    }
}
