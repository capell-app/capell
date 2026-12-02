<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'first_signed_in_at')) {
            Schema::table('users', function (Blueprint $table): void {
                // When the person first signed in. The Cloud bootstrap replaces the generated admin
                // password only while this is empty, so it never overwrites a password someone uses.
                $table->timestamp('first_signed_in_at')->nullable();
            });

            // Nobody recorded sign-ins before this column, so an existing user's history is unknown.
            // Treat every existing user as having signed in: the bootstrap then leaves them alone.
            $signedInAt = Schema::hasColumn('users', 'created_at')
                ? DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')
                : now();

            DB::table('users')->whereNull('first_signed_in_at')->update(['first_signed_in_at' => $signedInAt]);
        }

        if (! Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', function (Blueprint $table): void {
                // Set when the person signs in with a temporary password and must choose their own.
                // The Password Policy package uses the same column when it is installed.
                $table->boolean('must_change_password')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'first_signed_in_at')) {
            return;
        }

        // must_change_password stays: the Password Policy package shares it and drops it itself.
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('first_signed_in_at');
        });
    }
};
