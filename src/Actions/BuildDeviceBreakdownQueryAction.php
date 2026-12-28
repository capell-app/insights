<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Models\InsightsVisit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Visits in the window by device class: one row for each of desktop, mobile and tablet, a class
 * with no visits included at zero, most visits first and then in that order. Visits are weighted
 * for sampling like the other Insights totals. Visits with no known device class are left out.
 *
 * @method static Collection<int, array{device_type: string, visits: int}> run(InsightsWindowData $window)
 */
final class BuildDeviceBreakdownQueryAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Collection<int, array{device_type: string, visits: int}>
     */
    public function handle(InsightsWindowData $window): Collection
    {
        /** @var array<int, array{device_type: string, visits: int}> $devices */
        $devices = RememberInsightsDashboardAggregateAction::run(
            RememberInsightsDashboardAggregateAction::windowKey('device-breakdown-v2', $window),
            fn (): array => $this->buildDevices($window)->all(),
        );

        return collect($devices);
    }

    /**
     * @return Collection<int, array{device_type: string, visits: int}>
     */
    private function buildDevices(InsightsWindowData $window): Collection
    {
        /** @var Collection<string, float> $weightedVisits */
        $weightedVisits = InsightsVisit::query()
            ->whereNotNull('device_type')
            ->whereBetween('started_at', [$window->startsAt, $window->endsAt])
            ->when($window->siteId !== null, fn (Builder $builder): Builder => $builder->where('site_id', $window->siteId))
            ->when($window->languageId !== null, fn (Builder $builder): Builder => $builder->where('language_id', $window->languageId))
            ->groupBy('device_type')
            ->toBase()
            ->selectRaw('device_type, SUM(COALESCE(sample_weight, 1)) as weighted_visits')
            ->get()
            ->mapWithKeys(static fn (object $row): array => [
                (is_string($row->device_type ?? null) ? $row->device_type : '') => is_numeric($row->weighted_visits ?? null) ? (float) $row->weighted_visits : 0.0,
            ]);

        return collect(InsightsDeviceType::cases())
            ->map(static fn (InsightsDeviceType $type, int $position): array => [
                'device_type' => $type->value,
                'visits' => (int) round($weightedVisits->get($type->value, 0.0)),
                'position' => $position,
            ])
            ->sortBy([
                ['visits', 'desc'],
                ['position', 'asc'],
            ])
            ->map(static fn (array $row): array => [
                'device_type' => $row['device_type'],
                'visits' => $row['visits'],
            ])
            ->values();
    }
}
