<?php

declare(strict_types=1);

namespace Capell\Insights\Support\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/** Hands the dashboard's status strip this package's figures. */
final readonly class InsightsDashboardAlertContributor implements DashboardAlertContributor
{
    public function __construct(private InsightsDashboardFigures $figures) {}

    #[Override]
    public function alerts(Authenticatable $actor, ?int $siteId): array
    {
        return $this->figures->alerts($actor, $siteId);
    }
}
