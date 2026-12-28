<?php

declare(strict_types=1);

/**
 * Database evidence for scripts/upgrade-path.sh: what a site's database held before an upgrade,
 * and whether all of it is still there afterwards. Works on SQLite and on MySQL or MariaDB.
 *
 * Usage:
 *   database.php snapshot <dsn> <snapshot.json> [<allowed-changes.json> [<stored-pages.json>]]
 *   database.php compare <before.json> <after.json> <allowed-changes.json>
 *   database.php stored-again <before.json> <after.json> <allowed-changes.json>
 *   database.php pick-column <snapshot.json> <allowed-changes.json>
 *   database.php page-paths <dsn>
 *   database.php ready <dsn>
 *
 * <dsn> is a PDO data source name, for example sqlite:/path/database.sqlite or
 * mysql:host=127.0.0.1;port=3306;dbname=capell. A server's user and password are read from the
 * UPGRADE_PATH_DB_USER and UPGRADE_PATH_DB_PASSWORD environment variables.
 *
 * A snapshot records, for every table, its row count and for every column how many rows hold a
 * value. `compare` fails when a table or column has gone, or when a table has fewer rows or a
 * column fewer values than before, unless allowed-changes.json names it with a reason.
 * A table under "removed_rows" names the rows an upgrade removes on purpose, each by the values of
 * its key columns (for settings, group and name) with a reason. Given that file, `snapshot` records
 * those tables' row keys and which columns each row filled, and `compare` fails on any other row
 * that went, naming it. A removed row excuses only the values it held.
 * A table under "stored_page_links" links stored pages to the models they show. Given the list
 * stored-pages.php writes, `snapshot` records which pages had a stored copy. An upgrade may clear a
 * stored page, but only whole: `compare` fails when a copy stays without all of its links, because an
 * edit would never refresh it, and when links stay without their copy. Links of a page that had no
 * stored copy may go, because there is no copy for them to keep up to date. `stored-again` runs once
 * the upgrade is finished, and fails when a page stored before is not stored and linked again.
 * `pick-column` names a populated column that a migration can drop, for the seeded
 * destructive-migration fault. `page-paths` lists the addresses the site's pages are published
 * at, so pages no menu links to are checked too. `ready` exits 0 once the server accepts a
 * connection.
 */
