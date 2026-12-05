<?php

declare(strict_types=1);

namespace Capell\Insights\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardKpiContributor;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/** Hands the dashboard's KPI row this package's figures. */
final readonly class InsightsDashboardKpiContributor implements DashboardKpiContributor
{
    public function __construct(private InsightsDashboardFigures $figures) {}

    #[Override]
    public function kpis(Authenticatable $actor, ?int $siteId): array
    {
        return $this->figures->kpis($actor, $siteId);
    }
}
