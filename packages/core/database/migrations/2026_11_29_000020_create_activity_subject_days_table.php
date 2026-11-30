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
        $table = TableName::resolve('activity_subject_days');

        if (Schema::hasTable($table)) {
            return;
        }

        // One count per site, language, UTC day, kind and page or click, rolled up from the raw
        // five-minute buckets before they are pruned. Only page views and click names are kept;
        // nothing records a time of day or links to a visitor.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained(TableName::resolve('sites'), indexName: TableName::index('activity_subject_days', 'site_id', 'foreign'))->cascadeOnDelete();
            $table->string('language', 32);
            $table->date('day');
            $table->string('subject_type', 32);
            $table->string('subject_key', 191);
            $table->unsignedBigInteger('count')->default(0);

            $table->unique(
                ['day', 'site_id', 'language', 'subject_type', 'subject_key'],
                TableName::namedIndex('activity_subject_days', 'activity_subject_days_identity_unique'),
            );
            $table->index(['site_id', 'subject_type', 'day'], TableName::namedIndex('activity_subject_days', 'activity_subject_days_site_type_day_index'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('activity_subject_days'));
    }
};
