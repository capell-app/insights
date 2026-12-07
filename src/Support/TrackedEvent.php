<?php

declare(strict_types=1);

namespace Capell\Insights\Support;

use Capell\Insights\Enums\InsightsEventType;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * Marks a link, button or other element as a tracked Insights event. The tracker records a
 * custom event under the name whenever the element is clicked on a page it runs on.
 */
final class TrackedEvent
{
    public const string ATTRIBUTE = 'data-capell-insights-event';

    public const string LOCATION_ATTRIBUTE = 'data-capell-insights-location';

    /**
     * @return array<string, string>
     */
    public static function attributes(string $name, ?string $location = null): array
    {
        if (preg_match(InsightsEventType::TRACKED_EVENT_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Tracked event name [{$name}] must use only lower-case letters, digits and underscores, up to 64 characters.");
        }

        return array_filter(
            [self::ATTRIBUTE => $name, self::LOCATION_ATTRIBUTE => $location],
            static fn (?string $value): bool => $value !== null && $value !== '',
        );
    }

    public static function html(string $name, ?string $location = null): HtmlString
    {
        $attributes = [];

        foreach (self::attributes($name, $location) as $attribute => $value) {
            $attributes[] = $attribute . '="' . e($value) . '"';
        }

        return new HtmlString(implode(' ', $attributes));
    }
}
