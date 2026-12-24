<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(TableName::resolve('page_drafts'))) {
            Schema::create(TableName::resolve('page_drafts'), function (Blueprint $table): void {
                $table->id();
                $table->foreignId('site_id')->constrained(TableName::resolve('sites'), indexName: TableName::index('page_drafts', 'site_id', 'foreign'))->cascadeOnDelete();
                $table->string('record_type', 120);
                $table->unsignedBigInteger('record_id');
                // A draft outlives the account of whoever wrote it.
                $table->foreignUserId('started_by')->nullable()->constrained('users', indexName: TableName::index('page_drafts', 'started_by', 'foreign'))->nullOnDelete();
                $table->foreignUserId('saved_by')->nullable()->constrained('users', indexName: TableName::index('page_drafts', 'saved_by', 'foreign'))->nullOnDelete();
                $table->char('revision', 36);
                $table->json('parts');
                $table->dateTime('saved_at');
                $table->timestamps();

                $table->unique(['record_type', 'record_id'], TableName::namedIndex('page_drafts', 'page_drafts_record_unique'));
            });
        }

        // Changes the page form kept were deleted after seven days. They are people's work, so they stay now.
        DB::table(TableName::resolve('editor_scratch_drafts'))
            ->where(static fn (Builder $query): Builder => $query->where('context', 'page-editor')->orWhere('context', 'like', 'page-editor:%'))
            ->where('expires_at', '>', now('UTC'))
            ->update(['expires_at' => now('UTC')->addYears(5)]);
    }

    /** People's unpublished work is in this table, so going back a version leaves it. */
    public function down(): void {}
};
