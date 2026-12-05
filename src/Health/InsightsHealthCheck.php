<?php

declare(strict_types=1);

namespace Capell\Insights\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Support\TableName;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Insights\Actions\ResolveInsightsHashSaltAction;
use Capell\Insights\Models\InsightsConsent;
use Capell\Insights\Models\InsightsEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class InsightsHealthCheck implements ChecksExtensionHealth
{
    /**
     * @var list<string>
     */
    private const array BEACON_ROUTE_NAMES = [
        'capell-insights.events',
        'capell-insights.consent',
    ];

    /** Fewer silent consented visits than this is too little traffic to call a fault. */
    private const int MIN_SILENT_CONSENTED_VISITS = 3;

    private const int CONSENTED_VISIT_WINDOW_DAYS = 7;

    /** The tracker sends its page view straight after consent; this leaves time for the queue. */
    private const int CONSENTED_VISIT_GRACE_MINUTES = 60;

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(): Collection
    {
        $check = new self;

        return collect([
            $check->storageTablesCheck(),
            $check->beaconRoutesCheck(),
            $check->frontendTrackerRenderHookCheck(),
            $check->purgeScheduleCheck(),
            $check->rollupsScheduleCheck(),
            $check->visitorHashSecretCheck(),
            $check->consentedVisitsRecordingCheck(),
        ]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }

    /**
     * Asserts every analytics storage table exists.
     */
    public function storageTablesCheck(): DoctorCheckResultData
    {
        $missingTables = $this->missingTables();

        return new DoctorCheckResultData(
            label: 'Insights: database tables present',
            passed: $missingTables === [],
            message: $missingTables === []
                ? 'The visits, consents, events, and daily rollups tables are present.'
                : 'Missing tables: ' . implode(', ', $missingTables) . '.',
            remediation: $missingTables === []
                ? null
                : 'Run the Capell migrations to create the insights storage tables.',
            id: 'legacy.insights.storage.tables',
        );
    }

    /**
     * Asserts the public beacon and consent routes are registered.
     */
    public function beaconRoutesCheck(): DoctorCheckResultData
    {
        $missingRoutes = $this->missingBeaconRoutes();

        return new DoctorCheckResultData(
            label: 'Insights: tracking routes registered',
            passed: $missingRoutes === [],
            message: $missingRoutes === []
                ? 'The events beacon and consent endpoints are registered.'
                : 'Missing routes: ' . implode(', ', $missingRoutes) . '.',
            remediation: $missingRoutes === []
                ? null
                : 'Ensure the insights web routes are loaded and capell-insights.route_prefix is configured.',
            id: 'legacy.insights.beacon.routes',
        );
    }

    /**
     * Asserts a private secret is available before visitor identifiers are hashed.
     */
    public function visitorHashSecretCheck(): DoctorCheckResultData
    {
        $hasSecureSecret = $this->hasSecureVisitorHashSecret();

        return new DoctorCheckResultData(
            label: 'Insights: visitor protection secret configured',
            passed: $hasSecureSecret,
            message: $hasSecureSecret
                ? 'A non-default secret is configured for hashing visitor identifiers.'
                : 'Visitor identifiers are not hashed until a private salt or application key is available.',
            remediation: $hasSecureSecret
                ? null
                : 'Set capell-insights.hash_salt to a private value (or rely on app.key) before production.',
            id: 'legacy.insights.visitor.hash.secret',
        );
    }

    /**
     * Asserts events are stored for visitors who accepted analytics. The events endpoint answers
     * 204 whether it stores a beacon or drops it (bot filter, consent, site policy, a failing
     * queue), so a consented visit with no event at all is the only sign that recording stopped.
     */
    public function consentedVisitsRecordingCheck(): DoctorCheckResultData
    {
        $silentVisits = $this->silentConsentedVisitCount();
        $passed = $silentVisits === null;

        return new DoctorCheckResultData(
            label: 'Insights: events recorded for consented visitors',
            passed: $passed,
            message: $passed
                ? 'Visitors who accepted analytics in the last week have recorded events.'
                : sprintf('%d visits accepted analytics in the last %d days and none recorded an event.', $silentVisits, self::CONSENTED_VISIT_WINDOW_DAYS),
            remediation: $passed
                ? null
                : 'Check the insights queue worker, failed_jobs, the ignored user agents and paths, and the site access policy; POST /capell/insights/events answers 204 even when it drops a beacon.',
            id: 'insights.consented.visits.recording',
        );
    }

    /**
     * The number of recently consented visits when every one of them has no event, else null.
     */
    public function silentConsentedVisitCount(): ?int
    {
        try {
            $visitIds = InsightsConsent::query()
                ->where('categories->insights', true)
                ->whereBetween('decided_at', [
                    now()->subDays(self::CONSENTED_VISIT_WINDOW_DAYS),
                    now()->subMinutes(self::CONSENTED_VISIT_GRACE_MINUTES),
                ])
                ->whereNotNull('visit_id')
                // A visit from a request the events endpoint ignores is kept with no weight.
                ->whereHas('visit', static fn (Builder $visit): Builder => $visit->where('sample_weight', '>', 0))
                ->distinct()
                ->pluck('visit_id');
        } catch (Throwable) {
            return null;
        }

        if ($visitIds->count() < self::MIN_SILENT_CONSENTED_VISITS) {
            return null;
        }

        return InsightsEvent::query()->whereIn('visit_id', $visitIds)->exists() ? null : $visitIds->count();
    }

    /**
     * Asserts the frontend tracker render hook is registered and emits the tracker payload.
     */
    public function frontendTrackerRenderHookCheck(): DoctorCheckResultData
    {
        $hasRenderHook = $this->hasFrontendTrackerRenderHook();

        return new DoctorCheckResultData(
            label: 'Insights: public page tracking registered',
            passed: $hasRenderHook,
            message: $hasRenderHook
                ? 'The BodyEnd render hook emits the insights tracker payload.'
                : 'The BodyEnd render hook is missing the insights tracker payload.',
            remediation: $hasRenderHook
                ? null
                : 'Ensure the frontend RenderHookRegistry is bound and the Insights package is installed/enabled.',
            id: 'legacy.insights.frontend.tracker.render.hook',
        );
    }

    /**
     * Asserts the retention purge command is scheduled.
     */
    public function purgeScheduleCheck(): DoctorCheckResultData
    {
        $hasSchedule = $this->hasPurgeSchedule();

        return new DoctorCheckResultData(
            label: 'Insights: data retention cleanup scheduled',
            passed: $hasSchedule,
            message: $hasSchedule
                ? 'The insights retention purge command is scheduled monthly.'
                : 'The insights retention purge command is not scheduled.',
            remediation: $hasSchedule
                ? null
                : 'Ensure the Insights admin provider boots and schedules insights:purge monthly.',
            id: 'legacy.insights.retention.purge.schedule',
        );
    }

    /**
     * Asserts the daily rollup rebuild command is scheduled.
     */
    public function rollupsScheduleCheck(): DoctorCheckResultData
    {
        $hasSchedule = $this->hasRollupsSchedule();

        return new DoctorCheckResultData(
            label: 'Insights: daily summaries scheduled',
            passed: $hasSchedule,
            message: $hasSchedule
                ? 'The insights daily rollups rebuild command is scheduled daily.'
                : 'The insights daily rollups rebuild command is not scheduled.',
            remediation: $hasSchedule
                ? null
                : 'Ensure the Insights admin provider boots and schedules insights:rollups:rebuild daily.',
            id: 'legacy.insights.daily.rollups.schedule',
        );
    }

    /**
     * @return list<string>
     */
    public function missingTables(): array
    {
        return array_values(collect($this->requiredTableNames())
            ->reject(static fn (string $tableName): bool => Schema::hasTable($tableName))
            ->values()
            ->all());
    }

    /**
     * @return list<string>
     */
    public function missingBeaconRoutes(): array
    {
        return array_values(collect(self::BEACON_ROUTE_NAMES)
            ->reject(static fn (string $routeName): bool => Route::has($routeName))
            ->values()
            ->all());
    }

    public function hasSecureVisitorHashSecret(): bool
    {
        return ResolveInsightsHashSaltAction::run() !== null;
    }

    /**
     * @param  RenderHookRegistry<RenderHookContext>|null  $registry
     */
    public function hasFrontendTrackerRenderHook(?RenderHookRegistry $registry = null): bool
    {
        if (! $registry instanceof RenderHookRegistry && ! app()->bound(RenderHookRegistry::class)) {
            return false;
        }

        try {
            $output = ($registry ?? app()->make(RenderHookRegistry::class))
                ->renderAll(RenderHookLocation::BodyEnd);
        } catch (Throwable) {
            return false;
        }

        if (! Route::has('capell-insights.events') || ! Route::has('capell-insights.consent')) {
            return false;
        }

        return str_contains($output, 'data-capell-insights-tracker')
            && str_contains($output, route('capell-insights.events', [], false))
            && str_contains($output, route('capell-insights.consent', [], false));
    }

    public function hasPurgeSchedule(?Schedule $schedule = null): bool
    {
        return $this->hasScheduledCommand(
            command: 'insights:purge',
            expression: '0 0 1 * *',
            schedule: $schedule,
        );
    }

    public function hasRollupsSchedule(?Schedule $schedule = null): bool
    {
        return $this->hasScheduledCommand(
            command: 'insights:rollups:rebuild',
            expression: '0 0 * * *',
            schedule: $schedule,
        );
    }

    public function hasScheduledCommand(string $command, string $expression, ?Schedule $schedule = null): bool
    {
        try {
            $events = ($schedule ?? app()->make(Schedule::class))->events();
        } catch (Throwable) {
            return false;
        }

        foreach ($events as $event) {
            if (! $event instanceof Event) {
                continue;
            }

            if (! is_string($event->command)) {
                continue;
            }

            if (! str_contains((string) $event->command, $command)) {
                continue;
            }

            if ($event->getExpression() === $expression) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function requiredTableNames(): array
    {
        return [
            $this->tableName('visits', 'insights_visits'),
            $this->tableName('consents', 'insights_consents'),
            $this->tableName('events', 'insights_events'),
            $this->tableName('daily_rollups', 'insights_daily_rollups'),
        ];
    }

    private function tableName(string $key, string $fallback): string
    {
        $tables = config('capell-insights.tables', []);
        $value = is_array($tables) ? ($tables[$key] ?? null) : null;

        return TableName::resolve(is_string($value) && $value !== '' ? $value : $fallback);
    }
}
