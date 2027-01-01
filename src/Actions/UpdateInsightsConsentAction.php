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
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class UpdateInsightsConsentAction
{
    use AsFake;
    use AsObject;

    public function handle(
        Request $request,
        InsightsConsentData $data,
        InsightsConsentStatus $status,
        InsightsConsentRegion $region,
        ?CarbonImmutable $restoredDecidedAt = null,
    ): InsightsConsent {
        if ($status === InsightsConsentStatus::Granular && ! $request->boolean('terms_accepted')) {
            throw ValidationException::withMessages([
                'terms_accepted' => __('validation.accepted', ['attribute' => 'terms accepted']),
            ]);
        }

        // Country and device class are kept only for a decision that lets Insights measure.
        $recordVisitorProfile = $data->insights && ResolveInsightsAnalyticsDecisionAction::run($request) !== ConsentDecision::Denied;
        $visit = $this->resolveVisit($request, $region, $recordVisitorProfile);
        $acceptedTerms = $request->boolean('terms_accepted');
        // A re-sent decision keeps the date it was made, so sending it again never extends it.
        $decidedAt = $restoredDecidedAt ?? now()->toImmutable();

        $consent = InsightsConsent::query()->create([
            'visit_id' => $visit->getKey(),
            'consent_region' => $region,
            'status' => $status,
            'categories' => $data,
            'policy_version' => ResolveInsightsRuntimeSettingsAction::run()->policyVersion,
            'terms_accepted_at' => $acceptedTerms ? $decidedAt : null,
            'decided_at' => $decidedAt,
            'ip_hash' => $this->hashVisitorValue($request->ip(), $visit->site_id),
            'user_agent_hash' => $this->hashVisitorValue($request->userAgent(), $visit->site_id),
        ]);

        $visit->forceFill([
            'consent_region' => $region,
            'consent_status' => $status,
            'last_seen_at' => now()->toImmutable(),
        ]);

        // A visit made under an earlier refusal gains them when this browser agrees, and a visit
        // recorded under consent loses them when the browser withdraws it.
        if ($recordVisitorProfile && ! $visit->wasRecentlyCreated && $visit->country_code === null && $visit->device_type === null) {
            $visit->forceFill(CreateInsightsVisitAction::make()->visitorProfile($request));
        } elseif (! $recordVisitorProfile) {
            $visit->forceFill(['country_code' => null, 'device_type' => null]);
        }

        // A first decision that refuses is kept as a decision only: the page the visitor opened and
        // the campaign or link that sent them are part of the measuring they said no to.
        if (! $data->insights && $visit->wasRecentlyCreated) {
            $visit->forceFill([
                'landing_url' => '',
                'referrer_url' => null,
                'utm_source' => null,
                'utm_medium' => null,
                'utm_campaign' => null,
            ]);
        }

        // The decision is always kept as proof of consent, but a request the events endpoint
        // ignores (an ignored address, a bot or headless browser, a prefetch) never records an
        // event, so its visit carries no measurement weight and is not counted as a visitor.
        if ($visit->wasRecentlyCreated && resolve(RecordInsightsEventsAction::class)->shouldIgnoreRequest($request)) {
            $visit->forceFill(['sample_weight' => 0]);
        }

        $visit->save();

        // A browser that refuses is given no visit to remember, and lets go of one it still names.
        if ($data->insights) {
            Cookie::queue(RecordInsightsEventsAction::VISIT_COOKIE, $visit->uuid, 60 * 24 * 365);
        } elseif ($request->cookies->has(RecordInsightsEventsAction::VISIT_COOKIE)) {
            Cookie::queue(Cookie::forget(RecordInsightsEventsAction::VISIT_COOKIE));
        }

        $consent->load('visit');

        // A decision Privacy Centre made is already recorded there; mirroring it back
        // would overwrite its other categories with this form's defaults. A re-sent decision
        // was mirrored when it was first made.
        if ($request->input('source') !== 'privacy-center' && ! $restoredDecidedAt instanceof CarbonImmutable) {
            MirrorInsightsConsentToPrivacyCenterAction::run($consent);
        }

        RememberInsightsDashboardAggregateAction::flush();

        return $consent;
    }

    private function resolveVisit(Request $request, InsightsConsentRegion $region, bool $recordVisitorProfile): InsightsVisit
    {
        $visitUuid = $request->cookie(RecordInsightsEventsAction::VISIT_COOKIE);

        if (is_string($visitUuid) && $visitUuid !== '') {
            $visit = InsightsVisit::query()
                ->where('uuid', $visitUuid)
                ->first();

            // A visit on another site of this host stays with that site: the decision starts a
            // visit on this one.
            if ($visit instanceof InsightsVisit && ! resolve(RecordInsightsEventsAction::class)->isVisitForAnotherSite($visit, $request)) {
                return $visit;
            }
        }

        return CreateInsightsVisitAction::run($request, $region, recordVisitorProfile: $recordVisitorProfile);
    }

    private function hashVisitorValue(?string $value, ?int $siteId): ?string
    {
        if (! ResolveInsightsRuntimeSettingsAction::run()->hashVisitorData) {
            return null;
        }

        if ($value === null || trim($value) === '') {
            return null;
        }

        $salt = $this->hashSalt($siteId);

        return $salt === null ? null : hash_hmac('sha256', $value, $salt);
    }

    private function hashSalt(?int $siteId): ?string
    {
        return ResolveInsightsHashSaltAction::run($siteId);
    }
}
