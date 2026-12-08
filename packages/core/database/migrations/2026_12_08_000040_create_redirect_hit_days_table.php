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
        $table = TableName::resolve('redirect_hit_days');

        if (Schema::hasTable($table)) {
            return;
        }

        // One count per redirect and UTC day, so the admin can chart recent use. Nothing about
        // the visitor is stored, and rows older than the retention window are pruned daily.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('page_url_id')->constrained(TableName::resolve('page_urls'), indexName: TableName::namedIndex('redirect_hit_days', 'redirect_hit_days_page_url_id_foreign'))->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('hits')->default(0);

            $table->unique(['page_url_id', 'day'], TableName::namedIndex('redirect_hit_days', 'redirect_hit_days_identity_unique'));
            $table->index('day', TableName::namedIndex('redirect_hit_days', 'redirect_hit_days_day_index'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('redirect_hit_days'));
    }
};
