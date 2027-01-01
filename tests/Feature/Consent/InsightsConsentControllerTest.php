<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Insights\Actions\BuildAcquisitionSourcesQueryAction;
use Capell\Insights\Actions\ResolveInsightsHashSaltAction;
use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Health\InsightsHealthCheck;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Cookie;
use Torann\GeoIP\GeoIP;

beforeEach(function (): void {
    // Insights records nothing for a host that is no live site, so the test host is one.
    $this->serveTestHostSite();
    config()->set('capell-insights.default_consent_region', InsightsConsentRegion::UkOrEurope->value);
    config()->set('geoip.service');

    $geoip = Mockery::mock(GeoIP::class);
    $geoip->shouldReceive('config')->with('cache', 'none')->andReturn('none');
    $geoip->shouldNotReceive('getService');
    app()->instance('geoip', $geoip);

    // The consent banner posts from the visitor's own page, which a browser marks as same-origin.
    $this->withHeader('Sec-Fetch-Site', 'same-origin');
});

it('rejects granular consent without accepted terms', function (): void {
    $this->postJson(route('capell-insights.consent'), [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::Granular->value,
        'categories' => [
            'insights' => true,
            'marketing' => false,
            'preferences' => false,
        ],
    ])->assertUnprocessable();
});

it('rejects pending as a submitted consent decision', function (): void {
    $this->postJson(route('capell-insights.consent'), [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::Pending->value,
    ])->assertUnprocessable();

    expect(InsightsConsent::query()->count())->toBe(0)
        ->and(InsightsVisit::query()->count())->toBe(0);
});

it('stores uk or europe granular consent categories and visit row', function (): void {
    $response = $this->postJson(route('capell-insights.consent'), [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::Granular->value,
        'terms_accepted' => true,
        'categories' => [
            'insights' => true,
            'marketing' => false,
            'preferences' => false,
        ],
    ]);

    $response->assertOk()
        ->assertCookie('capell_insights_visit')
        ->assertJsonPath('enabled_categories', ['essential', 'insights'])
        ->assertJsonStructure(['visit_id', 'enabled_categories']);

    /** @var string $visitUuid */
    $visitUuid = $response->json('visit_id');

    $visit = InsightsVisit::query()
        ->where('uuid', $visitUuid)
        ->firstOrFail();

    $consent = InsightsConsent::query()
        ->where('visit_id', $visit->getKey())
        ->firstOrFail();

    expect($visit->consent_region)->toBe(InsightsConsentRegion::UkOrEurope)
        ->and($visit->consent_status)->toBe(InsightsConsentStatus::Granular)
        ->and($consent->consent_region)->toBe(InsightsConsentRegion::UkOrEurope)
        ->and($consent->status)->toBe(InsightsConsentStatus::Granular)
        ->and($consent->categories->enabledCategories())->toHaveCount(2)
        ->and($consent->categories->insights)->toBeTrue()
        ->and($consent->categories->marketing)->toBeFalse()
        ->and($consent->categories->preferences)->toBeFalse()
        ->and($consent->terms_accepted_at)->not->toBeNull();
});

it('stores essential only categories when non-essential consent is rejected', function (): void {
    config()->set('capell-insights.default_consent_region', InsightsConsentRegion::OutsideUkOrEurope->value);

    $response = $this->postJson(route('capell-insights.consent'), [
        'region' => InsightsConsentRegion::OutsideUkOrEurope->value,
        'status' => InsightsConsentStatus::RejectedNonEssential->value,
        'categories' => [
            'insights' => true,
            'marketing' => true,
            'preferences' => true,
        ],
    ]);

    // The refusal is all this browser is given to remember.
    $response->assertOk()
        ->assertJsonPath('enabled_categories', ['essential'])
        ->assertJsonPath('visit_id', null);
    expect($response->headers->getCookies())->toBe([]);

    $visit = InsightsVisit::query()->sole();

    $consent = InsightsConsent::query()
        ->where('visit_id', $visit->getKey())
        ->firstOrFail();

    expect($visit->consent_status)->toBe(InsightsConsentStatus::RejectedNonEssential)
        ->and($visit->consent_region)->toBe(InsightsConsentRegion::OutsideUkOrEurope)
        ->and($consent->categories->enabledCategories())->toHaveCount(1)
        ->and($consent->categories->insights)->toBeFalse()
        ->and($consent->categories->marketing)->toBeFalse()
        ->and($consent->categories->preferences)->toBeFalse();
});

