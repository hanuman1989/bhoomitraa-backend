<?php

namespace App\Services\SoilAssessment;

use Closure;
use Illuminate\Validation\Rule;

/**
 * The Soil Assessment option registry (config/soil_assessment.php + lang/{en,hi}/soil_assessment.php):
 * step order, fields, selection modes, codes, labels and image keys. Also converts Soil Problems
 * between the codes the UI sends and what is stored.
 */
final class SoilAssessmentOptions
{
    public const REVIEW_STEP = 7;

    /** Soil Problems: "no_problem" is a UI code stored as []; "unknown" is stored as ["unknown"]. */
    public const NO_PROBLEM = 'no_problem';

    public const UNKNOWN = 'unknown';

    /** Codes that cannot be combined with any other choice on a multiple-choice question. */
    public const EXCLUSIVE = [self::NO_PROBLEM, self::UNKNOWN];

    /** Steps 5 and 6 describe the current condition: reusing them needs a confirmation. */
    public const CONFIRMED_FIELDS = ['soil_moisture', 'soil_problems'];

    /** @return list<string> the six answer fields in step order */
    public static function fields(): array
    {
        return array_keys(config('soil_assessment.questions'));
    }

    public static function fieldForStep(int $step): ?string
    {
        return self::fields()[$step - 1] ?? null;
    }

    public static function stepFor(string $field): int
    {
        return (int) array_search($field, self::fields(), true) + 1;
    }

    public static function isMultiple(string $field): bool
    {
        return config("soil_assessment.questions.$field.mode") === 'multiple';
    }

    public static function needsConfirmation(string $field): bool
    {
        return in_array($field, self::CONFIRMED_FIELDS, true);
    }

    /** @return list<string> */
    public static function codes(string $field): array
    {
        return config("soil_assessment.questions.$field.options", []);
    }

    /**
     * The questions for the read payload, display-ready in the request locale. Cards, banners and
     * history show English and Hindi together (SRS §2.1), so each text also comes in the other
     * language as `other_*`, like the timeline's `other_title`.
     *
     * @return list<array<string, mixed>>
     */
    public static function questions(): array
    {
        $other = self::otherLocale();

        return array_map(fn (string $field): array => [
            'step' => self::stepFor($field),
            'field' => $field,
            'mode' => config("soil_assessment.questions.$field.mode"),
            'title' => __("soil_assessment.steps.$field"),
            'other_title' => __("soil_assessment.steps.$field", [], $other),
            'question' => __("soil_assessment.questions.$field"),
            'other_question' => __("soil_assessment.questions.$field", [], $other),
            'confirmation' => self::needsConfirmation($field) ? __("soil_assessment.confirmations.$field") : null,
            'other_confirmation' => self::needsConfirmation($field) ? __("soil_assessment.confirmations.$field", [], $other) : null,
            'exclusive_codes' => self::isMultiple($field) ? self::EXCLUSIVE : [],
            'options' => array_map(fn (string $code): array => [
                'code' => $code, 'label' => __("soil_assessment.options.$field.$code"),
                'other_label' => __("soil_assessment.options.$field.$code", [], $other), 'image' => "{$field}_{$code}",
            ], self::codes($field)),
        ], self::fields());
    }

    /** The supported language that is not the request's (Hindi for English and the reverse). */
    public static function otherLocale(): string
    {
        $locale = app()->getLocale();

        return collect(array_keys(config('languages.supported')))->first(fn (string $code): bool => $code !== $locale) ?? $locale;
    }

    /**
     * UI codes to the stored value. Soil Problems keeps option order, so equal answers compare equal.
     *
     * @param  string|list<string>|null  $answer
     * @return string|list<string>|null
     */
    public static function toStored(string $field, string|array|null $answer): string|array|null
    {
        if ($answer === null || ! self::isMultiple($field)) {
            return $answer;
        }
        if ($answer === [self::NO_PROBLEM]) {
            return [];
        }

        return array_values(array_intersect(self::codes($field), $answer));
    }

    /**
     * A stored value to the codes the UI shows: Soil Problems [] is "No Problem".
     *
     * @return string|list<string>|null
     */
    public static function toUi(string $field, mixed $stored): string|array|null
    {
        if ($stored === null || ! self::isMultiple($field)) {
            return $stored;
        }

        return $stored === [] ? [self::NO_PROBLEM] : array_values($stored);
    }

    /**
     * One answer for display: the UI value and its label in the request and the other language
     * ("Not answered" when there is none).
     *
     * @return array{value: string|list<string>|null, label: string, other_label: string}
     */
    public static function answer(string $field, mixed $stored): array
    {
        $value = self::toUi($field, $stored);
        $label = fn (?string $locale): string => match (true) {
            $value === null => __('soil_assessment.not_answered', [], $locale),
            is_array($value) => implode(', ', array_map(fn (string $code): string => self::label($field, $code, $locale), $value)),
            default => self::label($field, $value, $locale),
        };

        return ['value' => $value, 'label' => $label(null), 'other_label' => $label(self::otherLocale())];
    }

    /**
     * All six answers for display, keyed by field in step order.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, array{value: string|list<string>|null, label: string, other_label: string}>
     */
    public static function answers(array $stored): array
    {
        $answers = [];
        foreach (self::fields() as $field) {
            $answers[$field] = self::answer($field, $stored[$field] ?? null);
        }

        return $answers;
    }

    /**
     * Rules for one answer in UI codes. Soil Problems is a list of distinct codes in which
     * "no_problem" and "unknown" stand alone; pair with answerItemRules() for its items.
     *
     * @return list<mixed>
     */
    public static function answerRules(string $field): array
    {
        if (! self::isMultiple($field)) {
            return ['string', Rule::in(self::codes($field))];
        }

        return ['array', 'list', 'min:1', function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            $exclusive = is_array($value) && count($value) > 1 ? array_values(array_intersect(self::EXCLUSIVE, $value)) : [];
            if ($exclusive !== []) {
                $fail(__('soil_assessment.validation.problems_exclusive', ['option' => __("soil_assessment.options.$field.{$exclusive[0]}")]));
            }
        }];
    }

    /** @return list<mixed> */
    public static function answerItemRules(string $field): array
    {
        return ['string', 'distinct:strict', Rule::in(self::codes($field))];
    }

    /** @return array<string, string> custom messages for the rules above, for the attribute `$key` */
    public static function answerMessages(string $key): array
    {
        $invalid = __('soil_assessment.validation.answer_invalid');
        // Per rule, so the exclusive-codes rule keeps its own message.
        $messages = array_fill_keys(["$key.string", "$key.in", "$key.array", "$key.list", "$key.min", "$key.*.in", "$key.*.string"], $invalid);

        return [...$messages, "$key.*.distinct" => __('soil_assessment.validation.answer_duplicate')];
    }

    /** An explicit "Don't know" (or Soil Problems ["unknown"]). */
    public static function isUnknown(mixed $stored): bool
    {
        return $stored === self::UNKNOWN || $stored === [self::UNKNOWN];
    }

    private static function label(string $field, string $code, ?string $locale = null): string
    {
        return __("soil_assessment.options.$field.$code", [], $locale);
    }
}
