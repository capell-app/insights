<?php

declare(strict_types=1);

use Capell\Insights\Http\Controllers\InsightsBeaconController;
use Capell\Insights\Http\Controllers\InsightsConsentController;
use Capell\Insights\Http\Controllers\InsightsConsentPolicyController;
use Capell\Insights\Http\Middleware\IgnoreRememberMeCookies;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

$configuredRoutePrefix = config('capell-insights.route_prefix', 'capell/insights');
$routePrefix = trim(is_string($configuredRoutePrefix) ? $configuredRoutePrefix : 'capell/insights', '/');
$configuredThrottle = config('capell-insights.ingest.throttle_per_minute', 30);
$throttle = is_numeric($configuredThrottle) ? max(1, (int) $configuredThrottle) : 30;

Route::prefix($routePrefix)
    ->group(function () use ($throttle): void {
        Route::get('consent-policy', InsightsConsentPolicyController::class)
            ->middleware('throttle:60,1')
            ->name('capell-insights.consent-policy');

        Route::post('events', InsightsBeaconController::class)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                sprintf('throttle:%d,1', $throttle),
            ])
            ->withoutMiddleware([PreventRequestForgery::class, ValidateCsrfToken::class])
            ->name('capell-insights.events');

        // The tracker also calls this by itself, to re-send a decision the browser still holds, so it
        // runs outside the "web" group: the answer sets the visit cookie and starts no session.
        Route::post('consent', InsightsConsentController::class)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                IgnoreRememberMeCookies::class,
                'throttle:60,1',
            ])
            ->withoutMiddleware([PreventRequestForgery::class, ValidateCsrfToken::class])
            ->name('capell-insights.consent');
    });
