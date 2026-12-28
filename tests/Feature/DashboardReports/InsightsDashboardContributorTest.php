<?php

declare(strict_types=1);

use Capell\Admin\Data\Dashboard\DashboardKpiData;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardKpisFilamentWidget;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Filament\Widgets\DashboardTopPagesTable;
use Capell\Insights\Filament\Widgets\DashboardTrafficChart;
use Capell\Insights\Models\InsightsDailyRollup;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Insights\Support\Dashboard\InsightsDashboardFigures;
use Capell\Insights\Tests\Fixtures\Models\SiteScopedUser;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/** Asserts a dashboard card carries the given state, whatever the attribute line breaks. */
function insightsDashboardCard(string $kind, string $key, string $attribute, string $value, bool $present = true): Closure
{
    return static function (Testable $component) use ($kind, $key, $attribute, $value, $present): void {
        $pattern = sprintf('/data-%s-card="%s"\s+data-%s="%s"/', $kind, $key, $attribute, $value);
        expect((bool) preg_match($pattern, (string) $component->html()))->toBe($present);
    };
}

/** @return array{Site, User} */
function actingAsInsightsViewer(): array
{
    $site = Site::factory()->create();
    Permission::findOrCreate('View:InsightsPage', 'web');
    $user = User::factory()->create()->givePermissionTo('View:InsightsPage');
    $user->roles()->attach(Role::findOrCreate('insights-viewer', 'web'), ['team_id' => $site->id]);
    test()->actingAs($user);

    return [$site, $user];
}

/** @param list<DashboardKpiData> $kpis */
function insightsDashboardKpi(array $kpis, string $key): DashboardKpiData
{
    foreach ($kpis as $kpi) {
        if ($kpi->key === $key) {
            return $kpi;
        }
    }

    throw new RuntimeException('Missing dashboard KPI: ' . $key);
}

function insightsDashboardRollup(int $daysAgo, int $views, ?int $siteId = null): void
{
    InsightsDailyRollup::query()->create([
        'day' => CarbonImmutable::today()->subDays($daysAgo)->toDateString(),
        'site_id' => $siteId,
        'site_scope_id' => $siteId ?? 0,
        'language_scope_id' => 0,
        'type' => InsightsEventType::PageView->value,
        'path' => '/page-' . $daysAgo,
        'url' => 'https://example.test/page-' . $daysAgo,
        'events' => $views,
        'page_views' => $views,
        'clicks' => 0,
        'unique_visits' => 1,
    ]);
}

it('turns the traffic card amber when page views fall well below the previous 30 days', function (): void {
    [$site] = actingAsInsightsViewer();
    insightsDashboardRollup(40, 100, $site->id);
    insightsDashboardRollup(5, 40, $site->id);

    livewire(DashboardAlertsFilamentWidget::class)
        ->tap(insightsDashboardCard('status', 'traffic', 'state', 'attention'))
        ->assertSee('Page views 60% down on the usual');

    livewire(DashboardKpisFilamentWidget::class)
        ->tap(insightsDashboardCard('kpi', 'page-views', 'trend', 'bad'))
        ->assertSee('60% down on the previous 30 days')
        ->assertSeeHtml('statsOverviewStatChart(');
});

it('keeps the traffic card green when visits hold up, and says so when none are counted', function (): void {
    [$site] = actingAsInsightsViewer();

    livewire(DashboardAlertsFilamentWidget::class)
        ->tap(insightsDashboardCard('status', 'traffic', 'state', 'unavailable'))
        ->assertSee('No visits counted in the last 60 days. Visits are added up every night, so the first ones show the next day.');

    insightsDashboardRollup(40, 100, $site->id);
    insightsDashboardRollup(5, 110, $site->id);
    cache()->flush();

    livewire(DashboardAlertsFilamentWidget::class)
        ->tap(insightsDashboardCard('status', 'traffic', 'state', 'healthy'))
        ->assertSee('Page views 10% up on the usual');
});

it('shows no traffic figures to someone who may not open Insights', function (): void {
    test()->actingAsUser();
    insightsDashboardRollup(5, 40);

    livewire(DashboardAlertsFilamentWidget::class)->assertDontSeeHtml('data-status-card="traffic"');
    livewire(DashboardKpisFilamentWidget::class)->assertDontSeeHtml('data-kpi-card="page-views"');
});

