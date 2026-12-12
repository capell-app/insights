<?php

declare(strict_types=1);

use Capell\Insights\Actions\AnonymizeInsightsVisitAction;
use Capell\Insights\Actions\BuildInsightsVisitPrivacyExportAction;
use Capell\Insights\Actions\PurgeInsightsDataAction;
use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Models\InsightsVisit;
use Carbon\CarbonImmutable;

it('discloses the visit\'s country and device class in the privacy export', function (): void {
    $visit = InsightsVisit::factory()->create(['country_code' => 'GB', 'device_type' => InsightsDeviceType::Tablet]);

    $export = BuildInsightsVisitPrivacyExportAction::run($visit);

    expect($export['visit'])->toMatchArray(['country_code' => 'GB', 'device_type' => 'tablet']);
});

it('erases the country but keeps the device class when a visit is anonymised', function (): void {
    $visit = InsightsVisit::factory()->create(['country_code' => 'GB', 'device_type' => InsightsDeviceType::Mobile]);

    $anonymised = AnonymizeInsightsVisitAction::run($visit);

    expect($anonymised->country_code)->toBeNull()
        ->and($anonymised->device_type)->toBe(InsightsDeviceType::Mobile)
        ->and($anonymised->landing_url)->toBe('/erased-insights-visit');
});

it('removes the country and device class with a visit past retention', function (): void {
    CarbonImmutable::setTestNow('2026-07-05 00:00:00');

    try {
        $old = InsightsVisit::factory()->create([
            'country_code' => 'GB',
            'device_type' => InsightsDeviceType::Mobile,
            'started_at' => now()->subDays(120),
            'last_seen_at' => now()->subDays(120),
        ]);
        $recent = InsightsVisit::factory()->create([
            'country_code' => 'DE',
            'device_type' => InsightsDeviceType::Desktop,
            'started_at' => now()->subDays(10),
            'last_seen_at' => now()->subDays(10),
        ]);

        PurgeInsightsDataAction::run(90);

        expect(InsightsVisit::query()->whereNotNull('country_code')->pluck('country_code')->all())->toBe(['DE'])
            ->and(InsightsVisit::query()->whereKey($old->getKey())->exists())->toBeFalse()
            ->and(InsightsVisit::query()->whereKey($recent->getKey())->value('device_type'))->toBe(InsightsDeviceType::Desktop);
    } finally {
        CarbonImmutable::setTestNow();
    }
});
