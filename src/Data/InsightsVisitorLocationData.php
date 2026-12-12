<?php

declare(strict_types=1);

namespace Capell\Insights\Data;

use Capell\Insights\Enums\InsightsConsentRegion;
use Spatie\LaravelData\Data;

/**
 * Where a visitor is, as far as the server can tell: the consent region, and the country when the
 * authenticated edge parameter or a GeoIP provider named one. Nothing the browser sends sets either.
 */
final class InsightsVisitorLocationData extends Data
{
    public function __construct(
        public InsightsConsentRegion $region,
        public ?string $countryCode = null,
    ) {}
}
