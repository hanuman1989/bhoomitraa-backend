<?php

namespace App\Services\SoilReport;

use App\Helpers\AreaHelper;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\Fertilizer;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use App\Models\FertilizerRecommendationNutrient;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilTest\SoilTestClassifier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Fertilizer guidance for the Soil Health Report: the crop's one applicable recommendation and,
 * for each nutrient, the one row to show.
 *
 * - Soil test: the confirmed lab value, rated by the nutrient's current standard, has a row of that
 *   standard for its status.
 * - General: otherwise the nutrient's General row, with the reason.
 * - Unavailable: no row to show, with the reason ("ask expert").
 *
 * Quantities are copied exactly as approved and never added together; an explicit zero means
 * "not needed", a missing row is not zero. Products are alternatives ("use any one") listed by
 * their composition, never with an amount: no approved rule turns a nutrient amount into a product
 * amount. Timing comes only from the crop's own timeline. Read-only.
 */
final class SoilFertilizerGuidance
{
    public const SOIL_TEST = 'soil_test';

    public const GENERAL = 'general';

    public const UNAVAILABLE = 'unavailable';

    /** Several products for one need are alternatives: the farmer uses any one of them. */
    public const ANY_ONE = 'any_one';

    /** Timeline smart actions that mark a fertilizer activity (config/crop_timeline.php). */
    private const FERTILIZER_ACTIONS = ['fertilizer_recommendation', 'fertilizer_record'];

    /** Product-owner precaution lines (lang soil_report.fertilizer.precautions) in display order; no fertilizer stores its own yet. */
    private const PRECAUTIONS = ['urea_lime', 'seed_contact', 'urea_moisture'];

    /** How many crop products of one nutrient the screen shows before "More options". Nothing is hidden from the response. */
    public const VISIBLE_PRODUCTS = 3;

    /** Content in this unit is compared first; other units are listed after it (they cannot be compared). */
    private const RANKED_CONTENT_UNIT = 'percent_ww';

    /**
     * @param  array{crop_id?: int, crop_variety_id?: ?int, season_id?: ?int, irrigation_condition?: ?string, region_ids?: list<int>}  $crop  [] for the whole farm
     * @param  list<array<string, mixed>>|null  $labResults  the report's lab results (with `confirmed`); null without a soil test
     * @return array<string, mixed>
     */
    public function forContext(SoilAssessmentContext $context, array $crop, ?array $labResults): array
    {
        $cycle = $context->cycle;
        if ($cycle === null) {
            return ['state' => 'no_crop'];
        }
        $candidates = FertilizerRecommendation::query()->applicableTo($crop, $crop['region_ids'])->with('nutrients')->orderBy('id')->get();
        $chosen = FertilizerRecommendation::mostSpecific($candidates);
        if ($chosen->count() !== 1) {
            return ['state' => $chosen->isEmpty() ? 'no_recommendation' : 'conflicting', 'recommendation_ids' => $chosen->modelKeys()];
        }
        $recommendation = $chosen->first();
        $rows = $recommendation->nutrients->groupBy('nutrient_code');
        $codes = array_values(array_intersect(FertilizerRecommendationNutrient::CODES, [...$rows->keys()->all(), ...$this->testedNutrients($labResults)]));
        $nutrients = array_map(fn (string $code): array => $this->nutrient($code, $rows->get($code, collect()), $labResults, $cycle), $codes);

        return [
            'state' => 'available',
            'recommendation_id' => $recommendation->id,
            'nutrients' => $nutrients,
            'crop_area' => ['cultivated_area' => $this->exact($cycle->cultivated_area), 'area_unit' => $cycle->area_unit],
            'products' => $this->products($nutrients),
            'timeline_activities' => $this->timelineActivities($cycle),
        ];
    }

    /**
     * The fertilizer ids the farmer is shown, once each: crop products and treatment products.
     *
     * @param  array<string, mixed>  $guidance  as stored in the snapshot
     * @param  list<array<string, mixed>>  $treatments  the snapshot's treatments
     * @return list<int>
     */
    public static function fertilizerIds(array $guidance, array $treatments): array
    {
        $crop = $guidance['state'] === 'available' ? array_column($guidance['products'] ?? [], 'id') : [];
        $treatment = array_merge([], ...array_map(fn (array $entry): array => array_column($entry['fertilizer_options'] ?? [], 'id'), $treatments));

        return array_values(array_unique(array_map('intval', [...$crop, ...$treatment])));
    }

