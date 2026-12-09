<?php

namespace App\Services\SoilReport;

use App\Helpers\AreaHelper;
use App\Models\Farm;
use App\Models\FarmerSoilReport;
use App\Models\Region;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilTest\SoilTestClassifier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The report's 8 sections (SRS §6), assembled when the report is read from its snapshot and the
 * presented findings and treatments: header, basis, soil condition, problems, treatments,
 * fertilizer, next actions and technical details. Every section is always present; an empty one
 * carries `empty_state` instead of being left out. Texts are {"en", "hi"}.
 */
final class SoilReportSections
{
    public const ORDER = ['header', 'basis', 'soil_condition', 'problems', 'treatments', 'fertilizer', 'next_actions', 'technical'];

    /** Traffic light per rated status (prototype v5). */
    /**
     * Approved lights for the low/medium/high and deficient/sufficient scales. A scale with any other
     * status (the ICAR six classes, pH, EC) has no approved severity yet, so it shows no light.
     */
    private const LIGHTS = ['low' => 'red', 'medium' => 'yellow', 'high' => 'green', 'very_high' => 'yellow',
        'deficient' => 'red', 'sufficient' => 'green', 'excess' => 'red'];

    /** A problem of this priority shows a red light. */
    public const URGENT_PRIORITIES = ['high', 'critical'];

    /**
     * @param  array<string, mixed>  $presented  the report payload without its sections (SoilReportPresenter)
     * @return array<string, array<string, mixed>> keyed by section, in ORDER
     */
    public function build(FarmerSoilReport $report, SoilAssessmentContext $context, array $presented): array
    {
        $snapshot = $report->snapshot;
        // Version 1 and 2 reports were built before soil tests and fertilizer guidance.
        $legacy = ($snapshot['version'] ?? 1) < SoilReportBuilder::SNAPSHOT_VERSION;
        $basis = $legacy ? 'assessment_only' : SoilReportBuilder::basis($snapshot);
        $lab = $legacy ? null : $snapshot['lab'];
        $test = $this->testInfo($lab);
        $sections = [
            'header' => $this->header($report, $context, $test),
            'basis' => $this->basis($basis, $presented, $test, $lab, $legacy ? null : $snapshot['fertilizer']),
            'soil_condition' => $this->soilCondition($presented['answers'], $lab),
            'problems' => $this->problems($presented['findings'], $basis),
            'treatments' => $this->treatments($presented['findings'], $basis),
            'fertilizer' => $legacy ? $this->legacyFertilizer() : $this->fertilizer($snapshot['fertilizer'], $presented['treatments']),
            'next_actions' => $this->nextActions($report, $presented, $lab, $legacy),
            'technical' => $this->technical($report, $presented['findings'], $lab, $snapshot['fertilizer'] ?? null),
        ];
        $numbered = [];
        foreach (self::ORDER as $index => $key) {
            $numbered[$key] = ['number' => $index + 1, 'key' => $key, 'title' => SoilReportText::lang("soil_report.sections.$key.title"),
                'empty_state' => null, ...$sections[$key]];
        }

        return $numbered;
    }

    /** @return 'red'|'yellow' a problem's light by its priority */
    public static function problemLight(?string $priority): string
    {
        return in_array($priority, self::URGENT_PRIORITIES, true) ? 'red' : 'yellow';
    }

