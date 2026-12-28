<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Insights\Actions\BuildAcquisitionSourcesQueryAction;
use Capell\Insights\Actions\BuildDeviceBreakdownQueryAction;
use Capell\Insights\Actions\BuildRecentJourneysQueryAction;
use Capell\Insights\Actions\BuildTopActionsQueryAction;
use Capell\Insights\Actions\BuildTopCountriesQueryAction;
use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Tests\Support\LaravelDefaultCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-09-08 12:00:00');
    config()->set('capell-insights.dashboard_cache_ttl_seconds', 0);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @param array<string, mixed> $attributes */
function countryDeviceReportVisits(int $count, array $attributes): void
{
    InsightsVisit::factory()->count($count)->create([
        'started_at' => CarbonImmutable::parse('2026-09-07 10:00:00'),
        ...$attributes,
    ]);
}

function countryDeviceReportWindow(?int $siteId, ?int $languageId = null): InsightsWindowData
{
    return new InsightsWindowData(
        startsAt: CarbonImmutable::parse('2026-09-01 00:00:00'),
        endsAt: CarbonImmutable::parse('2026-09-08 23:59:59'),
        siteId: $siteId,
        languageId: $languageId,
    );
}

it('ranks the countries visits came from for the chosen site and language', function (): void {
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $language = Language::factory()->create();
    $otherLanguage = Language::factory()->create();
    $siteId = (int) $site->getKey();

    countryDeviceReportVisits(3, ['site_id' => $siteId, 'language_id' => $language->getKey(), 'country_code' => 'GB']);
    countryDeviceReportVisits(2, ['site_id' => $siteId, 'language_id' => $language->getKey(), 'country_code' => 'US']);
    countryDeviceReportVisits(2, ['site_id' => $siteId, 'language_id' => $otherLanguage->getKey(), 'country_code' => 'DE']);
    countryDeviceReportVisits(1, ['site_id' => $siteId, 'language_id' => $language->getKey(), 'country_code' => 'FR', 'sample_weight' => 4]);
    // Unknown country, another site, outside the window and an ignored (unweighted) visit are left out.
    countryDeviceReportVisits(5, ['site_id' => $siteId, 'language_id' => $language->getKey(), 'country_code' => null]);
    countryDeviceReportVisits(9, ['site_id' => $otherSite->getKey(), 'language_id' => $language->getKey(), 'country_code' => 'JP']);
    countryDeviceReportVisits(9, ['site_id' => $siteId, 'language_id' => $language->getKey(), 'country_code' => 'IT', 'started_at' => CarbonImmutable::parse('2026-08-01 10:00:00')]);
    countryDeviceReportVisits(1, ['site_id' => $siteId, 'language_id' => $language->getKey(), 'country_code' => 'ES', 'sample_weight' => 0]);

    expect(BuildTopCountriesQueryAction::run(countryDeviceReportWindow($siteId), null)->all())->toBe([
        ['country_code' => 'FR', 'visits' => 4],
        ['country_code' => 'GB', 'visits' => 3],
        ['country_code' => 'DE', 'visits' => 2],
        ['country_code' => 'US', 'visits' => 2],
    ])
        ->and(BuildTopCountriesQueryAction::run(countryDeviceReportWindow($siteId), 2)->all())->toBe([
            ['country_code' => 'FR', 'visits' => 4],
            ['country_code' => 'GB', 'visits' => 3],
        ])
        ->and(BuildTopCountriesQueryAction::run(countryDeviceReportWindow($siteId, (int) $otherLanguage->getKey()))->all())->toBe([
            ['country_code' => 'DE', 'visits' => 2],
        ]);
});

it('breaks visits down by every device class for the chosen site', function (): void {
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $siteId = (int) $site->getKey();

    countryDeviceReportVisits(2, ['site_id' => $siteId, 'device_type' => InsightsDeviceType::Desktop]);
    countryDeviceReportVisits(3, ['site_id' => $siteId, 'device_type' => InsightsDeviceType::Mobile]);
    countryDeviceReportVisits(4, ['site_id' => $siteId, 'device_type' => null]);
    countryDeviceReportVisits(6, ['site_id' => $otherSite->getKey(), 'device_type' => InsightsDeviceType::Tablet]);

    expect(BuildDeviceBreakdownQueryAction::run(countryDeviceReportWindow($siteId))->all())->toBe([
        ['device_type' => 'mobile', 'visits' => 3],
        ['device_type' => 'desktop', 'visits' => 2],
        ['device_type' => 'tablet', 'visits' => 0],
    ])
        ->and(BuildDeviceBreakdownQueryAction::run(countryDeviceReportWindow((int) $otherSite->getKey()))->all())->toBe([
            ['device_type' => 'tablet', 'visits' => 6],
            ['device_type' => 'desktop', 'visits' => 0],
            ['device_type' => 'mobile', 'visits' => 0],
        ]);
});

it('shows a report again from a cache that keeps no objects', function (Closure $report): void {
    LaravelDefaultCache::use();
    config()->set('capell-insights.dashboard_cache_ttl_seconds', 60);
    $siteId = (int) Site::factory()->create()->getKey();
    countryDeviceReportVisits(1, [
        'site_id' => $siteId, 'country_code' => 'GB', 'device_type' => InsightsDeviceType::Desktop, 'utm_source' => 'newsletter',
        'last_seen_at' => CarbonImmutable::parse('2026-09-07 10:05:00'),
    ]);
    InsightsEvent::factory()->create([
        'visit_id' => InsightsVisit::query()->sole()->getKey(),
        'site_id' => $siteId,
        'type' => InsightsEventType::Custom,
        'event_name' => 'signup_started',
        'occurred_at' => CarbonImmutable::parse('2026-09-07 10:01:00'),
    ]);

    $first = $report(countryDeviceReportWindow($siteId));

    expect($first)->toBeInstanceOf(Collection::class)->not->toBeEmpty()
        ->and($report(countryDeviceReportWindow($siteId)))->toEqual($first);
})->with([
    'countries' => [fn (InsightsWindowData $window): Collection => BuildTopCountriesQueryAction::run($window)],
    'devices' => [fn (InsightsWindowData $window): Collection => BuildDeviceBreakdownQueryAction::run($window)],
    'sources' => [fn (InsightsWindowData $window): Collection => BuildAcquisitionSourcesQueryAction::run($window)],
    'actions' => [fn (InsightsWindowData $window): Collection => BuildTopActionsQueryAction::run($window)],
    'journeys' => [fn (InsightsWindowData $window): Collection => BuildRecentJourneysQueryAction::run(window: $window)],
]);
