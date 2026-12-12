<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Insights\Actions\CreateInsightsVisitAction;
use Capell\Insights\Actions\RecordInsightsEventsAction;
use Capell\Insights\Data\InsightsConsentData;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Insights\Tests\Fixtures\ReturningGeoIpService;
use Illuminate\Cache\CacheManager;
use Illuminate\Http\Request;
use PHPUnit\Framework\Assert;
use Torann\GeoIP\GeoIP;

const COUNTRY_DEVICE_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

// Insights records nothing for a host that is no live site, so the test host is one.
beforeEach(function (): void {
    $this->serveTestHostSite();
    config()->set('capell-insights.default_consent_region');
    $this->saveInsightsSettings(['require_consent_for_all_regions' => false]);
});

function countryDeviceSite(): Site
{
    $site = SiteDomain::query()->where('domain', 'localhost')->firstOrFail()->site;
    Assert::assertInstanceOf(Site::class, $site);

    return $site;
}

/** A GeoIP provider that places every public address in the United States, unless told otherwise. */
function countryDeviceGeoIp(string $result = 'success'): ReturningGeoIpService
{
    config()->set('geoip.service', 'returning');
    $geoip = new GeoIP([
        'cache' => 'none',
        'cache_tags' => [],
        'log_failures' => false,
        'service' => 'returning',
        'services' => ['returning' => ['class' => ReturningGeoIpService::class, 'result' => $result]],
    ], resolve(CacheManager::class));
    app()->instance('geoip', $geoip);
    $service = $geoip->getService();
    Assert::assertInstanceOf(ReturningGeoIpService::class, $service);

    return $service;
}

/** @return array<string, mixed> */
function countryDevicePageView(): array
{
    return ['events' => [[
        'type' => InsightsEventType::PageView->value,
        'url' => 'https://example.test/',
        'title' => 'Home',
        'occurred_at' => now()->toIso8601String(),
    ]]];
}

it('records the GeoIP country and device class of a new visit from one provider lookup', function (): void {
    $service = countryDeviceGeoIp();

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withHeaders(['User-Agent' => COUNTRY_DEVICE_IPHONE])
        ->postJson(route('capell-insights.events'), countryDevicePageView())
        ->assertOk();

    $visit = InsightsVisit::query()->sole();

    expect($visit->country_code)->toBe('US')
        ->and($visit->device_type)->toBe(InsightsDeviceType::Mobile)
        ->and($visit->consent_region)->toBe(InsightsConsentRegion::OutsideUkOrEurope)
        // The consent check and the visit share the request's single lookup.
        ->and($service->lookups)->toBe(1);
});

it('records the country the authenticated edge parameter names', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.55', 'CAPELL_EDGE_COUNTRY' => 'CA'])
        ->postJson(route('capell-insights.events'), countryDevicePageView())
        ->assertOk();

    expect(InsightsVisit::query()->sole()->country_code)->toBe('CA');
});

it('never takes a country from anything the browser sends', function (): void {
    $this->saveInsightsSettings(['default_consent_region' => InsightsConsentRegion::OutsideUkOrEurope->value]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.55'])
        ->withHeaders(['CF-IPCountry' => 'FR', 'CAPELL-EDGE-COUNTRY' => 'FR', 'X-Country-Code' => 'FR'])
        ->postJson(route('capell-insights.events'), [...countryDevicePageView(), 'country_code' => 'FR', 'country' => 'FR'])
        ->assertOk();

    $visit = InsightsVisit::query()->sole();

    expect($visit->country_code)->toBeNull()
        ->and($visit->device_type)->toBe(InsightsDeviceType::Desktop);
});

it('leaves the country empty when the server cannot place the visitor', function (string $address, string $result, int $lookups): void {
    $service = countryDeviceGeoIp($result);
    $request = Request::create('/capell/insights/events', 'POST', server: ['REMOTE_ADDR' => $address, 'HTTP_USER_AGENT' => COUNTRY_DEVICE_IPHONE]);
    $request->attributes->set('site', countryDeviceSite());

    $visit = CreateInsightsVisitAction::run($request, InsightsConsentRegion::OutsideUkOrEurope, recordVisitorProfile: true);

    expect($visit->country_code)->toBeNull()
        ->and($visit->device_type)->toBe(InsightsDeviceType::Mobile)
        ->and($service->lookups)->toBe($lookups);
})->with([
    'private address' => ['10.0.0.8', 'success', 0],
    'provider default location' => ['8.8.8.8', 'default', 1],
    'unrecognised country' => ['8.8.8.8', 'invalid', 1],
    'no result' => ['8.8.8.8', 'missing', 1],
]);

it('leaves the country empty without a GeoIP provider', function (): void {
    config()->set('geoip.service');
    $request = Request::create('/capell/insights/events', 'POST', server: ['REMOTE_ADDR' => '8.8.8.8']);

    expect(CreateInsightsVisitAction::run($request, InsightsConsentRegion::OutsideUkOrEurope, recordVisitorProfile: true)->country_code)->toBeNull();
});

it('records neither for a caller that does not say the visitor may be measured', function (): void {
    $service = countryDeviceGeoIp();
    $request = Request::create('/capell/insights/events', 'POST', server: ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => COUNTRY_DEVICE_IPHONE]);
    $request->attributes->set('site', countryDeviceSite());

    $visit = CreateInsightsVisitAction::run($request, InsightsConsentRegion::OutsideUkOrEurope);

    expect($visit->country_code)->toBeNull()
        ->and($visit->device_type)->toBeNull()
        ->and($service->lookups)->toBe(0);
});

