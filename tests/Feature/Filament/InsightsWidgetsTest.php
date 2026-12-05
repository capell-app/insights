<?php

declare(strict_types=1);

use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Insights\Filament\Settings\Contributors\InsightsDashboardSettingsContributor;
use Capell\Insights\Filament\Widgets\RecentJourneysFilamentWidget;
use Capell\Insights\Filament\Widgets\TopActionsFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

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

it('renders insights dashboard widgets', function (string $widgetClass): void {
    $this->actingAsAdmin();

    Livewire::test($widgetClass)->assertOk();
})->with([
    RecentJourneysFilamentWidget::class,
    TopActionsFilamentWidget::class,
]);