it('keeps no page or campaign of a visitor who refuses, and counts no visit for them', function (): void {
    $this->withHeader('Referer', 'http://localhost/offer?utm_source=newsletter&utm_medium=email&utm_campaign=spring')
        ->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::RejectedNonEssential->value])
        ->assertOk();

    $visit = InsightsVisit::query()->sole();
    $sources = BuildAcquisitionSourcesQueryAction::run(new InsightsWindowData(
        startsAt: now()->subDay()->toImmutable(),
        endsAt: now()->addDay()->toImmutable(),
    ));

    expect($visit->consents()->sole()->status)->toBe(InsightsConsentStatus::RejectedNonEssential)
        ->and($visit->landing_url)->not->toContain('offer')
        ->and($visit->utm_source)->toBeNull()
        ->and($visit->utm_medium)->toBeNull()
        ->and($visit->utm_campaign)->toBeNull()
        ->and($sources->all())->toBe([]);
});

it('uses the server resolved consent region instead of the client supplied region', function (): void {
    config()->set('capell-insights.default_consent_region', InsightsConsentRegion::UkOrEurope->value);

    $this->postJson(route('capell-insights.consent'), [
        'region' => InsightsConsentRegion::OutsideUkOrEurope->value,
        'status' => InsightsConsentStatus::RejectedNonEssential->value,
    ])->assertOk();

    $visit = InsightsVisit::query()->sole();

    $consent = InsightsConsent::query()
        ->where('visit_id', $visit->getKey())
        ->firstOrFail();

    expect($visit->consent_region)->toBe(InsightsConsentRegion::UkOrEurope)
        ->and($consent->consent_region)->toBe(InsightsConsentRegion::UkOrEurope);
});

it('stores all non-essential categories when all consent is accepted', function (): void {
    $response = $this->postJson(route('capell-insights.consent'), [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::AcceptedAll->value,
        'categories' => [
            'insights' => false,
            'marketing' => false,
            'preferences' => false,
        ],
    ]);

    $response->assertOk()
        ->assertCookie('capell_insights_visit')
        ->assertJsonPath('enabled_categories', ['essential', 'insights', 'marketing', 'preferences']);

    /** @var string $visitUuid */
    $visitUuid = $response->json('visit_id');

    $visit = InsightsVisit::query()
        ->where('uuid', $visitUuid)
        ->firstOrFail();

    $consent = InsightsConsent::query()
        ->where('visit_id', $visit->getKey())
        ->firstOrFail();

    expect($visit->consent_status)->toBe(InsightsConsentStatus::AcceptedAll)
        ->and($consent->status)->toBe(InsightsConsentStatus::AcceptedAll)
        ->and($consent->categories->insights)->toBeTrue()
        ->and($consent->categories->marketing)->toBeTrue()
        ->and($consent->categories->preferences)->toBeTrue();
});

it('keeps a decision with the visit the browser names, and lets the browser forget that visit on a refusal', function (InsightsConsentStatus $status): void {
    $existingVisit = InsightsVisit::factory()->create([
        'consent_region' => InsightsConsentRegion::Unknown,
        'consent_status' => InsightsConsentStatus::Pending,
    ]);

    $response = $this
        ->withCredentials()
        ->withCookie('capell_insights_visit', $existingVisit->uuid)
        ->postJson(route('capell-insights.consent'), [
            'region' => InsightsConsentRegion::UkOrEurope->value,
            'status' => $status->value,
        ]);

    $response->assertOk();

    if ($status === InsightsConsentStatus::AcceptedAll) {
        $response->assertJsonPath('visit_id', $existingVisit->uuid)->assertCookie('capell_insights_visit');
    } else {
        $response->assertJsonPath('visit_id', null)->assertCookieExpired('capell_insights_visit');
    }

    $existingVisit->refresh();

    expect(InsightsVisit::query()->count())->toBe(1)
        ->and($existingVisit->consent_region)->toBe(InsightsConsentRegion::UkOrEurope)
        ->and($existingVisit->consent_status)->toBe($status)
        ->and(InsightsConsent::query()->where('visit_id', $existingVisit->getKey())->exists())->toBeTrue();
})->with([
    'agreed' => InsightsConsentStatus::AcceptedAll,
    'refused' => InsightsConsentStatus::RejectedNonEssential,
]);

