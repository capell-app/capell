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
        $table = TableName::resolve('capell_admin_notification_channels');

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('channel', 64)->unique(TableName::namedIndex('capell_admin_notification_channels', 'capell_admin_notification_channels_channel_unique'));
            // Encrypted by the application, so a copy of the database gives nobody the connection.
            $blueprint->text('connection')->nullable();
            $blueprint->string('connection_label')->nullable();
            $blueprint->dateTime('last_failed_at')->nullable();
            $blueprint->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('capell_admin_notification_channels'));
    }
};
