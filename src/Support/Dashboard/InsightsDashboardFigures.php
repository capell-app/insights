<?php

declare(strict_types=1);

namespace Capell\Insights\Support\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Data\Dashboard\DashboardAlertSignalData;
use Capell\Admin\Data\Dashboard\DashboardKpiData;
use Capell\Admin\Enums\DashboardAlertStateEnum;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Insights\Actions\BuildInsightsOverviewStatsAction;
use Capell\Insights\Data\InsightsWindowData;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Filament\Pages\InsightsPage;
use Capell\Insights\Models\InsightsDailyRollup;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Traffic on the dashboard: a status card that turns amber when page views fall well below
 * the usual (the previous 30 days), and visitor and page view KPIs with a daily sparkline.
 * Only for people who may open Insights.
 */
final class InsightsDashboardFigures
{
    public const int DAYS = 30;

    /** A drop of at least this percentage on the previous period needs attention. */
    public const int DROP_PERCENT = 30;

    /** @return list<DashboardAlertData> */
    public function alerts(Authenticatable $actor, ?int $siteId): array
    {
        $siteIds = $this->siteIds($actor, $siteId);
        if ($siteIds === []) {
            return [];
        }

        [$current, $previous] = $this->pageViewTotals($siteIds);
        $signals = [];
        if ($current + $previous > 0) {
            $change = $previous > 0 ? (int) round(($current - $previous) / $previous * 100) : null;
            $dropped = $change !== null && $change <= -self::DROP_PERCENT;
            $signals[] = new DashboardAlertSignalData(
                key: 'page-views',
                label: $change === null
                    ? trans_choice('capell-insights::dashboard.alert_views', $current, ['count' => number_format($current)])
                    : ($change < 0 ? (string) __('capell-insights::dashboard.alert_down', ['percent' => abs($change)]) : (string) __('capell-insights::dashboard.alert_up', ['percent' => abs($change)])),
                count: $current,
                state: $dropped ? DashboardAlertStateEnum::Attention : DashboardAlertStateEnum::Healthy,
            );
        }

        return [new DashboardAlertData(
            key: 'traffic',
            title: (string) __('capell-insights::dashboard.alert_title'),
            healthyMessage: $signals === [] ? '' : $signals[0]->label,
            signals: $signals,
            sort: 40,
            url: $this->url(),
            emptyMessage: (string) __('capell-insights::dashboard.alert_empty'),
        )];
    }

    /** @return list<DashboardKpiData> */
    public function kpis(Authenticatable $actor, ?int $siteId): array
    {
        $siteIds = $this->siteIds($actor, $siteId);
        if ($siteIds === []) {
            return [];
        }

        [$current, $previous] = $this->pageViewTotals($siteIds);
        if ($current + $previous === 0) {
            return [];
        }

        $visitorsNow = 0;
        $visitorsBefore = 0;
        foreach ($siteIds as $accessibleSiteId) {
            [$currentWindow, $previousWindow] = $this->windows($accessibleSiteId);
            [$now, $before] = resolve(DashboardSiteEvaluator::class)->run($actor, $accessibleSiteId, fn (): array => [$this->visitorDays($currentWindow), $this->visitorDays($previousWindow)]);
            $visitorsNow += $now;
            $visitorsBefore += $before;
        }

        $comparison = (string) __('capell-insights::dashboard.comparison', ['days' => self::DAYS]);

        return [
            new DashboardKpiData('visitors', (string) __('capell-insights::dashboard.kpi_visitors'), number_format($visitorsNow), $visitorsNow, $visitorsBefore, $comparison, [], sort: 10, url: $this->url()),
            new DashboardKpiData('page-views', (string) __('capell-insights::dashboard.kpi_page_views'), number_format($current), $current, $previous, $comparison, $this->dailyPageViews($siteIds), sort: 20, url: $this->url()),
        ];
    }

    /** A database sum arrives as a string, int or float depending on the driver. */
    private static function count(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** The Insights page, or no link where no admin panel is registered (console, some tests). */
    private function url(): ?string
    {
        return rescue(static fn (): string => InsightsPage::getUrl(), null, report: false);
    }

    private function allowed(Authenticatable $actor): bool
    {
        return $actor instanceof Authorizable && $actor->can('View:InsightsPage');
    }

    /** @return list<int> */
    private function siteIds(Authenticatable $actor, ?int $siteId): array
    {
        $evaluator = resolve(DashboardSiteEvaluator::class);

        return array_values(array_filter($evaluator->siteIds($actor, $siteId), fn (int $candidate): bool => $evaluator->allows($actor, $candidate, fn (): bool => $this->allowed($actor))));
    }

    /** @return array{InsightsWindowData, InsightsWindowData} */
    private function windows(int $siteId): array
    {
        $today = CarbonImmutable::today();

        return [
            new InsightsWindowData($today->subDays(self::DAYS), $today->subSecond(), $siteId),
            new InsightsWindowData($today->subDays(self::DAYS * 2), $today->subDays(self::DAYS)->subSecond(), $siteId),
        ];
    }

    private function visitorDays(InsightsWindowData $window): int
    {
        $stat = BuildInsightsOverviewStatsAction::run($window)->firstWhere('id', 'unique-visits');

        return is_array($stat) ? (int) $stat['value'] : 0;
    }

    /**
     * @param  list<int>  $siteIds
     * @return array{int, int} Page views in the last 30 full days and the 30 before.
     */
    private function pageViewTotals(array $siteIds): array
    {
        $today = CarbonImmutable::today();
        $split = $today->subDays(self::DAYS)->toDateString();
        $rows = $this->rollups($siteIds)
            ->whereDate('day', '>=', $today->subDays(self::DAYS * 2)->toDateString())
            ->whereDate('day', '<', $today->toDateString())
            ->selectRaw('CASE WHEN day >= ? THEN 1 ELSE 0 END as recent, SUM(page_views) as views', [$split])
            ->groupBy('recent')
            ->pluck('views', 'recent');

        return [self::count($rows[1] ?? 0), self::count($rows[0] ?? 0)];
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<int>
     */
    private function dailyPageViews(array $siteIds): array
    {
        $today = CarbonImmutable::today();
        $byDay = $this->rollups($siteIds)
            ->whereDate('day', '>=', $today->subDays(self::DAYS)->toDateString())
            ->whereDate('day', '<', $today->toDateString())
            ->selectRaw('day, SUM(page_views) as views')
            ->groupBy('day')
            ->pluck('views', 'day')
            ->mapWithKeys(static fn (mixed $views, mixed $day): array => [substr(is_scalar($day) ? (string) $day : '', 0, 10) => self::count($views)]);

        $series = [];
        for ($offset = self::DAYS; $offset >= 1; $offset--) {
            $series[] = (int) ($byDay[$today->subDays($offset)->toDateString()] ?? 0);
        }

        return $series;
    }

    /**
     * @param  list<int>  $siteIds
     * @return Builder<InsightsDailyRollup>
     */
    private function rollups(array $siteIds): Builder
    {
        return InsightsDailyRollup::query()
            ->where('type', InsightsEventType::PageView->value)
            ->whereIn('site_id', $siteIds);
    }
}