    /**
     * The report's "Which fertilizer to use" section. The expert alert is always there; crop advice
     * only with one applicable recommendation; treatment products always; precautions only for the
     * products shown.
     *
     * @param  array<string, mixed>  $guidance  as stored in the snapshot
     * @param  array<string, array<string, mixed>>  $standards  the snapshot's lab standard definitions
     * @param  array<int, array<string, mixed>>  $treatments  presented treatment cards keyed by id
     * @param  list<array<string, mixed>>  $snapshotTreatments  the snapshot's treatments (slugs of treatments and their products)
     * @param  Closure(?string): ?string  $imageUrl  a fertilizer image path as a URL, null when the file is gone
     * @return array<string, mixed>
     */
    public function section(array $guidance, array $standards, array $treatments, array $snapshotTreatments, Closure $imageUrl): array
    {
        $available = $guidance['state'] === 'available';
        $nutrients = $available ? $guidance['nutrients'] : [];
        $activities = $guidance['timeline_activities'] ?? [];
        $cropProducts = $available ? $this->cropProducts($guidance, $imageUrl) : [];
        $treatmentProducts = $this->treatmentProducts($treatments);

        return [
            'available' => $available,
            'reason' => $available ? null : $this->unavailableReason($guidance['state']),
            'expert_alert' => ['title' => SoilReportText::lang('soil_report.fertilizer.expert_alert.title'),
                'text' => SoilReportText::lang('soil_report.fertilizer.expert_alert.text')],
            'basis_note' => $this->basisNote($nutrients),
            'nutrients' => array_map(fn (array $nutrient): array => $this->nutrientRow($nutrient, $guidance['crop_area'], $standards), $nutrients),
            'crop_products' => $cropProducts,
            'treatment_products' => $treatmentProducts,
            'timing' => $available ? array_map(fn (array $activity): array => $this->timingItem($activity), $activities) : [],
            'timing_note' => ! $available ? null
                : SoilReportText::lang($activities === [] ? 'soil_report.fertilizer.timing.requires_confirmation' : 'soil_report.fertilizer.timing.no_split'),
            'precautions' => array_map(fn (string $line): array => SoilReportText::lang("soil_report.fertilizer.precautions.$line"),
                $this->precautionLines($cropProducts !== [] || $treatmentProducts !== [], $this->shownFertilizerSlugs($guidance, $cropProducts, $snapshotTreatments),
                    array_column($snapshotTreatments, 'slug'))),
        ];
    }

    /**
     * The precautions that apply to what is shown, in display order: seed contact for any product,
     * the urea lines only with a urea product, and urea with lime only when a lime treatment is in
     * the report too. Nothing is shown without any product. A snapshot saved before product slugs
     * were kept ($fertilizerSlugs null) cannot tell urea apart, so it keeps all three lines.
     *
     * @param  list<string>|null  $fertilizerSlugs  slugs of the products shown; null when the snapshot has none
     * @param  list<?string>  $treatmentSlugs  slugs of the report's treatments
     * @return list<string>
     */
    private function precautionLines(bool $anyProduct, ?array $fertilizerSlugs, array $treatmentSlugs): array
    {
        if (! $anyProduct) {
            return [];
        }
        if ($fertilizerSlugs === null) {
            return self::PRECAUTIONS;
        }
        $urea = array_intersect($fertilizerSlugs, config('soil_report.urea_fertilizer_slugs')) !== [];
        $lime = array_intersect($treatmentSlugs, config('soil_report.lime_treatment_slugs')) !== [];
        $applies = ['urea_lime' => $urea && $lime, 'seed_contact' => $anyProduct, 'urea_moisture' => $urea];

        return array_values(array_filter(self::PRECAUTIONS, fn (string $line): bool => $applies[$line]));
    }

