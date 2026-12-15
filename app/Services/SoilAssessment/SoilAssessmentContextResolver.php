<?php

namespace App\Services\SoilAssessment;

use App\Exceptions\SmartActionConflictException;
use App\Models\Farm;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the farmer → farm → crop → activity → draft chain for Soil Assessment and the assessed
 * area. Every lookup is owner-scoped (404 for another farmer); writes need an active crop, or an
 * active farm in the Farm Manager (409).
 */
class SoilAssessmentContextResolver
{
    public const ACTION = 'soil_assessment';

    public function resolve(int $userId, SoilAssessmentTarget $target, bool $lock = false): SoilAssessmentContext
    {
        return $target->isFarm() ? $this->forFarm($userId, $target->id, $lock) : $this->forActivity($userId, $target->id, $lock);
    }

    /** The farmer's activity offering Soil Assessment: 404 for another farmer, 422 when not offered. */
    public function forActivity(int $userId, string $activityId, bool $lock = false): SoilAssessmentContext
    {
        $activity = FarmCropActivity::offering($userId, $activityId, self::ACTION);
        if ($lock) {
            // All assessment writes take the stable farm lock before the cycle, activity and header.
            Farm::query()->where('user_id', $userId)->lockForUpdate()->findOrFail($activity->cycle->farm_id);
            FarmCropCycle::query()->ownedBy($userId)->where('farm_id', $activity->cycle->farm_id)
                ->lockForUpdate()->findOrFail($activity->farm_crop_cycle_id);
            $activity = FarmCropActivity::offering($userId, $activityId, self::ACTION, true);
        }

        return $this->build($activity->cycle, $activity);
    }

    /** A crop's context outside a smart action, for read-only soil context. */
    public function forCycle(FarmCropCycle $cycle): SoilAssessmentContext
    {
        return $this->build($cycle, null);
    }

    /** The farmer's farm, assessed as a whole without a crop (Farm Manager); 404 for another farmer. */
    public function forFarm(int $userId, string $farmId, bool $lock = false): SoilAssessmentContext
    {
        $farm = $this->farmQuery()->where('farms.user_id', $userId)
            ->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->findOrFail($farmId);
        $farmHash = $this->boundaryHash($farm->boundary_geojson);
        $snapshot = [
            'source_crop_cycle_id' => null,
            'crop_id' => null,
            'boundary_source' => $farm->boundary_source,
            'cultivated_area' => $farm->area === null ? null : (string) $farm->area,
            'area_unit' => $farm->area_unit,
            'boundary_hash' => $farmHash,
            'boundary' => $farm->boundary_geojson,
        ];

        return new SoilAssessmentContext(null, null, $farm, 'farm', $snapshot, $farmHash, $this->fingerprint($farm, 'farm', $snapshot));
    }

