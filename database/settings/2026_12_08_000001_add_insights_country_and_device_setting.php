<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('insights.record_country_and_device')) {
            $this->migrator->add('insights.record_country_and_device', config('capell-insights.record_country_and_device', true) === true);
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('insights.record_country_and_device');
    }
};
