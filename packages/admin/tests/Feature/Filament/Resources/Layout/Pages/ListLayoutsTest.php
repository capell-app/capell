<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\Components\Tables\Actions\ReplicateAction;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Layouts\Tables\LayoutsTable;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\Layouts\LayoutCardData;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;

uses(CreatesAdminUser::class)
    ->group('layout');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('can list layouts', function (): void {
    $layouts = Layout::factory()->count(5)->create();

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertCountTableRecords(5)
        ->assertCanSeeTableRecords($layouts);
});

it('renders layouts as cards with expandable container metadata', function (): void {
    Storage::fake('public');

    $layout = Layout::factory()->createOne([
        'name' => 'Editorial layout',
        'key' => 'editorial-layout',
        'admin' => [
            'generated_preview_image' => 'generated-layout-previews/editorial-layout.png',
        ],
        'containers' => [
            'hero' => [
                'name' => 'Hero',
                'widgets' => [
                    ['widget_key' => 'hero-banner'],
                ],
            ],
            'main' => [
                'label' => 'Main Content',
                'widgets' => [
                    ['widget_key' => 'rich-text'],
                ],
            ],
        ],
        'updated_at' => now()->subMinutes(5),
    ]);

    Page::factory()->layout($layout)->create();

    $card = LayoutCardData::fromLayout($layout->refresh());

    expect($card->imageUrl)->toBe(Storage::disk('public')->url('generated-layout-previews/editorial-layout.png'))
        ->and($card->containerCount)->toBe(2)
        ->and($card->containerNames)->toBe(['Hero', 'Main Content']);

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertSee('Editorial layout')
        ->assertSee('editorial-layout')
        ->assertSee('generated-layout-previews/editorial-layout.png')
        ->assertSee('2')
        ->assertSee('Hero')
        ->assertSee('Main Content')
        ->assertSee(__('capell-admin::table.layout_containers'))
        ->assertSee(__('capell-admin::table.expand'))
        ->assertSee(__('capell-admin::table.last_updated'));
});

it('names a layout once on its card and leaves out a picture that does not exist', function (): void {
    Layout::factory()->createOne(['name' => 'Plain layout', 'key' => 'plain', 'admin' => []]);

    $html = Livewire::test(ListLayouts::class)->assertSuccessful()->html();
    $card = Str::between($html, 'data-capell-layout-card="plain"', '<details');

    expect(mb_substr_count($card, 'Plain layout'))->toBe(1)
        ->and($card)->not->toContain('<img')
        ->and($card)->not->toContain('No preview image')
        ->and($html)->not->toContain(__('capell-admin::form.enabled'));
});

it('makes disabled and unused layouts obvious in the list', function (): void {
    Layout::factory()->createOne(['status' => false]);

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::form.disabled'))
        ->assertSee(__('capell-admin::table.layout_usage_unused'));
});

it('filters disabled and unused layouts from the selected variation-aware aggregate', function (): void {
    $disabledLayout = Layout::factory()->createOne(['status' => false]);
    $unusedLayout = Layout::factory()->createOne();
    $usedLayout = Layout::factory()->createOne();
    Page::factory()->layout($usedLayout)->createOne();

    $component = Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->filterTable('disabled')
        ->assertCanSeeTableRecords([$disabledLayout])
        ->assertCanNotSeeTableRecords([$unusedLayout, $usedLayout]);

    $component
        ->resetTableFilters()
        ->filterTable('unused')
        ->assertCanSeeTableRecords([$disabledLayout, $unusedLayout])
        ->assertCanNotSeeTableRecords([$usedLayout]);
});

it('hides the unused filter and its indicator from site-scoped actors', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Hidden usage layout']);
    $assignedSite = Site::factory()->createOne();
    $hiddenSite = Site::factory()->createOne();
    Page::factory()->site($hiddenSite)->layout($layout)->createOne();

    test()->actingAs(ScopedAdminUser::make(collect([$assignedSite->getKey()])));

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertTableFilterHidden('unused')
        ->set('tableFilters.unused.isActive', true)
        ->assertDontSee(__('capell-admin::table.unused'));
});

it('can search layouts', function (): void {
    $layouts = Layout::factory()
        ->sequence(fn (Sequence $sequence): array => ['name' => sprintf('Language(%d)', $sequence->index)])
        ->count(3)
        ->create();

    $name = $layouts->random()->name;

    $component = Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->searchTable($name)
        ->assertCountTableRecords(1)
        ->assertSee($name);

    $layouts->where('name', '!=', $name)
        ->each(fn (Layout $layout) => $component->assertDontSee($layout->name));
});

it('can sort layouts', function (): void {
    foreach (['Zulu layout', "O'Brien layout", 'Alpha layout', 'Middle layout'] as $name) {
        Layout::factory()->createOne(['name' => $name]);
    }

    $sortedLayoutNames = ['Alpha layout', 'Middle layout', "O'Brien layout", 'Zulu layout'];

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertCountTableRecords(4)
        ->sortTable('name')
        ->assertSeeInOrder($sortedLayoutNames);
});

it('can replicate layout', function (): void {
    $layout = Layout::factory()->createOne();

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(
            TestAction::make(ReplicateAction::class)->table($layout),
            data: [
                'name' => $layout->name . ' (copy)',
                'key' => $layout->key . '-copy',
            ],
        )
        ->assertHasNoFormErrors()
        ->assertCountTableRecords(2);

    assertDatabaseHas('layouts', [
        'name' => $layout->name . ' (copy)',
    ]);
});

