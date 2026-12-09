<?php

namespace App\Services\SoilProblemRules;

use App\Models\SoilAssessmentType;
use Illuminate\Support\Collection;

/** The rule as readable English and Hindi text, plus tokens for the dialog's preview. */
class RuleExpressionFormatter
{
    /**
     * Brackets wrap a group only when it has more than one condition and the rule has more than one group.
     *
     * @param  array<string, mixed>  $conditions
     * @param  Collection<int, SoilAssessmentType>  $options  keyed by id
     * @return array{en: string, hi: string, tokens: list<array<string, mixed>>}
     */
    public function format(array $conditions, Collection $options): array
    {
        $tokens = [];
        $bracketed = count($conditions['groups']) > 1;
        foreach ($conditions['groups'] as $index => $group) {
            if ($index > 0) {
                $tokens[] = $this->operator($conditions['match']);
            }
            $wrap = $bracketed && count($group['conditions']) > 1;
            if ($wrap) {
                $tokens[] = ['type' => 'bracket', 'value' => '('];
            }
            foreach ($group['conditions'] as $position => $leaf) {
                if ($position > 0) {
                    $tokens[] = $this->operator($group['match']);
                }
                $tokens[] = $this->leaf($leaf, $options);
            }
            if ($wrap) {
                $tokens[] = ['type' => 'bracket', 'value' => ')'];
            }
        }

        return ['en' => $this->text($tokens, 'en'), 'hi' => $this->text($tokens, 'hi'), 'tokens' => $tokens];
    }

    /**
     * A soil-test condition in words, e.g. "Nitrogen (N) is Low".
     *
     * @param  array{parameter_code: string, value: string}  $leaf
     */
    public static function labLabel(array $leaf, string $locale): string
    {
        return __('soil_problem_rules.lab_condition', [
            'parameter' => __("soil_test.parameters.{$leaf['parameter_code']}.label", [], $locale),
            'status' => __("fertilizer_recommendations.labels.{$leaf['value']}", [], $locale),
        ], $locale);
    }

    /** @return array{type: string, value: string} */
    private function operator(string $match): array
    {
        return ['type' => 'operator', 'value' => $match === 'all' ? 'AND' : 'OR'];
    }

    /**
     * @param  array<string, mixed>  $leaf
     * @param  Collection<int, SoilAssessmentType>  $options
     * @return array<string, mixed>
     */
    private function leaf(array $leaf, Collection $options): array
    {
        if ($leaf['source'] === 'soil_test') {
            return ['type' => 'soil_test', 'parameter_code' => $leaf['parameter_code'], 'value' => $leaf['value'],
                'label' => self::labLabel($leaf, 'en'), 'label_hi' => self::labLabel($leaf, 'hi')];
        }
        $id = (int) $leaf['soil_assessment_type_id'];
        $option = $options->get($id);
        $missing = __('soil_problem_rules.missing_option', ['id' => $id], 'en');

        return ['type' => 'option', 'id' => $id, 'label' => $option?->translation('en')?->title ?? $missing,
            'label_hi' => $option?->translation('hi')?->title ?? __('soil_problem_rules.missing_option', ['id' => $id], 'hi')];
    }

    /** @param  list<array<string, mixed>>  $tokens */
    private function text(array $tokens, string $locale): string
    {
        $words = array_map(fn (array $token): string => match ($token['type']) {
            'operator' => __('soil_problem_rules.operators.'.$token['value'], [], $locale),
            'bracket' => $token['value'],
            default => $locale === 'en' ? $token['label'] : $token['label_hi'],
        }, $tokens);

        return str_replace(['( ', ' )'], ['(', ')'], implode(' ', $words));
    }
}
