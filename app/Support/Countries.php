<?php

namespace App\Support;

use Locale;
use ResourceBundle;

/**
 * ISO country options for the country selects.
 *
 * The names come from the ICU data bundled with PHP, so they follow the
 * application locale instead of hard-coding English labels.
 */
class Countries
{
    /**
     * @return array<string, string> Two-letter code => localized country name.
     */
    public static function options(?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $countries = [];

        foreach (ResourceBundle::getLocales('') as $localeId) {
            $position = strrpos($localeId, '_');

            if ($position === false) {
                continue;
            }

            $code = substr($localeId, $position + 1);

            if (strlen($code) !== 2 || ! ctype_alpha($code)) {
                continue;
            }

            $code = strtoupper($code);
            $countries[$code] = Locale::getDisplayRegion('-'.$code, $locale) ?: $code;
        }

        asort($countries, SORT_NATURAL | SORT_FLAG_CASE);

        return $countries;
    }

    /**
     * Options shaped for TallStackUI's searchable select.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function selectOptions(?string $locale = null): array
    {
        $options = [];

        foreach (self::options($locale) as $code => $name) {
            $options[] = ['label' => $name, 'value' => $code];
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::options());
    }
}
