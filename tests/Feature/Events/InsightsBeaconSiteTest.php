<?php

declare(strict_types=1);

use Capell\Core\Contracts\Privacy\ConsentDecisionProvider;
use Capell\Core\Contracts\SiteAccessPolicyProvider;
use Capell\Core\Data\SiteAccessContextData;
use Capell\Core\Data\SiteAccessPolicyData;
use Capell\Core\Enums\ConsentDecision;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\SiteAccess\SiteAccessPolicyRegistry;
use Capell\Insights\Actions\RecordInsightsEventsAction;
use Capell\Insights\Actions\ResolveInsightsRuntimeSettingsAction;
use Capell\Insights\Data\InsightsBeaconData;
use Capell\Insights\Data\InsightsConsentData;
use Capell\Insights\Data\InsightsEventData;
use Capell\Insights\Data\InsightsRequestContextData;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Jobs\ProcessInsightsBeaconJob;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Insights\Tests\InsightsTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

// The beacon and consent routes learn the visitor's site from the host and the visitor's page.
// Without it, a visitor who needs no consent was never recorded, and every visit and event had
// no site, so the site-scoped Insights reports could not find them.

it('records a new visit on a known site and stamps it and its events with that site', function (): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);

    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', ['events' => [insightsSitePageView()]])
        ->assertSuccessful();

    $visit = InsightsVisit::query()->sole();

    expect($visit->site_id)->toBe($domain->site_id)
        ->and($visit->consent_region)->toBe(InsightsConsentRegion::OutsideUkOrEurope)
        ->and(InsightsEvent::query()->pluck('site_id')->all())->toBe([$domain->site_id]);
});

it('records nothing new for a host that is not an enabled site', function (string $host): void {
    SiteDomain::factory()->createOne(['domain' => 'disabled.example', 'scheme' => 'https', 'path' => null, 'status' => false]);

    insightsSitePost($this, $host, 'US', '/capell/insights/events', ['events' => [insightsSitePageView('https://' . $host . '/')]])
        ->assertSuccessful();

    expect(InsightsVisit::query()->count())->toBe(0)
        ->and(InsightsEvent::query()->count())->toBe(0);
})->with(['unknown host' => 'unknown.example', 'disabled domain' => 'disabled.example']);

it('takes a site mounted under a path from the page the visitor is on', function (string $path, array $payload, array $headers): void {
    SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $mounted = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => 'fr']);

    insightsSitePost($this, 'insights.example', 'US', $path, $payload, $headers)->assertSuccessful();

    $visit = InsightsVisit::query()->sole();

    expect($visit->site_id)->toBe($mounted->site_id)
        ->and($visit->language_id)->toBe($mounted->language_id);
})->with([
    'page view on the mounted site' => ['/capell/insights/events', ['events' => [insightsSitePageView('https://insights.example/fr/about')]], []],
    'consent given on the mounted site' => ['/capell/insights/consent', [
        'region' => InsightsConsentRegion::OutsideUkOrEurope->value,
        'status' => InsightsConsentStatus::AcceptedAll->value,
        'terms_accepted' => true,
    ], ['Referer' => 'https://insights.example/fr/about']],
]);

it('ignores a page on another host when it finds the site', function (): void {
    $root = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => 'fr']);

    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', ['events' => [insightsSitePageView('https://elsewhere.example/fr/about')]])
        ->assertSuccessful();

    expect(InsightsVisit::query()->sole()->site_id)->toBe($root->site_id);
});

it('stamps a visit created by a consent decision with the site', function (): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);

    insightsSitePost($this, 'insights.example', 'GB', '/capell/insights/consent', [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::AcceptedAll->value,
        'terms_accepted' => true,
    ])->assertOk();

    expect(InsightsVisit::query()->sole()->site_id)->toBe($domain->site_id);
});

it('records nothing, and does not fail, for a site with no translation in the domain language', function (): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $domain->site->translations()->delete();

    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', ['events' => [insightsSitePageView()]])
        ->assertSuccessful();

    expect(InsightsVisit::query()->count())->toBe(0)
        ->and(InsightsEvent::query()->count())->toBe(0);
});

it('records nothing for a site that is switched off', function (): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $domain->site->forceFill(['status' => false])->save();

    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', ['events' => [insightsSitePageView()]])
        ->assertSuccessful();

    expect(InsightsVisit::query()->count())->toBe(0);
});

