<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Admin\Filament\Resources\Languages\Pages\ManageLanguages;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Tests\Fixtures\Models\ReviewableStory;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('keeps what a package stored with a site, and empties the boxes a person empties', function (): void {
    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->language($language)->withTranslations($language)->createOne([
        'admin' => ['timezone' => 'Europe/London', 'package_note' => ['state' => 'ready']],
        'meta' => ['phone' => '0123456789', 'email' => 'hello@example.test', 'package_note' => 'Kept', 'mail' => ['use_site_logo' => true, 'reply_to' => 'desk@example.test']],
    ]);

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->fillForm(['admin' => ['timezone' => null], 'meta' => ['phone' => null, 'mail' => ['use_site_logo' => false]]])
        ->call('save')
        ->assertHasNoFormErrors();

    $site->refresh();

    expect(data_get($site->admin, 'package_note'))->toBe(['state' => 'ready'])
        ->and(data_get($site->admin, 'timezone'))->toBeNull()
        ->and(data_get($site->meta, 'package_note'))->toBe('Kept')
        ->and(data_get($site->meta, 'mail.reply_to'))->toBe('desk@example.test')
        ->and(data_get($site->meta, 'mail.use_site_logo'))->toBeFalse()
        ->and(data_get($site->meta, 'email'))->toBe('hello@example.test')
        ->and(data_get($site->meta, 'phone'))->toBeNull();
});

it('keeps what a package stored with a language', function (): void {
    $language = Language::factory()->english()->createOne(['meta' => ['rtl' => true, 'package_note' => 'Kept'], 'admin' => ['package_note' => 'Kept']]);

    Livewire::test(ManageLanguages::class)
        ->mountTableAction(EditAction::class, $language)
        ->fillForm(['meta' => ['rtl' => false]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $language->refresh();

    expect(data_get($language->meta, 'package_note'))->toBe('Kept')
        ->and(data_get($language->meta, 'rtl'))->toBeFalse()
        ->and(data_get($language->admin, 'package_note'))->toBe('Kept');
});

it('keeps what a package stored with a layout, and empties the boxes a person empties', function (): void {
    resolve(LayoutViewRegistry::class)->registerMaster('page.kept', 'Kept page');
    resolve(LayoutViewRegistry::class)->registerLayout('layout.kept', 'Kept layout');

    $layout = Layout::factory()->createOne([
        'meta' => ['master_file' => 'page.kept', 'layout_file' => 'layout.kept', 'package_note' => 'Kept'],
        'admin' => ['package_note' => 'Kept'],
    ]);

    Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])
        ->fillForm(['meta' => ['master_file' => null]])
        ->call('save')
        ->assertHasNoFormErrors();

    $layout->refresh();

    expect(data_get($layout->meta, 'package_note'))->toBe('Kept')
        ->and(data_get($layout->meta, 'layout_file'))->toBe('layout.kept')
        ->and(data_get($layout->meta, 'master_file'))->toBeNull()
        ->and(data_get($layout->admin, 'package_note'))->toBe('Kept');
});

it('keeps what a package stored with a page type, and empties the boxes a person empties', function (string $page, string $action): void {
    $blueprint = Blueprint::factory()->page()->createOne();
    $blueprint->update([
        'meta' => [...(array) $blueprint->meta, 'limit' => 10, 'package_note' => 'Kept'],
        'admin' => [...(array) $blueprint->admin, 'notes' => 'Old words', 'package_note' => 'Kept', 'image_source_policy' => ['package_slot' => 'wide']],
    ]);
    $record = $page === ListSites::class ? Site::factory()->createOne(['blueprint_id' => $blueprint->getKey()]) : $blueprint;

    Livewire::test($page)
        ->mountTableAction($action, $record)
        ->fillForm(['meta' => ['limit' => null], 'admin' => ['notes' => null]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $blueprint->refresh();

    expect(data_get($blueprint->meta, 'package_note'))->toBe('Kept')
        ->and(data_get($blueprint->admin, 'package_note'))->toBe('Kept')
        ->and(data_get($blueprint->admin, 'image_source_policy.package_slot'))->toBe('wide')
        // Emptying the last of these boxes hides them all, and the number must still go.
        ->and(data_get($blueprint->meta, 'limit'))->toBeNull()
        ->and(data_get($blueprint->admin, 'notes'))->toBeNull();
})->with([
    'Page types' => [ManageBlueprints::class, EditAction::class],
    'a site row' => [ListSites::class, 'edit-blueprint'],
]);

it('opens a page type with the form of its new type once its type is changed', function (): void {
    // Bug caught: the stored choice of form was kept, so the record went on opening with the form of its old type.
    $blueprint = Blueprint::factory()->site()->createOne();
    $blueprint->update(['admin' => [...(array) $blueprint->admin, 'type_configurator' => 'Default', 'package_note' => 'Kept']]);

    Livewire::test(ManageBlueprints::class)
        ->mountTableAction(EditAction::class, $blueprint)
        ->fillForm(['type' => 'page'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $blueprint->refresh();

    expect($blueprint->getRawOriginal('type'))->toBe('page')
        ->and(data_get($blueprint->admin, 'type_configurator'))->not->toBe('Default')
        ->and(data_get($blueprint->admin, 'package_note'))->toBe('Kept');
});

it('keeps what a package stored with a page when another package has a box beside it', function (): void {
    $extender = new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            return [...$tabs, Tab::make('Desk')->key('desk')->schema([TextInput::make('admin.desk'), TextInput::make('admin.shelf')])];
        }

        public function extendTranslationComponentsForHook(Schema $configurator, PageTranslationSchemaHookEnum $hook): array
        {
            return [];
        }

        public function extendSidebarComponents(Schema $configurator): array
        {
            return [];
        }
    };
    app()->instance($extender::class, $extender);
    app()->tag([$extender::class], PageSchemaExtender::TAG);

    $page = Page::factory()->withTranslations()->createOne(['admin' => ['desk' => 'News', 'shelf' => 'Top', 'package_note' => 'Kept']]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['admin' => ['desk' => 'Sport', 'shelf' => null]])
        ->call('save')
        ->assertHasNoFormErrors();

    $page->refresh();

    expect(data_get($page->admin, 'desk'))->toBe('Sport')
        ->and(data_get($page->admin, 'shelf'))->toBeNull()
        ->and(data_get($page->admin, 'package_note'))->toBe('Kept');
});

it('saves a kind of page that has no admin values', function (): void {
    $story = (new ReviewableStory)->newFromBuilder(['id' => 1, 'name' => 'Story', 'meta' => '{"package_note":"Kept"}']);
    $page = new class extends EditPage
    {
        /**
         * @param  array<string, mixed>  $data
         * @return array<string, mixed>
         */
        public function valuesToSave(ReviewableStory $record, array $data): array
        {
            // @phpstan-ignore assign.propertyType (a kind of page need not be a Page)
            $this->record = $record;

            return $this->mutateFormDataBeforeSave($data);
        }
    };
    $strict = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();

    try {
        expect($page->valuesToSave($story, ['name' => 'Story two']))->toBe(['name' => 'Story two']);
    } finally {
        Model::preventAccessingMissingAttributes($strict);
    }
});
