<?php

declare(strict_types=1);

use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;

// There is one page editor now, so a mode saved by the old "Page form shows" choice would keep
// a page stuck in a reduced form. The migration clears it and leaves every other meta key alone.
function runClearPageEditingModeMigration(): void
{
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_19_000010_clear_saved_page_editing_modes.php';
    $migration->up();
}

/** @param  array<string, mixed>|null  $meta */
function storeRawMeta(string $table, int $id, ?array $meta): void
{
    DB::table(TableName::resolve($table))->where('id', $id)->update(['meta' => $meta === null ? null : json_encode($meta)]);
}

/**
 * The stored meta with its keys sorted, so `toBe()` compares values and types but not key order:
 * MySQL's JSON column reorders object keys when it stores them, while SQLite and MariaDB keep them.
 *
 * @return array<string, mixed>|null
 */
function readRawMeta(string $table, int $id): ?array
{
    $meta = DB::table(TableName::resolve($table))->where('id', $id)->value('meta');
    $decoded = is_string($meta) ? json_decode($meta, true) : null;

    return is_array($decoded) ? sortRawMetaKeys($decoded) : null;
}

/**
 * @param  array<array-key, mixed>  $meta
 * @return array<array-key, mixed>
 */
function sortRawMetaKeys(array $meta): array
{
    ksort($meta);

    return array_map(static fn (mixed $value): mixed => is_array($value) ? sortRawMetaKeys($value) : $value, $meta);
}

it('clears the saved editing mode from pages and page types and keeps their other meta', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne(['key' => 'article']);
    $layoutFirstPage = Page::factory()->createOne();
    $simplePage = Page::factory()->createOne();
    $untouchedPage = Page::factory()->createOne();

    storeRawMeta('blueprints', $blueprint->id, ['editing_mode' => 'layout_first', 'listable' => true, 'icon' => 'heroicon-o-document']);
    storeRawMeta('pages', $layoutFirstPage->id, ['editing_mode' => 'layout_first', 'noindex' => true, 'robots' => ['follow' => false]]);
    storeRawMeta('pages', $simplePage->id, ['editing_mode' => 'simple']);
    storeRawMeta('pages', $untouchedPage->id, ['noindex' => false]);

    runClearPageEditingModeMigration();

    expect(readRawMeta('blueprints', $blueprint->id))->toBe(['icon' => 'heroicon-o-document', 'listable' => true])
        ->and(readRawMeta('pages', $layoutFirstPage->id))->toBe(['noindex' => true, 'robots' => ['follow' => false]])
        ->and(readRawMeta('pages', $simplePage->id))->toBeNull()
        ->and(readRawMeta('pages', $untouchedPage->id))->toBe(['noindex' => false]);

    // Running it again changes nothing and does not fail.
    runClearPageEditingModeMigration();

    expect(readRawMeta('blueprints', $blueprint->id))->toBe(['icon' => 'heroicon-o-document', 'listable' => true])
        ->and(readRawMeta('pages', $layoutFirstPage->id))->toBe(['noindex' => true, 'robots' => ['follow' => false]])
        ->and(readRawMeta('pages', $simplePage->id))->toBeNull()
        ->and(readRawMeta('pages', $untouchedPage->id))->toBe(['noindex' => false]);
});

it('keeps the mode Capell seeds on the error and maintenance page types', function (): void {
    // Bug caught: clearing these would give the system pages layout tools that the seeded page type leaves out.
    $error = Blueprint::factory()->page()->createOne(['key' => PageTypeEnum::NotFound->value]);
    $maintenance = Blueprint::factory()->page()->createOne(['key' => PageTypeEnum::Maintenance->value]);

    storeRawMeta('blueprints', $error->id, ['editing_mode' => 'simple', 'deletable' => false]);
    storeRawMeta('blueprints', $maintenance->id, ['editing_mode' => 'simple', 'deletable' => false]);

    runClearPageEditingModeMigration();

    expect(readRawMeta('blueprints', $error->id))->toBe(['deletable' => false, 'editing_mode' => 'simple'])
        ->and(readRawMeta('blueprints', $maintenance->id))->toBe(['deletable' => false, 'editing_mode' => 'simple']);
});

it('leaves pages with no meta alone', function (): void {
    $page = Page::factory()->createOne();
    storeRawMeta('pages', $page->id, null);

    runClearPageEditingModeMigration();

    expect(DB::table(TableName::resolve('pages'))->where('id', $page->id)->value('meta'))->toBeNull();
});