it('records nothing for a site behind an access policy', function (SiteAccessPolicyData $policy): void {
    SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    resolve(SiteAccessPolicyRegistry::class)->register(new readonly class($policy) implements SiteAccessPolicyProvider
    {
        public function __construct(private SiteAccessPolicyData $policy) {}

        public function key(): string
        {
            return 'insights-test-policy';
        }

        public function resolve(SiteAccessContextData $context): SiteAccessPolicyData
        {
            return $this->policy;
        }
    });

    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', ['events' => [insightsSitePageView()]])
        ->assertSuccessful();

    expect(InsightsVisit::query()->count())->toBe(0);
})->with([
    'a password or sign-in policy' => [new SiteAccessPolicyData(active: true, methods: ['password'])],
    'a policy whose configuration is unavailable' => [new SiteAccessPolicyData(active: true, configurationAvailable: false)],
]);

// Sites on one host share the visit cookie, because it is set for the host. A visitor who has a
// visit on the root site and opens the site mounted at /fr starts a visit on that site. Their
// consent decision comes with them, as Privacy Centre's consent cookie is also set for the host.
it('starts a visit on the second site of a host for a visitor who already has one on the first', function (bool $queued): void {
    config()->set('capell-insights.ingest.queue_enabled', $queued);
    $root = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $mounted = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => 'fr']);

    insightsSitePost($this, 'insights.example', 'GB', '/capell/insights/consent', [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::AcceptedAll->value,
        'terms_accepted' => true,
    ], ['Referer' => 'https://insights.example/about'])->assertOk();

    $rootVisit = InsightsVisit::query()->sole();

    $this->withCredentials()->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $rootVisit->uuid);
    $response = insightsSitePost($this, 'insights.example', 'GB', '/capell/insights/events', [
        'visit_id' => $rootVisit->uuid,
        'events' => [insightsSitePageView('https://insights.example/fr/about')],
    ])->assertOk();

    $mountedVisit = InsightsVisit::query()->whereKeyNot($rootVisit->getKey())->sole();

    expect($rootVisit->site_id)->toBe($root->site_id)
        ->and($mountedVisit->site_id)->toBe($mounted->site_id)
        ->and($response->json('visit_id'))->toBe($mountedVisit->uuid)
        ->and(InsightsEvent::query()->pluck('visit_id')->all())->toBe([$mountedVisit->getKey()])
        ->and(InsightsConsent::query()->where('visit_id', $mountedVisit->getKey())->sole()->categories->insights)->toBeTrue();
})->with([
    // A queued beacon cannot hand a new visit back to the browser, so this one is not queued.
    'with queued ingest, the default' => [true],
    'with immediate ingest' => [false],
]);

it('records a consent decision on the second site of a host against a visit on that site', function (): void {
    SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $mounted = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => 'fr']);

    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', ['events' => [insightsSitePageView()]])
        ->assertSuccessful();

    $rootVisit = InsightsVisit::query()->sole();

    $this->withCredentials()->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $rootVisit->uuid);
    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/consent', [
        'region' => InsightsConsentRegion::OutsideUkOrEurope->value,
        'status' => InsightsConsentStatus::RejectedNonEssential->value,
    ], ['Referer' => 'https://insights.example/fr/about'])->assertOk();

    $consentVisit = InsightsConsent::query()->sole()->visit;

    expect($consentVisit)->toBeInstanceOf(InsightsVisit::class)
        ->and($consentVisit?->site_id)->toBe($mounted->site_id)
        ->and($consentVisit?->getKey())->not->toBe($rootVisit->getKey());
});

// A consent decision on a site that records nothing used to create a visit with no site, and a
// beacon carrying that visit then skipped every site check because the visit named no site.
it('keeps no visit or decision from consent on a site that records nothing, yet lets the banner close', function (Closure $arrange, string $host): void {
    $arrange();

    $response = insightsSitePost($this, $host, 'GB', '/capell/insights/consent', [
        'region' => InsightsConsentRegion::UkOrEurope->value,
        'status' => InsightsConsentStatus::AcceptedAll->value,
        'terms_accepted' => true,
    ])->assertOk();

    expect($response->json('visit_id'))->toBeNull()
        ->and($response->json('enabled_categories'))->toContain('insights')
        ->and(InsightsVisit::query()->count())->toBe(0)
        ->and(InsightsConsent::query()->count())->toBe(0);
})->with('insights sites that record nothing');

