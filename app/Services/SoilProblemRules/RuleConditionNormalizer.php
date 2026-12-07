<?php

namespace App\Services\SoilProblemRules;

use Illuminate\Support\Arr;

class RuleConditionNormalizer
{
    /**
     * The conditions as stored: the admin's arrangement and order, with only contract keys and integer ids.
     *
     * @param  array<string, mixed>  $conditions  already validated by RuleConditionValidator
     * @return array<string, mixed>
     */
    public function forStorage(array $conditions): array
    {
        return ['match' => $conditions['match'], 'groups' => array_map(fn (array $group): array => [
            'match' => $group['match'],
            'conditions' => array_map(fn (array $leaf): array => $leaf['source'] === 'assessment'
                ? ['source' => 'assessment', 'soil_assessment_type_id' => (int) $leaf['soil_assessment_type_id']]
                : Arr::only($leaf, ['source', 'parameter_code', 'operator', 'value']), $group['conditions']),
        ], $conditions['groups'])];
    }

    /**
     * Equal for logically identical arrangements, so "(Hard Soil) AND (Subsoil Hardpan)" matches one
     * All group [Hard Soil, Subsoil Hardpan] in any order. Used for duplicate detection; never stored.
     *
     * @param  array<string, mixed>  $conditions
     */
    public function signature(array $conditions): string
    {
        $root = $conditions['match'];
        $merged = [];
        $groups = [];
        foreach ($conditions['groups'] as $group) {
            $leaves = array_map($this->leafKey(...), $group['conditions']);
            // A one-condition group's match is irrelevant, and a group joined the same way as the root
            // simply extends it: (A AND B) AND C is A AND B AND C.
            if (count($leaves) === 1 || $group['match'] === $root) {
                array_push($merged, ...$leaves);
            } else {
                $groups[] = ['match' => $group['match'], 'leaves' => $this->sorted($leaves)];
            }
        }
        if ($merged !== []) {
            $groups[] = ['match' => count($merged) === 1 ? 'all' : $root, 'leaves' => $this->sorted($merged)];
        }
        usort($groups, fn (array $first, array $second): int => strcmp(json_encode($first), json_encode($second)));

        return json_encode(['match' => count($groups) === 1 ? 'all' : $root, 'groups' => $groups]);
    }

    /** @param  array<string, mixed>  $leaf */
    private function leafKey(array $leaf): string
    {
        return $leaf['source'] === 'assessment'
            ? 'assessment:'.(int) $leaf['soil_assessment_type_id']
            : implode(':', [$leaf['source'], $leaf['parameter_code'] ?? '', $leaf['operator'] ?? '', json_encode($leaf['value'] ?? null)]);
    }

    /**
     * @param  list<string>  $leaves
     * @return list<string>
     */
    private function sorted(array $leaves): array
    {
        sort($leaves, SORT_STRING);

        return $leaves;
    }
}
