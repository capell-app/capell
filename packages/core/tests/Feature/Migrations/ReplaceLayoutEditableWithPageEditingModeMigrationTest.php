<?php

declare(strict_types=1);

use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Blueprint;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;

function runPageEditingModeMigration(): void
{
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_13_000010_replace_layout_editable_with_page_editing_mode.php';
    $migration->up();
}

function rollBackPageEditingModeMigration(): void
{
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_13_000010_replace_layout_editable_with_page_editing_mode.php';
    $migration->down();
}

/** @param  array<string, mixed>  $meta */
function blueprintWithRawMeta(array $meta): Blueprint
{
    $blueprint = Blueprint::factory()->page()->create();
    // Written straight to the row, as an install from before the editing mode stored it.
    DB::table(TableName::resolve('blueprints'))->where('id', $blueprint->getKey())->update(['meta' => json_encode($meta, JSON_THROW_ON_ERROR)]);

    return $blueprint;
}

it('turns a page type with layout changes switched off into title and content, and drops the old switch everywhere', function (): void {
    $switchedOff = blueprintWithRawMeta(['layout_editable' => false, 'listable' => false]);
    $switchedOn = blueprintWithRawMeta(['layout_editable' => true, 'sitemap' => true]);
    $onlySwitch = blueprintWithRawMeta(['layout_editable' => true]);
    $untouched = blueprintWithRawMeta(['listable' => true]);

    runPageEditingModeMigration();

    expect($switchedOff->refresh()->meta)->toBe(['listable' => false, 'editing_mode' => 'simple'])
        ->and(PageEditingMode::forBlueprint($switchedOff))->toBe(PageEditingMode::Simple)
        ->and($switchedOn->refresh()->meta)->toBe(['sitemap' => true])
        ->and(PageEditingMode::forBlueprint($switchedOn))->toBe(PageEditingMode::SimpleVisual)
        ->and($onlySwitch->refresh()->meta)->toBeNull()
        ->and($untouched->refresh()->meta)->toBe(['listable' => true]);
});

it('keeps an editing mode a page type already has', function (): void {
    $blueprint = blueprintWithRawMeta(['layout_editable' => false, 'editing_mode' => 'layout_first']);

    runPageEditingModeMigration();

    expect($blueprint->refresh()->meta)->toBe(['editing_mode' => 'layout_first']);
});

it('puts the switch back off for title and content page types when rolled back', function (): void {
    $simple = blueprintWithRawMeta(['editing_mode' => 'simple']);
    $visual = blueprintWithRawMeta(['editing_mode' => 'simple_visual', 'listable' => true]);

    rollBackPageEditingModeMigration();

    expect($simple->refresh()->meta)->toBe(['layout_editable' => false])
        ->and($visual->refresh()->meta)->toBe(['listable' => true]);
});
