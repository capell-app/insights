<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Core\Actions\SiteDomains\ResolveSiteDomainAction;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Exceptions\SiteDomainNotFoundException;
use Capell\Core\Exceptions\UrlSiteDomainNotFoundException;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\Frontend\Support\Loader\SiteResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Tells the beacon and consent requests which site the visitor is on. Insights records a new
 * visit only for a known site, and stamps the visit and its events with it so the site-scoped
 * reports can find them.
 *
 * The site comes from the host the browser posted to, plus the path of the page the visitor is
 * on, as Core's activity beacon resolves it. The path matters because a site or a language can
 * be mounted under a path on a shared host, such as /fr. A host that is no enabled site, or a
 * site behind an access policy such as a password, leaves the request without a site, so nothing
 * new is recorded for it.
 *
 * It runs after the request has passed the Insights-enabled, privacy-signal and origin checks,
 * so a refused beacon costs no site lookup.
 *
 * @method static void run(Request $request)
 */
final class ResolveInsightsSiteAction
{
    use AsFake;
    use AsObject;

    public function handle(Request $request): void
    {
        if (! $request->attributes->has('site')) {
            $this->resolve($request);
        }
    }

    private function resolve(Request $request): void
    {
        $url = $request->getSchemeAndHttpHost() . $this->pagePath($request);
        $sites = SiteLoader::getSites();

        // An unknown host is the common refusal. Checking it here first keeps it out of the
        // frontend log, which records a warning for every URL the full resolver cannot place.
        if (! $this->isKnownDomain($url, $sites)) {
            return;
        }

        try {
            [$site, $language, $domain] = SiteResolver::resolve($url, $sites);
        } catch (SiteDomainNotFoundException|UrlSiteDomainNotFoundException) {
            return;
        } catch (Throwable $throwable) {
            // A site that cannot be loaded, such as one with no translation for the domain's
            // language, is a configuration fault to fix, not a reason to fail the visitor's beacon.
            report($throwable);

            return;
        }

        if (! CanRecordInsightsForSiteAction::run($site, $request, $domain)) {
            return;
        }

        $request->attributes->set('site', $site);
        $request->attributes->set('language', $language);
        // The domain goes with the site to a queued beacon, so a domain's own access policy is
        // checked again when the beacon is written.
        $request->attributes->set('site_domain', $domain);
    }

    /** @param Collection<int, Site> $sites */
    private function isKnownDomain(string $url, Collection $sites): bool
    {
        if ($sites->isEmpty()) {
            return false;
        }

        try {
            return ResolveSiteDomainAction::run(SiteRequestTargetData::fromUrl($url), $sites) !== null;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The path of the page the visitor is on: the first event's page, or for a consent decision
     * the page the browser says it came from. Only the first event picks the site: a beacon is
     * sent from one page, so its events share it. A consent decision carries no page, so it
     * relies on the Referer, and a browser that withholds it is placed on the host's root site.
     * A page on another host says nothing about this one, so it is ignored, and the host's root
     * is used when no page is known.
     */
    private function pagePath(Request $request): string
    {
        $events = $request->input('events');
        $candidates = [
            is_array($events) && is_array($events[0] ?? null) ? ($events[0]['url'] ?? null) : null,
            $request->headers->get('referer'),
        ];

        foreach ($candidates as $url) {
            if (! is_string($url) || $url === '') {
                continue;
            }

            $host = parse_url($url, PHP_URL_HOST);
            $path = parse_url($url, PHP_URL_PATH);

            if (is_string($host) && strcasecmp($host, $request->getHost()) === 0 && is_string($path) && str_starts_with($path, '/')) {
                return $path;
            }
        }

        return '/';
    }
}
