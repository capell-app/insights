<?php

declare(strict_types=1);

namespace Capell\Insights\Http\Controllers;

use Capell\Core\Models\Site;
use Capell\Insights\Actions\RequireSameOriginConsentRequestAction;
use Capell\Insights\Actions\ResolveConsentRegionAction;
use Capell\Insights\Actions\ResolveInsightsSiteAction;
use Capell\Insights\Actions\UpdateInsightsConsentAction;
use Capell\Insights\Data\InsightsConsentData;
use Capell\Insights\Enums\InsightsConsentCategory;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InsightsConsentController
{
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

        // A host that is no enabled site, or a site behind an access policy, keeps no visit and
        // no decision. The answer still lets the banner close.
        if (! $request->attributes->get('site') instanceof Site) {
            return response()->json([
                'visit_id' => null,
                'enabled_categories' => $this->enabledCategories($consentData),
            ]);
        }

        $consent = UpdateInsightsConsentAction::run($request, $consentData, $status, $region);

        return response()->json([
            'visit_id' => $consent->visit?->uuid,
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
