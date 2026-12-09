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
        $table = TableName::resolve('capell_admin_report_findings');

        if (Schema::hasTable($table)) {
            return;
        }

        // One shared store for what the admin reports find. Each report owns a category (a slice) and
        // replaces it whenever it is built, so the Needs attention tile can read every slice in one query.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable()->index();
            $table->string('category', 60);
            $table->string('finding_key', 191);
            $table->string('severity', 16);
            $table->string('title');
            $table->text('description');
            $table->string('record_label')->nullable();
            $table->string('action_label')->nullable();
            $table->text('url')->nullable();
            $table->text('remediation')->nullable();
            $table->json('evidence')->nullable();
            $table->timestamps();

            $table->index(['category', 'site_id']);
            $table->index(['severity', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('capell_admin_report_findings'));
    }
};
