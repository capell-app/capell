<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('saves the page image source from the editor sidebar context', function (): void {
    $page = Page::factory()
        ->withTranslations()
        ->createOne([
            'meta' => [
                'image_source' => [
                    'type' => 'url',
                    'url' => 'https://images.unsplash.com/photo-1497366754035-f200968a6e72',
                ],
            ],
        ]);

    Livewire::test(EditPage::class, [
        'record' => $page->getRouteKey(),
    ])
        ->assertSchemaStateSet(function (array $state): array {
            expect(data_get($state, 'meta.image_source.type'))->toBe('url')
                ->and(data_get($state, 'meta.image_source.url'))->toBe('https://images.unsplash.com/photo-1497366754035-f200968a6e72');

            return [];
        })
        ->fillForm([
            'meta' => [
                'image_source' => [
                    'type' => 'url',
                    'url' => 'https://images.unsplash.com/photo-1500530855697-b586d89ba3ee',
                ],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(data_get($page->refresh()->meta, 'image_source'))->toMatchArray([
        'type' => 'url',
        'url' => 'https://images.unsplash.com/photo-1500530855697-b586d89ba3ee',
    ]);
});

it('shows the tabs below the content and only the essentials in the sidebar', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText([
            __('capell-admin::tab.layout'),
            __('capell-admin::tab.seo_settings'),
            __('capell-admin::tab.children'),
            __('capell-admin::form.parent_page'),
            __('capell-admin::form.page_template'),
            __('capell-admin::button.add_image'),
        ])
        ->assertDontSeeText([
            'Add hero',
            'Hero settings',
            'Page configuration',
            'Page context',
        ]);
});

it('keeps the layout select but hides an extension layout editor while no layout is chosen', function (): void {
    $extender = new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            // Mirrors an extension tab that hides itself without a layout.
            $tabs[] = Tab::make(__('capell-admin::tab.layout'))
                ->visible(fn (Get $get): bool => filled($get('layout_id')))
                ->schema([Text::make('Extension layout editor')]);

            return $tabs;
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

    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldVisible('layout_id')
        ->assertSeeText('Extension layout editor')
        // The extension's tab is reused rather than joined by a second Layout tab.
        ->tap(function ($editor): void {
            $layoutTabs = collect($editor->instance()->getSchema('form')->getFlatComponents(withHidden: true))
                ->filter(fn (mixed $component): bool => $component instanceof Tab && $component->getLabel() === __('capell-admin::tab.layout'));

            expect($layoutTabs)->toHaveCount(1);
        })
        ->fillForm(['layout_id' => null])
        ->assertFormFieldVisible('layout_id')
        ->assertDontSeeText('Extension layout editor');
});

it('leaves no empty row under the layout select when an extension has nothing to show there', function (bool $hasSomethingToShow): void {
    $extender = new readonly class($hasSomethingToShow) implements PageSchemaExtender
    {
        public function __construct(private bool $hasSomethingToShow) {}

        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            $tabs[] = Tab::make(__('capell-admin::tab.layout'))
                ->schema([Text::make('Extension layout editor')->visible($this->hasSomethingToShow)]);

            return $tabs;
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

    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldVisible('layout_id')
        ->tap(function ($editor) use ($hasSomethingToShow): void {
            $layoutTab = collect($editor->instance()->getSchema('form')->getFlatComponents())
                ->firstOrFail(fn (mixed $component): bool => $component instanceof Tab && $component->getLabel() === __('capell-admin::tab.layout'));

            expect($layoutTab->getChildSchema()?->getComponents())->toHaveCount($hasSomethingToShow ? 2 : 1);
        });
})->with(['something to show' => true, 'nothing to show' => false]);

it('shows an extension tab as a section of the Advanced tab, before Sub-pages, and still saves its fields', function (): void {
    $extender = new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            $tabs[] = Tab::make('Extension extras')
                ->statePath('meta.extension_extras')
                ->schema([TextInput::make('note')]);

            return $tabs;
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

    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    // Each tab row in the form, as its tab labels.
    $sectionTabs = collect($editor->instance()->getSchema('form')?->getFlatComponents(withHidden: true) ?? [])
        ->first(static fn (mixed $component): bool => $component instanceof Tabs && $component->getKey(isAbsolute: false) === DefaultPageConfigurator::SECTIONS_TABS_KEY);

    expect($sectionTabs)->toBeInstanceOf(Tabs::class);
    assert($sectionTabs instanceof Tabs);

    expect(collect($sectionTabs->getChildComponents())->map(static fn (mixed $tab): mixed => $tab instanceof Tab ? $tab->getLabel() : null)->all())
        ->toBe([__('capell-admin::tab.layout'), __('capell-admin::tab.seo_settings'), __('capell-admin::tab.advanced')]);

    $advanced = collect($sectionTabs->getChildComponents())->last();
    assert($advanced instanceof Tab);

    // The order comes first; the rest of the tab is sections.
    expect(collect($advanced->getChildComponents())->filter(static fn (mixed $component): bool => $component instanceof Section)->map(static fn (Section $section): mixed => $section->getHeading())->values()->all())
        ->toBe(['Extension extras', __('capell-admin::tab.children')]);

    $editor->fillForm(['meta' => ['extension_extras' => ['note' => 'Kept']]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(data_get($page->refresh()->meta, 'extension_extras.note'))->toBe('Kept');
});
