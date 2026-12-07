<?php

namespace App\Services\SoilReport;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Soil Report texts come in every supported language at once, e.g. {"en": "Possible", "hi": "संभावित"},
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
     * A lang key in every language; with a count, its plural form.
     *
     * @param  array<string, mixed>|callable(string): array<string, mixed>  $replace  values, or values per language
     * @return array<string, string>
     */
    public static function lang(string $key, array|callable $replace = [], ?int $count = null): array
    {
        return self::each(function (string $locale) use ($key, $replace, $count): string {
            $values = is_callable($replace) ? $replace($locale) : $replace;

            return $count === null ? __($key, $values, $locale) : trans_choice($key, $count, $values, $locale);
        });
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
     * A moment as a calendar date in the timeline timezone, e.g. {"en": "4 Dec 2026", "hi": "4 दिस॰ 2026"}.
     *
     * @return array<string, string>
     */
    public static function date(CarbonInterface $moment, string $format = 'j M Y'): array
    {
        $local = CarbonImmutable::instance($moment)->setTimezone(config('crop_timeline.timezone'));

        return self::each(fn (string $locale): string => $local->locale($locale)->translatedFormat($format));
    }

    /**
     * Several bilingual texts joined per language, e.g. two names into "Waterlogging, Soil Salinity".
     *
     * @param  list<array<string, ?string>>  $texts
     * @return array<string, string>
     */
    public static function join(array $texts, string $separator = ', '): array
    {
        return self::each(fn (string $locale): string => implode($separator, array_filter(array_column($texts, $locale), 'filled')));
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
