<?php

declare(strict_types=1);

namespace Capell\Insights\Support\Admin;

use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\Insights\Filament\Widgets\PagesListTrafficChart;
use Capell\Insights\Settings\InsightsSettings;
use Illuminate\Database\QueryException;
use Override;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** The page views chart above the list of pages, for sites that switched it on in the Insights settings. */
final class PagesListTrafficWidgetExtender implements PageResourceWidgetExtender
{
    #[Override]
    public function getWidgets(): array
    {
        return $this->isOn() ? [PagesListTrafficChart::class] : [];
    }

    private function isOn(): bool
    {
        try {
            return resolve(InsightsSettings::class)->show_page_views_above_lists;
        } catch (MissingSettings|QueryException) {
            // The update of the settings has not run yet.
            return false;
        }
    }
}
