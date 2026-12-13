<?php

declare(strict_types=1);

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

it('offers the page its own choice in the Layout tab and saves it', function (): void {
    $page = pageEditingModePage('simple_visual');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldExists('meta.editing_mode', fn ($field): bool => $field->getPlaceholder() === __('capell-admin::form.editing_mode_follow_page_type', [
            'mode' => __('capell-admin::form.editing_mode_options.simple_visual'),
        ]))
        ->fillForm(['meta.editing_mode' => 'layout_first'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(PageEditingMode::forPage($page->refresh()))->toBe(PageEditingMode::LayoutFirst);
});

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
