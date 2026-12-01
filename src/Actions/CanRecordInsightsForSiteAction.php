<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Core\Data\SiteAccessContextData;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\SiteAccess\SiteAccessPolicyRegistry;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Whether Insights may record for a site: it is switched on, so is the domain the visitor used if
 * there is one, and no access policy, such as a password, stands in front of it. The beacon and
 * consent routes ask it when they place a request on a site, and
 * {@see CanRecordForInsightsVisitAction} asks it again when anything is written for a visit, so a
 * site or domain switched off, or put behind a policy, after a beacon was queued records nothing.
 *
 * @method static bool run(Site $site, Request $request, ?SiteDomain $siteDomain = null)
 */
final class CanRecordInsightsForSiteAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site, Request $request, ?SiteDomain $siteDomain = null): bool
    {
        if ($site->status !== true || ($siteDomain instanceof SiteDomain && $siteDomain->status !== true)) {
            return false;
        }

        $policy = resolve(SiteAccessPolicyRegistry::class)->resolve(new SiteAccessContextData(
            request: $request,
            site: $site,
            siteDomain: $siteDomain,
            user: $request->user(),
        ));

        // The same refusal Core's agent routes apply to a protected site.
        return $policy?->active !== true && $policy?->configurationAvailable !== false;
    }
}
