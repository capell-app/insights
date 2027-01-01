<?php

declare(strict_types=1);

namespace Capell\Insights\Filament\Widgets\Concerns;

use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Language;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Insights\Data\InsightsWindowData;
use Spatie\Permission\PermissionRegistrar;

trait BuildsInsightsDashboardWindow
{
    use HasDashboardDateRange;

    /** A site or language that has no records, for a choice this person may not see or that is gone. */
    private const int NO_RECORDS = 0;

    private function getInsightsWindow(): InsightsWindowData
    {
        [$rangeStart, $rangeEnd] = $this->getDashboardDateRange();

        return new InsightsWindowData(
            startsAt: $rangeStart,
            endsAt: $rangeEnd,
            siteId: $this->currentDashboardSiteId(),
            languageId: $this->currentDashboardLanguageId(),
        );
    }

    /** The site chosen on the dashboard, or the one the person works in when none is chosen. */
    private function currentDashboardSiteId(): ?int
    {
        $chosenSiteId = $this->getDashboardSiteId();

        $actor = auth()->user();

        if ($chosenSiteId !== null) {
            // A person can have another role on each site, so the role on the chosen one decides.
            $mayOpen = $actor !== null && resolve(DashboardSiteEvaluator::class)->allows($actor, $chosenSiteId, static fn (): bool => self::canView());

            return $mayOpen ? $chosenSiteId : self::NO_RECORDS;
        }

        $siteId = resolve(PermissionRegistrar::class)->getPermissionsTeamId();

        if (is_numeric($siteId)) {
            return (int) $siteId;
        }

        $allowedSiteIds = SiteAccess::forActor($actor)->allowedSiteIds();

        // Everything together is for somebody who looks after every site.
        return $allowedSiteIds === null ? null : ($allowedSiteIds[0] ?? self::NO_RECORDS);
    }

    private function currentDashboardLanguageId(): ?int
    {
        $language = $this->getDashboardLanguage();

        if ($language === null) {
            return null;
        }

        $languageId = Language::query()->where('code', $language)->value('id');

        return is_numeric($languageId) ? (int) $languageId : self::NO_RECORDS;
    }
}
