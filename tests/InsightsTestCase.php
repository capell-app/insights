<?php

declare(strict_types=1);

namespace Capell\Insights\Tests;

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\SettingsMigrationProviderInterface;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Insights\Providers\InsightsServiceProvider;
use Capell\Insights\Settings\InsightsSettings;
use Capell\Insights\Settings\InsightsSettingsMigrationProvider;
use Capell\PrivacyCenter\Providers\PrivacyCenterServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Support\ManifestProviders;
use Illuminate\Foundation\Application;
use Livewire\LivewireServiceProvider;
use MichalOravec\PaginateRoute\PaginateRouteServiceProvider;
use Override;

class InsightsTestCase extends AbstractTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('capell-insights.ingest.queue_enabled', false);
        config()->set('capell-insights.require_signed_beacons', false);
        $this->withHeader('Origin', 'http://localhost');

        $this->registerAndMigrateSettings(
            CapellCore::getSettingMigrations(),
            __DIR__ . '/../../../vendor/capell-app/core/database/settings',
        );

        $this->registerAndMigrateSettings(
            CapellAdmin::getSettingMigrations(),
            __DIR__ . '/../../../vendor/capell-app/admin/database/settings',
        );

        if ($this->app instanceof Application && $this->app->bound(SettingsMigrationProviderInterface::class)) {
            $this->registerAndMigrateSettings(
                resolve(SettingsMigrationProviderInterface::class)->getSettingMigrations(),
                __DIR__ . '/../../../vendor/capell-app/frontend/database/settings',
            );
        }

        /** @var InsightsSettingsMigrationProvider $insightsSettingsMigrationProvider */
        $insightsSettingsMigrationProvider = resolve(InsightsSettingsMigrationProvider::class);

        $this->registerAndMigrateSettings(
            $insightsSettingsMigrationProvider->getSettingMigrations(),
            $insightsSettingsMigrationProvider->path(),
        );
    }

    /**
     * Places the test host, http://localhost, on a live site. Insights records nothing for a
     * request from a host that is no site, so a test of what the routes record needs one.
     */
    public function serveTestHostSite(): Site
    {
        return SiteDomain::factory()->createOne(['domain' => 'localhost', 'scheme' => 'http', 'path' => null])->site;
    }

    /**
     * Save Insights settings for a test; saved settings drive tracking and consent.
     *
     * @param  array<string, mixed>  $values
     */
    public function saveInsightsSettings(array $values): void
    {
        $settings = resolve(InsightsSettings::class);
        $settings->fill($values);
        $settings->save();
    }

    protected function getPackageServiceName(): string
    {
        return 'capell-insights';
    }

    /**
     * @param  Application  $app
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            AdminServiceProvider::class,
            FrontendServiceProvider::class,
            PaginateRouteServiceProvider::class,
            LivewireServiceProvider::class,
            ...ManifestProviders::for('privacy-center'),
            InsightsServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FrontendServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(PrivacyCenterServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(InsightsServiceProvider::$packageName);
    }
}