    /**
     * @param  array<string, mixed>|null  $test
     * @return array<string, mixed>
     */
    private function header(FarmerSoilReport $report, SoilAssessmentContext $context, ?array $test): array
    {
        $cycle = $context->cycle?->loadMissing('season.translations');
        $farm = $cycle?->farm ?? Farm::query()->find($context->farm->id);
        $district = $farm?->district_id === null ? null : Region::query()->with('translations')->find($farm->district_id);
        $area = $report->snapshot['context'] ?? ['area_scope' => $context->areaScope, 'cultivated_area' => $context->areaSnapshot['cultivated_area'],
            'area_unit' => $context->areaSnapshot['area_unit']];
        $assessedAt = $report->assessment?->assessed_at;

        return [
            'farm' => ['id' => $context->farm->id, 'name' => $context->farm->name],
            'crop' => $cycle === null ? null : ['id' => $cycle->crop_id, 'name' => SoilReportText::field($cycle->crop?->translations ?? collect(), 'name')],
            'variety' => $cycle?->cropVariety === null ? null : SoilReportText::field($cycle->cropVariety->translations, 'name'),
            'season' => $cycle?->season === null ? null : SoilReportText::field($cycle->season->translations, 'name'),
            'district' => $district === null ? null : SoilReportText::field($district->translations, 'name'),
            'area' => [
                'scope' => $area['area_scope'],
                'label' => SoilReportText::lang("soil_assessment.areas.{$area['area_scope']}"),
                'cultivated_area' => $area['cultivated_area'] === null ? null : (string) BigDecimal::of($area['cultivated_area'])->stripTrailingZeros(),
                'area_unit' => $area['area_unit'],
                'text' => $this->areaText($area['cultivated_area'], $area['area_unit']),
            ],
            'generated_at' => $report->generated_at->toIso8601String(),
            'generated_at_label' => SoilReportText::date($report->generated_at),
            'assessed_at' => $assessedAt?->toIso8601String(),
            'assessed_at_label' => $assessedAt === null ? SoilReportText::lang('soil_report.header.not_done') : SoilReportText::date($assessedAt),
            'soil_test' => $test,
            'soil_test_date_label' => $test['date_label'] ?? SoilReportText::lang('soil_report.header.not_available'),
        ];
    }

    /**
     * The soil test's date, age and area. Old means older than `soil_report.old_test_warning_months`:
     * a product setting for a warning line only; the test is still used.
     *
     * @param  array<string, mixed>|null  $lab
     * @return array<string, mixed>|null
     */
    private function testInfo(?array $lab): ?array
    {
        if ($lab === null) {
            return null;
        }
        $date = $lab['test_date'] === null ? null : CarbonImmutable::parse($lab['test_date'], config('crop_timeline.timezone'));
        $months = $date === null ? null : (int) $date->diffInMonths(CarbonImmutable::now(config('crop_timeline.timezone')));

        return [
            'soil_test_id' => $lab['soil_test_id'],
            'date' => $lab['test_date'],
            'date_label' => $date === null ? SoilReportText::lang('soil_report.header.date_unknown') : SoilReportText::date($date),
            'age_label' => match (true) {
                $months === null => null,
                $months < 24 => SoilReportText::lang('soil_report.age.months', ['count' => $months], $months),
                default => SoilReportText::lang('soil_report.age.years', ['count' => intdiv($months, 12)], intdiv($months, 12)),
            },
            'is_old' => $months !== null && $months >= (int) config('soil_report.old_test_warning_months'),
            'area_scope' => $lab['area_scope'],
            'area_label' => SoilReportText::lang("soil_assessment.areas.{$lab['area_scope']}"),
        ];
    }

    /**
     * @param  array<string, mixed>  $presented
     * @param  array<string, mixed>|null  $test
     * @param  array<string, mixed>|null  $lab
     * @param  array<string, mixed>|null  $guidance
     * @return array<string, mixed>
     */
    private function basis(string $basis, array $presented, ?array $test, ?array $lab, ?array $guidance): array
    {
        $dates = ['date' => $presented['assessed_at_label'], 'test_date' => $test['date_label'] ?? null];

        return [
            'basis' => $basis,
            'label' => SoilReportText::lang("soil_report.basis.labels.$basis"),
            'sentence' => SoilReportText::lang("soil_report.basis.sentences.$basis",
                fn (string $locale): array => array_map(fn (?array $date): ?string => $date[$locale] ?? null, $dates)),
            'soil_test_note' => $lab === null ? SoilReportText::lang('soil_report.basis.soil_test_optional') : null,
            'soil_test' => $this->soilTestUse($lab, $presented['findings'], $guidance),
        ];
    }

