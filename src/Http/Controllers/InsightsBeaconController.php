<?php

declare(strict_types=1);

namespace Capell\Insights\Http\Controllers;

use Capell\Insights\Actions\IngestInsightsBeaconAction;
use Capell\Insights\Actions\ValidateInsightsBeaconRequestAction;
use Capell\Insights\Data\InsightsBeaconData;
use Capell\Insights\Enums\InsightsEventType;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InsightsBeaconController
{
    private const int MAX_CONVERSION_VALUE = 100_000_000;

    public function __invoke(Request $request): JsonResponse|HttpResponse
    {
        if (ValidateInsightsBeaconRequestAction::run($request) === false) {
            return response()->noContent();
        }

        $outcome = IngestInsightsBeaconAction::run(
            InsightsBeaconData::fromValidated($request->validate($this->rules($request))),
            $request,
        );

        if ($outcome->consentRequired) {
            return response()->json([
                'visit_id' => null,
                'consent_required' => true,
            ]);
        }

        if ($outcome->visitUuid !== null) {
            return response()->json([
                'visit_id' => $outcome->visitUuid,
            ]);
        }

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request): array
    {
        return [
            'visit_id' => ['nullable', 'string', 'max:80'],
            'beacon_id' => ['nullable', 'uuid'],
            'referrer' => ['nullable', 'string', 'max:2048'],
            'events' => ['required', 'array', 'max:25'],
            'events.*.type' => ['required', Rule::enum(InsightsEventType::class)],
            'events.*.url' => ['required', 'url', 'max:512', $this->pathMaxRule()],
            'events.*.title' => ['nullable', 'string', 'max:255'],
            'events.*.occurred_at' => ['nullable', 'date'],
            'events.*.event_name' => ['nullable', 'string', 'max:100', $this->customEventNameRule($request)],
            'events.*.label' => ['nullable', 'string', 'max:255'],
            'events.*.location' => ['nullable', 'string', 'max:255'],
            'events.*.target_selector' => ['nullable', 'string', 'max:500'],
            'events.*.viewport_x' => ['nullable', 'integer', 'between:-100000,1000000'],
            'events.*.viewport_y' => ['nullable', 'integer', 'between:-100000,1000000'],
            'events.*.document_x' => ['nullable', 'integer', 'between:-100000,1000000'],
            'events.*.document_y' => ['nullable', 'integer', 'between:-100000,1000000'],
            'events.*.metadata' => ['nullable', 'array:nearest_landmark,source_package,conversion_value,conversion_currency'],
            'events.*.metadata.nearest_landmark' => ['nullable', 'string', 'max:255'],
            'events.*.metadata.source_package' => ['nullable', 'string', 'max:120'],
            'events.*.metadata.conversion_value' => ['nullable', 'numeric', 'between:0,' . self::MAX_CONVERSION_VALUE],
            'events.*.metadata.conversion_currency' => ['nullable', 'string', 'size:3'],
        ];
    }

    /**
     * A custom event is a named tracked action (data-capell-insights-event), so its name
     * follows the same pattern the tracker and the authoring helpers enforce.
     */
    private function customEventNameRule(Request $request): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request): void {
            $type = $request->input(Str::replaceLast('.event_name', '.type', $attribute));

            if ($type === InsightsEventType::Custom->value && (! is_string($value) || preg_match(InsightsEventType::TRACKED_EVENT_NAME_PATTERN, $value) !== 1)) {
                $fail(__('capell-insights::validation.tracked_event_name'));
            }
        };
    }

    private function pathMaxRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $path = parse_url($value, PHP_URL_PATH);

            if (is_string($path) && mb_strlen($path) > 512) {
                $fail(sprintf('The %s path must not be greater than 512 characters.', $attribute));
            }
        };
    }
}
