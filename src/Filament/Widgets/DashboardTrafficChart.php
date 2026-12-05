<?php

declare(strict_types=1);

namespace Capell\Insights\Filament\Widgets;

use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart as CoreTrafficChart;
use Capell\Core\Models\Language;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Models\InsightsDailyRollup;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Override;

final class DashboardTrafficChart extends CoreTrafficChart
{
    #[Override]
    public static function settingsKey(): string
    {
        return '';
    }

    #[Override]
    protected static function allowed(Authenticatable $actor, ?int $siteId = null): bool
    {
        return $actor instanceof Authorizable && $actor->can('View:InsightsPage');
    }

    /** @return array<string, int> */
    #[Override]
    protected function dailyViews(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): array
    {
        $sites = self::authorisedSiteIds($actor, $siteId);
        $languageId = $language === null ? null : Language::query()->where('code', $language)->value('id');

        return InsightsDailyRollup::query()->whereIn('site_id', $sites)
            ->where('type', InsightsEventType::PageView->value)
            ->whereDate('day', '>=', $start->toDateString())->whereDate('day', '<', $end->toDateString())
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language_id', $languageId ?? -1))
            ->selectRaw('day, SUM(page_views) as views')->groupBy('day')->pluck('views', 'day')
            ->mapWithKeys(static fn (mixed $views, mixed $day): array => [substr(is_scalar($day) ? (string) $day : '', 0, 10) => is_numeric($views) ? (int) $views : 0])->all();
    }
}