    /**
     * How the soil test took part: `none` (no test), `pending` (no value confirmed yet),
     * `not_comparable` (confirmed, but no value matches an approved standard) or `used`, with the
     * parts it actually changed: the soil condition, the problems (supporting or disagreeing) and
     * the fertilizer rows.
     *
     * @param  array<string, mixed>|null  $lab
     * @param  list<array<string, mixed>>  $findings  presented
     * @param  array<string, mixed>|null  $guidance
     * @return array<string, mixed>
     */
    private function soilTestUse(?array $lab, array $findings, ?array $guidance): array
    {
        $results = collect($lab['results'] ?? []);
        $usedFor = array_keys(array_filter([
            'soil_condition' => $results->contains('state', SoilTestClassifier::CLASSIFIED),
            'problems' => collect($findings)->contains(fn (array $finding): bool => $finding['supporting_lab'] !== [] || $finding['contradicting_lab'] !== []),
            'fertilizer' => collect($guidance['nutrients'] ?? [])->contains('basis', SoilFertilizerGuidance::SOIL_TEST),
        ]));
        $state = match (true) {
            $lab === null => 'none',
            $usedFor !== [] => 'used',
            $results->contains('confirmed', true) => 'not_comparable',
            default => 'pending',
        };

        return [
            'state' => $state,
            'confirmed_count' => $results->where('confirmed', true)->count(),
            'classified_count' => $results->where('state', SoilTestClassifier::CLASSIFIED)->count(),
            'pending_count' => $results->where('state', SoilReportBuilder::PENDING)->count(),
            'used_for' => $usedFor,
            'label' => match ($state) {
                'none' => null,
                'used' => SoilReportText::lang('soil_report.basis.soil_test_use.used', fn (string $locale): array => [
                    'parts' => SoilReportText::join(array_map(fn (string $part): array => SoilReportText::lang("soil_report.basis.soil_test_use.parts.$part"), $usedFor))[$locale]]),
                default => SoilReportText::lang("soil_report.basis.soil_test_use.$state"),
            },
        ];
    }

