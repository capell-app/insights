<?php

declare(strict_types=1);

namespace Capell\Insights\Filament\Widgets;

use Capell\Admin\Filament\Widgets\Dashboard\DashboardTopPagesTable as CoreTopPagesTable;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Insights\Actions\BuildPopularPagesQueryAction;
use Capell\Insights\Data\InsightsWindowData;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Override;

final class DashboardTopPagesTable extends CoreTopPagesTable
{
    private const int ROWS = 5;

    #[Override]
    public static function settingsKey(): string
    {
        return '';
    }

    #[Override]
    public static function canView(): bool
    {
        return DashboardTrafficChart::canView();
    }

    #[Override]
    public static function hasRecordedVisits(Authenticatable $actor, string $period, ?int $siteId, ?string $language): bool
    {
        return DashboardTrafficChart::hasRecordedVisits($actor, $period, $siteId, $language);
    }

    /** @return list<array{title: string, views: int, url: ?string}> */
    #[Override]
    protected function records(): array
    {
        $actor = auth()->user();
        if ($actor === null || ! self::canView()) {
            return [];
        }

        $days = match ($this->getDashboardPeriod()) {
            'today' => 1, 'this_week' => 7, 'this_year' => 365, default => 30
        };
        $end = CarbonImmutable::today('UTC');
        $language = $this->getDashboardLanguage();
        $languageId = $language === null ? null : Language::query()->where('code', $language)->value('id');
        if ($language !== null && ! is_numeric($languageId)) {
            return [];
        }

        $records = [];
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $this->getDashboardSiteId()) as $siteId) {
            if (! $evaluator->allows($actor, $siteId, fn (): bool => CapellAbility::allowsFor($actor, 'View:InsightsPage'))) {
                continue;
            }

            $records = [...$records, ...$evaluator->run($actor, $siteId, function () use ($actor, $days, $end, $languageId, $siteId): array {
                $window = new InsightsWindowData($end->subDays($days), $end->subSecond(), $siteId, is_numeric($languageId) ? (int) $languageId : null);
                $rows = [];
                // Most visited first, so the pages are looked up together, and no further than the list goes.
                foreach (collect(BuildPopularPagesQueryAction::run($window))->sortByDesc('page_views')->values()->chunk(25) as $visited) {
                    $urls = SiteAccess::forActor($actor)->query(PageUrl::class)->where('site_id', $siteId)
                        ->when($languageId !== null, fn ($query) => $query->where('language_id', $languageId))
                        ->whereIn('url', $visited->pluck('path')->all())->where('status', true)
                        // An uninstalled extension leaves its addresses behind, and its type has no class to load.
                        ->whereIn('pageable_type', ResolvePublicPageableMorphTypesAction::run())->with('pageable')->orderByDesc('id')->get();
                    $byPath = $urls->keyBy('url');
                    // MySQL finds an address whatever its capitals are.
                    $byPathInAnyCase = $urls->keyBy(static fn (PageUrl $url): string => mb_strtolower($url->url));

                    foreach ($visited as $row) {
                        $url = $byPath->get($row['path']) ?? $byPathInAnyCase->get(mb_strtolower((string) $row['path']));
                        $page = $url?->pageable;
                        if (! $url instanceof PageUrl || ! $page instanceof Page || ! Gate::forUser($actor)->allows('view', $page)) {
                            continue;
                        }

                        $destination = Gate::forUser($actor)->allows('update', $page) && $page->blueprint_id !== null
                            ? GetEditPageResourceUrlAction::run($page)
                            : ($page->publishVisibilityState() === PublishVisibilityStateEnum::published ? $url->full_url : null);
                        $rows[] = ['title' => $page->name, 'views' => $row['page_views'], 'url' => $destination];

                        if (count($rows) === self::ROWS) {
                            return $rows;
                        }
                    }
                }

                return $rows;
            })];
        }

        usort($records, static fn (array $left, array $right): int => $right['views'] <=> $left['views']);

        return array_slice($records, 0, self::ROWS);
    }
}
