<?php

declare(strict_types=1);

namespace Capell\Insights\Support\Admin;

use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\Insights\Filament\Widgets\PagesListTrafficChart;
use Override;

/** Adds the 30-day traffic chart above the Pages list. Registered only while Insights is installed. */
final class PagesListTrafficWidgetExtender implements PageResourceWidgetExtender
{
    #[Override]
    public function getWidgets(): array
    {
        return [PagesListTrafficChart::class];
    }
}
