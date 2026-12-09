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
        $table = TableName::resolve('capell_admin_user_preferences');

        if (Schema::hasTable($table)) {
            return;
        }

        // Small per-person admin interface choices (such as list or grid view),
        // kept apart from the host application's users table.
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->string('user_id');
            $table->string('key', 120);
            $table->json('value')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('capell_admin_user_preferences'));
    }
};
