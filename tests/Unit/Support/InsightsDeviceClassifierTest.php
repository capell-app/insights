<?php

declare(strict_types=1);

use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Support\InsightsDeviceClassifier;

it('classifies a visitor\'s device from the raw user agent', function (?string $userAgent, ?InsightsDeviceType $expected): void {
    expect(InsightsDeviceClassifier::classify($userAgent))->toBe($expected);
})->with([
    'iPhone Safari' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', InsightsDeviceType::Mobile],
    'Android phone Chrome' => ['Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', InsightsDeviceType::Mobile],
    'Android phone Firefox' => ['Mozilla/5.0 (Android 15; Mobile; rv:133.0) Gecko/133.0 Firefox/133.0', InsightsDeviceType::Mobile],
    'Android tablet Chrome' => ['Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', InsightsDeviceType::Tablet],
    'Android tablet Firefox' => ['Mozilla/5.0 (Android 14; Tablet; rv:133.0) Gecko/133.0 Firefox/133.0', InsightsDeviceType::Tablet],
    'iPad Safari' => ['Mozilla/5.0 (iPad; CPU OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.7 Mobile/15E148 Safari/604.1', InsightsDeviceType::Tablet],
    'Kindle Silk' => ['Mozilla/5.0 (Linux; Android 11; KFTRWI) AppleWebKit/537.36 (KHTML, like Gecko) Silk/131.3.1 like Chrome/131.0.0.0 Safari/537.36', InsightsDeviceType::Tablet],
    'desktop Chrome on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', InsightsDeviceType::Desktop],
    'desktop Safari on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', InsightsDeviceType::Desktop],
    'Windows desktop announcing Tablet PC support' => ['Mozilla/5.0 (Windows NT 6.1; WOW64; Trident/7.0; SLCC2; Media Center PC 6.0; Tablet PC 2.0; rv:11.0) like Gecko', InsightsDeviceType::Desktop],
    'empty' => ['', null],
    'blank' => ['   ', null],
    'missing' => [null, null],
]);
