<?php

declare(strict_types=1);

namespace Capell\Insights\Http\Controllers;

use Capell\Core\Models\Site;
use Capell\Insights\Actions\RequireSameOriginConsentRequestAction;
use Capell\Insights\Actions\ResolveConsentRegionAction;
use Capell\Insights\Actions\ResolveInsightsSiteAction;
use Capell\Insights\Actions\RestoreInsightsConsentAction;
use Capell\Insights\Actions\UpdateInsightsConsentAction;
use Capell\Insights\Data\InsightsConsentData;
use Capell\Insights\Enums\InsightsConsentCategory;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Models\InsightsConsent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InsightsConsentController
{
    /** 400 days: longer than any consent lifetime, and set even when the lifetime is not. */
    private const int MAX_DECISION_AGE_MS = 400 * 24 * 60 * 60 * 1000;

    public function __invoke(Request $request): JsonResponse
    {
        RequireSameOriginConsentRequestAction::run($request);

        $validated = $request->validate([
            'region' => ['sometimes', Rule::enum(InsightsConsentRegion::class)],
            'status' => [
                'required',
                Rule::in([
                    InsightsConsentStatus::AcceptedAll->value,
                    InsightsConsentStatus::RejectedNonEssential->value,
                    InsightsConsentStatus::Granular->value,
                ]),
            ],
            'terms_accepted' => ['boolean'],
            'source' => ['sometimes', Rule::in(['privacy-center'])],
            'categories.insights' => ['boolean'],
            'categories.marketing' => ['boolean'],
            'categories.preferences' => ['boolean'],
            'restore' => ['sometimes', 'boolean'],
            // A re-sent decision says how long ago it was made, by the browser's own clock, not
            // when: a timestamp would carry the browser's clock error and time zone with it.
            // The fixed ceiling stops an age so large that subtracting it overflows into the future.
            'decision_age_ms' => ['exclude_unless:restore,true', 'required', 'integer', 'min:0', 'max:' . self::MAX_DECISION_AGE_MS],
            'policy_version' => ['exclude_unless:restore,true', 'required', 'string', 'max:64'],
        ]);

        ResolveInsightsSiteAction::run($request);
        $region = ResolveConsentRegionAction::run();
        $status = InsightsConsentStatus::from((string) $validated['status']);

        if ($status === InsightsConsentStatus::Granular && ! $request->boolean('terms_accepted')) {
            throw ValidationException::withMessages([
                'terms_accepted' => __('validation.accepted', ['attribute' => 'terms accepted']),
            ]);
        }

        $consentData = $this->consentDataForStatus($status, $validated);
        $restoring = $request->boolean('restore');

        // Only a grant is ever re-sent: a refusal records nothing, so there is nothing to restore.
        if ($restoring && ! $consentData->insights) {
            throw ValidationException::withMessages([
                'status' => __('validation.in', ['attribute' => 'status']),
            ]);
        }

        // A host that is no enabled site, or a site behind an access policy, keeps no visit and
        // no decision. The answer still lets the banner close.
        if (! $request->attributes->get('site') instanceof Site) {
            return response()->json([
                'visit_id' => null,
                'enabled_categories' => $this->enabledCategories($consentData),
            ]);
        }

        if ($restoring) {
            $consent = RestoreInsightsConsentAction::run(
                $request,
                $consentData,
                $status,
                $region,
                now()->toImmutable()->subMilliseconds((int) $validated['decision_age_ms']),
                (string) $validated['policy_version'],
            );

            // A decision for another policy, past its lifetime, refused by a privacy signal or
            // overtaken by a later decision on this browser's visit is not put back on record.
            if (! $consent instanceof InsightsConsent) {
                return response()->json([
                    'visit_id' => null,
                    'enabled_categories' => [],
                ], 409);
            }
        } else {
            $consent = UpdateInsightsConsentAction::run($request, $consentData, $status, $region);
        }

        return response()->json([
            // A refusal is all this browser keeps, so it is given no visit.
            'visit_id' => $consent->categories->insights ? $consent->visit?->uuid : null,
            'enabled_categories' => $this->enabledCategories($consent->categories),
        ]);
    }

    /** @return list<string> */
    private function enabledCategories(InsightsConsentData $data): array
    {
        return array_values(array_map(
            static fn (InsightsConsentCategory $category): string => $category->value,
            $data->enabledCategories(),
        ));
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function consentDataForStatus(InsightsConsentStatus $status, array $validated): InsightsConsentData
    {
        if ($status === InsightsConsentStatus::AcceptedAll) {
            return new InsightsConsentData(
                essential: true,
                insights: true,
                marketing: true,
                preferences: true,
            );
        }

        if ($status === InsightsConsentStatus::RejectedNonEssential) {
            return new InsightsConsentData(essential: true);
        }

        return new InsightsConsentData(
            essential: true,
            insights: (bool) data_get($validated, 'categories.insights', false),
            marketing: (bool) data_get($validated, 'categories.marketing', false),
            preferences: (bool) data_get($validated, 'categories.preferences', false),
        );
    }
}
