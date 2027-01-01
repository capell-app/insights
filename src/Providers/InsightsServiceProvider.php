<?php

declare(strict_types=1);

namespace Capell\Insights\Providers;

use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\Install\RegisterProviderCommandsInCurrentProcessAction;
use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Privacy\PrivacySubjectRegistry;
use Capell\Core\Support\Security\HtmlSanitizerProfileExtension;
use Capell\Core\Support\Security\HtmlSanitizerProfileRegistry;
use Capell\Core\Support\TableName;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Events\FrontendRenderPreparing;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Insights\Actions\ResolveInsightsRuntimeSettingsAction;
use Capell\Insights\Console\Commands\PurgeInsightsDataCommand;
use Capell\Insights\Console\Commands\RebuildInsightsDailyRollupsCommand;
use Capell\Insights\Filament\Settings\InsightsSettingsSchema;
use Capell\Insights\Listeners\InvalidatePublicPagesAfterInsightsSettingsSaved;
use Capell\Insights\Metrics\InsightsTrafficMetricsCollector;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsDailyRollup;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Models\InsightsVisit;
use Capell\Insights\Settings\InsightsSettings;
use Capell\Insights\Settings\InsightsSettingsMigrationProvider;
use Capell\Insights\Support\Privacy\InsightsPrivacyContributor;
use Capell\Insights\Support\RenderHooks\RegisterInsightsTrackerHook;
use Capell\Insights\Support\Security\InsightsCspHashSources;
use Capell\Insights\Support\TrackedEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Override;
use ReflectionProperty;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelSettings\Events\SettingsSaved;

