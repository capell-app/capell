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
        $table = TableName::resolve('capell_admin_notification_role_defaults');

        if (Schema::hasTable($table)) {
            return;
        }

        // The table starts empty, so an update changes nobody's messages.
        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->id();
            // The id of a role, or the name of a role template where Capell keeps no role records.
            $blueprint->string('role_key', 64);
            $blueprint->string('group_key', 191);
            $blueprint->json('channels');
            $blueprint->boolean('people_may_change')->default(true);
            $blueprint->timestamps();

            $blueprint->unique(['role_key', 'group_key'], TableName::namedIndex('capell_admin_notification_role_defaults', 'capell_admin_notification_role_defaults_unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('capell_admin_notification_role_defaults'));
    }
};