    /** One header of this authorized crop cycle, or a direct-farm header; other contexts are 404. */
    public function draft(SoilAssessmentContext $context, string $id, bool $lock = false): FarmerSoilAssessment
    {
        return $this->drafts($context)->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())->findOrFail($id);
    }

    /** Activities share the crop cycle's headers; direct-farm headers have both crop references null. */
    public function drafts(SoilAssessmentContext $context): Builder
    {
        return FarmerSoilAssessment::query()->where('user_id', $context->farm->user_id)->where('farm_id', $context->farm->id)
            ->where('farm_crop_cycle_id', $context->cycle?->id)
            ->when($context->cycle === null, fn (Builder $query): Builder => $query->whereNull('crop_id'))
            ->with(['results.option.translations']);
    }

    public function ensureActive(SoilAssessmentContext $context): void
    {
        if (! $context->canWrite()) {
            $key = $context->isFarmLevel() ? 'read_only_farm' : 'read_only';
            throw new SmartActionConflictException('read_only', __("soil_assessment.conflicts.$key"));
        }
    }

    /** A draft can change while writes are allowed, the draft is open, the revision is current and the area is unchanged. */
    public function ensureWritable(SoilAssessmentContext $context, FarmerSoilAssessment $draft, int|string|null $revision = null): void
    {
        $this->ensureActive($context);
        $reason = match (true) {
            ! $draft->isOpen() => 'draft_closed',
            $revision !== null && (string) $draft->version() !== (string) $revision
                && $draft->updated_at->toISOString() !== $revision => 'stale_revision',
            ! $this->matches($context, $draft) => 'context_changed',
            default => null,
        };
        if ($reason !== null) {
            throw new SmartActionConflictException($reason, __("soil_assessment.conflicts.$reason"));
        }
    }

    public function matches(SoilAssessmentContext $context, FarmerSoilAssessment $draft): bool
    {
        return $draft->crop_id === $context->cycle?->crop_id
            && $this->fingerprint($context->farm, $draft->area_scope, $draft->area_snapshot ?? []) === $context->fingerprint;
    }

    private function build(FarmCropCycle $cycle, ?FarmCropActivity $activity): SoilAssessmentContext
    {
        $cycle = FarmCropCycle::query()->withBoundary()->with(['crop.translations', 'cropVariety.translations'])->findOrFail($cycle->id);
        $activity?->setRelation('cycle', $cycle);
        $farm = $this->farmQuery()->findOrFail($cycle->farm_id);
        $farmHash = $this->boundaryHash($farm->boundary_geojson);
        // Whole-farm coverage is established only when the crop was drawn from the farm's own boundary.
        $wholeFarm = $cycle->boundary_source === 'farm_boundary' && $farmHash !== null;
        $scope = $wholeFarm ? 'farm' : 'crop_area';
        $boundary = $wholeFarm ? $farm->boundary_geojson : $cycle->boundary_geojson;
        // SRS §15.3: the historical area is copied, so it survives a boundary change or a deleted crop.
        $snapshot = [
            'source_crop_cycle_id' => $cycle->id,
            'crop_id' => $cycle->crop_id,
            'boundary_source' => $cycle->boundary_source,
            'cultivated_area' => $cycle->cultivated_area === null ? null : (string) $cycle->cultivated_area,
            'area_unit' => $cycle->area_unit,
            'boundary_hash' => $this->boundaryHash($boundary),
            'boundary' => is_string($boundary) ? json_decode($boundary, true) : $boundary,
        ];

        return new SoilAssessmentContext($activity, $cycle, $farm, $scope, $snapshot, $farmHash, $this->fingerprint($farm, $scope, $snapshot));
    }

    private function farmQuery(): Builder
    {
        // The region columns give the report its region chain (Farm::regionContext()): state standards and recommendations.
        return Farm::query()->select(['farms.id', 'farms.user_id', 'farms.name', 'farms.area', 'farms.area_unit',
            'farms.boundary_source', 'farms.is_active', 'farms.region_id', 'farms.state_id', 'farms.district_id', 'farms.tehsil_id'])
            ->selectRaw(DB::getDriverName() === 'sqlite' ? 'farms.boundary as boundary_geojson' : 'ST_AsGeoJSON(farms.boundary) as boundary_geojson');
    }

    /** @param  array<string, mixed>  $snapshot */
    private function fingerprint(Farm $farm, string $scope, array $snapshot): string
    {
        // The hash stands in for the boundary itself.
        return hash('sha256', json_encode([$farm->id, $scope, Arr::except($snapshot, 'boundary')], JSON_THROW_ON_ERROR));
    }

    /** A stable hash of a GeoJSON geometry's coordinates; null without a boundary. */
    private function boundaryHash(mixed $geometry): ?string
    {
        $geometry = is_string($geometry) ? json_decode($geometry, true) : $geometry;
        $coordinates = is_array($geometry) ? ($geometry['coordinates'] ?? null) : null;

        return is_array($coordinates) && $coordinates !== [] ? hash('sha256', json_encode($coordinates, JSON_THROW_ON_ERROR)) : null;
    }
}
