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
        // On MariaDB and MySQL the column commits on its own, so an upgrade that stopped before
        // recording this migration may already have added it.
        if (Schema::hasColumn(TableName::resolve('metric_collection_runs'), 'collection_started_at')) {
            return;
        }

        Schema::table(TableName::resolve('metric_collection_runs'), function (Blueprint $table): void {
            // When the collector began reading its source, taken before the read. A run counted
            // its whole day only if this is after the day ended. Runs from before this column
            // recorded their start once they had read the day, so they leave it empty.
            $table->timestamp('collection_started_at')->nullable()->after('started_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn(TableName::resolve('metric_collection_runs'), 'collection_started_at')) {
            return;
        }

        Schema::table(TableName::resolve('metric_collection_runs'), function (Blueprint $table): void {
            $table->dropColumn('collection_started_at');
        });
    }
};