it('stores hmac visitor hashes when visitor data hashing is enabled', function (): void {
    $this->saveInsightsSettings(['hash_visitor_data' => true]);
    config()->set('capell-insights.hash_salt', 'insights-test-salt');

    $this
        ->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.50',
            'HTTP_USER_AGENT' => 'Capell Consent Test Browser',
        ])
        ->postJson(route('capell-insights.consent'), [
            'region' => InsightsConsentRegion::UkOrEurope->value,
            'status' => InsightsConsentStatus::RejectedNonEssential->value,
        ])->assertOk();

    $visit = InsightsVisit::query()->sole();

    $consent = InsightsConsent::query()
        ->where('visit_id', $visit->getKey())
        ->firstOrFail();

    // The salt is the visit's site's own, so one browser hashes differently on each site.
    $resolvedSalt = ResolveInsightsHashSaltAction::run($visit->site_id);
    throw_unless(is_string($resolvedSalt), RuntimeException::class, 'Expected Insights to resolve a visitor hash salt.');
    $expectedIpHash = hash_hmac('sha256', '203.0.113.50', $resolvedSalt);
    $expectedUserAgentHash = hash_hmac('sha256', 'Capell Consent Test Browser', $resolvedSalt);

    expect($visit->ip_hash)->toBe($expectedIpHash)
        ->and($visit->user_agent_hash)->toBe($expectedUserAgentHash)
        ->and($consent->ip_hash)->toBe($expectedIpHash)
        ->and($consent->user_agent_hash)->toBe($expectedUserAgentHash);
});

it('derives visitor hash salt from the application key when no private salt is configured', function (): void {
    $applicationKey = 'base64:' . base64_encode(str_repeat('i', 32));

    config()->set('app.key', $applicationKey);
    $this->saveInsightsSettings(['hash_visitor_data' => true]);
    config()->set('capell-insights.hash_salt');

    $this
        ->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.51',
            'HTTP_USER_AGENT' => 'Capell App Key Browser',
        ])
        ->postJson(route('capell-insights.consent'), [
            'status' => InsightsConsentStatus::RejectedNonEssential->value,
        ])->assertOk();

    $visit = InsightsVisit::query()->sole();

    $derivedSalt = ResolveInsightsHashSaltAction::run($visit->site_id);
    throw_unless(is_string($derivedSalt), RuntimeException::class, 'Expected Insights to derive a visitor hash salt from the application key.');

    expect($visit->ip_hash)->toBe(hash_hmac('sha256', '203.0.113.51', $derivedSalt))
        ->and($visit->user_agent_hash)->toBe(hash_hmac('sha256', 'Capell App Key Browser', $derivedSalt));
});

it('stores null visitor hashes when visitor data hashing is disabled', function (): void {
    $this->saveInsightsSettings(['hash_visitor_data' => false]);

    $this
        ->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.60',
            'HTTP_USER_AGENT' => 'Capell Consent Test Browser',
        ])
        ->postJson(route('capell-insights.consent'), [
            'region' => InsightsConsentRegion::UkOrEurope->value,
            'status' => InsightsConsentStatus::RejectedNonEssential->value,
        ])->assertOk();

    $visit = InsightsVisit::query()->sole();

    $consent = InsightsConsent::query()
        ->where('visit_id', $visit->getKey())
        ->firstOrFail();

    expect($visit->ip_hash)->toBeNull()
        ->and($visit->user_agent_hash)->toBeNull()
        ->and($consent->ip_hash)->toBeNull()
        ->and($consent->user_agent_hash)->toBeNull();
});

it('queues the insights visit cookie for one year', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-30 12:00:00'));

    $response = $this->postJson(route('capell-insights.consent'), [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::AcceptedAll->value,
    ]);

    $response->assertOk()
        ->assertCookie('capell_insights_visit');

    $visitCookie = $response->getCookie('capell_insights_visit', false);

    expect($visitCookie)->not->toBeNull()
        ->and($visitCookie?->getExpiresTime())->toBe(CarbonImmutable::now()->addYear()->getTimestamp());

    CarbonImmutable::setTestNow();
});

it('records no consent for a request a browser marks as coming from another site', function (string $header, string $value): void {
    $this->withoutHeaders(['Sec-Fetch-Site', 'Origin']);
    $this->withHeader($header, $value);

    $this->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::AcceptedAll->value])
        ->assertForbidden()
        ->assertCookieMissing('capell_insights_visit');

    expect(InsightsConsent::query()->count())->toBe(0)
        ->and(InsightsVisit::query()->count())->toBe(0);
})->with([
    'cross-site fetch metadata' => ['Sec-Fetch-Site', 'cross-site'],
    'same-site fetch metadata' => ['Sec-Fetch-Site', 'same-site'],
    'foreign origin' => ['Origin', 'https://hostile.example'],
    'opaque origin from a privacy-stripped form post' => ['Origin', 'null'],
    'foreign referer' => ['Referer', 'https://hostile.example/win-a-prize'],
]);

it('records no consent for a request that does not say where it came from', function (): void {
    $this->withoutHeaders(['Sec-Fetch-Site', 'Origin']);

    $this->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::AcceptedAll->value])
        ->assertForbidden();

    expect(InsightsConsent::query()->count())->toBe(0)
        ->and(InsightsVisit::query()->count())->toBe(0);
});

