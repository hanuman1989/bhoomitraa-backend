<?php

namespace App\Services\SoilReport;

use App\Models\FarmerSoilAssessment;
use App\Models\FarmerSoilAssessmentResult;
use App\Models\Fertilizer;
use App\Models\SoilAssessmentType;
use App\Models\SoilProblem;
use App\Models\SoilTreatment;
use Illuminate\Support\Collection;

/**
 * Assembles the stored report snapshot from an assessment, its findings and their treatments.
 * Pure assembly: every text is copied in both languages so later admin edits never change a
 * saved version. Images are stored as paths and turned into URLs when the report is read.
 */
class SoilReportBuilder
{
    /** 2: every treatment has `advisory` and its full content; version 1 stored `locked` and only a summary for it. */
    public const SNAPSHOT_VERSION = 2;

    private const PRIORITY_ORDER = ['critical', 'high', 'medium', 'low'];

    private const EVIDENCE_ORDER = ['lab_supported', 'reported', 'suspected'];

    private const PROBLEM_CONTENT = ['short_description', 'possible_causes', 'crop_impact', 'identification_signs', 'confirmation_guidance'];

    private const TREATMENT_CONTENT = ['short_description', 'description', 'benefits', 'application_guidance', 'precautions', 'expected_improvement'];

    /**
     * Display order: priority (critical first), then evidence (lab supported, reported, suspected), then name.
     *
     * @template TFinding of array{soil_problem_id: int, evidence: string}
     *
     * @param  list<TFinding>  $findings
     * @param  Collection<int, SoilProblem>  $problems  keyed by id, with translations
     * @return list<TFinding>
     */
    public function orderFindings(array $findings, Collection $problems): array
    {
        $key = function (array $finding) use ($problems): array {
            $problem = $problems->get($finding['soil_problem_id']);

            return [$this->rank(self::PRIORITY_ORDER, $problem?->default_priority), $this->rank(self::EVIDENCE_ORDER, $finding['evidence']),
                mb_strtolower((string) SoilReportText::field($problem?->translations ?? collect(), 'name')[config('languages.default')]),
                $finding['soil_problem_id']];
        };
        usort($findings, fn (array $first, array $second): int => $key($first) <=> $key($second));

        return $findings;
    }

    /**
     * @param  Collection<int, SoilAssessmentType>  $catalog  every assessment option, with translations
     * @param  list<array{soil_problem_id: int, evidence: string, evidence_all: list<string>, matched_rules: list<array<string, mixed>>, supporting_option_ids: list<int>}>  $findings  in display order
     * @param  Collection<int, SoilProblem>  $problems  keyed by id, with translations
     * @param  array{available: bool, groups: list<list<array<string, mixed>>>, treatments: array<int, array<string, mixed>>}  $recommendations
     * @param  list<array{missing_categories: list<string>}>  $notEvaluated
     * @return array<string, mixed>
     */
    public function build(FarmerSoilAssessment $assessment, Collection $catalog, array $findings, Collection $problems,
        array $recommendations, array $notEvaluated): array
    {
        $options = $catalog->keyBy('id');
        $missing = array_merge([], ...array_column($notEvaluated, 'missing_categories'));

        return [
            'version' => self::SNAPSHOT_VERSION,
            'assessment' => [
                'id' => $assessment->id,
                'assessed_at' => $assessment->assessed_at->toIso8601String(),
                'area_scope' => $assessment->area_scope,
                'area_label' => SoilReportText::lang("soil_assessment.areas.{$assessment->area_scope}"),
                'answers' => array_map(fn (string $category): array => $this->answer($assessment, $category, $catalog), SoilAssessmentType::CATEGORIES),
            ],
            'findings' => array_map(fn (array $finding, int $index): array => $this->finding($finding, $problems->get($finding['soil_problem_id']),
                $options, $recommendations['groups'][$index] ?? []), $findings, array_keys($findings)),
            'treatments' => array_map(fn (array $entry): array => $this->treatment($entry), $recommendations['treatments']),
            'missing_categories' => array_values(array_intersect(SoilAssessmentType::CATEGORIES, $missing)),
            'treatments_available' => $recommendations['available'],
        ];
    }

