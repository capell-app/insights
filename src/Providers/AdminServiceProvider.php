<?php

declare(strict_types=1);

namespace Capell\Insights\Providers;

use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Contracts\Dashboard\DashboardKpiContributor;
use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\Admin\Data\MarketingStudioActionData;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardRegionEnum;
use Capell\Admin\Enums\MarketingStudioSectionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\Insights\Filament\Pages\InsightsPage;
use Capell\Insights\Filament\Settings\Contributors\InsightsDashboardSettingsContributor;
use Capell\Insights\Filament\Widgets\DashboardTopPagesTable;
use Capell\Insights\Filament\Widgets\DashboardTrafficChart;
use Capell\Insights\Filament\Widgets\RecentJourneysFilamentWidget;
use Capell\Insights\Filament\Widgets\TopActionsFilamentWidget;
use Capell\Insights\Support\Admin\PagesListTrafficWidgetExtender;
use Capell\Insights\Support\Dashboard\InsightsDashboardAlertContributor;
use Capell\Insights\Support\Dashboard\InsightsDashboardKpiContributor;
use Capell\Insights\Support\RichEditor\TrackedEventRichContentPlugin;
use Filament\Forms\Components\RichEditor;
use Filament\Support\Assets\Js;
use Filament\Support\Components\ComponentManager;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\ServiceProvider;
use Override;

class AdminServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    #[Override]
    public function register(): void
    {
        $this->registerInstalledRuntime(InsightsServiceProvider::$packageName, 'admin');
    }

    protected function bootInstalledRuntime(): void
    {
        $this->registerTrackedEventEditor();

        $this
            ->registerDashboardSettingsContributor()
            ->registerPages()
            ->registerDashboardFilamentWidgets()
            ->registerMarketingStudioActions();
    }

    /**
     * Every rich editor gets the "Track as event" link field; Filament merges plugins, so this
     * adds to any a form configures itself.
     */
    private function registerTrackedEventEditor(): void
    {
        FilamentAsset::register([
            Js::make(TrackedEventRichContentPlugin::ASSET, __DIR__ . '/../../resources/js/tracked-event-link.js')
                ->module()
                ->loadedOnRequest(),
        ], package: InsightsServiceProvider::$name);

        // By class name: calling it on the component would load the whole component in every command.
        ComponentManager::resolve()->configureUsing(RichEditor::class, static function (RichEditor $editor): void {
            $editor->plugins([new TrackedEventRichContentPlugin]);
        });
    }

    private function registerDashboardSettingsContributor(): self
    {
        $this->app->tag([InsightsDashboardSettingsContributor::class], DashboardSettingsContributor::TAG);
        $this->app->tag([InsightsDashboardAlertContributor::class], DashboardAlertContributor::TAG);
        $this->app->tag([InsightsDashboardKpiContributor::class], DashboardKpiContributor::TAG);
        $this->app->tag([PagesListTrafficWidgetExtender::class], PageResourceWidgetExtender::TAG);

        return $this;
    }

    private function registerDashboardFilamentWidgets(): self
    {
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Trends, DashboardTrafficChart::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Insights, DashboardTopPagesTable::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardFilamentWidget(RecentJourneysFilamentWidget::class, DashboardEnum::Main, DashboardEnum::MarketingStudio);
        CapellAdmin::registerDashboardFilamentWidget(TopActionsFilamentWidget::class, DashboardEnum::Main, DashboardEnum::MarketingStudio);

        return $this;
    }

    private function registerMarketingStudioActions(): self
    {
        CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData(
            key: 'insights.performance',
            label: fn (): string => InsightsPage::getNavigationLabel(),
            url: fn (): string => InsightsPage::getUrl(),
            section: MarketingStudioSectionEnum::Performance,
            icon: 'heroicon-o-presentation-chart-line',
            sort: 20,
        ));

        return $this;
    }

    private function registerPages(): self
    {
        CapellAdmin::registerExtensionPage(InsightsServiceProvider::$packageName, InsightsPage::class);

        return $this;
    }
}