it('records consent for a request from this site', function (string $header, string $value): void {
    $this->withoutHeaders(['Sec-Fetch-Site', 'Origin']);
    $this->withHeader($header, $value);

    $this->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::AcceptedAll->value])
        ->assertOk()
        ->assertCookie('capell_insights_visit');

    expect(InsightsConsent::query()->count())->toBe(1);
})->with([
    'fetch metadata' => ['Sec-Fetch-Site', 'same-origin'],
    'origin' => ['Origin', 'http://localhost'],
    'referer' => ['Referer', 'http://localhost/pricing'],
]);

function installPrivacyCentreRecords(): void
{
    CapellCore::forcePackageInstalled('capell-app/privacy-center');

    (require __DIR__ . '/../../../../privacy-center/database/migrations/2026_05_31_000001_create_privacy_consent_policies_table.php')->up();
    (require __DIR__ . '/../../../../privacy-center/database/migrations/2026_05_31_000002_create_privacy_consent_records_table.php')->up();
}

it('does not mirror a decision that Privacy Centre made back into Privacy Centre', function (): void {
    installPrivacyCentreRecords();

    $this->postJson(route('capell-insights.consent'), [
        'status' => InsightsConsentStatus::Granular->value,
        'terms_accepted' => true,
        'source' => 'privacy-center',
        'categories' => ['insights' => true, 'marketing' => false, 'preferences' => false],
    ])->assertOk()->assertJsonPath('enabled_categories', ['essential', 'insights']);

    expect(DB::table('privacy_consent_records')->count())->toBe(0);
});

it('still mirrors a decision made on the Insights fallback banner', function (): void {
    installPrivacyCentreRecords();

    $this->postJson(route('capell-insights.consent'), [
        'status' => InsightsConsentStatus::AcceptedAll->value,
        'terms_accepted' => true,
    ])->assertOk();

    expect(DB::table('privacy_consent_records')->where('category', 'analytics')->value('decision'))->toBe('granted');
});

it('records consent from requests the events endpoint ignores without tripping the recording health check', function (array $headers, ?string $ignoredIp): void {
    // an ignored request (a headless sweep, an office address on ignored_ips) has its
    // beacons dropped. Its consent is still proof of a person's decision and is kept, but its
    // visit carries no measurement weight so the consented-visit health check does not count it.
    if ($ignoredIp !== null) {
        config()->set('capell-insights.ignored_ips', [$ignoredIp]);
    }

    $this->travelTo(now()->subHours(3));

    foreach (range(1, 3) as $attempt) {
        $this->withHeaders($headers)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.' . $attempt])
            ->postJson(route('capell-insights.consent'), [
                'status' => InsightsConsentStatus::AcceptedAll->value,
            ])
            ->assertOk();
        $this->flushHeaders();
        $this->withHeader('Sec-Fetch-Site', 'same-origin');
        $this->withCookies([]);
    }

    $this->travelBack();

    expect(InsightsConsent::query()->count())->toBe(3)
        ->and(InsightsConsent::query()->first()?->categories->insights)->toBeTrue()
        ->and(new InsightsHealthCheck()->consentedVisitsRecordingCheck()->passed)->toBeTrue();
})->with([
    'person on an ignored office range' => [['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Safari/605.1.15'], '198.51.100.*'],
    'headless browser' => [['User-Agent' => 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 HeadlessChrome/131.0.0.0 Safari/537.36'], null],
]);

it('counts a consenting visitor who is not ignored as a measured visit', function (): void {
    $this->postJson(route('capell-insights.consent'), ['status' => InsightsConsentStatus::AcceptedAll->value])->assertOk();

    expect((float) InsightsVisit::query()->sole()->sample_weight)->toBeGreaterThan(0.0);
});

// The tracker re-sends a decision the browser holds on a page the visitor only reads, so the answer
// sets the visit cookie and nothing else: no session, and no one signed in from "remember me".
it('sets the visit cookie and starts no session', function (): void {
    Event::fake([Login::class]);
    $user = User::factory()->createOne();
    $user->forceFill(['remember_token' => 'consent-remember-token'])->save();
    $guard = Auth::guard('web');
    throw_unless($guard instanceof SessionGuard, RuntimeException::class, 'The web guard keeps no session.');

    $response = $this
        ->withCredentials()
        ->withCookie($guard->getRecallerName(), implode('|', [$user->getKey(), 'consent-remember-token', $user->getAuthPassword()]))
        ->postJson(route('capell-insights.consent'), [
            'status' => InsightsConsentStatus::AcceptedAll->value,
            'restore' => true,
            'decision_age_ms' => 60_000,
            'policy_version' => config('capell-insights.policy_version'),
        ])
        ->assertOk();

    $cookieNames = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());

    expect($cookieNames)->toBe(['capell_insights_visit'])
        ->and(InsightsConsent::query()->count())->toBe(1);
    Event::assertNotDispatched(Login::class);
});
