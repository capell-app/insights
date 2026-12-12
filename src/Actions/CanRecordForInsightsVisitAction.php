<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsVisit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Whether a visit's site, region and consent record allow measurement. Insights applies it before
 * storing an event, and any package that stores data about a visit must apply the same rule
 * so a visitor who declined analytics is not recorded elsewhere.
 *
 * It is checked when the data is written, not only when the request arrived: a beacon can wait in
 * the queue while its site is switched off or put behind an access policy, and then records
 * nothing. Pass the request the data comes from, if any, so the site's access policy sees the
 * host and domain the visitor used.
 *
 * @method static bool run(InsightsVisit $visit, ?Request $request = null)
 */
final class CanRecordForInsightsVisitAction
{
    use AsFake;
    use AsObject;

    public function handle(InsightsVisit $visit, ?Request $request = null): bool
    {
        if (! $this->siteRecords($visit, $request)) {
            return false;
        }

        if ($this->canRecordForRegion($visit->consent_region)) {
            return true;
        }

        if ($visit->consent_region === InsightsConsentRegion::UkOrEurope
            || $visit->consent_region === InsightsConsentRegion::Unknown
            || ResolveInsightsRuntimeSettingsAction::run()->requireConsentForAllRegions) {
            return $this->hasInsightsConsent($visit);
        }

        return true;
    }

    public function canRecordForRegion(InsightsConsentRegion $region): bool
    {
        return ! ResolveInsightsRuntimeSettingsAction::run()->requireConsentForAllRegions
            && $region === InsightsConsentRegion::OutsideUkOrEurope;
    }

    public function latestConsent(InsightsVisit $visit): ?InsightsConsent
    {
        return $visit->consents()
            ->latest('decided_at')
            ->first();
    }

    /**
     * Whether a decision made at this time is past the configured consent lifetime. A decision
     * with no date is treated as expired.
     */
    public function decisionHasExpired(?CarbonImmutable $decidedAt): bool
    {
        $expiresDays = config('capell-insights.consent_expires_days', 180);

        if ($expiresDays === null || $expiresDays === false) {
            return false;
        }

        if (! is_numeric($expiresDays) || (int) $expiresDays < 1) {
            return false;
        }

        if (! $decidedAt instanceof CarbonImmutable) {
            return true;
        }

        return $decidedAt->addDays((int) $expiresDays)->isPast();
    }

    /**
     * A visit with no site, from before Insights recorded sites, is asked about the site the request
     * was placed on, so a beacon for one stops once that site is switched off or put behind a
     * policy, as one for a visit with a site does. Only data written with no request, or with a
     * request on no site, has no site to ask; a beacon on no site is refused before this.
     */
    private function siteRecords(InsightsVisit $visit, ?Request $request): bool
    {
        $requestSite = $request?->attributes->get('site');
        $requestSite = $requestSite instanceof Site ? $requestSite : null;

        if ($visit->site_id === null && ! $requestSite instanceof Site) {
            return true;
        }

        $site = $visit->site_id === null || $requestSite?->getKey() === $visit->site_id
            ? $requestSite
            : Site::query()->find($visit->site_id);

        if (! $site instanceof Site) {
            return false;
        }

        $siteDomain = $request?->attributes->get('site_domain');

        return CanRecordInsightsForSiteAction::run(
            $site,
            $request ?? Request::create('/'),
            $siteDomain instanceof SiteDomain && $siteDomain->site_id === $site->getKey() ? $siteDomain : null,
        );
    }

    private function hasInsightsConsent(InsightsVisit $visit): bool
    {
        $latestConsent = $this->latestConsent($visit);

        if ($latestConsent instanceof InsightsConsent) {
            return $latestConsent->categories->insights
                && $this->consentMatchesCurrentPolicy($latestConsent)
                && ! $this->consentHasExpired($latestConsent);
        }

        return $visit->consent_status === InsightsConsentStatus::AcceptedAll;
    }

    private function consentMatchesCurrentPolicy(InsightsConsent $consent): bool
    {
        return hash_equals(ResolveInsightsRuntimeSettingsAction::run()->policyVersion, $consent->policy_version);
    }

    private function consentHasExpired(InsightsConsent $consent): bool
    {
        return $this->decisionHasExpired($consent->decided_at);
    }
}
