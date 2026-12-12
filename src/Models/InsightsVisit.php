<?php

declare(strict_types=1);

namespace Capell\Insights\Models;

use Capell\Core\Support\TableName;
use Capell\Insights\Database\Factories\InsightsVisitFactory;
use Capell\Insights\Enums\InsightsConsentRegion;
use Capell\Insights\Enums\InsightsConsentStatus;
use Capell\Insights\Enums\InsightsDeviceType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

/**
 * @property string $uuid
 * @property string|null $ip_hash
 * @property string|null $user_agent_hash
 * @property string|null $visitor_hash
 * @property string|null $legacy_session_id
 * @property numeric-string $sample_weight
 * @property int|null $site_id
 * @property int|null $language_id
 * @property string|null $landing_url
 * @property string|null $referrer_url
 * @property string|null $utm_source
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property string|null $country_code
 * @property InsightsDeviceType|null $device_type
 * @property InsightsConsentRegion $consent_region
 * @property InsightsConsentStatus $consent_status
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $last_seen_at
 * @property int $visits
 */
class InsightsVisit extends Model
{
    /** @use HasFactory<InsightsVisitFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected static string $factory = InsightsVisitFactory::class;

    #[Override]
    public function getTable(): string
    {
        $tableName = config('capell-insights.tables.visits');

        return TableName::resolve(is_string($tableName) ? $tableName : 'insights_visits');
    }

    /**
     * @return HasMany<InsightsConsent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(InsightsConsent::class, 'visit_id');
    }

    /**
     * @return HasMany<InsightsEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(InsightsEvent::class, 'visit_id');
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'consent_region' => InsightsConsentRegion::class,
            'consent_status' => InsightsConsentStatus::class,
            'device_type' => InsightsDeviceType::class,
            'started_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
        ];
    }
}
