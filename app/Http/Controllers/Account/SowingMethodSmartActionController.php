<?php

namespace App\Http\Controllers\Account;

use App\Exceptions\SmartActionConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\SaveSowingMethodRequest;
use App\Http\Resources\Account\FarmCropActivityResource;
use App\Http\Resources\Account\SowingMethodOptionResource;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\SowingMethod;
use App\Services\FieldLayout\FieldLayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sowing / Planting Method for a Crop Timeline activity. The farmer picks one published method that
 * applies to the crop; its code is saved on the crop as `farm_crop_cycles.sowing_method`.
 * Lookups are owner-scoped (404 for another farmer) and need the action on the activity's template
 * (422). Reads work for any crop status; saving needs an active crop (409).
 * A saved Field Layout & Spacing plan depends on the method, so changing the method removes it.
 */
class SowingMethodSmartActionController extends Controller
{
    public const ACTION = 'sowing_planting_method';

    public function __construct(private FieldLayoutService $fieldLayouts) {}

    public function show(Request $request, string $activity): JsonResponse
    {
        $record = FarmCropActivity::offering($this->userId($request), $activity, self::ACTION);

        return response()->json(['status' => true, 'data' => $this->payload($request, $record->cycle), 'pagination' => null,
            'message' => __('crop_timeline.messages.sowing_method_retrieved')]);
    }

    /**
     * Saves the chosen method and marks the smart action used, in one transaction. A different
     * method removes the plans made for the old one (Field Layout & Spacing), and the farmer saves
     * them again. Returns the activity change for the timeline, the refreshed dialog payload as
     * `sowing_method`, and `removed_plans` (their labels). The activity is never completed and the
     * timeline is never regenerated.
     */
    public function update(SaveSowingMethodRequest $request, string $activity): JsonResponse
    {
        [$record, $removedPlans] = DB::transaction(function () use ($request, $activity): array {
            $record = FarmCropActivity::offering($this->userId($request), $activity, self::ACTION, lock: true);
            $cycle = FarmCropCycle::query()->lockForUpdate()->findOrFail($record->farm_crop_cycle_id);
            if ($cycle->status !== 'active') {
                throw new SmartActionConflictException('read_only', __('crop_timeline.sowing_method.read_only'));
            }
            if ($request->validated('revision') !== $this->revision($cycle)) {
                throw new SmartActionConflictException('stale_revision', __('crop_timeline.sowing_method.changed'));
            }
            $code = $request->validated('sowing_method');
            if (! SowingMethod::query()->published()->applicableToCrop($cycle->crop_id)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['sowing_method' => [__('crop_timeline.sowing_method.not_available')]]);
            }

            $removedPlans = $cycle->sowing_method === $code ? [] : $this->fieldLayouts->removeDependentPlans($cycle);

            $cycle->update(['sowing_method' => $code]);
            $record->recordSmartActionUse(self::ACTION);
            $record->markRecordAdded();

            return [$record->setRelation('cycle', $cycle), $removedPlans];
        }, attempts: 3);

        return response()->json(['status' => true, 'data' => [...(new FarmCropActivityResource($record))->resolve($request),
            'sowing_method' => $this->payload($request, $record->cycle), 'removed_plans' => $removedPlans],
            'pagination' => null, 'message' => __('crop_timeline.messages.sowing_method_saved')]);
    }

    /**
     * The dialog payload: every published method in master order (`sort_order`, then id), the saved
     * method as `selected`, whether the farmer may change it, and `dependent_plans`: the saved plans
     * a different method would remove. A saved code without a master row is shown as nothing saved.
     *
     * @return array<string, mixed>
     */
    private function payload(Request $request, FarmCropCycle $cycle): array
    {
        $methods = SowingMethod::query()->published()->with(['translations', 'images'])
            ->orderBy('sort_order')->orderBy('id')->get();
        $forThisCrop = SowingMethod::query()->published()->applicableToCrop($cycle->crop_id)->pluck('code')->all();
        $saved = $cycle->sowing_method === null ? null
            : $methods->firstWhere('code', $cycle->sowing_method)
                ?? SowingMethod::query()->with(['translations', 'images'])->firstWhere('code', $cycle->sowing_method);
        $canEdit = $cycle->status === 'active';

        return [
            'revision' => $this->revision($cycle),
            'permissions' => ['can_edit' => $canEdit, 'read_only_message' => $canEdit ? null : __('crop_timeline.sowing_method.read_only')],
            'selected' => $saved === null ? null : (new SowingMethodOptionResource($saved,
                in_array($saved->code, $forThisCrop, true) ? null : 'no_longer_available'))->resolve($request),
            'methods' => $methods->map(fn (SowingMethod $method): array => (new SowingMethodOptionResource($method,
                in_array($method->code, $forThisCrop, true) ? null : 'not_for_crop'))->resolve($request))->all(),
            'dependent_plans' => $this->fieldLayouts->dependentPlans($cycle),
        ];
    }

    /** Changes whenever the saved method changes, so saving over a choice made on another screen is a 409. */
    private function revision(FarmCropCycle $cycle): string
    {
        return md5((string) $cycle->sowing_method);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user('user')->id;
    }
}
