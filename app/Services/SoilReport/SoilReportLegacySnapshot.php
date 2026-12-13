<?php

namespace App\Services\SoilReport;

use App\Services\SoilAssessment\SoilAssessmentContext;

/**
 * Reads a snapshot saved before version 4 in the version 4 shape, with what it holds:
 * - every version: findings and treatments; `advisory` (v2–v3) or `locked` (v1) becomes the alert;
 * - version 3 also: the soil test and the fertilizer guidance;
 * - versions 1–2: no soil test, and fertilizer guidance that asks to update the report.
 * Missing texts stay null. The report then shows a notice to update it (SoilReportPresenter).
 */
final class SoilReportLegacySnapshot
{
    /** How versions 2–3 marked a treatment that needed a soil test first. */
    private const INFORMATION_ONLY = 'information_only';

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  SoilAssessmentContext|null  $context  supplies the area of versions 1–2; null where the area is not shown (summaries)
     * @return array<string, mixed>
     */
    public static function upgrade(array $snapshot, ?SoilAssessmentContext $context): array
    {
        $version = (int) ($snapshot['version'] ?? 1);

        return [
            ...$snapshot,
            'context' => $snapshot['context'] ?? ($context === null ? null : ['farm_id' => $context->farm->id, 'farm_crop_cycle_id' => $context->cycle?->id,
                'area_scope' => $snapshot['assessment']['area_scope'] ?? $context->areaScope,
                'cultivated_area' => $context->areaSnapshot['cultivated_area'], 'area_unit' => $context->areaSnapshot['area_unit']]),
            'lab' => $version >= 3 ? $snapshot['lab'] : null,
            'findings' => array_map(fn (array $finding): array => [
                'supporting_options' => [], 'supporting_lab' => [], 'contradicting_lab' => [], 'sources' => ['assessment'], 'treatment_groups' => [],
                'evidence_all' => [$finding['evidence']], 'matched_rules' => [], 'content' => [], ...$finding,
            ], $snapshot['findings'] ?? []),
            'treatments' => array_map(fn (array $treatment): array => [
                'timing' => ['application_timing' => null, 'application_days' => null], 'images' => [], 'fertilizer_options' => [], 'content' => [],
                'helps_problem_ids' => [], 'owner_finding_index' => 0, 'requires_expert_review' => false,
                ...$treatment, 'alert' => self::alert($treatment),
            ], $snapshot['treatments'] ?? []),
            'treatments_available' => $snapshot['treatments_available'] ?? true,
            'fertilizer' => $version >= 3 ? $snapshot['fertilizer'] : ['state' => 'update_needed'],
        ];
    }

    /** @param  array<string, mixed>  $treatment */
    private static function alert(array $treatment): ?string
    {
        $needsSoilTest = ($treatment['advisory'] ?? null) === self::INFORMATION_ONLY || ($treatment['locked'] ?? false);

        return SoilTreatmentRecommender::alert($needsSoilTest, (bool) ($treatment['requires_expert_review'] ?? false));
    }
}
