<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Data\Activity\ActivityRangeData;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Insights\Data\InsightsReportTableData;
use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Data\InsightsWorkspaceData;
use Capell\Insights\Enums\InsightsDeviceType;
use Capell\Insights\Models\InsightsEvent;
use Capell\Insights\Support\InsightsCountryName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildInsightsWorkspaceAction
{
    use AsFake;
    use AsObject;

    /** @param list<string> $funnelSteps */
    public function handle(InsightsWindowData $window, bool $showTrending, array $funnelSteps = []): InsightsWorkspaceData
    {
        $current = $this->counts($window);
        $metrics = [];
        foreach (['visitorDays' => 'visitor_days', 'pageViews' => 'page_views', 'clicks' => 'engagement'] as $property => $label) {
            $metrics[] = [
                'label' => (string) __('capell-insights::workspace.' . $label),
                'value' => $current->{$property},
            ];
        }

        $paths = PageUrl::query()->where('site_id', $window->siteId)
            ->whereIn('id', array_unique(array_column([...$current->topPages, ...$current->trendingPages], 'pageUrlId')))
            ->get(['id', 'url'])->mapWithKeys(fn (PageUrl $url): array => [$url->id => $url->url]);
        $popular = new InsightsReportTableData(
            __('capell-insights::widgets.popular_pages'),
            [__('capell-insights::widgets.path'), __('capell-insights::widgets.page_views')],
            array_map(fn (array $row): array => [(string) ($paths[$row['pageUrlId']] ?? ''), (string) $row['count']], $current->topPages),
        );
        $trending = new InsightsReportTableData(
            __('capell-insights::widgets.trending_pages'),
            [__('capell-insights::widgets.path'), __('capell-insights::widgets.current_page_views'), __('capell-insights::workspace.minimum_gain')],
            $showTrending ? array_map(fn (array $row): array => [(string) ($paths[$row['pageUrlId']] ?? ''), (string) $row['count'], '+' . $row['change']], $current->trendingPages) : [],
        );
        $journeys = new InsightsReportTableData(
            __('capell-insights::widgets.recent_journeys'),
            [__('capell-insights::widgets.steps'), __('capell-insights::widgets.last_path')],
            $this->rowsFromCollection(BuildRecentJourneysQueryAction::run(5, $window)->map(fn (array $row): array => [(string) $row['steps'], $row['last_path']])),
        );
        $actions = new InsightsReportTableData(
            __('capell-insights::widgets.top_actions'),
            [__('capell-insights::widgets.action'), __('capell-insights::widgets.events')],
            $this->rowsFromCollection(BuildTopActionsQueryAction::run($window, 5)->map(fn (array $row): array => [$row['action'], (string) $row['events']])),
        );
        $trackedEvents = new InsightsReportTableData(
            __('capell-insights::workspace.tracked_events'),
            [__('capell-insights::workspace.tracked_event'), __('capell-insights::widgets.events'), __('capell-insights::workspace.visitors')],
            $this->rowsFromCollection(BuildTrackedEventsQueryAction::run($window)->map(fn (array $row): array => [$row['event_name'], (string) $row['events'], (string) $row['visitors']])),
        );
        $acquisition = new InsightsReportTableData(
            __('capell-insights::widgets.acquisition_sources'),
            [__('capell-insights::workspace.source_type'), __('capell-insights::widgets.source'), __('capell-insights::workspace.arrivals')],
            array_map(fn (array $row): array => [match ($row['type']) {
                'referrer' => __('capell-insights::workspace.source_referrer'),
                default => __('capell-insights::workspace.source_campaign'),
            }, $row['name'], (string) $row['count']], $current->topSources),
        );
        $runtimeSettings = ResolveInsightsRuntimeSettingsAction::run();
        [$countries, $devices] = $this->countryAndDeviceTables($window, $runtimeSettings->recordCountryAndDevice);
        $funnel = new InsightsReportTableData(
            __('capell-insights::workspace.funnel'),
            [__('capell-insights::widgets.action'), __('capell-insights::workspace.visitors'), __('capell-insights::workspace.conversion_rate')],
            array_map(fn (array $row): array => [$row['name'], (string) $row['visitors'], $row['conversion_rate'] . '%'], BuildFunnelConversionReportAction::run($window, $funnelSteps, 'workspace')['steps']),
        );
        $latest = InsightsEvent::query()
            ->whereBetween('occurred_at', [$window->startsAt, $window->endsAt])
            ->when($window->siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $window->siteId))
            ->when($window->languageId !== null, fn (Builder $query): Builder => $query->where('language_id', $window->languageId))
            ->max('occurred_at');
        $latestEventAt = is_string($latest) ? CarbonImmutable::parse($latest) : null;

        return new InsightsWorkspaceData(
            metrics: $metrics,
            sections: ['content' => [$popular, $trending], 'journeys' => [$journeys, $actions, $trackedEvents], 'acquisition' => [$acquisition, $countries, $devices], 'funnel' => [$funnel]],
            latestEventAt: $latestEventAt,
            stale: $latestEventAt instanceof CarbonImmutable && $latestEventAt->lessThan($window->endsAt->min(CarbonImmutable::now())->subDay()),
            trackingEnabled: $runtimeSettings->enabled,
            consentRequiredEverywhere: $runtimeSettings->requireConsentForAllRegions,
        );
    }

    /**
     * Visits recorded before the setting was switched off still show; when there are none, the
     * empty state says recording is off rather than suggesting broader filters.
     *
     * @return array{0: InsightsReportTableData, 1: InsightsReportTableData}
     */
    private function countryAndDeviceTables(InsightsWindowData $window, bool $recording): array
    {
        $switchedOff = $recording ? null : (string) __('capell-insights::workspace.country_device_off');
        $countries = new InsightsReportTableData(
            __('capell-insights::widgets.top_countries'),
            [__('capell-insights::widgets.country'), __('capell-insights::widgets.visits')],
            $this->rowsFromCollection(BuildTopCountriesQueryAction::run($window, 10)
                ->map(fn (array $row): array => [InsightsCountryName::for($row['country_code']), (string) $row['visits']])),
            $switchedOff ?? (string) __('capell-insights::workspace.countries_empty'),
        );

        $deviceRows = BuildDeviceBreakdownQueryAction::run($window);
        $totalVisits = $deviceRows->reduce(static fn (int $total, array $row): int => $total + $row['visits'], 0);
        $devices = new InsightsReportTableData(
            __('capell-insights::widgets.devices'),
            [__('capell-insights::widgets.device'), __('capell-insights::widgets.visits'), __('capell-insights::widgets.share')],
            $totalVisits < 1 ? [] : $this->rowsFromCollection($deviceRows->map(fn (array $row): array => [
                InsightsDeviceType::from($row['device_type'])->getLabel(),
                (string) $row['visits'],
                (string) Number::percentage($row['visits'] / $totalVisits * 100, precision: 0, locale: app()->getLocale()),
            ])),
            $switchedOff,
        );

        return [$countries, $devices];
    }

    private function counts(InsightsWindowData $window): ActivityRangeData
    {
        throw_if($window->siteId === null, InvalidArgumentException::class, 'Choose a site before reading Core counts.');
        $language = $window->languageId !== null ? Language::query()->findOrFail($window->languageId)->code : null;

        // Core counts whole UTC calendar days; converting a local end-of-day instant would include another day.
        $firstDay = CarbonImmutable::parse($window->startsAt->toDateString(), 'UTC');
        $lastDay = CarbonImmutable::parse($window->endsAt->toDateString(), 'UTC');

        return resolve(ReadActivityRangeAction::class)->execute([$window->siteId], $language, $firstDay, $lastDay, 5);
    }

    /**
     * @template TRow of list<string>
     *
     * @param  Collection<int, TRow>  $rows
     * @return list<TRow>
     */
    private function rowsFromCollection(Collection $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            $list[] = $row;
        }

        return $list;
    }
}
