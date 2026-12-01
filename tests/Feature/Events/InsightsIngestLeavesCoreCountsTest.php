<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\SiteDomain;
use Capell\Insights\Actions\RecordInsightsEventsAction;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Illuminate\Support\Facades\DB;

// Core's beacon is the only writer of activity_buckets, so each page view and click is counted
// once whether or not Insights is installed and whatever the visitor decided. The Insights
// ingest records visit-level events for Insights alone and must never add to Core's counts,
// on the synchronous path for a new visit or the queued path for a continuing one.

it('leaves core activity counts unchanged when it records a visit', function (
    InsightsConsentRegion $region,
    ?InsightsConsentStatus $existingVisitConsent,
    int $expectedEvents,
): void {
    $domain = SiteDomain::factory()->createOne(['domain' => 'insights.example', 'scheme' => 'https', 'path' => null]);
    $site = $domain->site;
    resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '1');
    resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::Click, '1 /pricing');
    $coreCountsBefore = coreActivityCounts();

    $events = [
        coreCountsEvent(['type' => InsightsEventType::PageView->value]),
        coreCountsEvent([
            'type' => 'click',
            'event_name' => 'cta_click',
            'label' => 'Book a demo',
            'target_selector' => 'a[href="/pricing"]',
        ]),
    ];

    if ($existingVisitConsent instanceof InsightsConsentStatus) {
        // A continuing visit goes through ProcessInsightsBeaconJob, run here on the sync queue.
        $visit = InsightsVisit::factory()->create([
            'site_id' => $site->getKey(),
            'consent_region' => $region,
            'consent_status' => $existingVisitConsent,
            'last_seen_at' => now()->toImmutable(),
        ]);

        $this->withHeader('Origin', 'https://insights.example')
            ->withCredentials()
            ->withCookie(RecordInsightsEventsAction::VISIT_COOKIE, $visit->uuid)
            ->postJson('https://insights.example/capell/insights/events', ['visit_id' => $visit->uuid, 'events' => $events])
            ->assertSuccessful();
    } else {
        // A new visit is recorded synchronously, in the region the edge server reports.
        $this->withHeader('Origin', 'https://insights.example')->withServerVariables([
            'REMOTE_ADDR' => '81.2.69.142',
            'CAPELL_EDGE_COUNTRY' => $region === InsightsConsentRegion::UkOrEurope ? 'GB' : 'US',
        ])
            ->postJson('https://insights.example/capell/insights/events', ['events' => $events])
            ->assertSuccessful();
    }

    // The ingest really ran: events are stored exactly where Insights may store them.
    expect(InsightsEvent::query()->count())->toBe($expectedEvents)
        ->and(coreActivityCounts())->toBe($coreCountsBefore);
})->with([
    'new visit outside the UK and Europe, no consent needed' => [InsightsConsentRegion::OutsideUkOrEurope, null, 2],
    'new visit in the UK or Europe, consent not given' => [InsightsConsentRegion::UkOrEurope, null, 0],
    'continuing visit, consent given' => [InsightsConsentRegion::UkOrEurope, InsightsConsentStatus::AcceptedAll, 2],
    'continuing visit, consent not given' => [InsightsConsentRegion::UkOrEurope, InsightsConsentStatus::Pending, 0],
]);

/** @return array<int, array<array-key, mixed>> */
function coreActivityCounts(): array
{
    return DB::table('activity_buckets')
        ->orderBy('id')
        ->get(['site_id', 'language', 'subject_type', 'subject_key', 'bucket_started_at', 'count'])
        ->map(static fn (object $row): array => (array) $row)
        ->all();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function coreCountsEvent(array $overrides): array
{
    return array_merge([
        'url' => 'https://insights.example/',
        'title' => 'Home',
        'occurred_at' => now()->toIso8601String(),
    ], $overrides);
}
