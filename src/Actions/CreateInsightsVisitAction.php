<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Models\InsightsVisit;
use Capell\Insights\Support\Consent\ConsentRegionResolver;
use Capell\Insights\Support\InsightsDeviceClassifier;
use Capell\Insights\Support\InsightsUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static InsightsVisit run(Request $request, InsightsConsentRegion $region, ?string $landingUrl = null, ?string $referrerUrl = null, bool $recordVisitorProfile = false)
 */
final class CreateInsightsVisitAction
{
    use AsFake;
    use AsObject;

    private const array EMPTY_VISITOR_PROFILE = ['country_code' => null, 'device_type' => null];

    /**
     * The landing URL is the page the visitor opened (the beacon's own Referer when not given);
     * the referrer is the page that sent them, as reported by the browser. The country and device
     * class are kept only when the caller says this visitor may be measured, so a caller that does
     * not say records neither.
     */
    public function handle(Request $request, InsightsConsentRegion $region, ?string $landingUrl = null, ?string $referrerUrl = null, bool $recordVisitorProfile = false): InsightsVisit
    {
        $siteId = $this->modelKey($request->attributes->get('site'), Site::class);
        $landing = $landingUrl ?? $request->headers->get('referer') ?? $request->fullUrl();
        $utm = InsightsUrl::utmParameters($landing);

        return InsightsVisit::query()->create([
            'uuid' => (string) Str::uuid(),
            'site_id' => $siteId,
            'language_id' => $this->modelKey($request->attributes->get('language'), Language::class),
            'consent_region' => $region,
            'consent_status' => InsightsConsentStatus::Pending,
            'landing_url' => InsightsUrl::originAndPath($landing) ?? '',
            'referrer_url' => $this->externalReferrer($referrerUrl, $landing),
            'utm_source' => $utm['utm_source'],
            'utm_medium' => $utm['utm_medium'],
            'utm_campaign' => $utm['utm_campaign'],
            'ip_hash' => HashInsightsVisitorValueAction::run($request->ip(), $siteId),
            'user_agent_hash' => HashInsightsVisitorValueAction::run($request->userAgent(), $siteId),
            'visitor_hash' => $this->visitorHash($request, $siteId),
            'sample_weight' => ResolveInsightsSampleRateAction::weight(),
            'started_at' => now()->toImmutable(),
            'last_seen_at' => now()->toImmutable(),
            ...($recordVisitorProfile ? $this->visitorProfile($request) : self::EMPTY_VISITOR_PROFILE),
        ]);
    }

    /**
     * The visitor's country and device class, when the Insights setting keeps them. The country
     * comes only from the server's own lookup (the edge parameter or GeoIP), shared with the
     * consent check for this request; the device class comes from the raw user agent, which is
     * then kept only as a hash.
     *
     * @return array{country_code: string|null, device_type: InsightsDeviceType|null}
     */
    public function visitorProfile(Request $request): array
    {
        if (! ResolveInsightsRuntimeSettingsAction::run()->recordCountryAndDevice) {
            return self::EMPTY_VISITOR_PROFILE;
        }

        return [
            'country_code' => resolve(ConsentRegionResolver::class)->lookup($request)->countryCode,
            'device_type' => InsightsDeviceClassifier::classify($request->userAgent()),
        ];
    }

    /**
     * One daily-salted identity per address and browser, so several visits from the same
     * browser on the same day count as one unique visitor.
     */
    private function visitorHash(Request $request, ?int $siteId): ?string
    {
        $ip = $request->ip();
        $userAgent = $request->userAgent();

        if ($ip === null || $ip === '' || $userAgent === null || $userAgent === '') {
            return null;
        }

        return HashInsightsVisitorValueAction::run($ip . "\n" . $userAgent, $siteId);
    }

    private function externalReferrer(?string $referrerUrl, string $landingUrl): ?string
    {
        $referrerHost = InsightsUrl::host($referrerUrl);

        if ($referrerHost === null || $referrerHost === InsightsUrl::host($landingUrl)) {
            return null;
        }

        return InsightsUrl::originAndPath($referrerUrl);
    }

    /**
     * @param  class-string<Site|Language>  $expectedClass
     */
    private function modelKey(mixed $model, string $expectedClass): ?int
    {
        if (! $model instanceof $expectedClass) {
            return null;
        }

        $key = $model->getKey();

        return is_numeric($key) ? (int) $key : null;
    }
}