    /**
     * The six answers and one card per lab parameter: the rated status with a light, or not
     * tested, waiting for confirmation, or not comparable with the reason.
     *
     * @param  list<array<string, mixed>>  $answers
     * @param  array<string, mixed>|null  $lab
     * @return array<string, mixed>
     */
    private function soilCondition(array $answers, ?array $lab): array
    {
        $results = collect($lab['results'] ?? []);
        $untested = array_diff(array_keys(SoilTestClassifier::ruleStatuses()), $results->pluck('parameter_code')->all());
        $definitions = $lab['standards'] ?? [];
        $cards = [...$results->map(fn (array $result): array => $this->labCard($result, $definitions))->all(),
            ...($lab === null ? [] : array_map(fn (string $code): array => $this->labCard(['parameter_code' => $code, 'state' => 'not_tested'], []), array_values($untested)))];

        return [
            'answers' => $answers,
            'answers_empty_state' => $answers === [] ? SoilReportText::lang('soil_report.sections.soil_condition.empty_state.no_assessment') : null,
            'lab' => $cards,
            'lab_empty_state' => $lab === null ? SoilReportText::lang('soil_report.sections.soil_condition.empty_state.not_tested') : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, array<string, mixed>>  $definitions  the snapshot's standards (SoilReportBuilder::lab())
     * @return array<string, mixed>
     */
    private function labCard(array $result, array $definitions): array
    {
        $state = $result['state'];
        $classified = $state === SoilTestClassifier::CLASSIFIED;
        $unit = $result['unit_code'] ?? null;

        return [
            'parameter_code' => $result['parameter_code'],
            'label' => SoilReportText::lang("soil_test.parameters.{$result['parameter_code']}.label"),
            'state' => $state,
            'value_label' => ! isset($result['reported_value']) ? null : SoilReportText::each(fn (string $locale): string => trim($result['reported_value'].' '
                .($unit === null || $unit === 'unitless' ? '' : __("soil_test.units.$unit", [], $locale)))),
            'status' => $result['status'] ?? null,
            'status_label' => $classified ? SoilReportText::lang("soil_report.lab_statuses.{$result['status']}")
                : SoilReportText::lang("soil_report.soil_condition.states.$state"),
            'light' => $classified ? self::light($result['status'], $definitions[$result['standard_code']] ?? null) : 'grey',
            'reason' => $result['reason'] ?? null,
            'reason_label' => ($result['reason'] ?? null) === null ? null : self::reasonLabel($result['reason']),
            'standard_code' => $result['standard_code'] ?? null,
        ];
    }

    /**
     * The light of a classified status, or null when its scale has no approved severity (LIGHTS).
     * A report saved before definitions were kept is judged by the status alone.
     *
     * @param  array<string, mixed>|null  $definition
     */
    private static function light(string $status, ?array $definition): ?string
    {
        $scale = $definition === null ? [$status] : array_column($definition['classification_ranges'], 'status');

        return array_diff($scale, array_keys(self::LIGHTS)) === [] ? self::LIGHTS[$status] : null;
    }

    /** @return array<string, string> e.g. "Could not compare: test method not known" */
    public static function reasonLabel(string $reason): array
    {
        return SoilReportText::lang('soil_report.soil_condition.could_not_compare', fn (string $locale): array => [
            'reason' => __("soil_report.soil_condition.reasons.$reason", [], $locale)]);
    }

    /**
     * The findings without their treatment groups: the treatments section lists those, and each
     * treatment card is in the report's `treatments` once. A finding the soil test disagrees with
     * stays, marked `requires_confirmation` with its `lab_note`.
     *
     * @param  list<array<string, mixed>>  $findings  presented
     * @return array<string, mixed>
     */
    private function problems(array $findings, string $basis): array
    {
        return [
            'findings' => array_map(fn (array $finding): array => Arr::except($finding, 'treatment_groups'), $findings),
            'empty_state' => $findings !== [] ? null
                : SoilReportText::lang('soil_report.sections.problems.empty_state.'.($basis === 'limited' ? 'no_evidence' : 'none_found')),
        ];
    }

    /**
     * Treatments grouped by problem. Each item points at a card in the report's `treatments`; a
     * treatment is described once, under its first problem, and referenced elsewhere.
     *
     * @param  list<array<string, mixed>>  $findings  presented
     * @return array<string, mixed>
     */
    private function treatments(array $findings, string $basis): array
    {
        $byProblem = [];
        foreach ($findings as $finding) {
            if ($finding['treatment_groups'] === []) {
                continue;
            }
            $byProblem[] = ['soil_problem_id' => $finding['soil_problem_id'], 'name' => $finding['name'],
                'groups' => array_map(fn (array $group): array => ['recommendation_type' => $group['recommendation_type'], 'label' => $group['label'],
                    'items' => array_map(fn (array $item): array => ['treatment_id' => $item['treatment_id'], 'reference' => $item['reference']], $group['items'])],
                    $finding['treatment_groups'])];
        }

        return [
            'by_problem' => $byProblem,
            'empty_state' => $byProblem !== [] ? null : SoilReportText::lang('soil_report.sections.treatments.empty_state.'.match (true) {
                $basis === 'limited' => 'no_evidence',
                $findings === [] => 'no_problems',
                default => 'none_available',
            }),
        ];
    }

    /**
     * Version 1 and 2 reports have no fertilizer guidance: the farmer updates the report to see it.
     *
     * @return array<string, mixed>
     */
    private function legacyFertilizer(): array
    {
        return ['state' => 'update_needed', 'states' => [], 'warning' => null, 'soil_test_rows' => [], 'general_rows' => [], 'unavailable' => [],
            'nutrient_products' => [], 'products' => [], ...$this->productQuantity(), 'timing' => null, 'existing_plans' => null,
            'update_report' => true, 'empty_state' => SoilReportText::lang('soil_report.fertilizer.update_needed')];
    }

    /**
     * Soil-test rows, General rows (shown apart, with the warning) and unavailable nutrients; the
     * products that contain the needed nutrients (alternatives, no amount); the products linked to
     * the report's treatments, once each and kept apart from the crop's needs; the crop's timeline
     * fertilizer activities; and what the farmer already planned. `states` says at a glance which
     * parts are available (see the frontend contract in docs/soil-report).
     *
     * @param  array<string, mixed>  $guidance  SoilFertilizerGuidance
     * @param  array<int, array<string, mixed>>  $treatments  presented cards keyed by id
     * @return array<string, mixed>
     */
    private function fertilizer(array $guidance, array $treatments): array
    {
        $available = $guidance['state'] === 'available';
        $rows = collect($available ? $guidance['nutrients'] : [])->map(fn (array $nutrient): array => $this->nutrientRow($nutrient, $guidance['crop_area']));
        $general = $rows->where('basis', SoilFertilizerGuidance::GENERAL)->values();
        $nutrientProducts = array_map(fn (array $product): array => $this->nutrientProduct($product), $guidance['products'] ?? []);
        $treatmentProducts = $this->products($treatments);
        $activities = $guidance['timeline_activities'] ?? [];
        $warning = $guidance['warning'] ?? null;

        return [
            'state' => $guidance['state'],
            'states' => array_keys(array_filter([
                'approved_quantity_available' => $rows->contains(fn (array $row): bool => $row['row_id'] !== null),
                'product_info_only' => $nutrientProducts !== [] || $treatmentProducts !== [],
                'quantity_unavailable' => $available,
                'timing_unavailable' => $available && $activities === [],
                'lab_confirmation_required' => $warning !== null || collect($treatmentProducts)->contains('conditional', true),
                'expert_review_required' => $warning !== null || collect($treatments)->contains('requires_expert_review', true),
                'conflicting' => $guidance['state'] === 'conflicting',
            ])),
            'recommendation_id' => $guidance['recommendation_id'] ?? null,
            'warning' => match ($warning) {
                'full' => ['title' => SoilReportText::lang('soil_report.fertilizer.warning_title'), 'text' => SoilReportText::lang('soil_report.fertilizer.warning')],
                'partial' => ['title' => SoilReportText::lang('soil_report.fertilizer.warning_title'), 'text' => SoilReportText::lang('soil_report.fertilizer.warning_partial',
                    fn (string $locale): array => ['nutrients' => SoilReportText::join($general->pluck('label')->all())[$locale]])],
                default => null,
            },
            'soil_test_rows' => $rows->where('basis', SoilFertilizerGuidance::SOIL_TEST)->values()->all(),
            'general_rows' => $general->all(),
            'unavailable' => $rows->where('basis', SoilFertilizerGuidance::UNAVAILABLE)->values()->all(),
            'crop_total_note' => $available ? $this->cropTotalNote($rows, $guidance['crop_area']) : null,
            'nutrient_products' => $nutrientProducts,
            'nutrient_products_note' => $nutrientProducts === [] ? null : SoilReportText::lang('soil_report.fertilizer.products_note'),
            'products' => $treatmentProducts,
            ...$this->productQuantity(),
            'timing' => $available ? $this->fertilizerTiming($activities) : null,
            'existing_plans' => $available ? ['items' => $guidance['existing_plans'] ?? [],
                'note' => SoilReportText::lang('soil_report.fertilizer.existing.not_subtracted')] : null,
            'update_report' => false,
            'empty_state' => match ($guidance['state']) {
                'available' => null,
                'no_crop' => SoilReportText::lang('soil_report.fertilizer.select_crop'),
                default => SoilReportText::lang("soil_report.fertilizer.unavailable.{$guidance['state']}"),
            },
        ];
    }

    /**
     * Product amounts are never calculated: no approved rule allocates a nutrient amount to products.
     *
     * @return array{product_quantity: array{state: string, reason: string}, product_amount_note: array<string, string>}
     */
    private function productQuantity(): array
    {
        return ['product_quantity' => ['state' => 'unavailable', 'reason' => 'no_approved_allocation_rule'],
            'product_amount_note' => SoilReportText::lang('soil_report.fertilizer.product_amount_unavailable')];
    }

    /**
     * @param  array<string, mixed>  $product  from SoilFertilizerGuidance
     * @return array<string, mixed>
     */
    private function nutrientProduct(array $product): array
    {
        return [
            ...$product,
            'composition_label' => SoilReportText::each(fn (string $locale): string => implode(', ', array_map(fn (array $content): string => trans(
                'soil_report.fertilizer.composition_item', ['nutrient' => $content['nutrient_code'], 'value' => $content['content_value'],
                    'unit' => __("soil_report.fertilizer.content_units.{$content['content_unit_code']}", [], $locale)], $locale), $product['composition']))),
            'supplies_label' => SoilReportText::lang('soil_report.fertilizer.supplies', fn (string $locale): array => [
                'nutrients' => SoilReportText::join(array_map(fn (string $code): array => SoilReportText::lang("fertilizers.nutrient_codes.$code"), $product['supplies']))[$locale]]),
        ];
    }

    /**
     * The crop's timeline fertilizer activities, or "timing requires confirmation" when it has none.
     * The timeline never says which nutrient to apply when, so nothing is split.
     *
     * @param  list<array<string, mixed>>  $activities
     * @return array<string, mixed>
     */
    private function fertilizerTiming(array $activities): array
    {
        return [
            'state' => $activities === [] ? 'requires_confirmation' : 'timeline',
            'activities' => array_map(fn (array $activity): array => [...$activity,
                'window_label' => $activity['start_date'] === null ? null : SoilReportText::lang('soil_report.fertilizer.timing.window', fn (string $locale): array => [
                    'from' => SoilReportText::date(CarbonImmutable::parse($activity['start_date']))[$locale],
                    'to' => SoilReportText::date(CarbonImmutable::parse($activity['end_date'] ?? $activity['start_date']))[$locale]]),
            ], $activities),
            'note' => SoilReportText::lang($activities === [] ? 'soil_report.fertilizer.timing.requires_confirmation' : 'soil_report.fertilizer.timing.no_split'),
        ];
    }

    /**
     * @param  array<string, mixed>  $nutrient
     * @param  array{cultivated_area: ?string, area_unit: ?string}  $cropArea
     * @return array<string, mixed>
     */
    private function nutrientRow(array $nutrient, array $cropArea): array
    {
        $row = $nutrient['row'];
        $code = $nutrient['nutrient_code'];
        $label = SoilReportText::lang("fertilizers.nutrient_codes.$code");
        $total = $row['crop_total'] ?? null;

        return [
            'nutrient_code' => $code,
            'label' => $label,
            'basis' => $nutrient['basis'],
            'basis_label' => SoilReportText::lang("soil_report.fertilizer.basis.{$nutrient['basis']}"),
            'row_id' => $row['id'] ?? null,
            'soil_status' => $row['soil_status'] ?? null,
            'status_label' => $nutrient['lab'] === null ? null : SoilReportText::lang("soil_report.lab_statuses.{$nutrient['lab']['status']}"),
            'standard_code' => $row['soil_test_standard_code'] ?? null,
            // The standard the lab value was compared with, also when its row could not be used.
            'compared_standard_code' => $nutrient['standard_code'] ?? null,
            'recommended_quantity' => $row['recommended_quantity'] ?? null,
            'unit_code' => $row['unit_code'] ?? null,
            'area_unit_code' => $row['area_unit_code'] ?? null,
            'quantity_label' => $row === null ? null : SoilReportText::lang('soil_report.fertilizer.quantity', fn (string $locale): array => [
                'quantity' => $row['recommended_quantity'], 'unit' => __("soil_report.fertilizer.units.{$row['unit_code']}", [], $locale),
                'area_unit' => __("soil_report.fertilizer.area_units.{$row['area_unit_code']}", [], $locale)]),
            // An explicit zero is an approved "none needed"; a missing row is never zero.
            'none_needed' => $row !== null && BigDecimal::of($row['recommended_quantity'])->isZero(),
            'none_needed_label' => $row !== null && BigDecimal::of($row['recommended_quantity'])->isZero() ? SoilReportText::lang('soil_report.fertilizer.none_needed') : null,
            'crop_total' => $total,
            'crop_total_label' => $total === null ? null : SoilReportText::lang('soil_report.fertilizer.crop_total', fn (string $locale): array => [
                'area' => $this->areaText($cropArea['cultivated_area'], $cropArea['area_unit'])[$locale],
                'total' => (string) BigDecimal::of($total)->toScale(2, RoundingMode::HALF_UP)->stripTrailingZeros(),
                'unit' => __("soil_report.fertilizer.units.{$row['unit_code']}", [], $locale)]),
            'reason' => $nutrient['reason'],
            // The unclassified reason (e.g. basis_mismatch) or the level without a row (e.g. low).
            'reason_detail' => $nutrient['reason_detail'],
            'reason_label' => $nutrient['reason'] === null ? null : $this->fertilizerReason($nutrient['reason'], $nutrient['reason_detail']),
        ];
    }

    /**
     * Why no row has a total for the crop's area: the area is not known, or its unit has no
     * approved conversion (AreaHelper). Null when the totals are shown.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array{cultivated_area: ?string, area_unit: ?string}  $cropArea
     * @return array<string, string>|null
     */
    private function cropTotalNote(Collection $rows, array $cropArea): ?array
    {
        $shown = $rows->whereNotNull('row_id');
        if ($shown->isEmpty() || $shown->contains(fn (array $row): bool => $row['crop_total'] !== null)) {
            return null;
        }
        if ($cropArea['cultivated_area'] === null) {
            return SoilReportText::lang('soil_report.fertilizer.no_crop_total.unknown_area');
        }

        return SoilReportText::lang('soil_report.fertilizer.no_crop_total.unsupported_unit',
            ['area' => (string) BigDecimal::of($cropArea['cultivated_area'])->stripTrailingZeros().' '.$cropArea['area_unit']]);
    }

    /** @return array<string, string> why a nutrient shows its General row or nothing */
    private function fertilizerReason(string $reason, ?string $detail): array
    {
        return match ($reason) {
            'unclassified' => self::reasonLabel((string) $detail),
            'no_status_row' => SoilReportText::lang('soil_report.fertilizer.reasons.no_status_row',
                fn (string $locale): array => ['status' => __("soil_report.lab_statuses.$detail", [], $locale)]),
            default => SoilReportText::lang("soil_report.fertilizer.reasons.$reason"),
        };
    }

    /**
     * Products linked to the report's treatments, once each. A product is conditional only when
     * every treatment that links it needs a soil test first. Never a dose.
     *
     * @param  array<int, array<string, mixed>>  $treatments
     * @return list<array<string, mixed>>
     */
    private function products(array $treatments): array
    {
        $products = [];
        foreach ($treatments as $treatment) {
            foreach ($treatment['fertilizer_options'] as $option) {
                $products[$option['id']] ??= [...$option, 'treatment_ids' => [], 'treatment_names' => [], 'conditional' => true];
                $products[$option['id']]['treatment_ids'][] = $treatment['treatment_id'];
                $products[$option['id']]['treatment_names'][] = $treatment['name'];
                $products[$option['id']]['conditional'] = $products[$option['id']]['conditional'] && $treatment['conditional'];
            }
        }

        return array_values(array_map(fn (array $product): array => [
            ...Arr::except($product, 'treatment_names'),
            'for_label' => SoilReportText::lang('soil_report.for_problems', fn (string $locale): array => [
                'problems' => SoilReportText::join($product['treatment_names'])[$locale]]),
            'conditional_label' => SoilReportText::lang($product['conditional'] ? 'soil_report.fertilizer.product_conditional' : 'soil_report.fertilizer.product_usable'),
        ], $products));
    }

    /**
     * What the farmer can do next. Adding a soil test is always optional.
     *
     * @param  array<string, mixed>  $presented
     * @param  array<string, mixed>|null  $lab
     * @return array<string, mixed>
     */
    private function nextActions(FarmerSoilReport $report, array $presented, ?array $lab, bool $legacy): array
    {
        $pending = count(array_filter($lab['results'] ?? [], fn (array $result): bool => $result['state'] === SoilReportBuilder::PENDING));
        $action = fn (string $key, bool $available, string $label, array $extra = []): array => ['key' => $key, 'available' => $available,
            'label' => SoilReportText::lang("soil_report.next_actions.$label"), ...$extra];

        return ['actions' => [
            $action('add_soil_test', $lab === null, 'add_soil_test', ['optional' => true]),
            $action('review_soil_test', $lab !== null, 'review_soil_test', ['pending_count' => $pending]),
            $action('new_assessment', true, $report->assessment === null ? 'do_assessment' : 'new_assessment'),
            $action('update_report', $presented['can_regenerate'], 'update_report',
                ['highlight' => $presented['newer_evidence_available'] || $legacy]),
            $action('ask_expert', true, 'ask_expert'),
        ]];
    }

    /**
     * The measurements, rules and recommendation behind the report; the screen keeps it collapsed.
     *
     * @param  list<array<string, mixed>>  $findings  presented
     * @param  array<string, mixed>|null  $lab
     * @param  array<string, mixed>|null  $guidance
     * @return array<string, mixed>
     */
    private function technical(FarmerSoilReport $report, array $findings, ?array $lab, ?array $guidance): array
    {
        $codes = array_filter(array_unique([...array_column($lab['results'] ?? [], 'standard_code'),
            ...array_column(array_column($guidance['nutrients'] ?? [], 'row'), 'soil_test_standard_code')]));

        return [
            'collapsed' => true,
            'measurements' => $lab['results'] ?? [],
            'matched_rules' => array_map(fn (array $finding): array => ['soil_problem_id' => $finding['soil_problem_id'], 'evidence' => $finding['evidence'],
                'evidence_all' => $finding['evidence_all'], 'sources' => $finding['sources'], 'rules' => $finding['matched_rules'],
                'supporting_lab' => $finding['supporting_lab'], 'contradicting_lab' => $finding['contradicting_lab']], $findings),
            'standards' => array_values(array_map(fn (string $code): array => $this->standardReference($code, $lab['standards'] ?? []), $codes)),
            'recommendation' => ($guidance['recommendation_id'] ?? null) === null ? null : ['id' => $guidance['recommendation_id'],
                'rows_used' => array_values(array_filter(array_map(fn (array $nutrient): ?array => $nutrient['row'] === null ? null : ['nutrient_code' => $nutrient['nutrient_code'],
                    'row_id' => $nutrient['row']['id'], 'soil_status' => $nutrient['row']['soil_status'], 'standard_code' => $nutrient['row']['soil_test_standard_code']],
                    $guidance['nutrients'])))],
            'engine_version' => $report->engine_version,
            'snapshot_version' => $report->snapshot['version'] ?? 1,
            'generated_at' => $report->generated_at->toIso8601String(),
        ];
    }

    /**
     * A standard the report used or named, always with the same keys: from the report's own snapshot
     * when it kept the definition (the meaning at the time); else from the retired configuration,
     * which never changes; else only the citation of the current standard, whose definition may have
     * changed since the report was made (definition fields null).
     *
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array<string, mixed>
     */
    private function standardReference(string $code, array $definitions): array
    {
        $fields = ['unit_code', 'reporting_basis', 'test_method', 'classification_ranges'];
        $definition = $definitions[$code] ?? null;
        if ($definition !== null) {
            return ['code' => $code, 'source' => $definition['source_title'], 'source_reference' => $definition['source_reference'],
                ...Arr::only($definition, [...$fields, 'fingerprint']), 'retired' => false];
        }
        $standard = SoilTestClassifier::standard($code);
        $retired = $standard === null ? SoilTestClassifier::retiredStandard($code) : null;
        $sources = $retired === null ? 'soil_test_standards.sources.' : 'soil_test_standards_archive.sources.';
        $frozen = $retired === null ? [] : [...Arr::only($retired, $fields), 'fingerprint' => SoilTestClassifier::fingerprint($retired)];

        return ['code' => $code, 'source' => config($sources.(($standard ?? $retired)['source'] ?? '').'.title'),
            'source_reference' => ($standard ?? $retired)['source_reference'] ?? null,
            ...array_fill_keys([...$fields, 'fingerprint'], null), ...$frozen, 'retired' => $retired !== null];
    }

    /** @return array<string, string>|null e.g. "1.36 Acre"; null when the area is not known */
    private function areaText(?string $area, ?string $unit): ?array
    {
        $canonical = AreaHelper::canonicalUnit($unit);
        if ($area === null || $canonical === null) {
            return null;
        }
        $value = (string) BigDecimal::of($area)->stripTrailingZeros();
        $labels = AreaHelper::units()[$canonical];

        return SoilReportText::each(fn (string $locale): string => $value.' '.($labels["label_$locale"] ?? $labels['label']));
    }
}
