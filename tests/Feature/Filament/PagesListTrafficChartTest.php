<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Site;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Filament\Widgets\PagesListTrafficChart;
use Capell\Insights\Models\InsightsDailyRollup;
use Capell\Insights\Settings\InsightsSettings;
use Capell\Insights\Tests\Fixtures\Models\SiteScopedUser;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

function pageViewRollup(Site $site, CarbonImmutable $day, int $views, string $type = 'page_view'): void
{
    InsightsDailyRollup::query()->create([
        'day' => $day->toDateString(),
        'site_id' => $site->getKey(),
        'site_scope_id' => $site->getKey(),
        'language_scope_id' => 0,
        'language_id' => null,
        'type' => $type,
        'path' => '/',
        'page_views' => $views,
    ]);
}

// Outcome: the line a person sees has one point a day and counts views only; the drawing itself is a canvas.
it('shows the last 30 days of page views above the Pages list', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $today = CarbonImmutable::today('UTC');
    pageViewRollup($site, $today, 7);
    pageViewRollup($site, $today->subDays(29), 3);
    pageViewRollup($site, $today->subDays(30), 100);
    pageViewRollup($site, $today, 50, InsightsEventType::Click->value);

    expect(PageResource::getWidgets())->not->toContain(PagesListTrafficChart::class);
    $settings = resolve(InsightsSettings::class);
    $settings->show_page_views_above_lists = true;
    $settings->save();

    expect(PageResource::getWidgets())->toContain(PagesListTrafficChart::class);

    $chart = Livewire::test(PagesListTrafficChart::class)->assertSuccessful()->instance();
    assert($chart instanceof PagesListTrafficChart);
    /** @var array{labels: list<string>, datasets: list<array{label: string, data: list<int>}>} $data */
    $data = new ReflectionMethod($chart, 'getData')->invoke($chart);
    $series = $data['datasets'][0]['data'];

    expect($series)->toHaveCount(30)
        ->and(array_sum($series))->toBe(10)
        ->and(end($series))->toBe(7)
        ->and($series[0])->toBe(3);
});

it('is not offered to someone who cannot open Insights', function (): void {
    Permission::findOrCreate('ViewAny:Page', 'web');
    test()->actingAs(test()->createUserWithPermission('ViewAny:Page'));

    expect(PagesListTrafficChart::canView())->toBeFalse();
});

it('totals only the sites a person with one site can read', function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    config(['permission.teams' => true]);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();

    try {
        $siteA = Site::factory()->createOne();
        $siteB = Site::factory()->createOne();
        $viewer = Role::query()->firstOrCreate(['name' => 'pages-chart-viewer', 'guard_name' => 'web']);
        $viewer->givePermissionTo(Permission::findOrCreate('View:InsightsPage', 'web'));

        $actor = new SiteScopedUser;
        $actor->forceFill(['name' => 'One site', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')])->save();
        $actor->refresh();
        $actor->assignRoleForSite($siteA, $viewer);
        $registrar->setPermissionsTeamId($siteA->getKey());
        test()->actingAs($actor);

        $today = CarbonImmutable::today('UTC');
        pageViewRollup($siteA, $today, 3);
        pageViewRollup($siteB, $today, 900);

        $chart = Livewire::test(PagesListTrafficChart::class)->assertSuccessful()->instance();
        assert($chart instanceof PagesListTrafficChart);

        expect(pagesChartTotal($chart))->toBe(3);
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
    }
});

/** @param array<string, mixed> $state */
function pagesChartTotalFor(array $state): int
{
    $chart = Livewire::test(PagesListTrafficChart::class, $state)->instance();
    assert($chart instanceof PagesListTrafficChart);

    return pagesChartTotal($chart);
}

function pagesChartTotal(PagesListTrafficChart $chart): int
{
    /** @var array{datasets: list<array{data: list<int>}>} $data */
    $data = (fn (): array => $this->getData())->call($chart);

    return array_sum($data['datasets'][0]['data']);
}

it('follows the site tab or site filter of the Pages list', function (): void {
    test()->actingAsAdmin();
    $siteA = Site::factory()->createOne();
    $siteB = Site::factory()->createOne();
    $today = CarbonImmutable::today('UTC');
    pageViewRollup($siteA, $today, 4);
    pageViewRollup($siteB, $today, 20);

    expect(pagesChartTotalFor([]))->toBe(24)
        ->and(pagesChartTotalFor(['activeTab' => (string) $siteA->getKey()]))->toBe(4)
        ->and(pagesChartTotalFor(['tableFilters' => ['site_id' => ['value' => (string) $siteB->getKey()]]]))->toBe(20);
});

it('is hidden when there are no sites', function (): void {
    test()->actingAsAdmin();

    expect(PagesListTrafficChart::canView())->toBeFalse();
});

it('is hidden and empty when the rollups table is missing', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    Schema::drop('insights_daily_rollups');

    expect(PagesListTrafficChart::canView())->toBeFalse()
        ->and(pagesChartTotal(new PagesListTrafficChart))->toBe(0);
});

// Outcome: an open Pages list asks the server nothing by itself.
it('does not poll', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    Livewire::test(PagesListTrafficChart::class)->assertOk()->assertDontSeeHtml('wire:poll');
});
