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
        $table = TableName::resolve('capell_admin_notification_subscriptions');

        if (! Schema::hasColumn($table, 'channels')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                // Empty for every choice made before there were channels: a yes then means what the group sends by default.
                $blueprint->json('channels')->nullable();
            });
        }
    }

    /** People's own choices are in this column, so going back a version leaves it. */
    public function down(): void {}
};