it('records nothing from a beacon on a site that records nothing, even for a visit with no site', function (Closure $arrange, string $host, bool $queued): void {
    $arrange();
    config()->set('capell-insights.ingest.queue_enabled', $queued);
    Queue::fake();
    // A visit with no site and a decision to allow Insights, as consent on such a site once made.
    $visit = InsightsVisit::factory()->createOne([
        'site_id' => null,
        'consent_region' => InsightsConsentRegion::UkOrEurope,
        'consent_status' => InsightsConsentStatus::AcceptedAll,
    ]);
    InsightsConsent::factory()->for($visit, 'visit')->createOne([
        'status' => InsightsConsentStatus::AcceptedAll,
        'categories' => new InsightsConsentData(essential: true, insights: true, marketing: true, preferences: true),
        'policy_version' => ResolveInsightsRuntimeSettingsAction::run()->policyVersion,
    ]);

    $this->withCredentials()->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visit->uuid);
    insightsSitePost($this, $host, 'GB', '/capell/insights/events', [
        'visit_id' => $visit->uuid,
        'events' => [insightsSitePageView('https://' . $host . '/members/private-page')],
    ])->assertSuccessful();

    // A request that can record nothing queues nothing either.
    Queue::assertNothingPushed();

    expect(InsightsEvent::query()->count())->toBe(0);
})->with('insights sites that record nothing')->with([
    'with queued ingest, the default' => [true],
    'with immediate ingest' => [false],
]);

// A beacon waits in the queue for a worker, and its site can be switched off or put behind an
// access policy meanwhile. The check runs again when the beacon is written. A visit made before
// Insights recorded sites names none, so the check asks the site the beacon was placed on.
it('writes a queued beacon only if its site still records when the worker runs', function (Closure $change, int $events, bool $visitHasSite): void {
    config()->set('capell-insights.ingest.queue_enabled', true);
    Queue::fake();
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $visit = InsightsVisit::factory()->createOne([
        'site_id' => $visitHasSite ? $domain->site_id : null,
        'consent_region' => InsightsConsentRegion::OutsideUkOrEurope,
    ]);

    $this->withCredentials()->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visit->uuid);
    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', [
        'visit_id' => $visit->uuid,
        'events' => [insightsSitePageView()],
    ])->assertNoContent();

    $queued = null;
    Queue::assertPushed(ProcessInsightsBeaconJob::class, function (ProcessInsightsBeaconJob $job) use (&$queued): bool {
        $queued = $job;

        return true;
    });

    $change($domain);
    // The worker gets the job as the queue stores it.
    $worker = unserialize(serialize($queued));

    if (! $worker instanceof ProcessInsightsBeaconJob) {
        $this->fail('The beacon was not queued as a job.');
    }

    $worker->handle();

    expect(InsightsEvent::query()->count())->toBe($events);
})->with([
    'a site that still records' => [static function (SiteDomain $domain): void {}, 1],
    'a site switched off' => [static function (SiteDomain $domain): void {
        $domain->site->forceFill(['status' => false])->save();
    }, 0],
    'the domain switched off' => [static function (SiteDomain $domain): void {
        $domain->forceFill(['status' => false])->save();
    }, 0],
    'a site put behind a policy' => [static function (SiteDomain $domain): void {
        insightsSitePolicy(static fn (SiteAccessContextData $context): bool => $context->site?->is($domain->site) === true);
    }, 0],
    'a domain put behind a policy of its own' => [static function (SiteDomain $domain): void {
        insightsSitePolicy(static fn (SiteAccessContextData $context): bool => $context->siteDomain?->is($domain) === true);
    }, 0],
    'a host locked down' => [static function (SiteDomain $domain): void {
        insightsSitePolicy(static fn (SiteAccessContextData $context): bool => $context->request->getHost() === 'insights.example');
    }, 0],
])->with([
    'for a visit on the site' => [true],
    'for a visit from before Insights recorded sites' => [false],
]);

it("records nothing for a queued beacon the visitor's consent choice refuses", function (): void {
    // The sync queue runs the worker straight away, as a queue worker would later.
    config(['capell-insights.ingest.queue_enabled' => true, 'queue.default' => 'sync']);
    // A consent manager that reads the visitor's choice from a cookie, as Privacy Centre does.
    app()->instance(ConsentDecisionProvider::class, new class implements ConsentDecisionProvider
    {
        public function categories(): array
        {
            return ['analytics'];
        }

        public function purposes(): array
        {
            return [];
        }

        public function decide(string $purposeOrCategory, Request $request): ConsentDecision
        {
            return $request->cookie('insights_test_consent') === 'denied' ? ConsentDecision::Denied : ConsentDecision::Undecided;
        }
    });
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $visit = InsightsVisit::factory()->createOne(['site_id' => $domain->site_id, 'consent_region' => InsightsConsentRegion::OutsideUkOrEurope]);

    $this->withCredentials()
        ->withCookie('insights_test_consent', 'denied')
        ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visit->uuid);
    insightsSitePost($this, 'insights.example', 'US', '/capell/insights/events', [
        'visit_id' => $visit->uuid,
        'events' => [insightsSitePageView()],
    ])->assertNoContent();

    // The worker rebuilds the request without the visitor's cookies, so only intake can refuse it.
    expect(InsightsEvent::query()->count())->toBe(0);
});

