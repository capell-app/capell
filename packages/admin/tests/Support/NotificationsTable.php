<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The table Laravel's notifications:table migration creates. Without it nobody has a bell. */
final class NotificationsTable
{
    public static function create(): void
    {
        Schema::create('notifications', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }
}