    /**
     * Slugs of the shown products: crop products in a group and every treatment product. Null when
     * a shown product has no slug, as in a snapshot saved before slugs were stored.
     *
     * @param  array<string, mixed>  $guidance
     * @param  list<array<string, mixed>>  $cropProducts
     * @param  list<array<string, mixed>>  $snapshotTreatments
     * @return list<string>|null
     */
    private function shownFertilizerSlugs(array $guidance, array $cropProducts, array $snapshotTreatments): ?array
    {
        $shownIds = array_column(array_merge([], ...array_column($cropProducts, 'items')), 'fertilizer_id');
        $crop = array_filter($guidance['products'] ?? [], fn (array $product): bool => in_array($product['id'], $shownIds, true));
        $shown = [...$crop, ...array_merge([], ...array_column($snapshotTreatments, 'fertilizer_options'))];
        $slugs = array_column($shown, 'slug');

        return count($slugs) === count($shown) ? $slugs : null;
    }

    /** @return array<string, string> why there is no crop advice */
    private function unavailableReason(string $state): array
    {
        return match ($state) {
            'no_crop' => SoilReportText::lang('soil_report.fertilizer.select_crop'),
            'update_needed' => SoilReportText::lang('soil_report.fertilizer.update_needed'),
            default => SoilReportText::lang("soil_report.fertilizer.unavailable.$state"),
        };
    }

    /**
     * Where the advice comes from: all general, all soil test, or mixed (naming the general nutrients).
     *
     * @param  list<array<string, mixed>>  $nutrients
     * @return array<string, string>|null
     */
    private function basisNote(array $nutrients): ?array
    {
        $general = array_values(array_filter($nutrients, fn (array $nutrient): bool => $nutrient['basis'] === self::GENERAL));
        $soilTest = array_filter($nutrients, fn (array $nutrient): bool => $nutrient['basis'] === self::SOIL_TEST);

        return match (true) {
            $general === [] && $soilTest === [] => null,
            $soilTest === [] => SoilReportText::lang('soil_report.fertilizer.basis_notes.general'),
            $general === [] => SoilReportText::lang('soil_report.fertilizer.basis_notes.soil_test'),
            default => SoilReportText::lang('soil_report.fertilizer.basis_notes.mixed', fn (string $locale): array => ['nutrients' => SoilReportText::join(
                array_map(fn (array $nutrient): array => SoilReportText::lang("fertilizers.nutrient_codes.{$nutrient['nutrient_code']}"), $general))[$locale]]),
        };
    }

    /**
     * One nutrient as the farmer reads it: the crop-area total, "not needed" for an explicit zero,
     * or "ask expert" without an approved row.
     *
     * @param  array<string, mixed>  $nutrient
     * @param  array{cultivated_area: ?string, area_unit: ?string}  $cropArea
     * @param  array<string, array<string, mixed>>  $standards
     * @return array<string, mixed>
     */
    private function nutrientRow(array $nutrient, array $cropArea, array $standards): array
    {
        $row = $nutrient['row'];
        $lab = $nutrient['lab'];
        $level = $lab === null ? null : SoilReportText::lang("soil_report.lab_statuses.{$lab['status']}");
        $notNeeded = $row !== null && BigDecimal::of($row['recommended_quantity'])->isZero();

        return [
            'nutrient' => $nutrient['nutrient_code'],
            'name' => SoilReportText::lang("fertilizers.nutrient_codes.{$nutrient['nutrient_code']}"),
            'basis' => $nutrient['basis'],
            'basis_label' => match ($nutrient['basis']) {
                self::SOIL_TEST => SoilReportText::lang('soil_report.fertilizer.your_soil', fn (string $locale): array => ['level' => $level[$locale]]),
                self::GENERAL => SoilReportText::lang('soil_report.fertilizer.general_advice'),
                default => null,
            },
            'level' => $level,
            'light' => $lab === null ? null : SoilReportPresenter::light($lab['status'], $standards[$lab['standard_code']] ?? null),
            'crop_total' => $row['crop_total'] ?? null,
            'crop_total_label' => $row === null ? null : $this->amountLabel($row, $cropArea, $notNeeded),
            'not_needed' => $notNeeded,
            'unavailable_label' => $row === null ? SoilReportText::lang('soil_report.fertilizer.ask_expert') : null,
        ];
    }

