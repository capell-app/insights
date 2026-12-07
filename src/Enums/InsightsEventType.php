<?php

declare(strict_types=1);

namespace Capell\Insights\Enums;

use Filament\Support\Contracts\HasLabel;

enum InsightsEventType: string implements HasLabel
{
    case PageView = 'page_view';
    case Click = 'click';
    case Form = 'form';
    case Custom = 'custom';
    case Consent = 'consent';

    /** The name a tracked custom event may carry: lower-case letters, digits and underscores. */
    public const string TRACKED_EVENT_NAME_PATTERN = '/^[a-z0-9_]{1,64}$/';

    public function getLabel(): string
    {
        return __('capell-insights::settings.event_types.' . $this->value);
    }
}
