<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'last_signed_in_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            // When the person last signed in, shown on the Users list. Empty until their next sign-in.
            $table->timestamp('last_signed_in_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'last_signed_in_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('last_signed_in_at');
        });
    }
};
