<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('insights.show_page_views_above_lists')) {
            $this->migrator->add('insights.show_page_views_above_lists', false);
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('insights.show_page_views_above_lists');
    }
};
