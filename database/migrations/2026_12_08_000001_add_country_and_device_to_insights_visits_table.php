<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string SITE_STARTED_INDEX = 'insights_visits_site_started_index';

    private const string SITE_INDEX = 'insights_visits_site_id_index';

    public function up(): void
    {
        $tableName = $this->tableName();

        if (! Schema::hasTable($tableName)) {
            return;
        }

        // Each step checks its own result, so a run that stopped part-way (MySQL does not roll
        // back schema changes) finishes on the next attempt.
        if (! Schema::hasColumn($tableName, 'country_code')) {
            Schema::table($tableName, function (Blueprint $table): void {
                // Upper-case ISO 3166-1 alpha-2, from the server's own location lookup.
                $table->char('country_code', 2)->nullable();
            });
        }

        if (! Schema::hasColumn($tableName, 'device_type')) {
            Schema::table($tableName, function (Blueprint $table): void {
                // desktop, mobile or tablet, classified from the user agent before it is hashed.
                $table->string('device_type', 16)->nullable();
            });
        }

        // The country and device reports filter by site and period, then group.
        if (! Schema::hasIndex($tableName, $this->indexName())) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->index(['site_id', 'started_at'], $this->indexName());
            });
        }
    }

    public function down(): void
    {
        $tableName = $this->tableName();

        if (! Schema::hasTable($tableName)) {
            return;
        }

        if (Schema::hasIndex($tableName, $this->indexName())) {
            // MySQL and MariaDB drop the index they made for the site_id foreign key once this one
            // can serve it, and then refuse to drop this one, so give the key a plain index first.
            if (! $this->hasOtherSiteIndex($tableName)) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->index('site_id', TableName::namedIndex($this->baseTableName(), self::SITE_INDEX));
                });
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex($this->indexName());
            });
        }

        $columns = array_values(array_filter(['country_code', 'device_type'], static fn (string $column): bool => Schema::hasColumn($tableName, $column)));

        if ($columns !== []) {
            Schema::table($tableName, function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }

    private function hasOtherSiteIndex(string $tableName): bool
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if (strtolower($index['name']) !== strtolower($this->indexName()) && ($index['columns'][0] ?? null) === 'site_id') {
                return true;
            }
        }

        return false;
    }

    private function indexName(): string
    {
        return TableName::namedIndex($this->baseTableName(), self::SITE_STARTED_INDEX);
    }

    private function baseTableName(): string
    {
        return Config::string('capell-insights.tables.visits', 'insights_visits');
    }

    private function tableName(): string
    {
        return TableName::resolve($this->baseTableName());
    }
};
