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
        $table = TableName::resolve('capell_slow_page_days');

        if (Schema::hasTable($table)) {
            return;
        }

        // One row for each slow page or screen and day. Nothing about the person who asked is kept.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('subject_key', 40);
            $table->string('kind', 16);
            $table->string('name', 191);
            $table->string('label', 191)->nullable();
            $table->text('link')->nullable();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->boolean('is_update')->default(false);
            $table->unsignedInteger('hits')->default(0);
            $table->unsignedBigInteger('total_ms')->default(0);
            $table->unsignedBigInteger('worst_ms')->default(0);
            $table->unsignedBigInteger('database_ms')->default(0);
            $table->unsignedBigInteger('queries')->default(0);
            $table->unsignedBigInteger('repeats')->default(0);
            // The statement alone: its values are taken out before it is stored.
            $table->text('repeated_query')->nullable();
            $table->unsignedBigInteger('peak_memory')->default(0);
            $table->string('not_stored', 32)->nullable();
            $table->unsignedBigInteger('reported_ms')->nullable();
            $table->unsignedBigInteger('reported_at')->nullable();

            $table->unique(['subject_key', 'day'], TableName::namedIndex('capell_slow_page_days', 'capell_slow_page_days_subject_day_unique'));
            $table->index('day', TableName::namedIndex('capell_slow_page_days', 'capell_slow_page_days_day_index'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('capell_slow_page_days'));
    }
};
