<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The tracked events (custom events named with data-capell-insights-event, the helpers or the
 * rich editor) in a window, by name: how often each fired and for how many visits.
 *
 * @method static Collection<int, array{event_name: string, events: int, visitors: int}> run(InsightsWindowData $window, int $limit = 10)
 */
final class BuildTrackedEventsQueryAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Collection<int, array{event_name: string, events: int, visitors: int}>
     */
    public function handle(InsightsWindowData $window, int $limit = 10): Collection
    {
        return InsightsEvent::query()
            ->select([
                'event_name',
                DB::raw('COUNT(*) as events'),
                DB::raw('COUNT(DISTINCT visit_id) as visitors'),
            ])
            ->where('type', InsightsEventType::Custom)
            ->whereNotNull('event_name')
            ->whereBetween('occurred_at', [$window->startsAt, $window->endsAt])
            ->when($window->siteId !== null, fn (Builder $builder): Builder => $builder->where('site_id', $window->siteId))
            ->when($window->languageId !== null, fn (Builder $builder): Builder => $builder->where('language_id', $window->languageId))
            ->groupBy('event_name')
            ->orderByDesc('events')
            ->orderBy('event_name')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(static fn (object $row): array => [
                'event_name' => (string) $row->event_name,
                'events' => (int) $row->events,
                'visitors' => (int) $row->visitors,
            ])
            ->values();
    }
}
