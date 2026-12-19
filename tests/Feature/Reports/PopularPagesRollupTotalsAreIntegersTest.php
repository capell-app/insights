<?php

declare(strict_types=1);

use Capell\Insights\Actions\BuildPopularPagesQueryAction;
use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsDailyRollup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
});

// MariaDB returns SUM() as a decimal string. Stringified fetches make SQLite do the same, so this fails without the cast.
it('returns integer popular page totals summed from daily rollups', function (): void {
    DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    foreach (['2026-06-04', '2026-06-05'] as $day) {
        InsightsDailyRollup::query()->create([
            'day' => $day,
            'site_id' => null,
            'language_id' => null,
            'site_scope_id' => 0,
            'language_scope_id' => 0,
            'type' => InsightsEventType::PageView->value,
            'path' => '/docs',
            'url' => 'https://example.test/docs',
            'events' => 5,
            'page_views' => 5,
            'clicks' => 1,
            'unique_visits' => 3,
        ]);
    }

    $pages = BuildPopularPagesQueryAction::run(new InsightsWindowData(
        startsAt: CarbonImmutable::parse('2026-06-04 00:00:00'),
        endsAt: CarbonImmutable::parse('2026-06-05 00:00:00')->endOfDay(),
    ));

    $page = $pages->sole();

    expect($page['page_views'])->toBe(10)
        ->and($page['unique_visits'])->toBe(6)
        ->and($page['clicks'])->toBe(2);
});

it('leaves later tests with native integer fetches', function (): void {
    expect(DB::scalar('select 1'))->toBe(1);
});