// Before this release nothing placed the beacon route on a site, so every beacon still queued at
// deploy carries no site, domain or origin, and the worker drops it.
it('drops a beacon queued before this release, which names no site', function (): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $visit = InsightsVisit::factory()->createOne(['site_id' => $domain->site_id, 'consent_region' => InsightsConsentRegion::OutsideUkOrEurope]);
    // The context as the queue stored it before this release: only a site and language, both empty.
    $context = new ReflectionClass(InsightsRequestContextData::class)->newInstanceWithoutConstructor();
    $context->siteId = null;
    $context->languageId = null;

    $worker = unserialize(serialize(new ProcessInsightsBeaconJob(
        InsightsBeaconData::fromValidated(['visit_id' => $visit->uuid, 'events' => [insightsSitePageView()]]),
        $context,
    )));

    if (! $worker instanceof ProcessInsightsBeaconJob) {
        $this->fail('The stored job did not unserialise.');
    }

    $worker->handle();

    expect(InsightsEvent::query()->count())->toBe(0);
});

// A context stored before the domain and origin were kept still unserialises and runs.
it('runs a context stored without the domain and origin', function (): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $visit = InsightsVisit::factory()->createOne(['site_id' => $domain->site_id, 'consent_region' => InsightsConsentRegion::OutsideUkOrEurope]);
    $context = new ReflectionClass(InsightsRequestContextData::class)->newInstanceWithoutConstructor();
    $context->siteId = $domain->site_id;
    $context->languageId = null;

    $stored = unserialize(serialize($context));

    if (! $stored instanceof InsightsRequestContextData) {
        $this->fail('The stored context did not unserialise.');
    }

    RecordInsightsEventsAction::run(
        visitUuid: $visit->uuid,
        events: [['data' => InsightsEventData::from(insightsSitePageView()), 'occurred_at' => null]],
        request: $stored->toRequest(),
        startNewSession: false,
    );

    expect(InsightsEvent::query()->pluck('site_id')->all())->toBe([$domain->site_id]);
});

it('records nothing for a request with no site, even on a visit with no site', function (): void {
    $visit = InsightsVisit::factory()->createOne(['site_id' => null, 'consent_region' => InsightsConsentRegion::OutsideUkOrEurope]);

    $events = RecordInsightsEventsAction::run(
        visitUuid: $visit->uuid,
        events: [['data' => InsightsEventData::from(insightsSitePageView()), 'occurred_at' => null]],
        request: Request::create('https://unknown.example/capell/insights/events', 'POST'),
    );

    expect($events)->toHaveCount(0)
        ->and(InsightsEvent::query()->count())->toBe(0);
});

dataset('insights sites that record nothing', [
    'a site behind an access policy' => [function (): void {
        SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
        resolve(SiteAccessPolicyRegistry::class)->register(new readonly class implements SiteAccessPolicyProvider
        {
            public function key(): string
            {
                return 'insights-test-policy';
            }

            public function resolve(SiteAccessContextData $context): SiteAccessPolicyData
            {
                return new SiteAccessPolicyData(active: true, methods: ['password']);
            }
        });
    }, 'insights.example'],
    'a site that is switched off' => [function (): void {
        $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
        $domain->site->forceFill(['status' => false])->save();
    }, 'insights.example'],
    'an unknown host' => [function (): void {
        SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    }, 'unknown.example'],
]);

/** Puts an access policy in front of every request the condition matches. */
function insightsSitePolicy(Closure $applies): void
{
    resolve(SiteAccessPolicyRegistry::class)->register(new readonly class($applies) implements SiteAccessPolicyProvider
    {
        public function __construct(private Closure $applies) {}

        public function key(): string
        {
            return 'insights-test-policy';
        }

        public function resolve(SiteAccessContextData $context): ?SiteAccessPolicyData
        {
            return ($this->applies)($context) === true ? new SiteAccessPolicyData(active: true, methods: ['password']) : null;
        }
    });
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function insightsSitePost(InsightsTestCase $test, string $host, string $country, string $path, array $payload, array $headers = []): TestResponse
{
    // A browser posts to its own origin and says so.
    return $test
        ->withHeaders(['Origin' => 'https://' . $host, ...$headers])
        ->withServerVariables(['REMOTE_ADDR' => '81.2.69.142', 'CAPELL_EDGE_COUNTRY' => $country])
        ->postJson('https://' . $host . $path, $payload);
}

/** @return array<string, mixed> */
function insightsSitePageView(string $url = 'https://insights.example/'): array
{
    return [
        'type' => InsightsEventType::PageView->value,
        'url' => $url,
        'title' => 'Home',
        'occurred_at' => now()->toIso8601String(),
    ];
}
