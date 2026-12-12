<?php

declare(strict_types=1);

use Capell\Insights\Actions\CanRecordForInsightsVisitAction;
use Capell\Insights\Actions\HashInsightsVisitorValueAction;
use Capell\Insights\Actions\RecordInsightsEventsAction;
use Capell\Insights\Actions\ResolveInsightsSiteAction;
use Capell\Insights\Actions\RestoreInsightsConsentAction;
use Capell\Insights\Data\InsightsConsentData;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Torann\GeoIP\GeoIP;

// A returning visitor keeps their consent decision in the browser, but the server no longer ties
// their stored visit to this browser (the visit cookie is gone and their address or browser changed).
beforeEach(function (): void {
    $this->serveTestHostSite();
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00:00'));
    config()->set('capell-insights.default_consent_region', InsightsConsentRegion::UkOrEurope->value);
    config()->set('capell-insights.consent_expires_days', 180);
    config()->set('geoip.service');

    $geoip = Mockery::mock(GeoIP::class);
    $geoip->shouldReceive('config')->with('cache', 'none')->andReturn('none');
    $geoip->shouldNotReceive('getService');
    app()->instance('geoip', $geoip);

    $this->withHeader('Sec-Fetch-Site', 'same-origin');

    $this->staleVisit = InsightsVisit::factory()->create([
        'consent_region' => InsightsConsentRegion::UkOrEurope,
        'consent_status' => InsightsConsentStatus::Granular,
        'last_seen_at' => now()->subDays(48)->toImmutable(),
        'ip_hash' => HashInsightsVisitorValueAction::run('203.0.113.9', null),
        'user_agent_hash' => HashInsightsVisitorValueAction::run('An older browser', null),
    ]);
    $this->savedDecidedAt = now()->subDays(48)->toImmutable();
    InsightsConsent::factory()->create([
        'visit_id' => $this->staleVisit->getKey(),
        'status' => InsightsConsentStatus::Granular,
        'categories' => new InsightsConsentData(insights: true, marketing: true),
        'policy_version' => '1.0',
        'decided_at' => $this->savedDecidedAt,
    ]);
});

/**
 * @return array<string, mixed>
 */
function staleVisitBeacon(string $visitUuid): array
{
    return [
        'visit_id' => $visitUuid,
        'events' => [[
            'type' => InsightsEventType::PageView->value,
            'url' => 'https://example.test/pricing',
            'title' => 'Pricing',
            'occurred_at' => now()->toIso8601String(),
        ]],
    ];
}

