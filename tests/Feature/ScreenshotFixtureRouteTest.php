<?php

declare(strict_types=1);

// The tracker and consent-banner screenshot states once lived in the package's shipped routes, open in any installed
// site that set capell-insights.screenshot_fixtures_enabled. Captures use the workbench's own Insights route.
it('ships no screenshot fixture route in an installed copy, whatever its configuration says', function (string $screen): void {
    config()->set('capell-insights.screenshot_fixtures_enabled', true);

    require dirname(__DIR__, 2) . '/routes/web.php';

    $this->get('/screenshot-fixtures/insights/' . $screen)->assertNotFound();
})->with(['frontend-page-with-tracker-active', 'consent-banner-flow']);
