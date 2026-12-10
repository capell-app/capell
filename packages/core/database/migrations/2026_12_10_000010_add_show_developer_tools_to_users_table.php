<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'show_developer_tools')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            // "Show developer tools": a switch on the person's account that only the super admin can change.
            $table->boolean('show_developer_tools')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'show_developer_tools')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('show_developer_tools');
        });
    }
};
