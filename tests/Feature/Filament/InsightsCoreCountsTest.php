<?php

declare(strict_types=1);

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\Activity\PruneActivityBucketsAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Insights\Actions\BuildInsightsWorkspaceAction;
use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Filament\Pages\InsightsPage;
use Capell\Insights\Filament\Widgets\DashboardTopPagesTable;
use Capell\Insights\Filament\Widgets\DashboardTrafficChart;
use Capell\Insights\Filament\Widgets\RecentJourneysFilamentWidget;
use Capell\Insights\Filament\Widgets\TopActionsFilamentWidget;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Panel;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-02 12:00:00 UTC');
    config()->set('capell-insights.dashboard_cache_ttl_seconds', 0);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('reads Core counts after the real rollup and prune instead of consented visit events', function (): void {
    $language = Language::factory()->create(['code' => 'en']);
    $site = Site::factory()->create(['language_id' => $language->id]);
    $url = PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $language->id, 'url' => '/core-counted']);
    $record = resolve(RecordActivityBucketAction::class);
    $day = CarbonImmutable::parse('2026-11-20 12:00:00 UTC');
    foreach (range(1, 4) as $unused) {
        $record->execute($site, 'en', ActivityBucketSubjectEnum::PageView, (string) $url->id, $day);
    }

    $record->execute($site, 'en', ActivityBucketSubjectEnum::Click, $url->id . ' button', $day);
    $foreign = Site::factory()->create();
    $record->execute($foreign, 'en', ActivityBucketSubjectEnum::PageView, (string) $url->id, $day);
    $record->execute($site, 'de', ActivityBucketSubjectEnum::PageView, (string) $url->id, $day);

    $visit = InsightsVisit::factory()->create(['site_id' => $site->id, 'language_id' => $language->id]);
    InsightsEvent::factory()->create(['visit_id' => $visit->id, 'site_id' => $site->id, 'language_id' => $language->id, 'type' => InsightsEventType::PageView, 'path' => '/consented-only', 'occurred_at' => $day]);

    $this->artisan('capell:activity:rollup')->assertSuccessful();
    expect(resolve(PruneActivityBucketsAction::class)->execute(days: 1))->toBe(4)
        ->and(ActivityBucket::query()->count())->toBe(0);

    $window = new InsightsWindowData(CarbonImmutable::parse('2026-11-03'), CarbonImmutable::parse('2026-12-02')->endOfDay(), $site->id, $language->id);
    $report = BuildInsightsWorkspaceAction::run($window, true);
    expect($report->metrics[1])->toMatchArray(['value' => 4])
        ->and($report->metrics[2]['value'])->toBe(1)
        ->and($report->metrics[0]['label'])->toBe('Visitor-days')
        ->and($report->sections['content'][0]->rows)->toBe([['/core-counted', '4']]);

    $this->actingAsAdmin();
    $panel = Panel::make()->id('admin')->path('admin')->default();
    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
    Livewire::test(InsightsPage::class)
        ->set('siteId', $site->id)->set('languageId', $language->id)
        ->set('startsOn', '2026-11-03')->set('endsOn', '2026-12-02')
        ->call('applyFilters')->assertOk()->assertSee('/core-counted')->assertSee('Visitor-days');
});

it('keeps behavioural widgets on both dashboards without a second traffic counter', function (): void {
    $this->actingAsAdmin();
    Livewire::test(RecentJourneysFilamentWidget::class)->assertOk();
    Livewire::test(TopActionsFilamentWidget::class)->assertOk();
    $expected = [
        DashboardEnum::Main->value => [RecentJourneysFilamentWidget::class, TopActionsFilamentWidget::class, DashboardTrafficChart::class, DashboardTopPagesTable::class],
        DashboardEnum::MarketingStudio->value => [RecentJourneysFilamentWidget::class, TopActionsFilamentWidget::class],
    ];
    foreach ([DashboardEnum::Main, DashboardEnum::MarketingStudio] as $dashboard) {
        $widgets = CapellAdmin::getDashboardFilamentWidgets($dashboard);
        $owned = array_values(array_filter($widgets, fn (string $class): bool => str_starts_with($class, 'Capell\\Insights\\')));
        expect($owned)->toEqualCanonicalizing($expected[$dashboard->value]);
    }

    expect(collect(CapellAdmin::getOverviewStats(false))->pluck('key')->filter(fn (mixed $key): bool => is_string($key) && str_starts_with($key, 'insights_overview.'))->all())->toBe([]);
});

it('uses the selected calendar dates for Core UTC counts in a non UTC application', function (string $timezone): void {
    $site = Site::factory()->create();
    foreach ([1, 2, 3] as $day) {
        ActivityBucket::query()->create([
            'site_id' => $site->id, 'language' => 'en', 'subject_type' => ActivityBucketSubjectEnum::PageView,
            'subject_key' => '42', 'bucket_started_at' => '2026-12-0' . $day . ' 12:00:00', 'count' => $day,
        ]);
    }

    $window = new InsightsWindowData(
        CarbonImmutable::parse('2026-12-02', $timezone),
        CarbonImmutable::parse('2026-12-02', $timezone)->endOfDay(),
        $site->id,
    );

    expect(BuildInsightsWorkspaceAction::run($window, false)->metrics[1]['value'])->toBe(2);
})->with(['America/New_York', 'Asia/Tokyo']);