it('stores neither when the setting is off', function (): void {
    $service = countryDeviceGeoIp();
    $this->saveInsightsSettings(['record_country_and_device' => false]);

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withHeaders(['User-Agent' => COUNTRY_DEVICE_IPHONE])
        ->postJson(route('capell-insights.events'), countryDevicePageView())
        ->assertOk();

    $visit = InsightsVisit::query()->sole();

    expect($visit->ip_hash)->toBeString()
        ->and($visit->country_code)->toBeNull()
        ->and($visit->device_type)->toBeNull()
        ->and($service->lookups)->toBe(1);
});

it('keeps them only with a consent decision that lets Insights measure', function (string $status, ?string $countryCode, ?InsightsDeviceType $deviceType): void {
    countryDeviceGeoIp();

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withHeaders(['User-Agent' => COUNTRY_DEVICE_IPHONE])
        ->postJson(route('capell-insights.consent'), ['status' => $status])
        ->assertOk();

    $visit = InsightsVisit::query()->sole();

    expect($visit->consent_status->value)->toBe($status)
        ->and($visit->country_code)->toBe($countryCode)
        ->and($visit->device_type)->toBe($deviceType);
})->with([
    'accepted' => [InsightsConsentStatus::AcceptedAll->value, 'US', InsightsDeviceType::Mobile],
    'refused' => [InsightsConsentStatus::RejectedNonEssential->value, null, null],
]);

it('keeps them off under a privacy signal even when the banner is accepted', function (): void {
    countryDeviceGeoIp();

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withHeaders(['User-Agent' => COUNTRY_DEVICE_IPHONE, 'Sec-GPC' => '1'])
        ->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::AcceptedAll->value])
        ->assertOk();

    $visit = InsightsVisit::query()->sole();

    expect($visit->country_code)->toBeNull()
        ->and($visit->device_type)->toBeNull();
});

it('adds them to the visit when a browser that refused later agrees', function (): void {
    countryDeviceGeoIp();
    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withHeaders(['User-Agent' => COUNTRY_DEVICE_IPHONE])
        ->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::RejectedNonEssential->value])
        ->assertOk();
    $visit = InsightsVisit::query()->sole();

    $this->withCredentials()->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visit->uuid)
        ->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::AcceptedAll->value])
        ->assertOk();

    $visit->refresh();

    expect(InsightsVisit::query()->count())->toBe(1)
        ->and($visit->country_code)->toBe('US')
        ->and($visit->device_type)->toBe(InsightsDeviceType::Mobile);
});

it('clears them from the visit when a browser that agreed withdraws consent', function (): void {
    countryDeviceGeoIp();
    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withHeaders(['User-Agent' => COUNTRY_DEVICE_IPHONE])
        ->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::AcceptedAll->value])
        ->assertOk();
    $visit = InsightsVisit::query()->sole();
    expect($visit->country_code)->toBe('US');

    $this->withCredentials()->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visit->uuid)
        ->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::RejectedNonEssential->value])
        ->assertOk();

    $visit->refresh();

    expect(InsightsVisit::query()->count())->toBe(1)
        ->and($visit->consent_status)->toBe(InsightsConsentStatus::RejectedNonEssential)
        ->and($visit->country_code)->toBeNull()
        ->and($visit->device_type)->toBeNull();
});

it('starts a new session with them only when the carried decision lets Insights measure', function (bool $insights, ?string $countryCode, ?InsightsDeviceType $deviceType): void {
    countryDeviceGeoIp();
    $site = countryDeviceSite();
    $previousVisit = InsightsVisit::factory()->create([
        'site_id' => $site->getKey(),
        'consent_region' => InsightsConsentRegion::UkOrEurope,
        'consent_status' => $insights ? InsightsConsentStatus::AcceptedAll : InsightsConsentStatus::RejectedNonEssential,
        'started_at' => now()->subHours(3)->toImmutable(),
        'last_seen_at' => now()->subHours(2)->toImmutable(),
    ]);
    InsightsConsent::factory()->create([
        'visit_id' => $previousVisit->getKey(),
        'status' => $insights ? InsightsConsentStatus::AcceptedAll : InsightsConsentStatus::RejectedNonEssential,
        'categories' => new InsightsConsentData(insights: $insights),
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withHeaders(['User-Agent' => COUNTRY_DEVICE_IPHONE])
        ->withCredentials()->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $previousVisit->uuid)
        ->postJson(route('capell-insights.events'), ['visit_id' => $previousVisit->uuid, ...countryDevicePageView()]);

    $nextVisit = InsightsVisit::query()->whereKeyNot($previousVisit->getKey())->sole();

    expect($nextVisit->country_code)->toBe($countryCode)
        ->and($nextVisit->device_type)->toBe($deviceType);
})->with([
    'agreed' => [true, 'US', InsightsDeviceType::Mobile],
    'refused' => [false, null, null],
]);