    /**
     * "82.6 kg for your 1.36 Acre"; the approved rate ("80 kg per hectare") when the crop area is not
     * known or its unit has no approved conversion; "Not needed" for an explicit zero.
     *
     * @param  array<string, mixed>  $row
     * @param  array{cultivated_area: ?string, area_unit: ?string}  $cropArea
     * @return array<string, string>
     */
    private function amountLabel(array $row, array $cropArea, bool $notNeeded): array
    {
        $area = SoilReportText::area($cropArea['cultivated_area'], $cropArea['area_unit']);
        if ($notNeeded) {
            return SoilReportText::lang('soil_report.fertilizer.not_needed');
        }
        if ($row['crop_total'] === null || $area === null) {
            return SoilReportText::lang('soil_report.fertilizer.quantity', fn (string $locale): array => ['quantity' => $row['recommended_quantity'],
                'unit' => __("soil_report.fertilizer.units.{$row['unit_code']}", [], $locale),
                'area_unit' => __("soil_report.fertilizer.area_units.{$row['area_unit_code']}", [], $locale)]);
        }

        return SoilReportText::lang('soil_report.fertilizer.crop_total', fn (string $locale): array => [
            'total' => (string) BigDecimal::of($row['crop_total'])->toScale(2, RoundingMode::HALF_UP)->stripTrailingZeros(),
            'unit' => __("soil_report.fertilizer.units.{$row['unit_code']}", [], $locale), 'area' => $area[$locale]]);
    }

    /**
     * Per needed nutrient, the products that give it, as alternatives. A nutrient without any
     * published product is left out.
     *
     * @param  array<string, mixed>  $guidance
     * @param  Closure(?string): ?string  $imageUrl
     * @return list<array<string, mixed>>
     */
    private function cropProducts(array $guidance, Closure $imageUrl): array
    {
        $groups = [];
        foreach ($this->neededCodes($guidance['nutrients']) as $code) {
            $products = $this->rankedFor($code, array_filter($guidance['products'], fn (array $product): bool => in_array($code, $product['supplies'], true)));
            if ($products === []) {
                continue;
            }
            $visible = min(self::VISIBLE_PRODUCTS, count($products));
            $groups[] = ['nutrient' => $code, 'label' => $this->forLabel(SoilReportText::lang("fertilizers.nutrient_codes.$code")), 'choice' => self::ANY_ONE,
                'items' => array_map(fn (array $product): array => $this->cropProduct($product, $code, $imageUrl), $products),
                'visible_count' => $visible, 'more_label' => $this->moreLabel(count($products) - $visible)];
        }

        return $groups;
    }

    /**
     * All the products that give a nutrient, the highest content of it first; equal content keeps
     * the lower fertilizer id first. Content in another unit than % w/w cannot be compared with it
     * and comes after.
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private function rankedFor(string $code, array $products): array
    {
        usort($products, function (array $first, array $second) use ($code): int {
            [$firstUnit, $firstContent] = $this->contentOf($first, $code);
            [$secondUnit, $secondContent] = $this->contentOf($second, $code);

            return ($firstUnit !== self::RANKED_CONTENT_UNIT) <=> ($secondUnit !== self::RANKED_CONTENT_UNIT)
                ?: $secondContent->compareTo($firstContent)
                ?: $first['id'] <=> $second['id'];
        });

        return $products;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{0: ?string, 1: BigDecimal} the unit and content of one nutrient in a product's composition
     */
    private function contentOf(array $product, string $code): array
    {
        $content = collect($product['composition'])->firstWhere('nutrient_code', $code);

        return [$content['content_unit_code'] ?? null, BigDecimal::of($content['content_value'] ?? '0')];
    }

