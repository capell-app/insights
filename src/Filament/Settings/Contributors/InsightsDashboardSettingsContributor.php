<?php

declare(strict_types=1);

namespace Capell\Insights\Filament\Settings\Contributors;

use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Override;

final class InsightsDashboardSettingsContributor implements DashboardSettingsContributor
{
    /**
     * @return list<array{key: string, label: string, group: string, section?: DashboardWidgetSectionEnum}>
     */
    #[Override]
    public function settingsKeys(): array
    {
        return [
            [
                'key' => 'insights_recent_journeys',
                'label' => __('capell-insights::widgets.recent_journeys'),
                'group' => __('capell-insights::settings.fieldset'),
                'section' => DashboardWidgetSectionEnum::Marketing,
            ],
            [
                'key' => 'insights_top_actions',
                'label' => __('capell-insights::widgets.top_actions'),
                'group' => __('capell-insights::settings.fieldset'),
                'section' => DashboardWidgetSectionEnum::Marketing,
            ],
        ];
    }
}
