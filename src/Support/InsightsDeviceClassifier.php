<?php

declare(strict_types=1);

namespace Capell\Insights\Support;

use Capell\Insights\Enums\InsightsDeviceType;

/**
 * Sorts a raw user agent into desktop, mobile or tablet. Only the class is kept: the user agent
 * itself is stored, if at all, as a one-way hash.
 */
final class InsightsDeviceClassifier
{
    private const array TABLET_MARKERS = ['ipad', 'tablet', 'kindle', 'silk/', 'playbook'];

    private const array MOBILE_MARKERS = ['mobi', 'iphone', 'ipod', 'android', 'windows phone', 'blackberry', 'bb10', 'opera mini', 'iemobile'];

    public static function classify(?string $userAgent): ?InsightsDeviceType
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return null;
        }

        $userAgent = strtolower($userAgent);

        if (self::isTablet($userAgent)) {
            return InsightsDeviceType::Tablet;
        }

        if (self::containsAny($userAgent, self::MOBILE_MARKERS)) {
            return InsightsDeviceType::Mobile;
        }

        return InsightsDeviceType::Desktop;
    }

    private static function isTablet(string $userAgent): bool
    {
        // Older Windows desktops announce "Tablet PC" support without being tablets.
        if (self::containsAny(str_replace('tablet pc', '', $userAgent), self::TABLET_MARKERS)) {
            return true;
        }

        // Android phones say "Mobile"; Android tablets leave it out.
        return str_contains($userAgent, 'android') && ! str_contains($userAgent, 'mobile');
    }

    /** @param list<string> $markers */
    private static function containsAny(string $userAgent, array $markers): bool
    {
        foreach ($markers as $marker) {
            if (str_contains($userAgent, $marker)) {
                return true;
            }
        }

        return false;
    }
}