/**
 * A re-sent grant as the tracker sends it: how long ago, by the browser's clock, it was made.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function restoredGrant(CarbonImmutable $decidedAt, array $overrides = []): array
{
    return array_merge([
        'status' => InsightsConsentStatus::Granular->value,
        'terms_accepted' => true,
        'categories' => ['insights' => true, 'marketing' => true, 'preferences' => false],
        'restore' => true,
        'policy_version' => '1.0',
        'decision_age_ms' => (int) round($decidedAt->diffInMilliseconds(now())),
    ], $overrides);
}

it('asks for the saved decision when a beacon names a visit this browser no longer owns, then records for the restored visit', function (): void {
    $this->postJson(route('capell-insights.events'), staleVisitBeacon($this->staleVisit->uuid))
        ->assertOk()
        ->assertExactJson(['visit_id' => null, 'consent_required' => true]);

    expect(InsightsEvent::query()->count())->toBe(0);

    $restored = $this->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt))
        ->assertOk()
        ->assertCookie(RecordInsightsEventsAction::VISIT_COOKIE)
        ->assertJsonPath('enabled_categories', ['essential', 'insights', 'marketing']);

    $newVisitUuid = $restored->json('visit_id');
    assert(is_string($newVisitUuid));
    $newVisit = InsightsVisit::query()->where('uuid', $newVisitUuid)->sole();
    $consent = $newVisit->consents()->sole();

    // The saved decision keeps its own date, so re-sending it never extends its expiry.
    expect($newVisit->is($this->staleVisit))->toBeFalse()
        ->and($consent->decided_at?->equalTo($this->savedDecidedAt))->toBeTrue()
        ->and($consent->terms_accepted_at?->equalTo($this->savedDecidedAt))->toBeTrue()
        ->and($consent->policy_version)->toBe('1.0')
        ->and($consent->categories->insights)->toBeTrue();

    $this->withCredentials()
        ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $newVisitUuid)
        ->postJson(route('capell-insights.events'), staleVisitBeacon($newVisitUuid))
        ->assertNoContent();

    expect(InsightsEvent::query()->sole()->visit_id)->toBe($newVisit->getKey());
});

it('asks for the saved decision when a first beacon carries no visit at all in a consent region', function (): void {
    $this->postJson(route('capell-insights.events'), staleVisitBeacon(''))
        ->assertOk()
        ->assertExactJson(['visit_id' => null, 'consent_required' => true]);

    expect(InsightsVisit::query()->count())->toBe(1)
        ->and(InsightsEvent::query()->count())->toBe(0);
});

it('records nothing when a re-sent decision does not grant insights', function (array $overrides): void {
    $this->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt, $overrides))
        ->assertUnprocessable();

    expect(InsightsConsent::query()->count())->toBe(1)
        ->and(InsightsVisit::query()->count())->toBe(1);
})->with([
    'saved refusal' => [['status' => InsightsConsentStatus::RejectedNonEssential->value, 'categories' => []]],
    'granular without insights' => [['categories' => ['insights' => false, 'marketing' => true, 'preferences' => false]]],
    'no decision age' => [['decision_age_ms' => null]],
    'a decision age that is not whole milliseconds' => [['decision_age_ms' => '1.5']],
    'a decision age that is a date' => [['decision_age_ms' => 'yesterday']],
    'a decision made in the future' => [['decision_age_ms' => -1]],
]);

it('records nothing for a re-sent decision made under another policy', function (): void {
    $this->saveInsightsSettings(['policy_version' => '2.0']);

    $this->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt))
        ->assertConflict();

    expect(InsightsConsent::query()->count())->toBe(1)
        ->and(InsightsVisit::query()->count())->toBe(1);
});

it('records nothing for a re-sent decision older than the consent lifetime', function (): void {
    $this->postJson(route('capell-insights.consent'), restoredGrant(now()->subDays(181)->toImmutable()))
        ->assertConflict();

    expect(InsightsConsent::query()->count())->toBe(1)
        ->and(InsightsVisit::query()->count())->toBe(1);
});

it('refuses a decision age too large to be a real decision', function (): void {
    // Subtracting an age this large overflows the date into the far future, which would never expire.
    $this->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt, ['decision_age_ms' => PHP_INT_MAX]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('decision_age_ms');

    expect(InsightsConsent::query()->count())->toBe(1)
        ->and(InsightsVisit::query()->count())->toBe(1);
});

it('does not restore a decision dated in the future', function (): void {
    $request = Request::create('https://example.test/capell-insights/consent', 'POST', ['terms_accepted' => true]);
    ResolveInsightsSiteAction::run($request);

    $restored = RestoreInsightsConsentAction::run(
        $request,
        new InsightsConsentData(insights: true, marketing: true),
        InsightsConsentStatus::Granular,
        InsightsConsentRegion::UkOrEurope,
        now()->addYear()->toImmutable(),
        '1.0',
    );

    expect($restored)->toBeNull()
        ->and(InsightsConsent::query()->count())->toBe(1);
});

it('records nothing for a re-sent decision when the browser sends a privacy signal', function (string $header): void {
    $this->withHeader($header, '1')
        ->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt))
        ->assertConflict();

    expect(InsightsConsent::query()->count())->toBe(1)
        ->and(InsightsVisit::query()->count())->toBe(1);
})->with(['Sec-GPC', 'DNT']);

it('keeps one decision for a visit that already records when the saved decision is re-sent', function (): void {
    $acceptedVisit = InsightsVisit::factory()->create([
        'consent_region' => InsightsConsentRegion::UkOrEurope,
        'consent_status' => InsightsConsentStatus::Granular,
    ]);
    InsightsConsent::factory()->create([
        'visit_id' => $acceptedVisit->getKey(),
        'status' => InsightsConsentStatus::Granular,
        'categories' => new InsightsConsentData(insights: true, marketing: true),
        'policy_version' => '1.0',
        'decided_at' => $this->savedDecidedAt,
    ]);

    $this->withCredentials()
        ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $acceptedVisit->uuid)
        ->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt))
        ->assertOk()
        ->assertJsonPath('visit_id', $acceptedVisit->uuid)
        ->assertJsonPath('enabled_categories', ['essential', 'insights', 'marketing']);

    expect($acceptedVisit->consents()->count())->toBe(1)
        ->and(InsightsConsent::query()->count())->toBe(2)
        ->and(InsightsVisit::query()->count())->toBe(2);
});

it('adds nothing and renews nothing when the same decision is re-sent again from the restored visit', function (): void {
    $first = $this->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt))->assertOk();
    $restoredVisitUuid = $first->json('visit_id');
    assert(is_string($restoredVisitUuid));

    $this->travel(2)->days();

    $this->withCredentials()
        ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $restoredVisitUuid)
        ->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt))
        ->assertOk()
        ->assertJsonPath('visit_id', $restoredVisitUuid);

    $restoredVisit = InsightsVisit::query()->where('uuid', $restoredVisitUuid)->sole();

    expect(InsightsConsent::query()->count())->toBe(2)
        ->and($restoredVisit->consents()->sole()->decided_at?->equalTo($this->savedDecidedAt))->toBeTrue();
});

it("keeps a later refusal on this browser's visit instead of putting an older grant back", function (): void {
    $refusedVisit = InsightsVisit::factory()->create([
        'consent_region' => InsightsConsentRegion::UkOrEurope,
        'consent_status' => InsightsConsentStatus::RejectedNonEssential,
    ]);
    InsightsConsent::factory()->create([
        'visit_id' => $refusedVisit->getKey(),
        'status' => InsightsConsentStatus::RejectedNonEssential,
        'categories' => new InsightsConsentData,
        'policy_version' => '1.0',
        'decided_at' => now()->subDay()->toImmutable(),
    ]);

    $this->withCredentials()
        ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $refusedVisit->uuid)
        ->postJson(route('capell-insights.consent'), restoredGrant($this->savedDecidedAt))
        ->assertConflict();

    expect($refusedVisit->consents()->count())->toBe(1)
        ->and(InsightsConsent::query()->count())->toBe(2);
});

it('dates a re-sent decision by its age, so a fast browser clock cannot extend it', function (): void {
    // The browser's clock runs five days fast, so the date it holds is five days late; the age it
    // measures on that same clock is still the true 179 days. Any date it sends is ignored.
    $restored = $this->postJson(route('capell-insights.consent'), restoredGrant(now()->subDays(179)->toImmutable(), [
        'decided_at' => now()->subDays(174)->utc()->format('Y-m-d\TH:i:s.v\Z'),
    ]))->assertOk();

    $visitUuid = $restored->json('visit_id');
    assert(is_string($visitUuid));
    $visit = InsightsVisit::query()->where('uuid', $visitUuid)->sole();

    expect($visit->consents()->sole()->decided_at?->equalTo(now()->subDays(179)))->toBeTrue()
        ->and(CanRecordForInsightsVisitAction::run($visit))->toBeTrue();

    // Two days on the decision is 181 days old, past the 180-day lifetime.
    $this->travel(2)->days();

    expect(CanRecordForInsightsVisitAction::run($visit->refresh()))->toBeFalse();
});

describe('in an app that is not on UTC', function (): void {
    beforeEach(function (): void {
        $this->previousTimezone = date_default_timezone_get();
        config()->set('app.timezone', 'America/New_York');
        date_default_timezone_set('America/New_York');
    });

    afterEach(function (): void {
        config()->set('app.timezone', $this->previousTimezone);
        date_default_timezone_set($this->previousTimezone);
    });

    it('stores a re-sent decision at the moment it was made', function (): void {
        $decidedAt = now()->subDays(48)->toImmutable();

        // An older tracker sent the browser's UTC timestamp; the server never trusts it.
        $restored = $this->postJson(route('capell-insights.consent'), restoredGrant($decidedAt, [
            'decided_at' => $decidedAt->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ]))->assertOk();

        $visitUuid = $restored->json('visit_id');
        assert(is_string($visitUuid));
        $consent = InsightsVisit::query()->where('uuid', $visitUuid)->sole()->consents()->sole();

        expect($consent->decided_at?->getTimestamp())->toBe($decidedAt->getTimestamp())
            ->and(CanRecordForInsightsVisitAction::make()->decisionHasExpired($consent->decided_at))->toBeFalse()
            ->and(CanRecordForInsightsVisitAction::make()->decisionHasExpired($consent->decided_at?->subDays(133)))->toBeTrue();
    });

    it('lets a refusal made straight after a re-sent grant stop recording', function (): void {
        // A grant from an hour ago: stored at a UTC wall-clock time it would read as hours ahead of the refusal.
        $decidedAt = now()->subHour()->toImmutable();

        $restored = $this->postJson(route('capell-insights.consent'), restoredGrant($decidedAt, [
            'decided_at' => $decidedAt->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ]))->assertOk();

        $visitUuid = $restored->json('visit_id');
        assert(is_string($visitUuid));
        $visit = InsightsVisit::query()->where('uuid', $visitUuid)->sole();

        expect(CanRecordForInsightsVisitAction::run($visit))->toBeTrue();

        $this->withCredentials()
            ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visitUuid)
            ->postJson(route('capell-insights.consent'), [
                'status' => InsightsConsentStatus::RejectedNonEssential->value,
                'terms_accepted' => true,
            ])
            ->assertOk();

        expect(CanRecordForInsightsVisitAction::run($visit->refresh()))->toBeFalse();

        $this->withCredentials()
            ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visitUuid)
            ->postJson(route('capell-insights.events'), staleVisitBeacon($visitUuid))
            ->assertNoContent();

        expect(InsightsEvent::query()->count())->toBe(0);
    });
});
