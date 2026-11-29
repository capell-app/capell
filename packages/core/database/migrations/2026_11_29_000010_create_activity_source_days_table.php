<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = TableName::resolve('activity_source_days');

        if (Schema::hasTable($table)) {
            return;
        }

        // One count per site, language, UTC day and source (another site's hostname or a
        // campaign's utm values). No time of day and nothing that links to a visitor is stored.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained(TableName::resolve('sites'), indexName: TableName::index('activity_source_days', 'site_id', 'foreign'))->cascadeOnDelete();
            $table->string('language', 32);
            $table->date('day');
            $table->string('source_type', 16);
            $table->string('source_key', 191);
            $table->unsignedBigInteger('count')->default(0);

            $table->unique(
                ['site_id', 'language', 'day', 'source_type', 'source_key'],
                TableName::namedIndex('activity_source_days', 'activity_source_days_identity_unique'),
            );
            $table->index(['site_id', 'day'], TableName::namedIndex('activity_source_days', 'activity_source_days_site_day_index'));
            $table->index('day', TableName::namedIndex('activity_source_days', 'activity_source_days_day_index'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('activity_source_days'));
    }
};
