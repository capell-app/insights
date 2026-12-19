<?php

declare(strict_types=1);

use Capell\Insights\Models\InsightsVisit;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent caches each model's table columns in a static array to decide which attributes are
 * guarded. A test that read insights_visits before a later column existed left country_code
 * guarded for every following test in the same process. These two tests run in order: the first
 * leaves a stale cache behind, the second must not see it.
 */
function insightsGuardableColumnCache(): ReflectionProperty
{
    return new ReflectionProperty(Model::class, 'guardableColumns');
}

it('leaves a stale guardable column cache behind', function (): void {
    insightsGuardableColumnCache()->setValue(null, [InsightsVisit::class => ['id']]);

    expect((new InsightsVisit)->isFillable('country_code'))->toBeFalse();
});

it('starts each test without the guardable column cache an earlier test left', function (): void {
    expect(insightsGuardableColumnCache()->getValue())->not->toHaveKey(InsightsVisit::class)
        ->and((new InsightsVisit)->isFillable('country_code'))->toBeTrue();
});