    /**
     * One question and the farmer's answer, e.g. Soil Problems: "Hard Soil, Subsoil Hardpan".
     *
     * @param  Collection<int, SoilAssessmentType>  $catalog
     * @return array<string, mixed>
     */
    private function answer(FarmerSoilAssessment $assessment, string $category, Collection $catalog): array
    {
        $chosen = $assessment->results->where('assessment_type', $category)
            ->map(fn (FarmerSoilAssessmentResult $row): ?SoilAssessmentType => $catalog->first(fn (SoilAssessmentType $option): bool => $row->soil_assessment_type_id !== null
                ? $option->id === $row->soil_assessment_type_id
                : $option->assessment_type === $category && $option->slug === $row->other_type))
            ->filter()->values();
        $first = $chosen->first();

        return [
            'category' => $category,
            'label' => SoilReportText::lang("soil_assessment.steps.$category"),
            'value' => $chosen->isEmpty() ? SoilReportText::lang('soil_assessment.not_answered')
                : SoilReportText::join($chosen->map(fn (SoilAssessmentType $option): array => SoilReportText::field($option->translations, 'title'))->all()),
            'option_ids' => $chosen->pluck('id')->all(),
            'image_key' => $first === null ? null : "{$category}_{$first->slug}",
            'image' => $first?->image,
        ];
    }

    /**
     * @param  array{soil_problem_id: int, evidence: string, evidence_all: list<string>, matched_rules: list<array<string, mixed>>, supporting_option_ids: list<int>}  $finding
     * @param  Collection<int, SoilAssessmentType>  $options  keyed by id
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>
     */
    private function finding(array $finding, SoilProblem $problem, Collection $options, array $groups): array
    {
        return [
            'soil_problem_id' => $problem->id,
            'slug' => $problem->slug,
            'name' => SoilReportText::field($problem->translations, 'name'),
            'type' => $problem->problem_type,
            'priority' => $problem->default_priority,
            'evidence' => $finding['evidence'],
            'evidence_all' => $finding['evidence_all'],
            'matched_rules' => $finding['matched_rules'],
            'supporting_options' => collect($finding['supporting_option_ids'])->map(fn (int $id): ?SoilAssessmentType => $options->get($id))->filter()
                ->map(fn (SoilAssessmentType $option): array => ['id' => $option->id, 'category' => $option->assessment_type,
                    'name' => SoilReportText::field($option->translations, 'title'), 'image' => $option->image])->values()->all(),
            'content' => $this->texts($problem->translations, self::PROBLEM_CONTENT),
            'image' => $problem->image,
            'treatment_groups' => $groups,
        ];
    }

    /**
     * SHA-256 of the snapshot with associative keys sorted at every level and list order kept. The
     * snapshot holds no build time, so the same answers and knowledge give the same hash.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function canonicalHash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonical($snapshot), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    /**
     * Full content, images and products for every treatment; an information-only one is told apart
     * by `advisory` alone.
     *
     * @param  array{treatment: SoilTreatment, advisory: string, owner_finding_index: int, helps_problem_ids: list<int>}  $entry
     * @return array<string, mixed>
     */
    private function treatment(array $entry): array
    {
        $treatment = $entry['treatment'];

        return [
            'id' => $treatment->id,
            'slug' => $treatment->slug,
            'name' => SoilReportText::field($treatment->translations, 'name'),
            'type' => $treatment->treatment_type,
            'timing' => ['application_timing' => $treatment->application_timing, 'application_days' => $treatment->application_days],
            'requires_soil_test' => $treatment->requires_soil_test,
            'requires_expert_review' => $treatment->requires_expert_review,
            'advisory' => $entry['advisory'],
            'content' => $this->texts($treatment->translations, self::TREATMENT_CONTENT),
            'images' => $treatment->images->pluck('image')->values()->all(),
            // Product options only, never quantities.
            'fertilizer_options' => $treatment->fertilizers->map(fn (Fertilizer $fertilizer): array => ['id' => $fertilizer->id,
                'name' => SoilReportText::field($fertilizer->translations, 'name'), 'image' => $fertilizer->primaryImage?->image_path])->values()->all(),
            'owner_finding_index' => $entry['owner_finding_index'],
            'helps_problem_ids' => $entry['helps_problem_ids'],
        ];
    }

    /**
     * @param  Collection<int, mixed>  $translations
     * @param  list<string>  $fields
     * @return array<string, array<string, ?string>>
     */
    private function texts(Collection $translations, array $fields): array
    {
        $texts = [];
        foreach ($fields as $field) {
            $texts[$field] = SoilReportText::field($translations, $field);
        }

        return $texts;
    }

    /** @param  list<string>  $order */
    private function rank(array $order, ?string $value): int
    {
        $position = array_search($value, $order, true);

        return $position === false ? count($order) : $position;
    }
}
