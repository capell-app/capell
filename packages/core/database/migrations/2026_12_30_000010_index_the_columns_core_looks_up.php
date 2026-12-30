<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lists, clean-ups and links look rows up by these columns, or show the first rows in their order. Without an index the
 * database reads the whole table for each of them. A table that already has an index beginning with the same columns
 * keeps the one it has: MySQL and MariaDB make one for every foreign key, PostgreSQL and SQLite do not.
 */
return new class extends Migration
{
    /** PostgreSQL holds up every write to a table until the transaction ends, so each index is a step of its own. */
    public $withinTransaction = false;

    public function up(): void
    {
        foreach ($this->indexes() as [$table, $columns]) {
            if (! Schema::hasColumns($table, $columns) || $this->isIndexed($table, $columns)) {
                continue;
            }

            // capell-security-scan: dynamic-table adds indexes to the tables listed in indexes()
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $this->name($table, $columns)));
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as [$table, $columns]) {
            $name = $this->name($table, $columns);

            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                // capell-security-scan: dynamic-table drops the indexes this migration added
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }

    /** @return list<array{string, list<string>}> table, columns */
    private function indexes(): array
    {
        return [
            [TableName::resolve('activity_buckets'), ['bucket_started_at']],
            [TableName::resolve('activity_source_days'), ['source_key']],
            [TableName::resolve('block_templates'), ['name']],
            [TableName::resolve('blueprint_property_sets'), ['property_set_id']],
            [TableName::resolve('blueprints'), ['key']],
            [TableName::resolve('blueprints'), ['group']],
            [TableName::resolve('blueprints'), ['name']],
            [TableName::resolve('capell_admin_notification_role_defaults'), ['group_key']],
            [TableName::resolve('capell_role_assignments'), ['site_id']],
            [TableName::resolve('capell_security_remediation_approvals'), ['superseded_at', 'revoked_at']],
            [TableName::resolve('capell_security_remediation_runs'), ['outcome']],
            [TableName::resolve('capell_security_remediation_runs'), ['finding_id']],
            [TableName::resolve('capell_security_remediation_runs'), ['started_at']],
            [TableName::resolve('capell_slow_page_days'), ['reported_at']],
            [TableName::resolve('content_graph_edges'), ['language_id']],
            [TableName::resolve('deletion_batch_records'), ['deletion_batch_id']],
            [TableName::resolve('editor_scratch_drafts'), ['expires_at']],
            [TableName::resolve('editor_scratch_drafts'), ['site_id']],
            [TableName::resolve('languages'), ['fallback_language_id']],
            [TableName::resolve('languages'), ['locale']],
            [TableName::resolve('languages'), ['name']],
            [TableName::resolve('layout_content_snapshots'), ['theme_id']],
            [TableName::resolve('layout_content_snapshots'), ['site_id']],
            [TableName::resolve('layouts'), ['group']],
            [TableName::resolve('layouts'), ['name']],
            [TableName::resolve('layouts'), ['site_id']],
            [TableName::resolve('layouts'), ['theme_id']],
            [TableName::external('media'), ['disk', 'file_name']],
            [TableName::external('media'), ['size']],
            [TableName::external('media'), ['collection_name']],
            [TableName::external('media'), ['mime_type']],
            [TableName::resolve('metric_collection_runs'), ['owner_package', 'collector_key', 'day']],
            [TableName::resolve('metric_daily_rollups'), ['owner_package', 'collector_key', 'day']],
            [TableName::resolve('metric_daily_rollups'), ['site_id']],
            [TableName::resolve('metric_events'), ['site_id']],
            [TableName::resolve('page_drafts'), ['site_id']],
            [TableName::resolve('page_property_values'), ['translation_id']],
            [TableName::resolve('page_property_values'), ['property_definition_id']],
            [TableName::resolve('page_property_values'), ['term_id']],
            [TableName::resolve('page_property_values'), ['referenced_page_id']],
            [TableName::resolve('page_role_restrictions'), ['role_id']],
            [TableName::resolve('page_term'), ['term_id']],
            [TableName::resolve('page_urls'), ['language_id']],
            [TableName::resolve('page_urls'), ['created_at']],
            [TableName::resolve('pages'), ['name']],
            [TableName::resolve('pages'), ['updated_at']],
            [TableName::resolve('pages'), ['created_at']],
            [TableName::resolve('pages'), ['blueprint_id']],
            [TableName::resolve('pages'), ['layout_id']],
            [TableName::resolve('public_read_owed_withdrawals'), ['step', 'created_at']],
            [TableName::resolve('site_domains'), ['language_id']],
            [TableName::resolve('sites'), ['blueprint_id']],
            [TableName::resolve('sites'), ['name']],
            [TableName::resolve('sites'), ['theme_id']],
            [TableName::resolve('sites'), ['language_id']],
            [TableName::resolve('taxonomies'), ['property_set_id']],
            [TableName::resolve('term_property_values'), ['referenced_term_id']],
            [TableName::resolve('term_property_values'), ['referenced_page_id']],
            [TableName::resolve('terms'), ['parent_id']],
            [TableName::resolve('themes'), ['blueprint_id']],
            [TableName::resolve('themes'), ['name']],
            [TableName::external('users'), ['preferred_admin_language_id']],
        ];
    }

    /** @param list<string> $columns */
    private function name(string $table, array $columns): string
    {
        // Both columns would make the name too long to keep on a table with its usual name.
        $named = $columns === ['superseded_at', 'revoked_at'] ? ['superseded_at'] : $columns;
        $name = strtolower(Schema::getConnection()->getTablePrefix() . $table . '_' . implode('_', $named) . '_lookup');

        return strlen($name) <= TableName::MAX_IDENTIFIER_LENGTH ? $name : substr($name, 0, 54) . '_' . substr(hash('sha256', $name), 0, 8);
    }

    /** @param list<string> $columns */
    private function isIndexed(string $table, array $columns): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (array_slice($index['columns'], 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }
};
