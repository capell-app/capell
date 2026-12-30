<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The dashboard and the activity list show the newest changes first. Without this index the database reads and sorts
     * everything anybody ever changed to find them.
     */
    public function up(): void
    {
        $schema = $this->schema();

        if (! $schema->hasTable($this->table()) || $schema->hasIndex($this->table(), ['created_at'])) {
            return;
        }

        $schema->table($this->table(), function (Blueprint $table): void {
            $table->index('created_at', $this->table() . '_created_at_index');
        });
    }

    public function down(): void
    {
        $schema = $this->schema();

        if (! $schema->hasTable($this->table()) || ! $schema->hasIndex($this->table(), $this->table() . '_created_at_index')) {
            return;
        }

        $schema->table($this->table(), function (Blueprint $table): void {
            $table->dropIndex($this->table() . '_created_at_index');
        });
    }

    /** The activity log may be kept in a database of its own. */
    private function schema(): Builder
    {
        $connection = Config::get('activitylog.database_connection');

        return Schema::connection(is_string($connection) && $connection !== '' ? $connection : null);
    }

    private function table(): string
    {
        $table = Config::get('activitylog.table_name');

        return is_string($table) && $table !== '' ? $table : 'activity_log';
    }
};