it('keeps visitor and page view KPIs after a persistent cache hit without unserializing classes', function (): void {
    [$site] = actingAsInsightsViewer();
    insightsDashboardRollup(5, 40, $site->id);
    $directory = storage_path('framework/cache/insights-dashboard-' . bin2hex(random_bytes(8)));
    $files = new Filesystem;
    Cache::extend('dashboard-persistent', fn (): Repository => new Repository(new FileStore($files, $directory, serializableClasses: false)));
    config()->set('cache.stores.dashboard-persistent', ['driver' => 'dashboard-persistent']);
    Cache::setDefaultDriver('dashboard-persistent');

    try {
        livewire(DashboardKpisFilamentWidget::class)
            ->assertSeeHtml('data-kpi-card="visitors"')
            ->assertSeeHtml('data-kpi-card="page-views"');

        livewire(DashboardKpisFilamentWidget::class)
            ->assertSeeHtml('data-kpi-card="visitors"')
            ->assertSeeHtml('data-kpi-card="page-views"');
    } finally {
        $files->deleteDirectory($directory);
    }
});

it('compares the last thirty complete days with the preceding thirty days in the authorised site', function (): void {
    CarbonImmutable::withTestNow(CarbonImmutable::parse('2026-12-03 12:00:00 UTC'), function (): void {
        [$site] = actingAsInsightsViewer();
        $foreign = Site::factory()->createOne();
        foreach ([[1, 10], [30, 20], [31, 40], [60, 30], [61, 900], [0, 900]] as [$days, $views]) {
            insightsDashboardRollup($days, $views, $site->id);
        }

        insightsDashboardRollup(1, 900, $foreign->id);

        livewire(DashboardTrafficChart::class, ['pageFilters' => ['site_id' => $site->id, 'date_range' => 'last_30_days']])
            ->assertOk()
            ->assertSee('30 views · 40 fewer (57%) than the previous period')
            ->assertSee('3 Nov 2026')
            ->assertSee('2 Dec 2026')
            ->assertSee('4 Oct 2026')
            ->assertSee('2 Nov 2026');
    });
});

