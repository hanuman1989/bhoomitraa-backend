<?php

namespace App\Services\SoilAssessment;

use App\Http\Resources\SoilAssessmentTypeResource;
use App\Models\SoilAssessmentType;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;

/**
 * Fixed question semantics with a request-local database catalog for codes, labels and images.
 * Legacy response codes are derived from normalized results for existing clients.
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
        return SoilAssessmentType::CATEGORIES;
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
        return $field === 'soil_problems';
    }

    public static function needsConfirmation(string $field): bool
    {
        return in_array($field, self::CONFIRMED_FIELDS, true);
    }

    /** @return list<string> */
    public static function codes(string $field): array
    {
        return self::catalog()->where('assessment_type', $field)->where('status', true)->pluck('slug')->all();
    }

    /** One bilingual catalog query per HTTP request, including inactive options needed by history. */
    public static function catalog(): Collection
    {
        $request = request();
        $catalog = $request->attributes->get('soil_assessment.catalog');
        if (! $catalog instanceof Collection) {
            $catalog = SoilAssessmentType::query()->with('translations')->ordered()->get();
            $request->attributes->set('soil_assessment.catalog', $catalog);
        }

        return $catalog;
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
            'mode' => self::isMultiple($field) ? 'multiple' : 'single',
            'title' => __("soil_assessment.steps.$field"),
            'other_title' => __("soil_assessment.steps.$field", [], $other),
            'question' => __("soil_assessment.questions.$field"),
            'other_question' => __("soil_assessment.questions.$field", [], $other),
            'confirmation' => self::needsConfirmation($field) ? __("soil_assessment.confirmations.$field") : null,
            'other_confirmation' => self::needsConfirmation($field) ? __("soil_assessment.confirmations.$field", [], $other) : null,
            'exclusive_codes' => self::isMultiple($field) ? self::EXCLUSIVE : [],
            'options' => self::catalog()->where('assessment_type', $field)->where('status', true)->values()
                ->map(fn (SoilAssessmentType $option): array => [
                    ...(new SoilAssessmentTypeResource($option))->resolve(request()),
                    'code' => $option->slug, 'label' => $option->translation()?->title,
                    'other_label' => $option->translation($other)?->title,
                    'image' => $field.'_'.$option->slug,
                ])->all(),
        ], self::fields());
    }

    /** The supported language that is not the request's (Hindi for English and the reverse). */
    public static function otherLocale(): string
    {
        $locale = app()->getLocale();

        return collect(array_keys(config('languages.supported')))->first(fn (string $code): bool => $code !== $locale) ?? $locale;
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
     * @return array{value: string|list<string>|null, label: string, other_label: string, selected_option_ids: list<int>, other_type: ?string, options: array}
     */
    public static function answer(string $field, mixed $stored): array
    {
        $value = self::toUi($field, $stored);
        $label = fn (?string $locale): string => match (true) {
            $value === null => __('soil_assessment.not_answered', [], $locale),
            is_array($value) => implode(', ', array_map(fn (string $code): string => self::label($field, $code, $locale), $value)),
            default => self::label($field, $value, $locale),
        };

        $codes = $value === null ? [] : (is_array($value) ? $value : [$value]);
        $options = self::catalog()->where('assessment_type', $field)->whereIn('slug', $codes)->values();

        return ['value' => $value, 'label' => $label(null), 'other_label' => $label(self::otherLocale()),
            'selected_option_ids' => $options->whereNotIn('slug', SoilAssessmentType::SPECIAL)->pluck('id')->all(),
            'other_type' => $options->whereIn('slug', SoilAssessmentType::SPECIAL)->first()?->slug,
            'options' => SoilAssessmentTypeResource::collection($options)->resolve(request())];
    }

    /**
     * All six answers for display, keyed by field in step order.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, array<string, mixed>>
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
                $fail(__('soil_assessment.validation.problems_exclusive', ['option' => self::label($field, $exclusive[0])]));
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
        return self::catalog()->first(fn (SoilAssessmentType $option): bool => $option->assessment_type === $field && $option->slug === $code)
            ?->translation($locale)?->title ?? $code;
    }
}
