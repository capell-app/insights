<?php

declare(strict_types=1);

namespace Capell\Insights\Data;

use Spatie\LaravelData\Data;

/**
 * What the events endpoint tells the tracker after a beacon: the visit to keep using when it
 * changed, or that nothing was recorded because this browser has no visit with a consent
 * decision, so the tracker may re-send a decision it still holds.
 */
final class InsightsBeaconOutcomeData extends Data
{
    public function __construct(
        public ?string $visitUuid = null,
        public bool $consentRequired = false,
    ) {}
}