function connect(string $dsn): PDO
{
    if (str_starts_with($dsn, 'sqlite:') && ! is_file(substr($dsn, 7))) {
        throw new RuntimeException(sprintf('No SQLite database at %s.', substr($dsn, 7)));
    }

    $user = getenv('UPGRADE_PATH_DB_USER');
    $password = getenv('UPGRADE_PATH_DB_PASSWORD');

    return new PDO($dsn, $user === false ? null : $user, $password === false ? null : $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function isSqlite(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

/**
 * @param  array<string, list<string>>  $keyed  key columns of the tables whose row keys are recorded
 * @param  array<string, list<string>>  $storedPages  addresses of the pages with a stored copy, by the table that links them
 * @return array<string, array{rows: int, columns: array<string, array{values: int, droppable: bool}>, keys?: array<string, list<string>>, stored_pages?: list<string>}>
 */
function snapshot(PDO $pdo, array $keyed = [], array $storedPages = []): array
{
    $snapshot = [];

    foreach (tableNames($pdo) as $table) {
        $quotedTable = quoteIdentifier($pdo, $table);
        $columns = [];

        foreach (columnsOf($pdo, $table) as $name => $droppable) {
            $columns[$name] = [
                'values' => (int) $pdo->query(sprintf('SELECT COUNT(%s) FROM %s', quoteIdentifier($pdo, $name), $quotedTable))->fetchColumn(),
                'droppable' => $droppable,
            ];
        }

        $snapshot[$table] = [
            'rows' => (int) $pdo->query(sprintf('SELECT COUNT(*) FROM %s', $quotedTable))->fetchColumn(),
            'columns' => $columns,
        ];

        $keyColumns = $keyed[$table] ?? [];
        if ($keyColumns !== [] && array_diff($keyColumns, array_keys($columns)) === []) {
            $snapshot[$table]['keys'] = rowKeys($pdo, $quotedTable, $keyColumns);
        }

        if (array_key_exists($table, $storedPages)) {
            $snapshot[$table]['stored_pages'] = $storedPages[$table];
        }
    }

    return $snapshot;
}

/**
 * Each row's key and the columns that hold a value in that row, so a declared row removal can be
 * told apart from any other row loss in the same table, and the values it took are known per column.
 * A key is the JSON list of its key column values, so no value can make two keys collide.
 *
 * @param  list<string>  $keyColumns
 * @return array<string, list<string>>
 */
function rowKeys(PDO $pdo, string $quotedTable, array $keyColumns): array
{
    $keys = [];

    foreach ($pdo->query(sprintf('SELECT * FROM %s', $quotedTable))->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = rowKey(array_map(static fn (string $column): mixed => $row[$column], $keyColumns));
        $keys[$key] = array_keys(array_filter($row, static fn (mixed $value): bool => $value !== null));
    }

    ksort($keys);

    return $keys;
}

/**
 * @param  list<mixed>  $values
 */
function rowKey(array $values): string
{
    return json_encode(array_map(strval(...), $values), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * The declared rows of a removal, by row key, each with its reason.
 *
 * @param  array<mixed>  $rows
 * @return array<string, string>
 */
function declaredRows(array $rows): array
{
    $declared = [];

    foreach ($rows as $row) {
        if (is_array($row) && is_array($row['key'] ?? null) && is_string($row['reason'] ?? null)) {
            $declared[rowKey(array_values($row['key']))] = $row['reason'];
        }
    }

    return $declared;
}

/**
 * A row key as people read it: its values separated by slashes.
 */
function describeRowKey(string $key): string
{
    return implode(' / ', (array) json_decode($key, true, flags: JSON_THROW_ON_ERROR));
}

/**
 * @return list<string>
 */
function tableNames(PDO $pdo): array
{
    $sql = isSqlite($pdo)
        ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        : "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name";

    return array_map(strval(...), $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Each column of a table, and whether a migration can drop it: not a key, not indexed and not
 * part of a foreign key.
 *
 * @return array<string, bool>
 */
function columnsOf(PDO $pdo, string $table): array
{
    $columns = [];

    if (isSqlite($pdo)) {
        $quotedTable = quoteIdentifier($pdo, $table);
        $constrained = constrainedSqliteColumns($pdo, $quotedTable);

        foreach ($pdo->query(sprintf('PRAGMA table_info(%s)', $quotedTable))->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $columns[(string) $column['name']] = (int) $column['pk'] === 0 && ! in_array($column['name'], $constrained, true);
        }

        return $columns;
    }

    $statement = $pdo->prepare(
        'SELECT c.column_name AS name, EXISTS (
            SELECT 1 FROM information_schema.statistics s
            WHERE s.table_schema = c.table_schema AND s.table_name = c.table_name AND s.column_name = c.column_name
        ) AS constrained
        FROM information_schema.columns c
        WHERE c.table_schema = DATABASE() AND c.table_name = ?
        ORDER BY c.ordinal_position',
    );
    $statement->execute([$table]);

    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $column) {
        // Every MySQL key, primary and foreign included, is backed by an index.
        $columns[(string) $column['name']] = (int) $column['constrained'] === 0;
    }

    return $columns;
}

/**
 * Columns SQLite refuses to drop: those in an index or a foreign key.
 *
 * @return list<string>
 */
function constrainedSqliteColumns(PDO $pdo, string $quotedTable): array
{
    $columns = [];

    foreach ($pdo->query(sprintf('PRAGMA index_list(%s)', $quotedTable))->fetchAll(PDO::FETCH_ASSOC) as $index) {
        foreach ($pdo->query(sprintf('PRAGMA index_info(%s)', quoteIdentifier($pdo, (string) $index['name'])))->fetchAll(PDO::FETCH_ASSOC) as $indexed) {
            $columns[] = (string) $indexed['name'];
        }
    }

    foreach ($pdo->query(sprintf('PRAGMA foreign_key_list(%s)', $quotedTable))->fetchAll(PDO::FETCH_ASSOC) as $foreignKey) {
        $columns[] = (string) $foreignKey['from'];
    }

    return array_values(array_unique($columns));
}

function quoteIdentifier(PDO $pdo, string $identifier): string
{
    return isSqlite($pdo)
        ? '"' . str_replace('"', '""', $identifier) . '"'
        : '`' . str_replace('`', '``', $identifier) . '`';
}

/**
 * @param  array<string, array{rows: int, columns: array<string, array{values: int, droppable: bool}>}>  $before
 * @param  array<string, array{rows: int, columns: array<string, array{values: int, droppable: bool}>}>  $after
 * @param  array{tables: array<string, string>, columns: array<string, string>, renamed_tables: array<string, string>, removed_rows: array<string, mixed>, stored_page_links: array<string, list<string>>}  $allowed
 * @return list<string>
 */
function losses(array $before, array $after, array $allowed): array
{
    $losses = [];

    foreach ($before as $table => $tableBefore) {
        if (array_key_exists($table, $allowed['tables'])) {
            continue;
        }

        // A declared rename keeps the table's data under its new name, so its rows and values are checked there.
        $target = $table;
        if (! array_key_exists($table, $after) && array_key_exists($table, $allowed['renamed_tables'])) {
            $target = $allowed['renamed_tables'][$table];
        }

        if (! array_key_exists($target, $after)) {
            $losses[] = $target === $table
                ? sprintf('table %s has gone (%d rows before the upgrade)', $table, $tableBefore['rows'])
                : sprintf('table %s was declared renamed to %s, which does not exist (%d rows before the upgrade)', $table, $target, $tableBefore['rows']);

            continue;
        }

        // Rows removed on purpose are named in the allowed changes. Every other row that went is a
        // loss, and the counts below are checked against what is left once the named rows go.
        // A removed row only excuses the values it held: a column it left empty gets no allowance.
        $removedOnPurpose = 0;
        $valuesRemovedOnPurpose = [];
        if (array_key_exists($table, $allowed['removed_rows'])) {
            if (! isset($tableBefore['keys'], $after[$target]['keys'])) {
                $losses[] = sprintf('table %s declares removed rows, but a snapshot holds no row keys for it', $table);
            } else {
                $declared = $allowed['removed_rows'][$table]['rows'];

                foreach (array_diff_key($tableBefore['keys'], $after[$target]['keys']) as $key => $filledColumns) {
                    if (! array_key_exists($key, $declared)) {
                        $losses[] = sprintf('row %s of table %s has gone', describeRowKey($key), $target);

                        continue;
                    }

                    $removedOnPurpose++;
                    foreach ($filledColumns as $column) {
                        $valuesRemovedOnPurpose[$column] = ($valuesRemovedOnPurpose[$column] ?? 0) + 1;
                    }
                }
            }
        }

        if (array_key_exists($table, $allowed['stored_page_links']) && $tableBefore['rows'] > 0) {
            $links = storedPageLinkLosses($tableBefore, $after[$target], $target, $allowed['stored_page_links'][$table]);
            $losses = [...$losses, ...$links['losses']];
            $removedOnPurpose += count($links['excused']);
            foreach (array_merge(...array_values($links['excused'])) as $column) {
                $valuesRemovedOnPurpose[$column] = ($valuesRemovedOnPurpose[$column] ?? 0) + 1;
            }
        }

        $rowsExpected = $tableBefore['rows'] - $removedOnPurpose;
        if ($after[$target]['rows'] < $rowsExpected) {
            $losses[] = sprintf('table %s lost rows: %d before, %d after', $target, $tableBefore['rows'], $after[$target]['rows']);
        }

        foreach ($tableBefore['columns'] as $column => $columnBefore) {
            if (array_key_exists($table . '.' . $column, $allowed['columns'])) {
                continue;
            }

            if (! array_key_exists($column, $after[$target]['columns'])) {
                $losses[] = sprintf('column %s.%s has gone (%d values before the upgrade)', $target, $column, $columnBefore['values']);

                continue;
            }

            $valuesAfter = $after[$target]['columns'][$column]['values'];

            if ($valuesAfter < $columnBefore['values'] - ($valuesRemovedOnPurpose[$column] ?? 0)) {
                $losses[] = sprintf('column %s.%s lost values: %d before, %d after', $target, $column, $columnBefore['values'], $valuesAfter);
            }
        }
    }

    return $losses;
}

/**
 * What went from a table that links stored pages to the models they show, and the links that may
 * go because their page had no stored copy, each with the columns it filled.
 *
 * @param  array<string, mixed>  $before
 * @param  array<string, mixed>  $after
 * @param  list<string>  $keyColumns  the page's address column first
 * @return array{losses: list<string>, excused: array<string, list<string>>}
 */
function storedPageLinkLosses(array $before, array $after, string $table, array $keyColumns): array
{
    if (! isset($before['keys'], $after['keys'], $before['stored_pages'], $after['stored_pages'])) {
        return ['losses' => [sprintf('table %s links stored pages, but a snapshot does not say which pages are stored', $table)], 'excused' => []];
    }

    // No stored page at all means the copies were looked for in the wrong place, not that every link may go.
    if ($before['stored_pages'] === []) {
        return ['losses' => [sprintf('table %s links pages, but none of them was found stored before the upgrade', $table)], 'excused' => []];
    }

    $losses = [];
    $excused = [];

    // A page cleared whole is made again; `stored-again` checks that it was.
    $cleared = array_diff($before['stored_pages'], $after['stored_pages']);
    $linked = linkedPages($after['keys']);

    foreach (array_intersect($cleared, $linked) as $page) {
        $losses[] = sprintf('page %s was stored before the upgrade and is not stored now', $page);
    }

    foreach (array_diff_key($before['keys'], $after['keys']) as $key => $filledColumns) {
        $page = json_decode((string) $key, true, flags: JSON_THROW_ON_ERROR)[0];

        if (in_array($page, $before['stored_pages'], true) && (! in_array($page, $cleared, true) || in_array($page, $linked, true))) {
            $losses[] = sprintf('stored page %s lost its link in table %s (%s: %s)', $page, $table, implode(' / ', $keyColumns), describeRowKey($key));

            continue;
        }

        $excused[$key] = $filledColumns;
    }

    return ['losses' => $losses, 'excused' => $excused];
}

/**
 * The addresses that have at least one link.
 *
 * @param  array<string, list<string>>  $keys
 * @return list<string>
 */
function linkedPages(array $keys): array
{
    return array_values(array_unique(array_map(
        static fn (string $key): string => (string) json_decode($key, true, flags: JSON_THROW_ON_ERROR)[0],
        array_keys($keys),
    )));
}

/**
 * The pages stored before the upgrade that are not stored, or have no link, once it is finished.
 *
 * @param  array<string, array<string, mixed>>  $before
 * @param  array<string, array<string, mixed>>  $after
 * @param  array<string, list<string>>  $storedPageLinks
 * @return list<string>
 */
function pagesNotStoredAgain(array $before, array $after, array $storedPageLinks): array
{
    $missing = [];

    foreach (array_keys($storedPageLinks) as $table) {
        $pages = $before[$table]['stored_pages'] ?? [];

        if ($pages === []) {
            $missing[] = sprintf('table %s links pages, but none of them was found stored before the upgrade', $table);

            continue;
        }

        $complete = array_intersect($after[$table]['stored_pages'] ?? [], linkedPages($after[$table]['keys'] ?? []));

        foreach (array_diff($pages, $complete) as $page) {
            $missing[] = sprintf('page %s was stored before the upgrade and was not stored again after it', $page);
        }
    }

    return $missing;
}

/**
 * @param  array<string, array{rows: int, columns: array<string, array{values: int, droppable: bool}>}>  $snapshot
 * @param  array{tables: array<string, string>, columns: array<string, string>}  $allowed
 * @return array{string, string}|null
 */
function pickColumn(array $snapshot, array $allowed): ?array
{
    $candidates = [];

    foreach ($snapshot as $table => $details) {
        if (array_key_exists($table, $allowed['tables'])) {
            continue;
        }

        foreach ($details['columns'] as $column => $columnDetails) {
            $guarded = array_key_exists($table . '.' . $column, $allowed['columns']);

            if ($columnDetails['droppable'] && $columnDetails['values'] > 0 && ! $guarded) {
                $candidates[] = [$table, $column];
            }
        }
    }

    // Page content first, so the seeded fault removes something an editor wrote.
    $rank = static fn (array $candidate): array => [$candidate[0] !== 'pages', ! str_contains($candidate[0], 'page'), $candidate];
    usort($candidates, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));

    return $candidates[0] ?? null;
}

/**
 * @return array<string, mixed>
 */
function readJson(string $path): array
{
    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new RuntimeException(sprintf('Cannot read %s.', $path));
    }

    $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException(sprintf('%s does not hold a JSON object.', $path));
    }

    return $decoded;
}

/**
 * @return array{tables: array<string, string>, columns: array<string, string>, renamed_tables: array<string, string>, removed_rows: array<string, array{key: list<string>, rows: array<string, string>}>, stored_page_links: array<string, list<string>>}
 */
function readAllowedChanges(string $path): array
{
    $allowed = readJson($path);
    $renamed = [];
    foreach (is_array($allowed['renamed_tables'] ?? null) ? $allowed['renamed_tables'] : [] as $from => $rename) {
        if (is_string($from) && is_array($rename) && is_string($rename['to'] ?? null)) {
            $renamed[$from] = $rename['to'];
        }
    }

    $removedRows = [];
    foreach (is_array($allowed['removed_rows'] ?? null) ? $allowed['removed_rows'] : [] as $table => $removal) {
        if (is_string($table) && is_array($removal) && is_array($removal['key'] ?? null) && is_array($removal['rows'] ?? null)) {
            $removedRows[$table] = [
                'key' => array_values(array_map(strval(...), $removal['key'])),
                'rows' => declaredRows($removal['rows']),
            ];
        }
    }

    $storedPageLinks = [];
    foreach (is_array($allowed['stored_page_links'] ?? null) ? $allowed['stored_page_links'] : [] as $table => $links) {
        if (is_string($table) && is_array($links) && is_array($links['key'] ?? null) && is_string($links['reason'] ?? null)) {
            $storedPageLinks[$table] = array_values(array_map(strval(...), $links['key']));
        }
    }

    return [
        'tables' => is_array($allowed['tables'] ?? null) ? $allowed['tables'] : [],
        'columns' => is_array($allowed['columns'] ?? null) ? $allowed['columns'] : [],
        'renamed_tables' => $renamed,
        'removed_rows' => $removedRows,
        'stored_page_links' => $storedPageLinks,
    ];
}

/**
 * @param  list<string>  $arguments
 */
function main(array $arguments): int
{
    $command = $arguments[1] ?? '';

    if ($command === 'snapshot' && in_array(count($arguments), [4, 5, 6], true)) {
        $keyed = [];
        $storedPages = [];
        if (isset($arguments[4])) {
            $allowed = readAllowedChanges($arguments[4]);
            $keyed = array_map(static fn (array $removal): array => $removal['key'], $allowed['removed_rows']) + $allowed['stored_page_links'];
            $storedPages = isset($arguments[5]) ? array_fill_keys(array_keys($allowed['stored_page_links']), readJson($arguments[5])) : [];
        }

        $snapshot = snapshot(connect($arguments[2]), $keyed, $storedPages);
        file_put_contents($arguments[3], json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
        printf("%d tables, %d rows\n", count($snapshot), array_sum(array_column($snapshot, 'rows')));

        return 0;
    }

    if ($command === 'compare' && count($arguments) === 5) {
        $losses = losses(readJson($arguments[2]), readJson($arguments[3]), readAllowedChanges($arguments[4]));

        foreach ($losses as $loss) {
            printf("LOST: %s\n", $loss);
        }

        if ($losses !== []) {
            printf("%d loss(es). An intended removal is declared, with its reason, in %s.\n", count($losses), $arguments[4]);

            return 1;
        }

        echo "Every table, column, row and value from before the upgrade is still present.\n";

        return 0;
    }

    if ($command === 'stored-again' && count($arguments) === 5) {
        $missing = pagesNotStoredAgain(readJson($arguments[2]), readJson($arguments[3]), readAllowedChanges($arguments[4])['stored_page_links']);

        foreach ($missing as $page) {
            printf("LOST: %s\n", $page);
        }

        if ($missing !== []) {
            return 1;
        }

        echo "Every page that was stored before the upgrade is stored again.\n";

        return 0;
    }

    if ($command === 'pick-column' && count($arguments) === 4) {
        $picked = pickColumn(readJson($arguments[2]), readAllowedChanges($arguments[3]));

        if ($picked === null) {
            fwrite(STDERR, "The snapshot has no populated column that a migration could drop.\n");

            return 1;
        }

        echo $picked[0] . ' ' . $picked[1] . PHP_EOL;

        return 0;
    }

    if ($command === 'page-paths' && count($arguments) === 3) {
        $paths = connect($arguments[2])
            ->query("SELECT DISTINCT url FROM page_urls WHERE url LIKE '/%' AND deleted_at IS NULL ORDER BY url")
            ->fetchAll(PDO::FETCH_COLUMN);
        echo implode(PHP_EOL, $paths), PHP_EOL;

        return 0;
    }

    if ($command === 'ready' && count($arguments) === 3) {
        try {
            connect($arguments[2])->query('SELECT 1');
        } catch (PDOException) {
            return 1;
        }

        return 0;
    }

    fwrite(STDERR, "Usage: database.php snapshot|compare|stored-again|pick-column|page-paths|ready ... (see the file header)\n");

    return 2;
}

exit(main($argv));
