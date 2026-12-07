<?php

declare(strict_types=1);

namespace Capell\Insights\Support\RichEditor;

use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Support\TrackedEvent;
use DOMElement;
use Override;
use Tiptap\Core\Extension;

/**
 * Keeps a link's tracked event name through the editor's HTML round trip. Filament's link mark
 * stores only href, target, rel and class; this adds data-capell-insights-event as a global
 * attribute on it, and drops a name the tracker would refuse.
 */
final class TrackedEventLinkAttributes extends Extension
{
    /** @var string */
    public static $name = 'capellInsightsTrackedEvent';

    public static function valid(mixed $name): ?string
    {
        return is_string($name) && preg_match(InsightsEventType::TRACKED_EVENT_NAME_PATTERN, $name) === 1 ? $name : null;
    }

    /** @return list<array{types: list<string>, attributes: array<string, array<string, mixed>>}> */
    #[Override]
    public function addGlobalAttributes(): array
    {
        return [[
            'types' => ['link'],
            'attributes' => [
                'insightsEvent' => [
                    'default' => null,
                    'parseHTML' => static fn (DOMElement $element): ?string => self::valid($element->getAttribute(TrackedEvent::ATTRIBUTE)),
                    'renderHTML' => static function (object $attributes): ?array {
                        $name = self::valid($attributes->insightsEvent ?? null);

                        return $name === null ? null : [TrackedEvent::ATTRIBUTE => $name];
                    },
                ],
            ],
        ]];
    }
}
