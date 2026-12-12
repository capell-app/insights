<?php

declare(strict_types=1);

namespace Capell\Insights\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The coarse kind of device a visit came from, classified from the user agent before it is hashed.
 */
enum InsightsDeviceType: string implements HasLabel
{
    case Desktop = 'desktop';
    case Mobile = 'mobile';
    case Tablet = 'tablet';

    public function getLabel(): string
    {
        return __('capell-insights::widgets.device_types.' . $this->value);
    }
}
