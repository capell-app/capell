# Database And Migrations

Packages own their database tables. Core tables should not grow package-specific columns unless the column is part of a stable extension contract.

## Declare Database Needs In The Manifest

Declare what the package ships in the `database` section of `capell.json`:

```json
"database": {
    "migrations": true,
    "settings": true,
    "requiredTables": ["example_items"]
}
```

- `migrations` is `true` when the package ships migrations in `database/migrations`.
- `settings` is `true` when the package ships settings migrations.
- `requiredTables` lists tables the package expects to exist before it runs.

Install previews and the package lifecycle read these flags to show what an install changes, so keep them in step with the files the package ships.

## Package Migrations

Place normal migrations in `database/migrations`.

Use Spatie Package Tools from the package provider:

```php
$package
    ->name(self::$name)
    ->hasMigrations([
        'create_example_items_table',
    ]);
```

For dynamic discovery, packages can scan migration filenames and pass them to Package Tools.

## Production Timestamp Defaults

With `explicit_defaults_for_timestamp=0` (the default before MariaDB 10.10), MariaDB gives the first required TIMESTAMP an implicit `ON UPDATE CURRENT_TIMESTAMP` and can reject later required TIMESTAMP columns because of zero defaults. For migrations dated 2026-09-29 onwards, use `dateTime()`, `nullable()`, `useCurrent()` or an explicit `default()`; the Foundation migration guard rejects unspecified required TIMESTAMP columns. Event and expiry values must remain unchanged when unrelated fields are updated.

The forward Core migration `2026_09_29_000001_remove_implicit_timestamp_updates` is self-contained so published copies remain independent of movable package code. It uses Laravel's schema grammar to inspect only columns in Core-created tables and the schema builder to remove automatic updates where MySQL or MariaDB actually added them. The grammar's unprocessed column metadata retains automatic updates that `getColumns()` omits. It preserves nullability, precision, supported insert defaults, comments, indexes and existing values. NULL, CURRENT_TIMESTAMP and literal timestamp defaults are supported; other expressions raise a clear error before altering the column, so they cannot become quoted literals. Other schema grammars and already-safe columns are unchanged, and rollback deliberately does not restore the unsafe behaviour. The optional `RepairsImplicitTimestampUpdates` dialect capability remains available to other callers. Applying the migration cannot reconstruct timestamps that were already rewritten; audit those rows separately against reliable event or expiry records.

The standard Integration regression always uses its own in-memory SQLite connection, independently of the suite's default driver and inherited service environment:

```bash
./capell pest packages/core/tests/Database/ImplicitTimestampRepairTest.php --configuration=phpunit.xml
```

The MariaDB legacy-semantics proof is declared separately in `phpunit.mariadb.xml` and the standard-suite discovery exceptions. Set `DB_HOST`, `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD` to a disposable MariaDB server, then explicitly name its Laravel connection:

```bash
CAPELL_MARIADB_CONNECTION=mariadb vendor/bin/pest --configuration=phpunit.mariadb.xml
```

The proof fails if the connection name is absent or the test session cannot set `explicit_defaults_for_timestamp=0`, the only precondition for the legacy behaviour it repairs; it never checks which server version it runs on, and no environment skip is used. It creates and removes only its own database. `DB_HOST` alone never selects this proof.

The same file declares the editor recovery lock proofs (`packages/admin/tests/MariaDB/EditorScratchDraftConcurrencyTest.php`). They hold row locks on separately committed connections, so they run against a disposable server's `capell_editor_race_test` database and throw, never skip, when pointed anywhere else:

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_USERNAME=root DB_PASSWORD=secret DB_DATABASE=capell_editor_race_test \
CAPELL_MARIADB_CONNECTION=mysql vendor/bin/pest --configuration=phpunit.mariadb.xml
```

The same file declares the package admission lock proofs (`packages/core/tests/MariaDB/PackageAdmissionConcurrencyTest.php`), run against the same `capell_editor_race_test` database. They prove that a disable, uninstall or quarantine waits for admitted work to commit, that admission waits for an in-flight disable and then refuses, and that rolled-back work releases the lock.

### Lock First, Then Read

From MariaDB 11.6.2 on, `innodb_snapshot_isolation` is on by default. A transaction that has read anything may no longer lock a row that somebody changed after that first read: the server answers "Record has changed since last read" (error 1020) and ends the transaction. MariaDB 10.11 and 11.4 leave the setting off and give the changed row back, so a fault of this kind does not show there. Take the lock as the first statement of the transaction, and work out who may do it, for example with `SiteAccess`, before the transaction starts. `packages/admin/tests/MariaDB/PageDraftFormConcurrencyTest.php` is the proof for the draft of a page.

## Keys Of Any Model On The mariadb Driver

Laravel's `mariadb` driver creates `uuid()` and `uuidMorphs()` columns as MariaDB's native UUID type. That type refuses a numeric key and cannot be compared with a numeric column (error 4078), while SQLite and the `mysql` driver create text and accept both. A column that holds the key of any model, numeric or UUID, must therefore be a string: use `string('owner_id', 36)` or `char('owner_id', 36)`, and keep `uuid()` for values that are always UUIDs.

Core migration `2026_11_22_000010_store_asset_attachment_keys_as_text` converts the `related_id` and `asset_id` columns of `asset_attachments` to `CHAR(36)` where they are native UUID columns, and leaves every other driver untouched. Its proof (`packages/core/tests/MariaDB/AssetAttachmentKeysTest.php`) is declared in `phpunit.mariadb.xml` and needs a disposable MariaDB server:

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_USERNAME=root DB_PASSWORD=secret \
CAPELL_MARIADB_CONNECTION=mariadb vendor/bin/pest --configuration=phpunit.mariadb.xml --testsuite=MariaDBAssetAttachmentKeys
```

