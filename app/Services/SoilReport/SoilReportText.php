<?php

namespace App\Services\SoilReport;

use Illuminate\Support\Collection;

/**
 * Texts in every supported language at once, e.g. {"en": "Possible", "hi": "संभावित"},
 * because the farmer screens show English and Hindi together.
 */
final class SoilReportText
{
    /** @return list<string> */
    public static function locales(): array
    {
        return array_keys(config('languages.supported'));
    }

    /**
     * One translated column of a model's translation rows, falling back to the default language.
     *
     * @param  Collection<int, mixed>  $translations
     * @return array<string, ?string>
     */
    public static function field(Collection $translations, string $field): array
    {
        $fallback = $translations->firstWhere('locale', config('languages.default'))?->{$field};

        return self::each(fn (string $locale): ?string => $translations->firstWhere('locale', $locale)?->{$field} ?? $fallback);
    }

    /**
     * @param  callable(string): mixed  $text
     * @return array<string, mixed>
     */
    public static function each(callable $text): array
    {
        $texts = [];
        foreach (self::locales() as $locale) {
            $texts[$locale] = $text($locale);
        }

        return $texts;
    }
}
