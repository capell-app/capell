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
        $table = TableName::resolve('redirect_suggestion_dismissals');

        if (Schema::hasTable($table)) {
            return;
        }

        // Missing addresses an editor chose not to redirect, so the suggested redirects list
        // does not offer them again. Keyed like page_urls: one row per site, language and path.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained(TableName::resolve('sites'), indexName: TableName::index('redirect_suggestion_dismissals', 'site_id', 'foreign'))->cascadeOnDelete();
            $table->foreignId('language_id')->constrained(TableName::resolve('languages'), indexName: TableName::index('redirect_suggestion_dismissals', 'language_id', 'foreign'))->cascadeOnDelete();
            $table->string('url', 191);
            $table->unsignedBigInteger('dismissed_by')->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'language_id', 'url'], TableName::namedIndex('redirect_suggestion_dismissals', 'redirect_suggestion_dismissals_identity_unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('redirect_suggestion_dismissals'));
    }
};
