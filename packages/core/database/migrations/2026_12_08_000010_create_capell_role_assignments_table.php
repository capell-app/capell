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
        $table = TableName::resolve('capell_role_assignments');

        if (Schema::hasTable($table)) {
            return;
        }

        // Role templates given to people in an embedded install. The host's own
        // role and permission tables are never read or written by Capell there.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->string('assignable_type', 191);
            $table->string('assignable_id', 64);
            $table->string('template', 32);
            // Null means the template applies on every site.
            $table->foreignId('site_id')->nullable()->constrained(TableName::resolve('sites'), indexName: TableName::index('capell_role_assignments', 'site_id', 'foreign'))->cascadeOnDelete();
            $table->timestamps();

            $table->index(['assignable_type', 'assignable_id'], TableName::namedIndex('capell_role_assignments', 'capell_role_assignments_assignable_index'));
            $table->unique(['assignable_type', 'assignable_id', 'template', 'site_id'], TableName::namedIndex('capell_role_assignments', 'capell_role_assignments_identity_unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('capell_role_assignments'));
    }
};
