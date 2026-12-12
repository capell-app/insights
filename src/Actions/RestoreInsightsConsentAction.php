<?php

declare(strict_types=1);

namespace Capell\Insights\Actions;

use Capell\Core\Enums\ConsentDecision;
use Capell\Insights\Data\InsightsConsentData;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsVisit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Puts a decision the browser still holds back on record when the server has no visit for this
 * browser, such as a returning visitor whose visit was made on another address or browser.
 *
 * Only a current grant is accepted: it must allow insights, be made under the current policy and
 * still be within the consent lifetime, and the browser must not be sending a privacy signal. The
 * browser sends how long ago the decision was made, so it is dated on the server's clock and in
 * the app's time zone: re-sending it never extends it, whatever the browser's clock says. A visit
 * that already records for this browser keeps the decision it has, and a later decision on this
 * browser's visit stands.
 *
 * @method static InsightsConsent|null run(Request $request, InsightsConsentData $data, InsightsConsentStatus $status, InsightsConsentRegion $region, CarbonImmutable $decidedAt, string $policyVersion)
 */
final class RestoreInsightsConsentAction
{
    use AsFake;
    use AsObject;

    public function handle(
        Request $request,
        InsightsConsentData $data,
        InsightsConsentStatus $status,
        InsightsConsentRegion $region,
        CarbonImmutable $decidedAt,
        string $policyVersion,
    ): ?InsightsConsent {
        if (! $data->insights || ! $this->isCurrent($decidedAt, $policyVersion)) {
            return null;
        }

        if (ResolveInsightsAnalyticsDecisionAction::run($request) === ConsentDecision::Denied) {
            return null;
        }

        $cookieVisit = $this->cookieVisit($request);
        $latestConsent = $cookieVisit instanceof InsightsVisit
            ? CanRecordForInsightsVisitAction::make()->latestConsent($cookieVisit)
            : null;

        if ($cookieVisit instanceof InsightsVisit && $latestConsent instanceof InsightsConsent) {
            // A visit that already records for this browser keeps the decision it has.
            if (CanRecordForInsightsVisitAction::run($cookieVisit, $request)) {
                return $latestConsent->load('visit');
            }

            // A decision this browser's visit recorded since, such as a refusal, stands. Stored
            // dates keep whole seconds, so a decision in the same second counts as later.
            if (! $latestConsent->decided_at instanceof CarbonImmutable || $latestConsent->decided_at->greaterThanOrEqualTo($decidedAt->startOfSecond())) {
                return null;
            }
        }

        return UpdateInsightsConsentAction::run($request, $data, $status, $region, $decidedAt);
    }

    private function isCurrent(CarbonImmutable $decidedAt, string $policyVersion): bool
    {
        // A decision dated after now would never expire and would outrank every later refusal.
        if ($decidedAt->isFuture()) {
            return false;
        }

        if (! hash_equals(ResolveInsightsRuntimeSettingsAction::run()->policyVersion, $policyVersion)) {
            return false;
        }

        return ! CanRecordForInsightsVisitAction::make()->decisionHasExpired($decidedAt);
    }

    /** The visit this browser's cookie names on this site. */
    private function cookieVisit(Request $request): ?InsightsVisit
    {
        $visitUuid = $request->cookie(RecordInsightsEventsAction::VISIT_COOKIE);

        if (! is_string($visitUuid) || $visitUuid === '') {
            return null;
        }

        $visit = InsightsVisit::query()->where('uuid', $visitUuid)->first();

        if (! $visit instanceof InsightsVisit || resolve(RecordInsightsEventsAction::class)->isVisitForAnotherSite($visit, $request)) {
            return null;
        }

        return $visit;
    }
}
