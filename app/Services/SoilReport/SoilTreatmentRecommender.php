<?php

namespace App\Services\SoilReport;

use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Schema;

/**
 * Picks the treatments for each finding from the verified, active problem–treatment links of
 * published treatments. A link is used when its allowed evidence contains any evidence the finding
 * has. Each treatment is described once, under the first finding that uses it (its owner). Nothing is
 * held back: a treatment the farmer should check first carries an expert alert instead.
 */
class SoilTreatmentRecommender
{
    /** The order of the groups under a finding. */
    public const GROUP_ORDER = ['confirmation', 'primary', 'supportive', 'alternative', 'preventive'];

    /** The treatment needs a soil test, and no finding that uses it is supported by one. */
    public const NEEDS_SOIL_TEST = 'needs_soil_test';

    /** The treatment needs an expert's review. */
    public const NEEDS_EXPERT = 'needs_expert';

    /**
     * @param  list<array{soil_problem_id: int, evidence_all: list<string>}>  $findings  in display order
     * @return array{
     *     available: bool,
     *     groups: list<list<array{recommendation_type: string, treatment_ids: list<int>}>>,
     *     treatments: array<int, array{treatment: SoilTreatment, alert: ?string, owner_finding_index: int, helps_problem_ids: list<int>}>
     * }
     */
    public function recommend(array $findings): array
    {
        if (! Schema::hasTable('soil_treatments') || ! Schema::hasTable('soil_problem_treatments')) {
            return ['available' => false, 'groups' => array_fill(0, count($findings), []), 'treatments' => []];
        }
        $links = $findings === [] ? new Collection : $this->links(array_column($findings, 'soil_problem_id'))->groupBy('soil_problem_id');
        $groups = [];
        $treatments = [];
        foreach ($findings as $index => $finding) {
            $usable = $links->get($finding['soil_problem_id'], new Collection)
                ->filter(fn (SoilProblemTreatment $link): bool => array_intersect($link->allowed_evidence ?? [], $finding['evidence_all']) !== []);
            $groups[$index] = [];
            foreach (self::GROUP_ORDER as $type) {
                $group = $usable->where('recommendation_type', $type)->values();
                if ($group->isEmpty()) {
                    continue;
                }
                $ids = $group->map(fn (SoilProblemTreatment $link): int => (int) $link->soil_treatment_id)->all();
                $groups[$index][] = ['recommendation_type' => $type, 'treatment_ids' => $ids];
                foreach ($group as $link) {
                    $id = (int) $link->soil_treatment_id;
                    $treatments[$id] ??= ['treatment' => $link->soilTreatment, 'owner_finding_index' => $index, 'helps_problem_ids' => [], 'lab' => false];
                    $treatments[$id]['helps_problem_ids'][] = $finding['soil_problem_id'];
                    $treatments[$id]['lab'] = $treatments[$id]['lab'] || in_array('lab_supported', $finding['evidence_all'], true);
                }
            }
        }

        return ['available' => true, 'groups' => $groups, 'treatments' => array_map(fn (array $entry): array => [
            'treatment' => $entry['treatment'],
            'alert' => self::alert($entry['treatment']->requires_soil_test && ! $entry['lab'], $entry['treatment']->requires_expert_review),
            'owner_finding_index' => $entry['owner_finding_index'],
            'helps_problem_ids' => $entry['helps_problem_ids'],
        ], $treatments)];
    }

    /** A missing soil test outweighs an expert review: the soil test answers the question first. */
    public static function alert(bool $needsSoilTest, bool $needsExpert): ?string
    {
        return match (true) {
            $needsSoilTest => self::NEEDS_SOIL_TEST,
            $needsExpert => self::NEEDS_EXPERT,
            default => null,
        };
    }

    /**
     * Usable links ordered by sort_order then id, with each treatment's texts, images and eligible fertilizers.
     *
     * @param  list<int>  $problemIds
     * @return Collection<int, SoilProblemTreatment>
     */
    private function links(array $problemIds): Collection
    {
        return SoilProblemTreatment::query()->whereIn('soil_problem_id', $problemIds)
            ->where('verification_status', 'verified')->where('is_active', true)
            ->whereHas('soilTreatment', fn (Builder $treatments): Builder => $treatments->published())
            ->with(['soilTreatment.translations', 'soilTreatment.images',
                'soilTreatment.fertilizers' => fn (BelongsToMany $fertilizers): BelongsToMany => $fertilizers->published()
                    ->with(['translations', 'primaryImage'])->orderBy('fertilizers.id')])
            ->orderBy('sort_order')->orderBy('id')->get();
    }
}
