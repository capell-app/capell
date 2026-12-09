<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string Findings = 'capell_admin_report_findings';

    private const string Slices = 'capell_admin_report_finding_slices';

    public function up(): void
    {
        // One shared store for what the admin reports find. Each report owns a category (a slice) and
        // replaces it whenever it is built, so the Needs attention tile can read every slice in one query.
        // A finding with no site is global. Deleting a site removes its findings and slice rows.
        if (! Schema::hasTable(TableName::resolve(self::Findings))) {
            Schema::create(TableName::resolve(self::Findings), function (Blueprint $table): void {
                $table->id();
                $table->foreignId('site_id')->nullable()
                    ->constrained(TableName::resolve('sites'), indexName: TableName::index(self::Findings, 'site_id', 'foreign'))
                    ->cascadeOnDelete();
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

                $table->index(['category', 'site_id', 'severity'], TableName::index(self::Findings, ['category', 'site_id', 'severity'], 'index'));
                $table->index(['severity', 'id'], TableName::index(self::Findings, ['severity', 'id'], 'index'));
            });
        }

        // One row per category and site (slice_key is the category plus the site, or "global") recording when that
        // slice was last replaced, so an empty slice still says how fresh it is. The unique key also serialises two
        // reports replacing the same slice at once.
        if (! Schema::hasTable(TableName::resolve(self::Slices))) {
            Schema::create(TableName::resolve(self::Slices), function (Blueprint $table): void {
                $table->id();
                $table->foreignId('site_id')->nullable()
                    ->constrained(TableName::resolve('sites'), indexName: TableName::index(self::Slices, 'site_id', 'foreign'))
                    ->cascadeOnDelete();
                $table->string('category', 60);
                $table->string('slice_key', 100);
                $table->timestamp('refreshed_at');

                $table->unique('slice_key', TableName::index(self::Slices, 'slice_key', 'unique'));
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve(self::Slices));
        Schema::dropIfExists(TableName::resolve(self::Findings));
    }
};