    /** @return array<string, string>|null "See 2 more options" for the products after the visible ones */
    private function moreLabel(int $hidden): ?array
    {
        return $hidden <= 0 ? null : SoilReportText::lang('soil_report.fertilizer.more_options', ['count' => $hidden], $hidden);
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  Closure(?string): ?string  $imageUrl
     * @return array<string, mixed>
     */
    private function cropProduct(array $product, string $gives, Closure $imageUrl): array
    {
        $alsoGives = array_values(array_diff(array_column(array_filter($product['composition'],
            fn (array $content): bool => BigDecimal::of($content['content_value'])->isPositive()), 'nutrient_code'), [$gives]));

        return [
            'fertilizer_id' => $product['id'],
            'name' => $product['name'],
            'image_url' => $imageUrl($product['image']),
            'gives' => $gives,
            'also_gives' => $alsoGives,
            'also_gives_label' => $alsoGives === [] ? null : SoilReportText::lang('soil_report.fertilizer.also_gives', fn (string $locale): array => [
                'nutrients' => SoilReportText::join(array_map(fn (string $code): array => SoilReportText::lang("fertilizers.nutrient_codes.$code"), $alsoGives))[$locale]]),
            ...$this->noAmount(),
        ];
    }

    /**
     * The fertilizers of each treatment that has some, with the treatment's alert.
     *
     * @param  array<int, array<string, mixed>>  $treatments  presented cards keyed by id
     * @return list<array<string, mixed>>
     */
    private function treatmentProducts(array $treatments): array
    {
        $groups = [];
        foreach ($treatments as $card) {
            if ($card['fertilizers']['items'] === []) {
                continue;
            }
            $groups[] = ['treatment_id' => $card['treatment_id'], 'name' => $card['name'], 'label' => $this->forLabel($card['name']), 'choice' => self::ANY_ONE,
                'items' => array_map(fn (array $item): array => [...$item, ...$this->noAmount()], $card['fertilizers']['items']),
                'alert' => $card['alert'], 'alert_text' => $card['alert_text']];
        }

        return $groups;
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array<string, mixed>
     */
    private function timingItem(array $activity): array
    {
        return [...Arr::only($activity, ['activity_id', 'title', 'stage', 'start_date', 'end_date']),
            'window_label' => $activity['start_date'] === null ? null : SoilReportText::lang('soil_report.fertilizer.timing.window', fn (string $locale): array => [
                'from' => SoilReportText::date(CarbonImmutable::parse($activity['start_date']))[$locale],
                'to' => SoilReportText::date(CarbonImmutable::parse($activity['end_date'] ?? $activity['start_date']))[$locale]])];
    }

    /**
     * @param  array<string, ?string>  $name
     * @return array<string, string> "For Zinc (Zn)"
     */
    private function forLabel(array $name): array
    {
        return SoilReportText::lang('soil_report.fertilizer.for', fn (string $locale): array => ['name' => $name[$locale]]);
    }

    /** @return array{amount: null, amount_label: array<string, string>} product amounts are never calculated */
    private function noAmount(): array
    {
        return ['amount' => null, 'amount_label' => SoilReportText::lang('soil_report.fertilizer.amount_label')];
    }

    /**
     * Nutrients the crop needs: an approved, non-zero row is shown.
     *
     * @param  list<array<string, mixed>>  $nutrients
     * @return list<string>
     */
    private function neededCodes(array $nutrients): array
    {
        return array_values(array_column(array_filter($nutrients, fn (array $nutrient): bool => $nutrient['row'] !== null
            && ! BigDecimal::of($nutrient['row']['recommended_quantity'])->isZero()), 'nutrient_code'));
    }

    /**
     * The one row a nutrient shows and why, with the standard used or tried.
     *
     * @param  Collection<int, FertilizerRecommendationNutrient>  $rows
     * @param  list<array<string, mixed>>|null  $labResults
     * @return array<string, mixed>
     */
    private function nutrient(string $code, Collection $rows, ?array $labResults, FarmCropCycle $cycle): array
    {
        $choice = $this->soilTestRow($code, $rows->where('soil_status', '!=', 'general'), $labResults);
        if ($choice['row'] !== null) {
            return ['nutrient_code' => $code, 'basis' => self::SOIL_TEST, 'reason' => null, 'reason_detail' => null,
                'standard_code' => $choice['standard_code'], 'lab' => $choice['lab'], 'row' => $this->row($choice['row'], $cycle)];
        }
        $general = $rows->firstWhere('soil_status', 'general');

        return ['nutrient_code' => $code, 'basis' => $general === null ? self::UNAVAILABLE : self::GENERAL,
            'reason' => $rows->isEmpty() ? 'no_rows' : $choice['reason'], 'reason_detail' => $choice['detail'],
            'standard_code' => $choice['standard_code'], 'lab' => null, 'row' => $general === null ? null : $this->row($general, $cycle)];
    }

    /**
     * The soil-test row for the status the report rated the nutrient's parameter with. The parameter
     * is the one of the nutrient's linked All India standard (parameterOf()); without an active,
     * verified one the nutrient uses its General row. A row matches by parameter and status: its
     * standard must be one of the parameter's standards (nitrogen_in for N), and its soil status the
     * lab status. So a value rated "low" by a state standard uses the recommendation's "low"
     * quantity. A row whose code no standard has any more is never used.
     *
     * @param  Collection<int, FertilizerRecommendationNutrient>  $rows  the nutrient's soil-test rows
     * @param  list<array<string, mixed>>|null  $labResults  rated by the report (SoilReportBuilder::lab())
     * @return array{row: ?FertilizerRecommendationNutrient, lab: ?array<string, string>, reason: ?string, detail: ?string, standard_code: ?string}
     */
    private function soilTestRow(string $nutrientCode, Collection $rows, ?array $labResults): array
    {
        if ($rows->isEmpty()) {
            return self::miss('no_soil_test_rows');
        }
        $parameterCode = self::parameterOf($nutrientCode);
        if ($parameterCode === null) {
            return self::miss('no_linked_standard');
        }
        $rows = $rows->filter(fn (FertilizerRecommendationNutrient $row): bool => SoilTestClassifier::findByCode((string) $row->soil_test_standard_code)?->parameter_code === $parameterCode);
        if ($rows->isEmpty()) {
            return self::miss('retired_standard');
        }
        if ($labResults === null) {
            return self::miss('no_soil_test');
        }
        $result = collect($labResults)->firstWhere('parameter_code', $parameterCode);
        if ($result === null) {
            return self::miss('not_tested');
        }
        if (! $result['confirmed']) {
            return self::miss('pending');
        }
        if ($result['state'] !== SoilTestClassifier::CLASSIFIED) {
            return self::miss('unclassified', $result['reason'] ?? 'no_standard', $result['standard_code']);
        }
        $row = $rows->firstWhere('soil_status', $result['status']);
        if ($row === null) {
            // The status is known but has no approved row: the General row is never shown as if it were for this status.
            return self::miss('no_status_row', $result['status'], $result['standard_code']);
        }

        return ['row' => $row, 'lab' => ['parameter_code' => $parameterCode, 'status' => $result['status'], 'standard_code' => $result['standard_code']],
            'reason' => null, 'detail' => null, 'standard_code' => $result['standard_code']];
    }

    /**
     * The lab parameter whose rating picks a nutrient's soil-test row: the parameter of the nutrient's
     * linked All India standard, active and verified (nitrogen for N through nitrogen_in), resolved
     * from the database links as in the admin form. Null when there is none, or more than one.
     */
    private static function parameterOf(string $nutrientCode): ?string
    {
        ['code' => $code, 'reason' => $reason] = FertilizerRecommendationNutrient::standardFor($nutrientCode);

        return $reason === null ? SoilTestClassifier::findByCode((string) $code)?->parameter_code : null;
    }

    /** @return array{row: null, lab: null, reason: string, detail: ?string, standard_code: ?string} */
    private static function miss(string $reason, ?string $detail = null, ?string $standardCode = null): array
    {
        return ['row' => null, 'lab' => null, 'reason' => $reason, 'detail' => $detail, 'standard_code' => $standardCode];
    }

    /**
     * Nutrients the soil test measured with an approved standard, so a nutrient the recommendation
     * has no row for is still listed as unavailable: those whose linked All India standard
     * (parameterOf()) belongs to a rated parameter.
     *
     * @param  list<array<string, mixed>>|null  $labResults
     * @return list<string>
     */
    private function testedNutrients(?array $labResults): array
    {
        $measured = array_column(array_filter($labResults ?? [], fn (array $result): bool => $result['confirmed']), 'parameter_code');
        $rated = array_intersect($measured, array_keys(SoilTestClassifier::ruleStatuses()));

        return array_values(array_filter(FertilizerRecommendationNutrient::doseCodes(), fn (string $code): bool => in_array(self::parameterOf($code), $rated, true)));
    }

    /**
     * The approved row as stored, with its total for the crop's own area when the crop's unit
     * converts to the row's area unit (AreaHelper). Never the whole farm's area.
     *
     * @return array<string, mixed>
     */
    private function row(FertilizerRecommendationNutrient $row, FarmCropCycle $cycle): array
    {
        $area = AreaHelper::convert($cycle->cultivated_area === null ? null : (string) $cycle->cultivated_area, $cycle->area_unit, $row->area_unit_code);
        $quantity = $this->exact($row->recommended_quantity);

        return [
            'id' => $row->id,
            'soil_status' => $row->soil_status,
            'soil_test_standard_code' => $row->soil_test_standard_code,
            'recommended_quantity' => $quantity,
            'unit_code' => $row->unit_code,
            'area_unit_code' => $row->area_unit_code,
            'crop_total' => $area === null ? null : (string) BigDecimal::of($quantity)->multipliedBy($area)->stripTrailingZeros(),
        ];
    }

    /**
     * Published products that contain a nutrient the crop needs (a shown, non-zero row), with
     * their full composition. They are alternatives: never added up, never allocated, no amount.
     *
     * @param  list<array<string, mixed>>  $nutrients
     * @return list<array<string, mixed>>
     */
    private function products(array $nutrients): array
    {
        $needed = $this->neededCodes($nutrients);
        if ($needed === []) {
            return [];
        }
        $order = array_flip(FertilizerNutrient::CODES);

        return Fertilizer::query()->published()
            ->whereHas('nutrients', fn (Builder $content): Builder => $content->whereIn('nutrient_code', $needed)->where('content_value', '>', 0))
            ->with(['translations', 'primaryImage', 'nutrients'])->orderBy('fertilizers.id')->get()
            ->map(function (Fertilizer $fertilizer) use ($needed, $order): array {
                $composition = $fertilizer->nutrients->sortBy(fn (FertilizerNutrient $content): int => $order[$content->nutrient_code] ?? PHP_INT_MAX)->values();

                return [
                    'id' => $fertilizer->id,
                    'slug' => $fertilizer->slug,
                    'name' => SoilReportText::field($fertilizer->translations, 'name'),
                    'image' => $fertilizer->primaryImage?->image_path,
                    'composition' => $composition->map(fn (FertilizerNutrient $content): array => ['nutrient_code' => $content->nutrient_code,
                        'content_value' => $this->exact($content->content_value), 'content_unit_code' => $content->content_unit_code])->all(),
                    'supplies' => array_values(array_intersect($needed, $composition->filter(fn (FertilizerNutrient $content): bool => BigDecimal::of((string) $content->content_value)
                        ->isPositive())->pluck('nutrient_code')->all())),
                ];
            })->all();
    }

    /**
     * The crop's own timeline activities for fertilizer, with their current window (as rescheduled)
     * and the planned one. The timeline does not say which nutrient goes when, so no split is made.
     *
     * @return list<array<string, mixed>>
     */
    private function timelineActivities(FarmCropCycle $cycle): array
    {
        return $cycle->activities()->with(['template.translations', 'template.cropStage.translations'])
            ->orderBy('start_date')->orderBy('id')->get()
            ->filter(fn (FarmCropActivity $activity): bool => array_intersect(self::FERTILIZER_ACTIONS, $activity->template?->smart_actions ?? []) !== [])
            ->map(fn (FarmCropActivity $activity): array => [
                'activity_id' => $activity->id,
                'title' => SoilReportText::field($activity->template->translations, 'title'),
                'stage' => $activity->template->cropStage === null ? null : SoilReportText::field($activity->template->cropStage->translations, 'name'),
                'start_date' => $activity->start_date?->toDateString(),
                'end_date' => $activity->end_date?->toDateString(),
                'planned_start_date' => $activity->planned_start_date?->toDateString(),
                'planned_end_date' => $activity->planned_end_date?->toDateString(),
                'status' => $activity->status,
            ])->values()->all();
    }

    /** A stored decimal without its padding zeros ("80.0000" → "80"); the value is unchanged. */
    private function exact(mixed $value): ?string
    {
        return $value === null ? null : (string) BigDecimal::of((string) $value)->stripTrailingZeros();
    }
}