it('groups related site and theme editing actions for layouts', function (): void {
    $site = Site::factory()->createOne();
    $theme = Theme::factory()->createOne(['name' => 'Layout theme']);
    $layout = Layout::factory()->site($site)->createOne(['theme_id' => $theme->getKey()]);

    $component = Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertTableActionHasUrl('edit-site', SiteResource::getUrl('edit', ['record' => $site]), record: $layout)
        ->mountTableAction('edit-theme', $layout)
        ->assertMountedActionModalSee($theme->name);

    $recordActions = $component->instance()->getTable()->getRecordActions();

    expect($recordActions[0]->getName())->toBe('restore')
        ->and($recordActions[1]->getName())->toBe('edit')
        ->and($recordActions[2])->toBeInstanceOf(ActionGroup::class);

    assert($recordActions[2] instanceof ActionGroup);

    expect(array_keys($recordActions[2]->getFlatActions()))
        ->toContain('edit-site', 'edit-theme');
});

it('saves the theme opened from a layout row, and leaves the layout alone', function (): void {
    Blueprint::factory()->theme()->default()->create();
    $theme = Theme::factory()->createOne(['name' => 'Layout theme']);
    $layout = Layout::factory()->createOne(['name' => 'Two columns', 'theme_id' => $theme->getKey()]);

    Livewire::test(ListLayouts::class)
        ->callTableAction('edit-theme', $layout, ['name' => 'Renamed theme'])
        ->assertHasNoTableActionErrors();

    expect($theme->refresh()->name)->toBe('Renamed theme')
        ->and($layout->refresh()->name)->toBe('Two columns');
});

it('keeps the colour changed in the theme opened from a layout row', function (): void {
    Blueprint::factory()->theme()->default()->create();
    $theme = Theme::factory()->createOne(['meta' => ['editor' => ['brand' => ['primaryColor' => '#0f766e', 'accentColor' => '#b91c1c']]]]);
    $layout = Layout::factory()->createOne(['theme_id' => $theme->getKey()]);

    Livewire::test(ListLayouts::class)
        ->mountTableAction('edit-theme', $layout)
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#0f766e', 'meta.editor.brand.accentColor' => '#b91c1c'])
        ->fillForm(['meta' => ['editor' => ['brand' => ['primaryColor' => '#123456']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(data_get($theme->refresh()->meta, 'editor.brand.primaryColor'))->toBe('#123456')
        ->and(data_get($theme->meta, 'editor.brand.accentColor'))->toBe('#b91c1c');
});

it('can delete layout', function (): void {
    $layout = Layout::factory()->createOne();

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(TestAction::make(DeleteAction::class)->table($layout))
        ->assertHasNoFormErrors()
        ->assertCountTableRecords(0);

    assertSoftDeleted($layout, ['id' => $layout->id]);
});

it('can group delete layouts', function (): void {
    $layouts = Layout::factory()->count(5)->create();

    Livewire::test(ListLayouts::class)
        ->assertSuccessful()
        ->selectTableRecords($layouts)
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertHasNoFormErrors();

    foreach ($layouts as $layout) {
        assertSoftDeleted($layout, ['id' => $layout->id]);
    }
});

it('page counts only include assigned sites for non-global users', function (): void {
    $layout = Layout::factory()->createOne();
    $assignedSite = Site::factory()->createOne();
    $hiddenSite = Site::factory()->createOne();

    Page::factory()->count(2)->site($assignedSite)->layout($layout)->create();
    Page::factory()->count(3)->site($hiddenSite)->layout($layout)->create();

    test()->actingAs(ScopedAdminUser::make(collect([$assignedSite->getKey()])));

    $method = new ReflectionMethod(LayoutsTable::class, 'getTableQueryModifier');

    $layoutWithCount = $method->invoke(null, Layout::query())
        ->whereKey($layout->getKey())
        ->firstOrFail();

    expect((int) $layoutWithCount->pages_count)->toBe(2);
});

it('asks for the name of a new layout first, in a box named after its button', function (): void {
    $component = Livewire::test(ListLayouts::class)->mountAction('create');
    $page = $component->instance();
    assert($page instanceof ListLayouts);

    $create = $page->getMountedAction();
    assert($create instanceof CreateAction);
    $fields = array_keys($page->getSchema('mountedActionSchema0')?->getFlatFields() ?? []);

    expect($fields[0] ?? null)->toBe('name')
        ->and($fields)->not->toContain('meta.master_file')
        ->and($create->getModalHeading())->toBe($create->getLabel())
        ->and($create->canCreateAnother())->toBeFalse();

    $component->setActionData(['name' => 'Landing page', 'key' => 'landing-page', 'group' => 'default'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Layout::query()->where('key', 'landing-page')->sole()->status)->toBeTruthy();
});

it('gives each field of a new layout the whole width of a phone', function (): void {
    $page = Livewire::test(ListLayouts::class)->mountAction('create')->instance();
    assert($page instanceof ListLayouts);

    $nameAndKey = $page->getSchema('mountedActionSchema0')?->getFlatFields()['name']->getContainer()->getParentComponent();

    expect($nameAndKey?->getColumnSpan('default'))->toBe(1)
        ->and($nameAndKey?->getColumnSpan('lg'))->toBe(2)
        ->and($nameAndKey?->getColumns('default'))->not->toBe(2)
        ->and($nameAndKey?->getColumns('lg'))->toBe(2);
});