On PostgreSQL a `CHAR` column hands back the blanks it is padded with, so a key shorter than the column never matches. Use `string('owner_id', 36)` there, and compare it with a numeric key through a cast: PostgreSQL has no comparison between text and a number. Core migration `2026_12_23_000010_store_short_text_without_padding_on_postgresql` changes the padded columns on PostgreSQL only; `packages/core/tests/Feature/Database/DatabaseFamilyQueriesTest.php` is its proof.

Hosted CI runs the whole of `phpunit.mariadb.xml` against MariaDB 11.8 in the merge queue, on `main` and nightly (`.github/workflows/mariadb-suite.yml`). When a migration adds a table, record it in both `main-default.json` and `main-mariadb-default.json` under `packages/core/tests/fixtures/table-naming/`; the ordinary suite fails while the two list different tables.

## Extension Lifecycle Ledger

Composer presence makes a package available. The `capell_extensions` row controls whether it can affect runtime.

Statuses:

- `installing`: install has started and runtime is inactive.
- `enabled`: runtime providers may load.
- `disabled`: installed but runtime providers must not load.
- `failed`: install failed; runtime remains inactive and error details live in `metadata.install_error`.

Package install actions should mark a package `installing` before running package install commands, `enabled` only after success, and `failed` when an install command throws or exits unsuccessfully.

### Package admission

A package's side-effect work (listeners, queued jobs, adapters) should run through `RunUnderPackageAdmissionAction::run($packageName, $work)` instead of checking `CapellCore::isPackageEnabled()`. That check reads this process's cached lifecycle, so a long-lived worker keeps acting after another process disables the package. Admission reads the `capell_extensions` row fresh with a shared lock and runs the work in the same transaction on the default connection. A disable, uninstall or quarantine updates that row, so it waits for admitted work to commit, and work admitted afterwards is refused. Missing rows, quarantined, failed, disabled and runtime-gate-blocked packages are refused, and the work does not run. The result reports `admitted`, a `reason` and the work's `value`. Writes through another connection are not covered by the lock.

## Settings Migrations

Place settings migrations in `database/settings` and make them idempotent:

```php
if (! $this->migrator->exists('example.enabled')) {
    $this->migrator->add('example.enabled', true);
}
```

Set `"database": { "settings": true }` in `capell.json`. Capell then publishes and runs them when the package is installed.

## Models

Register package models with Capell when they should appear in package metadata, protected-table checks, exports, or diagnostics:

```php
CapellCore::registerModels([ExampleModel::class]);
```

Use morph maps for polymorphic package models.
Capell model and page-type registration retains explicit legacy class-name keys for existing rows, while keeping short aliases first for new writes. Laravel versions that enforce morph maps on reads require these legacy keys.

## Protected Tables

If a package table should not be removed by cleanup tools, register it:

```php
CapellCore::registerProtectedTable(fn (): string => 'example_items');
```

## Cross-Package Data

Use extension points and Capell installed-state checks instead of hard dependencies when another package is optional.

Do not use `class_exists()` alone to decide whether a Capell package's tables or models are available. Composer can autoload a package class before `capell:extension-install` has marked the package installed or before its migrations have created the tables.

```php
if (CapellCore::isPackageInstalled('capell-app/blog') && class_exists(Article::class)) {
    ExampleRegistry::register(Article::class);
}
```

If code may run during install, upgrade, diagnostics, or other partial database states, also guard the table before querying:

```php
if (
    CapellCore::isPackageInstalled('capell-app/blog')
    && Schema::hasTable('articles')
    && class_exists(Article::class)
) {
    Article::query()->latest()->first();
}
```
