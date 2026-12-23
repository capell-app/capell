<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL pads a CHAR column with blanks and hands the blanks back. An attachment key read "12" plus 34 spaces and
 * never matched its record, a metric without a currency read as three spaces and was refused, and a payload hash of
 * fewer than 64 characters never matched itself. These columns can hold values shorter than their length, so store them
 * as VARCHAR, which drops the padding. Other databases do not return the padding and are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (TableName::existsAndIsOwned('asset_attachments', '2026_05_10_190832_15_create_asset_attachments_table')) {
            $table = TableName::resolve('asset_attachments');

            if ($this->isPadded($table, 'related_id')) {
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->string('related_id', 36)->change());
            }

            if ($this->isPadded($table, 'asset_id')) {
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->string('asset_id', 36)->change());
            }
        }

        if (TableName::existsAndIsOwned('metric_daily_rollups', '2026_07_22_000002_create_metric_daily_rollups_table')) {
            $table = TableName::resolve('metric_daily_rollups');

            if ($this->isPadded($table, 'currency')) {
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->string('currency', 3)->default('')->change());
            }
        }

        if (TableName::existsAndIsOwned('capell_idempotency_keys', '2026_11_15_000010_create_capell_idempotency_keys_table')) {
            $table = TableName::resolve('capell_idempotency_keys');

            if ($this->isPadded($table, 'payload_hash')) {
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->string('payload_hash', 64)->change());
            }
        }
    }

    public function down(): void
    {
        // Deliberately not reversed: padded values are the fault this repairs.
    }

    private function isPadded(string $table, string $column): bool
    {
        // PostgreSQL's own name for a padded CHAR; no other database reports it.
        return Schema::getColumnType($table, $column) === 'bpchar';
    }
};