final class InsightsServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-insights';

    public static string $packageName = 'capell-app/insights';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('capell-insights')
            ->hasTranslations()
            ->hasViews(self::$name)
            ->hasMigrations([
                '2026_05_10_190855_01_create_insights_visits_table',
                '2026_05_10_190855_02_create_insights_consents_table',
                '2026_05_10_190855_03_create_insights_events_table',
                '2026_05_10_190855_05_import_legacy_page_views',
                '2026_06_06_000001_create_insights_daily_rollups_table',
                '2026_07_22_000001_add_path_digest_to_insights_daily_rollups_table',
                '2026_09_25_000001_invalidate_legacy_insights_html_cache',
                '2026_11_12_000001_add_dedupe_key_to_insights_events_table',
                '2026_11_12_000002_strip_query_strings_from_insights_visit_urls',
                '2026_11_12_000003_add_visitor_hash_and_sample_weight_to_insights_visits_table',
                '2026_11_12_000004_create_insights_daily_visitors_table',
                '2026_12_08_000001_add_country_and_device_to_insights_visits_table',
                '2026_12_30_000010_index_the_columns_insights_looks_up',
            ]);
    }

    #[Override]
    public function registeringPackage(): void
    {
        // The original admin provider emitted contributions before the main provider.
        $this->app->register(AdminServiceProvider::class);

        parent::registeringPackage();
    }

    #[Override]
    public function packageRegistered(): void
    {
        $this->registerSettingsMigrations();
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', self::$name);
        $this->publishSettingsMigrations();
        Event::listen(SettingsSaved::class, InvalidatePublicPagesAfterInsightsSettingsSaved::class);
        Event::listen(FrontendRenderPreparing::class, static function (FrontendRenderPreparing $event): void {
            $event->context->setFrontendData(
                RegisterInsightsTrackerHook::RUNTIME_SETTINGS_FRONTEND_DATA_KEY,
                ResolveInsightsRuntimeSettingsAction::run(),
            );
        });
        // Late activation may run inside a foreign route group.
        $router = $this->app->make(Router::class);
        $groups = new ReflectionProperty(Router::class, 'groupStack');
        $previous = $groups->getValue($router);
        $groups->setValue($router, []);
        try {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/web.php');
        } finally {
            $groups->setValue($router, $previous);
        }

        // The hook checks the saved enable setting at render time, so it is always contributed.
        if ($this->app->bound(FrontendHookRegistrar::class)) {
            resolve(FrontendHookRegistrar::class)->contribute(
                location: RenderHookLocation::BodyEnd,
                extension: new RegisterInsightsTrackerHook,
                owner: RegisterInsightsTrackerHook::OWNER,
                key: RegisterInsightsTrackerHook::KEY,
                cacheSafe: true,
            );
        }

        // The tracker is inlined into cached pages, so a hash-based CSP needs its hash.
        $this->app->tag([InsightsCspHashSources::class], ProvidesCspHashSources::TAG);

        $this->registerTrackedEventAuthoring();

        $this->registerModels()
            ->registerSettings()
            ->registerPrivacyContributors()
            ->registerProtectedTables();
        $this->surface()->metricCollector(InsightsTrafficMetricsCollector::class);
        if ($this->app->runningInConsole()) {
            RegisterProviderCommandsInCurrentProcessAction::run(function (): void {
                $this->commands([PurgeInsightsDataCommand::class, RebuildInsightsDailyRollupsCommand::class]);
            });
        }

        $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command('insights:purge')->monthly();
            $schedule->command('insights:rollups:rebuild')->daily();
        });
    }

    #[Override]
    protected function isPackageInstalled(): bool
    {
        return CapellCore::isPackageInstalled(self::$packageName);
    }

    /**
     * One place for a developer to mark something as a tracked event in Blade: the insightsEvent
     * directive. Filament components take TrackedEvent::attributes() as extra attributes.
     */
    private function registerTrackedEventAuthoring(): void
    {
        Blade::directive('insightsEvent', static fn (string $expression): string => '<?php echo \\' . TrackedEvent::class . '::html(' . $expression . '); ?>');

        // Rich text keeps an editor's "Track as event" name on links (TrackedEventRichContentPlugin).
        if ($this->app->bound(HtmlSanitizerProfileRegistry::class)) {
            resolve(HtmlSanitizerProfileRegistry::class)->extend(
                HtmlSanitizerProfile::RichText,
                new HtmlSanitizerProfileExtension(elements: ['a' => [TrackedEvent::ATTRIBUTE]]),
            );
        }
    }

    private function publishSettingsMigrations(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        /** @var InsightsSettingsMigrationProvider $provider */
        $provider = $this->app->make(InsightsSettingsMigrationProvider::class);

        $this->publishes([
            $provider->path() . '/2026_05_10_190856_01_create_insights_settings.php' => database_path('settings/2026_05_10_190856_01_create_insights_settings.php'),
            $provider->path() . '/2026_06_14_000001_rename_insights_form_tracking_setting.php' => database_path('settings/2026_06_14_000001_rename_insights_form_tracking_setting.php'),
            $provider->path() . '/2026_11_18_000001_make_insights_settings_authoritative.php' => database_path('settings/2026_11_18_000001_make_insights_settings_authoritative.php'),
        ], 'capell-insights-settings');
    }

    private function registerModels(): self
    {
        $this->surface()->models([
            InsightsVisit::class,
            InsightsConsent::class,
            InsightsEvent::class,
            InsightsDailyRollup::class,
        ]);

        return $this;
    }

    private function registerSettings(): self
    {
        $this->surface()->settingsClass('insights', InsightsSettings::class);
        $this->surface()->settingsSchema('insights', InsightsSettingsSchema::class);
        CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
            packageName: self::$packageName,
            label: 'capell-insights::settings.fieldset',
            settingsGroup: 'insights',
            icon: 'heroicon-o-chart-pie',
        ));

        return $this;
    }

    private function registerSettingsMigrations(): self
    {
        $this->app->singleton(InsightsSettingsMigrationProvider::class);

        return $this;
    }

    private function registerPrivacyContributors(): self
    {
        $this->app->tag([InsightsPrivacyContributor::class], PrivacySubjectRegistry::EXPORTER_TAG);
        $this->app->tag([InsightsPrivacyContributor::class], PrivacySubjectRegistry::ERASER_TAG);

        return $this;
    }

    private function registerProtectedTables(): self
    {
        CapellCore::registerProtectedTable(fn (): string => TableName::resolve(Config::string('capell-insights.tables.visits', 'insights_visits')));
        CapellCore::registerProtectedTable(fn (): string => TableName::resolve(Config::string('capell-insights.tables.consents', 'insights_consents')));
        CapellCore::registerProtectedTable(fn (): string => TableName::resolve(Config::string('capell-insights.tables.events', 'insights_events')));
        CapellCore::registerProtectedTable(fn (): string => $this->configString('capell-insights.tables.daily_rollups', 'insights_daily_rollups'));

        return $this;
    }

    private function configString(string $key, string $fallback): string
    {
        $value = config($key, $fallback);

        return TableName::resolve(is_string($value) && $value !== '' ? $value : $fallback);
    }
}
