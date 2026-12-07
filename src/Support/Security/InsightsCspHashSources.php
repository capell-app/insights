<?php

declare(strict_types=1);

namespace Capell\Insights\Support\Security;

use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Security\CspHashSource;
use Capell\Insights\Actions\GetInsightsTrackerScriptAction;
use Override;

/**
 * Tells a host's Content Security Policy which inline script Insights writes into cached public
 * HTML. The tracker body never varies by site, page or request (its settings travel in a JSON
 * block, which does not execute), so one hash covers every cached page of the release.
 */
final class InsightsCspHashSources implements ProvidesCspHashSources
{
    #[Override]
    public function scriptHashSources(): array
    {
        return [CspHashSource::forContent(GetInsightsTrackerScriptAction::run())];
    }

    #[Override]
    public function styleHashSources(): array
    {
        return [];
    }
}
