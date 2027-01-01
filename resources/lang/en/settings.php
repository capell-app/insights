<?php

declare(strict_types=1);

return [
    'advanced' => 'Advanced',
    'collection' => 'Collection',
    'consent_retention' => 'Consent and retention',
    'developer' => 'Developer: hashing and exclusions',
    'recommended_privacy' => 'Recommended: require consent in every region and keep visitor hashing on. Existing choices are kept until you save.',

    'automatic_click_tracking' => 'Automatic click tracking',
    'default_consent_region' => 'Default consent region',
    'default_consent_region_helper' => 'Fallback consent region when detection fails. Blank uses the capell-insights config value, otherwise it is unknown.',
    'tracked_event' => [
        'label' => 'Track as event',
        'helper' => 'Records clicks on this link as an Insights event: lower-case letters, digits and underscores. Leave empty to not track.',
    ],
    'event_types' => [
        'page_view' => 'Page view',
        'click' => 'Click',
        'form' => 'Form submission',
        'custom' => 'Custom event',
        'consent' => 'Consent',
    ],
    'enabled' => 'Enable insights',
    'enabled_helper' => 'Turns Insights tracking on or off.',
    'fieldset' => 'Insights',
    'hash_visitor_data' => 'Hash visitor data',
    'hash_visitor_data_helper' => 'Stores visitor identifiers only as one-way hashes. When off, none is stored. Applies to new data only.',
    'ignored_paths' => 'Ignored paths',
    'ignored_paths_helper' => 'One path pattern per line, such as /account*. Matching pages load no tracker and record no visits or events.',
    'ignored_selectors' => 'Ignored selectors',
    'ignored_selectors_helper' => 'One CSS selector per line. Clicks on matching elements, or inside them, are not recorded.',
    'policy_version' => 'Policy version',
    'policy_version_helper' => 'Change this when your consent policy changes. Earlier consenters are asked again before anything is recorded.',
    'record_country_and_device' => 'Record visitor country and device type',
    'record_country_and_device_helper' => 'Keeps country and device for consented visits; cleared on withdrawal. Country needs a server lookup. New visits only.',
    'require_consent_for_all_regions' => 'Require consent for all regions',
    'retention_days' => 'Retention',
    'retention_days_helper' => 'Monthly cleanup removes events, consents and rollups older than this, plus inactive visits with no events.',
    'track_clicks' => 'Track clicks',
    'show_page_views_above_lists' => 'Show page views above the list of pages',
    'show_page_views_above_lists_helper' => 'A chart of the last 30 days, above Pages and other lists of pages.',
    'track_page_views' => 'Track page views',
];
