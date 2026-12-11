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
        $table = TableName::resolve('admin_permission_default_role_grants');

        if (Schema::hasTable($table)) {
            return;
        }

        // One row per role given a package permission's default, so a role created after the
        // permission was first granted, such as Author on upgrade, receives it once and a later
        // sync never hands it back after an administrator removes it.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->string('permission');
            $table->string('guard_name');
            $table->string('role_name');
            $table->dateTime('granted_at');
            $table->unique(['permission', 'guard_name', 'role_name'], TableName::namedIndex('admin_permission_default_role_grants', 'admin_perm_default_role_grants_unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('admin_permission_default_role_grants'));
    }
};
