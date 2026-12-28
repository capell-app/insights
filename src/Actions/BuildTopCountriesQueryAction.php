<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Models\InsightsVisit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The countries most visits in the window came from, as upper-case ISO 3166-1 alpha-2 codes, most
 * visits first and then by code. Visits are weighted for sampling like the other Insights totals.
 * Visits with no known country are left out, so the figures add up to less than the visit total.
 *
 * @method static Collection<int, array{country_code: string, visits: int}> run(InsightsWindowData $window, ?int $limit = 5)
 */
final class BuildTopCountriesQueryAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Collection<int, array{country_code: string, visits: int}>
     */
    public function handle(InsightsWindowData $window, ?int $limit = 5): Collection
    {
        /** @var array<int, array{country_code: string, visits: int}> $countries */
        $countries = RememberInsightsDashboardAggregateAction::run(
            RememberInsightsDashboardAggregateAction::windowKey('top-countries-v2', $window, [
                'limit' => $limit,
            ]),
            fn (): array => $this->buildCountries($window, $limit)->all(),
        );

        return collect($countries);
    }

    /**
     * @return Collection<int, array{country_code: non-empty-string, visits: positive-int}>
     */
    private function buildCountries(InsightsWindowData $window, ?int $limit): Collection
    {
        $countries = InsightsVisit::query()
            ->whereNotNull('country_code')
            ->whereBetween('started_at', [$window->startsAt, $window->endsAt])
            ->when($window->siteId !== null, fn (Builder $builder): Builder => $builder->where('site_id', $window->siteId))
            ->when($window->languageId !== null, fn (Builder $builder): Builder => $builder->where('language_id', $window->languageId))
            ->groupBy('country_code')
            ->toBase()
            ->selectRaw('country_code, SUM(COALESCE(sample_weight, 1)) as weighted_visits')
            ->get()
            ->map(static fn (object $row): array => [
                'country_code' => is_string($row->country_code ?? null) ? $row->country_code : '',
                'visits' => (int) round(is_numeric($row->weighted_visits ?? null) ? (float) $row->weighted_visits : 0.0),
            ])
            ->filter(static fn (array $row): bool => $row['country_code'] !== '' && $row['visits'] > 0)
            ->sortBy([
                ['visits', 'desc'],
                ['country_code', 'asc'],
            ])
            ->values();

        return $limit === null ? $countries : $countries->take(max(0, $limit))->values();
    }
}
