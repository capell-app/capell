<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Support\Install\InstalledPackageManifestDiscovery;
use Capell\Core\Support\TableName;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use ReflectionClass;

/**
 * Every text a link to a file could sit in: all text and JSON columns of all content Capell knows about.
 *
 * Nothing here names a column to read. A new column, or a new package, is read from the day it exists. What is left
 * out is named below, each with the reason it cannot hold a link somebody relies on.
 *
 * @internal
 */
final class StoredText
{
    /** Tables that record what happened, or repeat what another table says. */
    private const array TABLES_WITHOUT_LINKS = [
        // The files themselves.
        'media',
        // Event stores.
        'stored_events', 'snapshots', 'page_revisions', 'capell_inbound_webhook_events',
        // Logs.
        'activity_log', 'capell_upgrade_log', 'capell_upgrade_runs', 'capell_upgrade_run_events',
        'capell_public_render_contract_events',
        // Visitor counts.
        'activity_buckets', 'activity_visitors', 'activity_source_days', 'activity_subject_days',
        'metric_collection_runs', 'metric_daily_rollups', 'metric_events',
        // Copies made to look things up: the text itself is read where it is written.
        'content_graph_edges', 'redirect_health_snapshots', 'redirect_hit_days',
    ];

    /** Passwords, tokens, keys, signatures and fingerprints. */
    private const string COLUMNS_WITHOUT_LINKS = '/(?:^|_)(?:password|token|secret|credentials|encrypted|private_key|public_key|api_key|signature|hash|digest|uuid)$/';

    /** What each database calls its text and JSON columns. Fixed-length codes, numbers and dates hold no link. */
    private const string TEXT_TYPES = '/varchar|character varying|text|json/i';

    private const int ROWS_AT_A_TIME = 50;

    /**
     * Rows are read fifty at a time, bin included, without a transaction or a lock.
     *
     * @param  string|null  $table  the table being read, so a caller can name it when reading fails
     * @return iterable<string>
     */
    public static function each(?string &$table = null): iterable
    {
        foreach (self::rows($table) as [, $text]) {
            yield $text;
        }
    }

    /**
     * The same text with the key of the row it is in, or null for a table without one key of its own.
     *
     * @return iterable<array{int|string|null, string}>
     */
    public static function rows(?string &$table = null): iterable
    {
        foreach (self::tables() as [$connection, $table]) {
            yield from self::textIn($connection, $table);
        }
    }

    /** The model that keeps its rows in the table, if one is known. */
    public static function modelFor(string $table): ?Model
    {
        return array_find(self::models(), static fn (Model $model): bool => $model->getTable() === $table);
    }

    /** @return iterable<array{int|string|null, string}> */
    private static function textIn(Connection $connection, string $table): iterable
    {
        $schema = $connection->getSchemaBuilder();

        // A table that does not exist has no columns, so a package that is not set up yet adds nothing.
        $columns = array_column(array_filter(
            $schema->getColumns($table),
            static fn (array $column): bool => preg_match(self::TEXT_TYPES, $column['type_name']) === 1
                && preg_match(self::COLUMNS_WITHOUT_LINKS, $column['name']) !== 1,
        ), 'name');

        if ($columns === []) {
            return;
        }

        $primary = array_values(array_filter($schema->getIndexes($table), static fn (array $index): bool => $index['primary']))[0]['columns'] ?? [];
        $query = $connection->table($table)->select(array_values(array_unique([...$primary, ...$columns])));

        if (count($primary) === 1) {
            $rows = $query->lazyById(self::ROWS_AT_A_TIME, $primary[0]);
        } else {
            foreach ($primary === [] ? [$columns[0]] : $primary as $column) {
                $query->orderBy($column);
            }

            $rows = $query->lazy(self::ROWS_AT_A_TIME);
        }

        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $text = $row->{$column};

                if (is_string($text) && $text !== '') {
                    yield [count($primary) === 1 ? $row->{$primary[0]} : null, self::readable($text)];
                }
            }
        }
    }

    /** Some words are stored encrypted, such as private notes. */
    private static function readable(string $text): string
    {
        // Every value Laravel encrypts starts with {"iv":" in base 64.
        if (! str_starts_with($text, 'eyJpdiI6')) {
            return $text;
        }

        try {
            return Crypt::decryptString($text);
        } catch (DecryptException) {
            // Written with another key, or only looks encrypted.
            return $text;
        }
    }

    /** @return list<array{Connection, string}> */
    private static function tables(): array
    {
        $connection = DB::connection();
        $skipped = array_map(TableName::physical(...), self::TABLES_WITHOUT_LINKS);
        // A package that is switched off keeps its content, so its tables are read too.
        $named = CapellCore::getProtectedTables();

        foreach (resolve(InstalledPackageManifestDiscovery::class)->discover() as $manifest) {
            $named = [...$named, ...array_map(TableName::physical(...), array_filter((array) ($manifest->database['requiredTables'] ?? []), is_string(...)))];
        }

        $found = [];

        foreach (self::models() as $model) {
            $found[$model->getConnection()->getName() . '.' . $model->getTable()] = [$model->getConnection(), $model->getTable()];
        }

        // Content whose model nobody registered is still named in the package's manifest.
        foreach ($named as $table) {
            $found[$connection->getName() . '.' . $table] ??= [$connection, $table];
        }

        return array_values(array_filter($found, static fn (array $source): bool => ! in_array($source[1], $skipped, true)));
    }

    /**
     * Core's own models, and every model a package has made known.
     *
     * @return list<Model>
     */
    private static function models(): array
    {
        $page = new ReflectionClass(Page::class);
        $files = glob(dirname((string) $page->getFileName()) . '/*.php');
        $core = array_map(
            static fn (string $file): string => $page->getNamespaceName() . '\\' . basename($file, '.php'),
            $files === false ? [] : $files,
        );
        $models = [];

        foreach (array_unique([...$core, ...array_values(CapellCore::getModels()), ...array_values(Relation::morphMap())]) as $class) {
            if (is_a($class, Model::class, true) && new ReflectionClass($class)->isInstantiable()) {
                $models[] = new $class;
            }
        }

        return $models;
    }
}
