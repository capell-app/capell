<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function pageEditingModePage(?string $pageTypeMode, ?string $pageMode = null): Page
{
    $type = Blueprint::factory()->page()->create([
        'meta' => $pageTypeMode === null ? [] : [PageEditingMode::META_KEY => $pageTypeMode],
    ]);

    $page = Page::factory()->type($type)
        ->withTranslations(data: ['title' => 'Spring offer', 'content' => '<p>Written by hand</p>'])
        ->create(['meta' => $pageMode === null ? [] : [PageEditingMode::META_KEY => $pageMode]]);

    return $page->refresh();
}

/** @return list<string> */
function pageEditingModeVisibleFieldNames(Testable $editor): array
{
    $form = $editor->instance()->getSchema('form');
    throw_unless($form instanceof Schema, RuntimeException::class, 'Expected the page form.');

    return array_values(array_map(
        static fn (Field $field): string => $field->getName(),
        $form->getFlatFields(),
    ));
}

/**
 * Every visible field, whatever its name or label, that offers someone an editing mode.
 *
 * @return list<string>
 */
function pageEditingModeChoices(Testable $editor, string $schemaName): array
{
    $form = $editor->instance()->getSchema($schemaName);
    throw_unless($form instanceof Schema, RuntimeException::class, 'Expected the form to be open.');

    $modes = array_map(static fn (PageEditingMode $mode): string => $mode->value, PageEditingMode::cases());
    $fields = $form->getFlatFields();
    expect($fields)->not->toBeEmpty();

    return array_values(array_map(
        static fn (Field $field): string => $field->getName(),
        array_filter($fields, static fn (Field $field): bool => method_exists($field, 'getOptions')
            && array_intersect($modes, array_map(strval(...), array_keys($field->getOptions()))) !== []),
    ));
}

it('shows the content field for title and content and for title, content and layout, and leaves it out for title and layout', function (?string $pageTypeMode, bool $showsContent): void {
    $page = pageEditingModePage($pageTypeMode);

    $fields = pageEditingModeVisibleFieldNames(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]));

    expect(in_array('content', $fields, true))->toBe($showsContent)
        // The title stays in every mode.
        ->and(in_array('title', $fields, true))->toBeTrue();
})->with([
    'page type never chose' => [null, true],
    'title and content' => ['simple', true],
    'title, content and layout' => ['simple_visual', true],
    'title and layout' => ['layout_first', false],
]);

it('lets the page override its page type', function (): void {
    $page = pageEditingModePage('simple_visual', 'layout_first');

    expect(PageEditingMode::forPage($page))->toBe(PageEditingMode::LayoutFirst)
        ->and(pageEditingModeVisibleFieldNames(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])))->not->toContain('content');
});

it('keeps the content written before the page switched to title and layout when the page is saved', function (): void {
    $page = pageEditingModePage('layout_first');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->translations()->sole()->content)->toBe('<p>Written by hand</p>');
});

it('shows no mode choice on the page form, and keeps a stored one when the page is saved', function (?string $pageMode): void {
    $page = pageEditingModePage('simple_visual', $pageMode);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(pageEditingModeChoices($editor, 'form'))->toBe([]);

    $editor->call('save')->assertHasNoFormErrors();

    expect(data_get($page->refresh()->getAttribute('meta'), PageEditingMode::META_KEY))->toBe($pageMode);
})->with([
    'follows its page type' => [null],
    'title and content' => ['simple'],
    'title and layout' => ['layout_first'],
]);

it('shows no mode choice on the page type form, and keeps a stored one when the page type is saved', function (?string $pageTypeMode): void {
    $type = Blueprint::factory()->page()->create([
        'meta' => $pageTypeMode === null ? [] : [PageEditingMode::META_KEY => $pageTypeMode],
    ]);

    $editor = Livewire::test(ManageBlueprints::class)->mountTableAction('edit', $type);

    expect(pageEditingModeChoices($editor, 'mountedActionSchema0'))->toBe([]);

    $editor->callMountedTableAction()->assertHasNoFormErrors();

    expect(data_get($type->refresh()->getAttribute('meta'), PageEditingMode::META_KEY))->toBe($pageTypeMode);
})->with([
    'never chose' => [null],
    'title and content, as the error and maintenance page types are seeded' => ['simple'],
    'title and layout' => ['layout_first'],
]);

it("leaves the page's own choice out of the form for someone who may not change the layout, and keeps it when they save", function (): void {
    $page = pageEditingModePage('simple_visual', 'simple');

    // A page editor with no layout permissions: they may edit the page, not change its layout.
    foreach (['View:Page', 'Update:Page'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $editor = test()->createUserWithPermission(['View:Page', 'Update:Page']);
    $editor->assignedSiteIds = collect([$page->site_id]);

    test()->actingAs($editor);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSuccessful()
        ->assertFormFieldDoesNotExist('meta.editing_mode')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->getAttribute('meta'))->toMatchArray([PageEditingMode::META_KEY => 'simple']);
});
