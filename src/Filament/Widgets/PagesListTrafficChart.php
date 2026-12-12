<?php

declare(strict_types=1);

namespace Capell\Insights\Filament\Widgets;

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsDailyRollup;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Locked;
use Override;

/**
 * Page views for the last 30 days, above the Pages list. It reads the daily rollups, only for
 * sites the person may read analytics on, and is offered only to people who can open Insights.
 */
final class PagesListTrafficChart extends ChartWidget
{
    use InteractsWithPageTable;

    private const int DAYS = 30;

    private const int CACHE_SECONDS = 60;

    /** Passed by the Pages list to every header widget. */
    #[Locked]
    public ?string $resource = null;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '12rem';

    protected ?string $pollingInterval = null;

    /** @var list<int>|null */
    protected ?array $siteIdsMemo = null;

    #[Override]
    public static function canView(): bool
    {
        $actor = auth()->user();

        return $actor !== null && Schema::hasTable('insights_daily_rollups') && self::authorisedSiteIds($actor) !== [];
    }

    #[Override]
    public function getHeading(): string
    {
        return (string) __('capell-insights::widgets.pages_list_traffic_heading');
    }

    #[Override]
    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getData(): array
    {
        $end = CarbonImmutable::today('UTC');
        $start = $end->subDays(self::DAYS - 1);
        $byDay = $this->dailyViews($start, $end);
        $labels = [];
        $views = [];

        for ($offset = 0; $offset < self::DAYS; $offset++) {
            $day = $start->addDays($offset);
            $labels[] = $day->format('j M');
            $views[] = $byDay[$day->toDateString()] ?? 0;
        }

        return [
            'labels' => $labels,
            'datasets' => [['label' => (string) __('capell-insights::widgets.pages_list_traffic_series'), 'data' => $views]],
        ];
    }

    protected function getTablePage(): string
    {
        return ListPages::class;
    }

    /** @return list<int> */
    private static function authorisedSiteIds(Authenticatable $actor): array
    {
        $evaluator = resolve(DashboardSiteEvaluator::class);

        return array_values(array_filter(
            $evaluator->siteIds($actor, null),
            static fn (int $siteId): bool => $evaluator->allows($actor, $siteId, static fn (): bool => $actor instanceof Authorizable && $actor->can('View:InsightsPage')),
        ));
    }

    /** The site the Pages list is narrowed to by its site tab or site filter, if any. */
    private function selectedSiteId(): ?int
    {
        $filter = $this->tableFilters['site_id'] ?? null;
        $selected = is_numeric($this->activeTab) ? $this->activeTab : (is_array($filter) ? ($filter['value'] ?? null) : null);

        return is_numeric($selected) ? (int) $selected : null;
    }

    /** @return list<int> */
    private function siteIds(): array
    {
        $actor = auth()->user();

        if ($this->siteIdsMemo === null) {
            $this->siteIdsMemo = $actor === null ? [] : self::authorisedSiteIds($actor);
        }

        $selected = $this->selectedSiteId();

        return $selected === null ? $this->siteIdsMemo : array_values(array_intersect($this->siteIdsMemo, [$selected]));
    }

    /** @return array<string, int> */
    private function dailyViews(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $siteIds = $this->siteIds();

        if ($siteIds === [] || ! Schema::hasTable('insights_daily_rollups')) {
            return [];
        }

        /** @var array<string, int> $views */
        $views = Cache::remember(
            'capell-insights:pages-traffic:' . hash('sha256', implode(',', $siteIds)) . ':' . $end->toDateString(),
            self::CACHE_SECONDS,
            static fn (): array => InsightsDailyRollup::query()
                ->whereIn('site_id', $siteIds)
                ->where('type', InsightsEventType::PageView->value)
                ->whereBetween('day', [$start->startOfDay()->toDateTimeString(), $end->endOfDay()->toDateTimeString()])
                ->selectRaw('day, SUM(page_views) as views')
                ->groupBy('day')
                ->pluck('views', 'day')
                ->mapWithKeys(static fn (mixed $views, mixed $day): array => [substr(is_scalar($day) ? (string) $day : '', 0, 10) => is_numeric($views) ? (int) $views : 0])
                ->all(),
        );

        return $views;
    }
}
