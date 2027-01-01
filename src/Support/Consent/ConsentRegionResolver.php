<?php

declare(strict_types=1);

namespace Capell\Insights\Support\Consent;

use Capell\Core\Support\Http\PublicAddressPolicy;
use Capell\Insights\Data\InsightsVisitorLocationData;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Settings\InsightsSettings;
use Illuminate\Http\Request;
use Throwable;
use Torann\GeoIP\GeoIP;
use Torann\GeoIP\Location;

final class ConsentRegionResolver
{
    private const array UK_AND_EUROPE_COUNTRY_CODES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE',
        'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT',
        'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'IS', 'LI', 'NO', 'CH',
        // Places with a country code of their own where the law of the EU holds: French Guiana,
        // Guadeloupe, Martinique, Mayotte, Reunion, Saint Martin and the Aland Islands.
        'GF', 'GP', 'MQ', 'YT', 'RE', 'MF', 'AX',
        // Gibraltar, Guernsey, Jersey and the Isle of Man have the same rule in laws of their own.
        'GI', 'GG', 'JE', 'IM',
    ];

    /** A provider lookup is kept on the request, so the consent check and the visit share it. */
    private const string PROVIDER_LOOKUP_ATTRIBUTE = 'capell-insights.provider-location';

    public function resolve(): InsightsConsentRegion
    {
        return $this->lookup(request())->region;
    }

    /**
     * The visitor's consent region and, when the server knows it, their country: from the
     * authenticated edge parameter first, then a GeoIP provider, which is asked at most once a
     * request. The configured fallback region names no country.
     */
    public function lookup(Request $request): InsightsVisitorLocationData
    {
        $edgeCountryCode = $this->resolveEdgeCountryCode($request);

        if ($edgeCountryCode !== null) {
            return new InsightsVisitorLocationData($this->regionForCountryCode($edgeCountryCode), $edgeCountryCode);
        }

        $geoipService = config('geoip.service');

        if (function_exists('geoip') && app()->bound('geoip') && is_string($geoipService) && $geoipService !== '') {
            return $this->rememberedProviderLookup($request);
        }

        return new InsightsVisitorLocationData($this->resolveConfiguredRegion() ?? InsightsConsentRegion::Unknown);
    }

    public function resolveFromLocation(mixed $location): InsightsConsentRegion
    {
        $countryCode = $this->locatedCountryCode($location);

        return $countryCode === null ? InsightsConsentRegion::Unknown : $this->regionForCountryCode($countryCode);
    }

    private function rememberedProviderLookup(Request $request): InsightsVisitorLocationData
    {
        $remembered = $request->attributes->get(self::PROVIDER_LOOKUP_ATTRIBUTE);

        if ($remembered instanceof InsightsVisitorLocationData) {
            return $remembered;
        }

        $countryCode = $this->providerCountryCode($request->ip());
        $location = $countryCode === null
            // A failed lookup must not enable tracking through a permissive default.
            ? new InsightsVisitorLocationData(InsightsConsentRegion::Unknown)
            : new InsightsVisitorLocationData($this->regionForCountryCode($countryCode), $countryCode);

        $request->attributes->set(self::PROVIDER_LOOKUP_ATTRIBUTE, $location);

        return $location;
    }

    private function providerCountryCode(?string $ip): ?string
    {
        try {
            $geoip = resolve('geoip');

            if (! $geoip instanceof GeoIP || $ip === null || ! resolve(PublicAddressPolicy::class)->isPublicAddress($ip)) {
                return null;
            }

            return $this->lookupProviderCountryCode($geoip, $ip);
        } catch (Throwable) {
            return null;
        }
    }

    private function lookupProviderCountryCode(GeoIP $geoip, string $ip): ?string
    {
        // This lookup is always for the requesting visitor, so both cache modes apply.
        $cache = in_array($geoip->config('cache', 'none'), ['all', 'some'], true)
            ? $geoip->getCache()
            : null;
        // The ordinary GeoIP cache can contain defaults whose flags were overwritten.
        $key = 'capell-insights:consent-country:v1:' . $ip;
        $cachedCountryCode = $this->locatedCountryCode($cache?->get($key));

        if ($cachedCountryCode !== null) {
            return $cachedCountryCode;
        }

        // getLocation() hides failures behind fallback hydration and rewrites default flags.
        $countryCode = $this->locatedCountryCode($geoip->getService()->locate($ip));

        if ($countryCode !== null) {
            $cache?->set($key, new Location([
                'iso_code' => $countryCode,
                'default' => false,
            ]));
        }

        return $countryCode;
    }

    /** The recognised country of a real provider result; a provider's default location names none. */
    private function locatedCountryCode(mixed $location): ?string
    {
        $countryCode = $this->countryCodeFromLocation($location);

        if ($countryCode === null || data_get($location, 'default', false)) {
            return null;
        }

        return $countryCode;
    }

    private function regionForCountryCode(string $countryCode): InsightsConsentRegion
    {
        if (in_array($countryCode, self::UK_AND_EUROPE_COUNTRY_CODES, true)) {
            return InsightsConsentRegion::UkOrEurope;
        }

        return InsightsConsentRegion::OutsideUkOrEurope;
    }

    private function resolveEdgeCountryCode(Request $request): ?string
    {
        $parameter = config('capell-insights.edge_country_server_parameter', 'CAPELL_EDGE_COUNTRY');

        // HTTP_* keys are client headers, never server-authenticated edge metadata.
        if (! is_string($parameter) || $parameter === '' || str_starts_with(strtoupper($parameter), 'HTTP_')) {
            return null;
        }

        // FPM imports process variables into $_SERVER. local_only excludes
        // FastCGI request params, which ordinary getenv() would also return.
        if (getenv($parameter, true) !== false) {
            return null;
        }

        return $this->normalizeCountryCode($request->server($parameter));
    }

    private function resolveConfiguredRegion(): ?InsightsConsentRegion
    {
        // The admin setting is the editor-facing control; the config value is
        // only a deployment fallback when no setting has been saved.
        $configuredRegion = $this->settingsRegion() ?? config('capell-insights.default_consent_region');

        if (! is_string($configuredRegion)) {
            return null;
        }

        return InsightsConsentRegion::tryFrom($configuredRegion);
    }

    private function settingsRegion(): ?string
    {
        if (! app()->bound(InsightsSettings::class)) {
            return null;
        }

        /** @var InsightsSettings $settings */
        $settings = resolve(InsightsSettings::class);

        return $settings->default_consent_region;
    }

    private function countryCodeFromLocation(mixed $location): ?string
    {
        $countryCode = null;

        if (is_array($location)) {
            $countryCode = $location['iso_code']
                ?? $location['isoCode']
                ?? $location['country_code']
                ?? $location['countryCode']
                ?? null;
        }

        if (is_object($location)) {
            $countryCode = $location->iso_code
                ?? $location->isoCode
                ?? $location->country_code
                ?? $location->countryCode
                ?? null;
        }

        return $this->normalizeCountryCode($countryCode);
    }

    private function normalizeCountryCode(mixed $countryCode): ?string
    {
        if (! is_string($countryCode)) {
            return null;
        }

        if (! in_array($countryCode, Iso3166CountryCodes::ALPHA_2, true)) {
            return null;
        }

        return $countryCode;
    }
}
