<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Insights\Providers\InsightsServiceProvider;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use ReflectionClass;
use RuntimeException;

final class GetInsightsTrackerScriptAction
{
    use AsFake;
    use AsObject;

    public function handle(): string
    {
        $providerPath = new ReflectionClass(InsightsServiceProvider::class)->getFileName();
        $path = dirname(is_string($providerPath) ? $providerPath : __DIR__, 3) . '/resources/js/capell-insights.js';
        // capell-security-scan: local-stream reads the tracker script in this package's resources, located from its provider
        $contents = file_get_contents($path);

        throw_unless(is_string($contents), RuntimeException::class, 'Unable to read Capell Insights tracker script.');

        throw_if(stripos($contents, '</script') !== false, RuntimeException::class, 'The Capell Insights tracker script must not contain a closing script tag.');

        return trim($contents);
    }
}