it('checks Insights authority per site for native charts top pages and fixed traffic figures', function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    config(['permission.teams' => true]);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
    try {
        $siteA = Site::factory()->createOne();
        $siteB = Site::factory()->createOne();
        $viewer = Role::query()->firstOrCreate(['name' => 'native-insights-viewer', 'guard_name' => 'web']);
        $editor = Role::query()->firstOrCreate(['name' => 'native-insights-editor', 'guard_name' => 'web']);
        $viewer->givePermissionTo(Permission::findOrCreate('View:InsightsPage', 'web'));
        foreach (['ViewAny:Page', 'View:Page'] as $ability) {
            $permission = Permission::findOrCreate($ability, 'web');
            $viewer->givePermissionTo($permission);
            $editor->givePermissionTo($permission);
        }

        $actor = new SiteScopedUser;
        $actor->forceFill(['name' => 'Mixed Insights roles', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')])->save();
        $actor->refresh();
        $actor->assignRoleForSite($siteA, $viewer);
        $actor->assignRoleForSite($siteB, $editor);
        $registrar->setPermissionsTeamId($siteB->id);
        test()->actingAs($actor);
        foreach ([[$siteA, 3, 'Allowed Insights page'], [$siteB, 900, 'Private Insights page']] as [$site, $views, $title]) {
            insightsDashboardRollup(1, $views, $site->id);
            $visit = InsightsVisit::factory()->createOne(['site_id' => $site->id, 'sample_weight' => $views === 3 ? 1 : 900]);
            InsightsEvent::factory()->createOne(['visit_id' => $visit->id, 'site_id' => $site->id, 'occurred_at' => CarbonImmutable::yesterday('UTC')->addHours(12)]);
            SiteDomain::factory()->site($site)->language($site->language)->createOne(['default' => true]);
            $page = Page::withoutEvents(fn () => Page::factory()->site($site)->createOne(['name' => $title]));
            PageUrl::factory()->page($page)->language($site->language)->site($site)->state(['url' => '/page-1'])->createOne();
        }

        $figures = new InsightsDashboardFigures;
        expect(insightsDashboardKpi($figures->kpis($actor, null), 'page-views')->current)->toBe(3)
            ->and(insightsDashboardKpi($figures->kpis($actor, null), 'visitors')->current)->toBe(1)
            ->and($figures->kpis($actor, $siteB->id))->toBe([])
            ->and($figures->alerts($actor, $siteB->id))->toBe([])
            ->and(DashboardTrafficChart::hasRecordedVisits($actor, 'last_30_days', $siteB->id, null))->toBeFalse();
        livewire(DashboardTrafficChart::class, ['pageFilters' => ['site_id' => null, 'date_range' => 'last_30_days']])->assertSee('3 views.');
        livewire(DashboardTrafficChart::class, ['pageFilters' => ['site_id' => $siteB->id, 'date_range' => 'last_30_days']])->assertSee(__('capell-admin::dashboard.traffic_no_visits'));
        livewire(DashboardTopPagesTable::class, ['pageFilters' => ['site_id' => null, 'date_range' => 'last_30_days']])->assertSee('Allowed Insights page')->assertDontSee('Private Insights page');
        livewire(DashboardTopPagesTable::class, ['pageFilters' => ['site_id' => $siteB->id, 'date_range' => 'last_30_days']])->assertDontSee('Private Insights page');
        expect($registrar->getPermissionsTeamId())->toBe($siteB->id);
        $actor->removeRoleForSite($siteA, $viewer);
        expect($figures->kpis($actor, null))->toBe([])
            ->and(DashboardTrafficChart::hasRecordedVisits($actor, 'last_30_days', null, null))->toBeFalse();
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});

it('lists the top pages when an uninstalled extension left its address behind', function (): void {
    [$site, $actor] = actingAsInsightsViewer();
    $actor->givePermissionTo(Permission::findOrCreate('ViewAny:Page', 'web'), Permission::findOrCreate('View:Page', 'web'));
    SiteDomain::factory()->site($site)->language($site->language)->createOne(['default' => true]);

    foreach ([1 => 'Left behind', 2 => 'Still here'] as $day => $name) {
        insightsDashboardRollup($day, 9, $site->id);
        $page = Page::withoutEvents(fn () => Page::factory()->site($site)->createOne(['name' => $name]));
        PageUrl::factory()->page($page)->language($site->language)->site($site)->state(['url' => '/page-' . $day])->createOne();
    }

    PageUrl::query()->where('url', '/page-1')->update(['pageable_type' => 'record_of_an_uninstalled_extension']);

    livewire(DashboardTopPagesTable::class, ['pageFilters' => ['site_id' => $site->id, 'date_range' => 'last_30_days']])
        ->assertOk()
        ->assertSee('Still here')
        ->assertDontSee('Left behind');
});

it('keeps every traffic figure within the supplied actors accessible sites', function (): void {
    [$site, $actor] = actingAsInsightsViewer();
    $other = Site::factory()->create();
    $actor->roles()->attach(Role::findOrCreate('insights-viewer', 'web'), ['team_id' => $other->id]);
    $foreign = Site::factory()->create();
    foreach ([[$site, 40, 100], [$site, 5, 40], [$other, 40, 20], [$other, 5, 10], [$foreign, 40, 900], [$foreign, 5, 900]] as [$scope, $days, $views]) {
        insightsDashboardRollup($days, $views, $scope->id);
    }

    insightsDashboardRollup(5, 700); // Unassigned traffic must not enter a site-scoped total.
    foreach ([$site, $other, $foreign] as $scope) {
        $visit = InsightsVisit::factory()->create(['site_id' => $scope->id]);
        InsightsEvent::factory()->create([
            'visit_id' => $visit->id,
            'site_id' => $scope->id,
            'occurred_at' => CarbonImmutable::today()->subDays(5)->addHour(),
        ]);
    }

    // A different authenticated actor must not supply the scope for the explicit contributor actor.
    $global = User::factory()->create();
    $global->assignGlobalRole('super_admin');

    test()->actingAs($global);
    $figures = new InsightsDashboardFigures;
    $kpis = $figures->kpis($actor, null);
    expect(insightsDashboardKpi($kpis, 'page-views')->current)->toBe(50)
        ->and(insightsDashboardKpi($kpis, 'page-views')->previous)->toBe(120)
        ->and(array_sum(insightsDashboardKpi($kpis, 'page-views')->sparkline))->toBe(50)
        ->and(insightsDashboardKpi($kpis, 'visitors')->current)->toBe(2)
        ->and($figures->alerts($actor, null)[0]->signals[0]->count)->toBe(50);

    $selected = $figures->kpis($actor, $site->id);
    expect(insightsDashboardKpi($selected, 'page-views')->current)->toBe(40)
        ->and(insightsDashboardKpi($selected, 'visitors')->current)->toBe(1)
        ->and($figures->alerts($actor, $site->id)[0]->signals[0]->count)->toBe(40)
        ->and($figures->kpis($actor, $foreign->id))->toBe([])
        ->and($figures->alerts($actor, $foreign->id))->toBe([])
        ->and($figures->kpis($actor, 999999))->toBe([]);

    expect(insightsDashboardKpi($figures->kpis($global, null), 'page-views')->current)->toBe(950)
        ->and(insightsDashboardKpi($figures->kpis($global, $site->id), 'page-views')->current)->toBe(40);
});

it('returns no traffic figures when page permission has no accessible sites', function (): void {
    $site = Site::factory()->create();
    insightsDashboardRollup(5, 300, $site->id);
    Permission::findOrCreate('View:InsightsPage', 'web');
    $actor = User::factory()->create()->givePermissionTo('View:InsightsPage');
    $figures = new InsightsDashboardFigures;

    expect($figures->alerts($actor, null))->toBe([])
        ->and($figures->kpis($actor, null))->toBe([]);
});
