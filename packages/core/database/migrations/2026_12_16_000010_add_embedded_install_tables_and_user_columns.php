<?php

declare(strict_types=1);

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An embedded install leaves out the migrations that tie Capell tables to the host's roles, add a foreign key
 * to the host's users table or rewrite its rows (InstallMode::HOST_TABLE_MIGRATIONS). This creates the same
 * table and columns for it, with no foreign key to a host table and no change to existing users rows.
 * A standalone install already has them from those migrations, so it changes nothing there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! InstallMode::isEmbedded()) {
            return;
        }

        $restrictions = TableName::resolve('page_role_restrictions');
        if (! Schema::hasTable($restrictions)) {
            // Page-type role restrictions are a standalone feature: the table stays empty in an embedded install.
            Schema::create($restrictions, function (Blueprint $table): void {
                $table->id();
                $table->morphs('restrictable', TableName::index('page_role_restrictions', ['restrictable_type', 'restrictable_id'], 'index'));
                $table->unsignedBigInteger('role_id')->index(TableName::index('page_role_restrictions', 'role_id', 'index'));
                $table->timestamps();

                $table->unique(['restrictable_type', 'restrictable_id', 'role_id'], TableName::namedIndex('page_role_restrictions', 'restrictable_role'));
            });
        }

        if (! Schema::hasTable('users')) {
            return;
        }

        $columns = [
            'preferred_admin_language_id' => static fn (Blueprint $table) => $table->unsignedBigInteger('preferred_admin_language_id')->nullable(),
            // Left empty for existing users: TemporaryAdminPassword never replaces a password in an embedded install.
            'first_signed_in_at' => static fn (Blueprint $table) => $table->timestamp('first_signed_in_at')->nullable(),
            'must_change_password' => static fn (Blueprint $table) => $table->boolean('must_change_password')->default(false),
        ];

        foreach ($columns as $column => $define) {
            if (! Schema::hasColumn('users', $column)) {
                Schema::table('users', static function (Blueprint $table) use ($define): void {
                    $define($table);
                });
            }
        }
    }

    public function down(): void
    {
        if (! InstallMode::isEmbedded()) {
            return;
        }

        Schema::dropIfExists(TableName::resolve('page_role_restrictions'));

        foreach (['preferred_admin_language_id', 'first_signed_in_at', 'must_change_password'] as $column) {
            if (Schema::hasTable('users') && Schema::hasColumn('users', $column)) {
                Schema::table('users', static function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
