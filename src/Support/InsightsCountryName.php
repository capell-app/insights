<?php

declare(strict_types=1);

namespace Capell\Insights\Support;

use Locale;

/**
 * The name of a country in the admin's language, from the ICU data PHP's intl extension ships.
 */
final class InsightsCountryName
{
    public static function for(string $countryCode, ?string $locale = null): string
    {
        $name = Locale::getDisplayRegion('-' . $countryCode, $locale ?? app()->getLocale());

        return is_string($name) && $name !== '' ? $name : $countryCode;
    }
}
