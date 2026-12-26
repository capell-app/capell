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
        $table = TableName::resolve('page_drafts');

        if (! Schema::hasColumn($table, 'goes_live_at')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dateTime('goes_live_at')->nullable()->index(TableName::namedIndex('page_drafts', 'page_drafts_goes_live_at_index'));
            });
        }

        if (! Schema::hasColumn($table, 'scheduled_by')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                // The draft goes live with the rights of whoever chose the date.
                $blueprint->foreignUserId('scheduled_by')->nullable()->constrained('users', indexName: TableName::index('page_drafts', 'scheduled_by', 'foreign'))->nullOnDelete();
            });
        }
    }

    /** People's unpublished work is in this table, so going back a version leaves it as it is. */
    public function down(): void {}
};
