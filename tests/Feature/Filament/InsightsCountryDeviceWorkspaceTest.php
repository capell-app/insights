<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Filament\Pages\InsightsPage;
use Capell\Insights\Models\InsightsVisit;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Panel;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-09-08 12:00:00');
    config()->set('capell-insights.dashboard_cache_ttl_seconds', 0);
    $this->actingAsAdmin();
    $panel = Panel::make()->id('admin')->path('admin')->default();
    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('shows top countries by name and the device breakdown beside the acquisition sources', function (): void {
    $site = Site::factory()->create(['name' => 'Editorial site']);
    $visit = ['site_id' => $site->getKey(), 'started_at' => CarbonImmutable::parse('2026-09-07 10:00:00')];
    InsightsVisit::factory()->count(2)->create([...$visit, 'country_code' => 'GB', 'device_type' => InsightsDeviceType::Mobile]);
    InsightsVisit::factory()->create([...$visit, 'country_code' => 'DE', 'device_type' => InsightsDeviceType::Desktop]);

    Livewire::test(InsightsPage::class)
        ->set('siteId', $site->getKey())
        ->assertOk()
        ->assertSeeInOrder([
            'Acquisition sources',
            'Top countries', 'Country', 'Visits', 'United Kingdom', '2', 'Germany', '1',
            'Devices', 'Device', 'Visits', 'Share of visits', 'Mobile', '2', '67%', 'Desktop', '1', '33%', 'Tablet', '0', '0%',
        ])
        ->assertDontSee('Country and device recording is switched off');
});

it('explains an empty country report, and says when recording is switched off', function (bool $recording, string $message): void {
    $site = Site::factory()->create(['name' => 'Editorial site']);
    $this->saveInsightsSettings(['record_country_and_device' => $recording]);

    Livewire::test(InsightsPage::class)
        ->set('siteId', $site->getKey())
        ->assertOk()
        ->assertSeeInOrder(['Top countries', $message, 'Devices']);
})->with([
    'recording' => [true, 'No visits with a known country in this period.'],
    'switched off' => [false, 'Country and device recording is switched off in Insights settings'],
]);
