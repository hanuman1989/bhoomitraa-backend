<?php

namespace App\Services\SoilAssessment;

use App\Models\Farm;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmerSoilAssessment;

/**
 * The server-derived Soil Assessment context: farm, crop, assessed area and its fingerprint.
 * Client ids are never used to build it.
 *
 * - Crop Timeline: an activity and its crop; the area is the crop's area (or the whole farm when
 *   the crop uses the farm boundary).
 * - Farm Manager: the farm only (`cycle` and `activity` are null); the area is the whole farm.
 * - SoilContextService: a crop without an activity.
 */
final class SoilAssessmentContext
{
    /**
     * @param  'farm'|'crop_area'  $areaScope
     * @param  array{source_crop_cycle_id: ?int, crop_id: ?int, boundary_source: ?string, cultivated_area: ?string, area_unit: ?string, boundary_hash: ?string, boundary: ?array}  $areaSnapshot
     */
    public function __construct(
        public readonly ?FarmCropActivity $activity,
        public readonly ?FarmCropCycle $cycle,
        public readonly Farm $farm,
        public readonly string $areaScope,
        public readonly array $areaSnapshot,
        public readonly ?string $farmBoundaryHash,
        public readonly string $fingerprint,
    ) {}

    /** Opened from the Farm Manager: the whole farm, no crop. */
    public function isFarmLevel(): bool
    {
        return $this->cycle === null;
    }

    /** Completed and cancelled crops, and inactive farms, are read-only. */
    public function canWrite(): bool
    {
        return $this->cycle === null ? $this->farm->is_active : $this->cycle->status === 'active';
    }

    /**
     * Whether a saved record describes this context's area. Areas are matched by boundary, never by
     * equal size or by farm alone: 'applicable', 'different_area' or 'uncertain_area'.
     *
     * @param  array<string, mixed>|null  $snapshot
     */
    public function applicability(string $scope, ?array $snapshot): string
    {
        return self::areaApplicability($scope, $snapshot, $this->areaScope, $this->areaSnapshot, $this->farmBoundaryHash, $this->cycle?->id);
    }

    /**
     * The same rules between a saved record's area and any target area: the target's scope and
     * snapshot, the farm boundary hash the target was taken with, and the target's crop cycle.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @param  array<string, mixed>  $targetSnapshot
     */
    public static function areaApplicability(string $scope, ?array $snapshot, string $targetScope, array $targetSnapshot,
        ?string $farmBoundaryHash, ?int $targetCycleId): string
    {
        $hash = $snapshot['boundary_hash'] ?? null;
        if ($scope === 'farm') {
            // A whole-farm record covers every part of the farm while the farm boundary is unchanged.
            // A farm that was not mapped then and is still not mapped is the same whole farm.
            return match (true) {
                $hash === null => $farmBoundaryHash === null ? 'applicable' : 'uncertain_area',
                $hash === $farmBoundaryHash => 'applicable',
                default => 'different_area',
            };
        }
        // A crop-area record is never reused for the whole farm (SRS §8.2, §9.2).
        if ($targetScope === 'farm') {
            return 'different_area';
        }
        if ($hash !== null) {
            return $hash === ($targetSnapshot['boundary_hash'] ?? null) ? 'applicable' : 'different_area';
        }

        // Without a drawn boundary, only this crop's own unchanged area is known to be the same area.
        $sameCrop = ($targetSnapshot['boundary_hash'] ?? null) === null
            && ($snapshot['source_crop_cycle_id'] ?? null) === $targetCycleId
            && ($snapshot['cultivated_area'] ?? null) === ($targetSnapshot['cultivated_area'] ?? null)
            && ($snapshot['area_unit'] ?? null) === ($targetSnapshot['area_unit'] ?? null);

        return $sameCrop ? 'applicable' : 'uncertain_area';
    }

    public function isApplicable(FarmerSoilAssessment $assessment): bool
    {
        return $this->applicability($assessment->area_scope, $assessment->area_snapshot) === 'applicable';
    }

    /** 'current_crop', 'farm' (a whole-farm record) or 'previous_crop'. */
    public function origin(FarmerSoilAssessment $assessment): string
    {
        return match (true) {
            $this->cycle !== null && $assessment->farm_crop_cycle_id === $this->cycle->id => 'current_crop',
            $assessment->area_scope === 'farm' => 'farm',
            default => 'previous_crop',
        };
    }
}
