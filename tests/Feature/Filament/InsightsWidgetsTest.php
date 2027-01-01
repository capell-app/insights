<?php

declare(strict_types=1);

use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Filament\Settings\Contributors\InsightsDashboardSettingsContributor;
use Capell\Insights\Filament\Widgets\RecentJourneysFilamentWidget;
use Capell\Insights\Filament\Widgets\TopActionsFilamentWidget;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Insights\Tests\Fixtures\Models\SiteScopedUser;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

it('exposes insights dashboard settings keys with translated labels', function (): void {
    $entries = (new InsightsDashboardSettingsContributor)->settingsKeys();

    expect(collect($entries)->pluck('key')->all())->toBe([
        'insights_recent_journeys',
        'insights_top_actions',
    ]);

    foreach ($entries as $entry) {
        expect($entry['label'])->toBeString()->not->toBe('')
            ->and(str_contains($entry['label'], 'capell-insights::'))->toBeFalse()
            ->and($entry['group'])->toBeString()->not->toBe('');
    }
});

it('has concrete translations for insights widget labels', function (): void {
    $translationKeys = [
        'popular_pages',
        'trending_pages',
        'recent_journeys',
        'top_actions',
        'acquisition_sources',
        'metric',
        'value',
        'path',
        'source',
        'medium',
        'campaign',
        'referrer',
        'visits',
        'page_views',
        'unique_visits',
        'clicks',
        'current_page_views',
        'previous_page_views',
        'change',
        'visit',
        'steps',
        'last_path',
        'action',
        'events',
        'direct',
        'referral',
    ];

    foreach ($translationKeys as $translationKey) {
        $translated = __('capell-insights::widgets.' . $translationKey);

        expect($translated)->toBeString()->not->toBe('capell-insights::widgets.' . $translationKey);
    }
});

it('registers the insights dashboard settings contributor', function (): void {
    $contributors = collect(app()->tagged(DashboardSettingsContributor::TAG))
        ->map(fn (DashboardSettingsContributor $contributor): string => $contributor::class);

    expect($contributors)->toContain(InsightsDashboardSettingsContributor::class);

});

it('shows only what visitors did on the site and in the language chosen on the dashboard', function (): void {
    $this->actingAsAdmin();
    config()->set('capell-insights.dashboard_cache_ttl_seconds', 0);
    $english = Language::factory()->create(['code' => 'en']);
    $german = Language::factory()->create(['code' => 'de']);
    $chosen = Site::factory()->create(['language_id' => $english->getKey()]);
    $other = Site::factory()->create(['language_id' => $english->getKey()]);

    foreach ([[$chosen, $english, 'chosen_english'], [$chosen, $german, 'chosen_german'], [$other, $english, 'other_english']] as [$site, $language, $name]) {
        $place = ['site_id' => $site->getKey(), 'language_id' => $language->getKey()];
        $visit = InsightsVisit::factory()->create($place);
        InsightsEvent::factory()->create([
            ...$place,
            'visit_id' => $visit->getKey(),
            'type' => InsightsEventType::Custom,
            'event_name' => $name,
            'path' => '/' . $name,
        ]);
    }

    foreach ([RecentJourneysFilamentWidget::class, TopActionsFilamentWidget::class] as $widget) {
        $filters = ['date_range' => 'today', 'site_id' => $chosen->getKey()];

        Livewire::test($widget, ['pageFilters' => $filters])
            ->assertSee('chosen_english')
            ->assertSee('chosen_german')
            ->assertDontSee('other_english');

        Livewire::test($widget, ['pageFilters' => [...$filters, 'language' => 'de']])
            ->assertSee('chosen_german')
            ->assertDontSee('chosen_english');
    }
});

it('follows the role a person has on the site chosen on the dashboard', function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    config(['permission.teams' => true]);
    config()->set('capell-insights.dashboard_cache_ttl_seconds', 0);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();

    try {
        $managed = Site::factory()->createOne();
        $written = Site::factory()->createOne();
        $manager = Role::query()->firstOrCreate(['name' => config()->string('capell.roles.administrator'), 'guard_name' => 'web']);
        $writer = Role::query()->firstOrCreate(['name' => 'insights-widgets-writer', 'guard_name' => 'web']);
        $actor = new SiteScopedUser;
        $actor->forceFill(['name' => 'Two roles', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')])->save();
        $actor->refresh();
        $actor->assignRoleForSite($managed, $manager);
        $actor->assignRoleForSite($written, $writer);

        foreach ([[$managed, 'managed_site'], [$written, 'written_site']] as [$site, $name]) {
            InsightsEvent::factory()->create([
                'site_id' => $site->getKey(),
                'visit_id' => InsightsVisit::factory()->create(['site_id' => $site->getKey()])->getKey(),
                'type' => InsightsEventType::Custom,
                'event_name' => $name,
                'path' => '/' . $name,
            ]);
        }

        foreach ([RecentJourneysFilamentWidget::class, TopActionsFilamentWidget::class] as $widget) {
            $registrar->setPermissionsTeamId($managed->id);
            test()->actingAs($actor->fresh());

            Livewire::test($widget, ['pageFilters' => ['date_range' => 'today']])
                ->assertSee('managed_site')
                ->assertDontSee('written_site');
            Livewire::test($widget, ['pageFilters' => ['date_range' => 'today', 'site_id' => $written->getKey()]])
                ->assertDontSee('managed_site')
                ->assertDontSee('written_site');

            $registrar->setPermissionsTeamId(null);
            Livewire::test($widget, ['pageFilters' => ['date_range' => 'today']])
                ->assertDontSee('managed_site')
                ->assertDontSee('written_site');
        }
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }
});
