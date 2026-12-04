<?php

namespace App\Http\Resources\Account;

use App\Models\FarmCropCycle;
use App\Models\FarmCropLayout;
use App\Services\FieldLayout\FieldLayoutService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A crop's saved Field Layout & Spacing plan as it was accepted, with its estimate, and whether it
 * needs a review because the crop changed since (`is_stale`, derived on read).
 */
class FarmCropLayoutResource extends JsonResource
{
    public function __construct(FarmCropLayout $plan, private FarmCropCycle $cycle)
    {
        parent::__construct($plan);
    }

    public function toArray(Request $request): array
    {
        /** @var FarmCropLayout $plan */
        $plan = $this->resource;
        $service = app(FieldLayoutService::class);
        $staleReasons = $service->staleReasons($plan, $this->cycle);
        $snapshot = $plan->context_snapshot;

        return [
            'id' => $plan->id,
            'crop_field_layout_id' => $plan->crop_field_layout_id,
            'layout_type' => $plan->layout_type,
            'layout_title' => $plan->layout?->translation()?->title ?? $snapshot['layout_title'] ?? null,
            'configuration' => (object) $plan->configuration,
            ...$service->estimate($plan->layout_type, $plan->configuration, $plan->calculation_result, $snapshot['establishment_type'] ?? null),
            'notes' => $plan->notes,
            'revision' => $plan->revision,
            'is_customized' => (bool) ($snapshot['is_customized'] ?? false),
            'is_stale' => $staleReasons !== [],
            'stale_reasons' => $staleReasons,
            'template_changed' => $service->layoutChanged($plan),
            'saved_at_label' => CarbonImmutable::instance($plan->updated_at)->setTimezone(config('crop_timeline.timezone'))
                ->locale(app()->getLocale())->translatedFormat('j M Y'),
        ];
    }
}
