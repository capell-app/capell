<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\TranslatedFields;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Testing\Filament\ReadsRawSchemaComponents;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @return array<int, mixed> */
function pageEditorComponents(Testable $editor): array
{
    $instance = $editor->instance();
    assert($instance instanceof EditPage);

    return $instance->getSchema('form')?->getFlatComponents(withHidden: true) ?? [];
}

/** @return list<list<string>> */
function pageEditorTabRows(Testable $editor): array
{
    $rows = [];

    foreach (pageEditorComponents($editor) as $component) {
        if (! $component instanceof Tabs) {
            continue;
        }

        $labels = [];

        foreach ($component->getChildComponents() as $tab) {
            if ($tab instanceof Tab && $tab->isVisible()) {
                $label = $tab->getLabel();
                $labels[] = is_string($label) ? $label : '';
            }
        }

        $rows[] = $labels;
    }

    return $rows;
}

/** @return list<string> */
function pageEditorSectionKeysInTab(Testable $editor, string $tabLabel): array
{
    $tab = collect(pageEditorComponents($editor))
        ->first(static fn (mixed $component): bool => $component instanceof Tab && $component->getLabel() === $tabLabel);

    if (! $tab instanceof Tab) {
        return [];
    }

    $keys = [];

    foreach ($tab->getChildComponents() as $component) {
        if ($component instanceof Section) {
            $keys[] = (string) $component->getKey(isAbsolute: false);
        }
    }

    return $keys;
}

/** @return list<string> */
function pageEditorFieldNames(Testable $editor): array
{
    $names = [];

    foreach (pageEditorComponents($editor) as $component) {
        if ($component instanceof Field) {
            $names[] = $component->getName();
        }
    }

    return $names;
}

it('puts the content first and only Layout, SEO settings and Advanced in tabs below it, with Sub-pages in Advanced', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(pageEditorTabRows($editor))->toContain([
        __('capell-admin::tab.layout'),
        __('capell-admin::tab.seo_settings'),
        __('capell-admin::tab.advanced'),
    ])
        ->and(collect(pageEditorTabRows($editor))->flatten()->all())
        ->not->toContain(__('capell-admin::tab.children'))
        ->not->toContain(__('capell-admin::tab.content'))
        ->and(pageEditorSectionKeysInTab($editor, __('capell-admin::tab.advanced')))->toBe(['page-relation-children']);

    // The tabs come after the page's content in the form.
    $titleIndex = -1;
    $tabsIndex = -1;

    foreach (array_values(pageEditorComponents($editor)) as $index => $component) {
        if ($titleIndex === -1 && $component instanceof Field && Str::endsWith($component->getName(), 'title')) {
            $titleIndex = $index;
        }

        if ($component instanceof Tabs && $component->getKey(isAbsolute: false) === DefaultPageConfigurator::SECTIONS_TABS_KEY) {
            $tabsIndex = $index;
        }
    }

    expect($titleIndex)->toBeGreaterThanOrEqual(0)
        ->and($tabsIndex)->toBeGreaterThan($titleIndex);
});

it('opens one of the tabs from the address, so a link can lead to a field', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $tabs = collect(pageEditorComponents(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])))
        ->first(static fn (mixed $component): bool => $component instanceof Tabs && $component->getKey(isAbsolute: false) === DefaultPageConfigurator::SECTIONS_TABS_KEY);
    assert($tabs instanceof Tabs);

    expect($tabs->isTabPersistedInQueryString())->toBeTrue()
        ->and($tabs->getTabQueryStringKey())->toBe('part')
        ->and($tabs->getId())->toBe('page-sections');
});

it('keeps Sub-pages as the only relation section in the Advanced tab of a child page', function (): void {
    $parent = Page::factory()->withTranslations()->createOne();
    $page = Page::factory()->withTranslations()->parent($parent)->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(pageEditorTabRows($editor))->toContain([
        __('capell-admin::tab.layout'),
        __('capell-admin::tab.seo_settings'),
        __('capell-admin::tab.advanced'),
    ])
        ->and(pageEditorSectionKeysInTab($editor, __('capell-admin::tab.advanced')))->toBe(['page-relation-children']);
});

it('shows an extension tab keyed for Layout as a section of the Layout tab, and saves its fields', function (): void {
    $extender = new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            $tabs[] = Tab::make('Hero probe')
                ->key(DefaultPageConfigurator::LAYOUT_SECTION_KEY_PREFIX . 'hero-probe', isInheritable: false)
                ->schema([TextInput::make('meta.hero_probe')]);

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

    expect(pageEditorTabRows($editor))->toContain([
        __('capell-admin::tab.layout'),
        __('capell-admin::tab.seo_settings'),
        __('capell-admin::tab.advanced'),
    ])
        ->and(pageEditorSectionKeysInTab($editor, __('capell-admin::tab.layout')))->toContain('layout-section-hero-probe')
        ->and(pageEditorSectionKeysInTab($editor, __('capell-admin::tab.advanced')))->toBe(['page-relation-children']);

    $editor->assertFormFieldExists('meta.hero_probe')
        ->fillForm(['meta.hero_probe' => 'Tall'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->getMeta('hero_probe'))->toBe('Tall');
});

it('keeps an extension tab keyed for menus as a tab of its own before Advanced, and leaves it out while it is hidden', function (bool $visible): void {
    $extender = new readonly class($visible) implements PageSchemaExtender
    {
        public function __construct(private bool $visible) {}

        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            return [
                Tab::make('Menus probe')
                    ->key(DefaultPageConfigurator::MENUS_TAB_KEY, isInheritable: false)
                    ->visible($this->visible)
                    ->schema([Text::make('In the main menu')]),
                ...$tabs,
            ];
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

    expect(pageEditorTabRows($editor))->toContain([
        __('capell-admin::tab.layout'),
        __('capell-admin::tab.seo_settings'),
        ...($visible ? ['Menus probe'] : []),
        __('capell-admin::tab.advanced'),
    ]);

    $visible ? $editor->assertSeeText('In the main menu') : $editor->assertDontSeeText('In the main menu');
})->with(['visible' => [true], 'hidden' => [false]]);

it('shows Name, Parent page and Template in that order in the sidebar, and Order once, first in the Advanced tab', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['order' => 7]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $names = pageEditorFieldNames($editor);
    $positions = array_flip($names);

    expect($positions)->toHaveKeys(['name', 'parent_id', 'blueprint_id'])
        ->and($positions['name'])->toBeLessThan($positions['parent_id'])
        ->and($positions['parent_id'])->toBeLessThan($positions['blueprint_id'])
        ->and(array_count_values($names)['order'] ?? 0)->toBe(1)
        ->and($editor->get('data.order'))->toEqual(7);

    $advanced = collect(pageEditorComponents($editor))
        ->first(static fn (mixed $component): bool => $component instanceof Tab && $component->getLabel() === __('capell-admin::tab.advanced'));
    assert($advanced instanceof Tab);
    $first = array_values($advanced->getChildComponents())[0] ?? null;

    expect($first)->toBeInstanceOf(TextInput::class);
    assert($first instanceof TextInput);
    expect($first->getName())->toBe('order');

    $editor->assertSeeText(__('capell-admin::page_order.helper'));

    $editor->fillForm(['name' => 'Renamed page', 'order' => 3])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh())
        ->name->toBe('Renamed page')
        ->order->toBe(3);
});

it('shows Add image until the page has an image, and the source choice only once it is clicked', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $actions = imageActionsKey($editor);

    $editor->assertActionVisible(TestAction::make('addImage')->schemaComponent($actions, schema: 'form'))
        ->assertDontSeeText(__('capell-admin::form.image_source_type'));

    $editor->callAction(TestAction::make('addImage')->schemaComponent($actions, schema: 'form'))
        ->assertSeeText(__('capell-admin::form.image_source_type'))
        ->assertActionVisible(TestAction::make('cancelImage')->schemaComponent($actions, schema: 'form'));

    // Cancel goes back to Add image without changing anything.
    $editor->callAction(TestAction::make('cancelImage')->schemaComponent($actions, schema: 'form'))
        ->assertDontSeeText(__('capell-admin::form.image_source_type'))
        ->assertActionVisible(TestAction::make('addImage')->schemaComponent($actions, schema: 'form'));
});

it('shows a set image as a preview with Change and Remove, and Remove clears it', function (): void {
    $page = Page::factory()->withTranslations()->createOne([
        'meta' => ['image_source' => ['type' => 'url', 'url' => 'https://images.unsplash.com/photo-1497366754035-f200968a6e72']],
    ]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $actions = imageActionsKey($editor);

    $editor->assertActionVisible(TestAction::make('changeImage')->schemaComponent($actions, schema: 'form'))
        ->assertActionVisible(TestAction::make('removeImage')->schemaComponent($actions, schema: 'form'))
        ->assertDontSeeText(__('capell-admin::form.image_source_type'))
        ->assertSeeHtml('photo-1497366754035-f200968a6e72');

    $editor->callAction(TestAction::make('removeImage')->schemaComponent($actions, schema: 'form'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect(data_get($page->refresh()->meta, 'image_source.url'))->toBeNull();
});

function imageActionsKey(Testable $editor): string
{
    foreach (pageEditorComponents($editor) as $component) {
        if ($component instanceof Actions && Str::endsWith((string) $component->getKey(), 'image_source-image-actions')) {
            return Str::after((string) $component->getKey(), 'form.');
        }
    }

    throw new RuntimeException('The page editor has no image actions.');
}

it("puts each language's search and sharing fields in the SEO settings tab, not in the content, and still saves them", function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $components = pageEditorComponents($editor);

    $repeater = collect($components)->first(static fn (mixed $component): bool => $component instanceof TranslationsRepeater);
    expect($repeater)->toBeInstanceOf(TranslationsRepeater::class);
    assert($repeater instanceof TranslationsRepeater);

    $children = $repeater->getDefaultChildComponents();
    $itemKeys = [];

    foreach (is_array($children) ? $children : [] as $component) {
        if ($component instanceof Component) {
            $itemKeys[] = $component->getKey(isAbsolute: false);
        }
    }

    expect($itemKeys)->not->toContain('search-meta')
        ->not->toContain('extra-content')
        ->and(collect($components)->contains(static fn (mixed $component): bool => $component instanceof TranslatedFields
            && $component->getKey(isAbsolute: false) === 'search-and-sharing'))->toBeTrue();

    $data = $editor->get('data.translations');
    expect($data)->toBeArray();
    assert(is_array($data));
    $item = (string) array_key_first($data);

    $editor->set('data.translations.' . $item . '.meta.description', 'Described in the SEO tab')
        ->set('data.translations.' . $item . '.meta.summary', 'Summarised in the SEO tab')
        ->call('save')
        ->assertHasNoFormErrors();

    $translation = $page->refresh()->translations()->firstOrFail();

    expect(data_get($translation->meta, 'description'))->toBe('Described in the SEO tab')
        ->and(data_get($translation->meta, 'summary'))->toBe('Summarised in the SEO tab');
});

/** A page on a site in English, translated into each of the given languages. */
function pageEditorPageIn(Language ...$languages): Page
{
    $site = Site::factory()->language($languages[0])->createOne();
    $page = Page::factory()->site($site)->createOne(['name' => 'Opening times']);
    $page->translations()->forceDelete();

    foreach ($languages as $language) {
        Translation::factory()->translatable($page)->language($language)->createOne(['title' => 'Opening times ' . $language->getKey()]);
    }

    return $page;
}

function pageEditorShowsLanguageTabs(Testable $editor): bool
{
    return preg_match('/id="[^"]*\.translations\.[^"]*\.tab"/', $editor->html()) === 1;
}

it('shows a single-language page as one plain section, with no language tab strip', function (): void {
    $page = pageEditorPageIn(Language::factory()->english()->createOne());

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('Opening times');

    expect(pageEditorShowsLanguageTabs($editor))->toBeFalse();
});

it('keeps the language tab strip when a page has more than one language', function (): void {
    $page = pageEditorPageIn(
        Language::factory()->english()->createOne(),
        Language::factory()->forCountry('Cymraeg', 'cy', 'cy', 'gb-wls', 2)->createOne(),
    );

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(pageEditorShowsLanguageTabs($editor))->toBeTrue();
});

it('gives landing and results pages the same editor, with the content first and the tabs below it', function (string $configurator): void {
    $blueprint = Blueprint::factory()->page()->createOne(['admin' => ['configurator' => $configurator]]);
    $page = Page::factory()->withTranslations()->type($blueprint)->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(pageEditorTabRows($editor))->toContain([
        __('capell-admin::tab.layout'),
        __('capell-admin::tab.seo_settings'),
        __('capell-admin::tab.advanced'),
    ])
        ->and(pageEditorFieldNames($editor))->toContain('order');
})->with([
    'landing' => [LandingPageConfigurator::getKey()],
    'results' => [ResultsPageConfigurator::getKey()],
]);

it('shows the search fields in the SEO settings tab without a second SEO settings heading', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $html = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html();

    // The tab is labelled SEO settings; a section heading inside it would repeat it.
    expect(preg_match_all('/fi-section-header-heading[^>]*>\s*' . preg_quote(__('capell-admin::tab.seo_settings'), '/') . '\s*</', $html))->toBe(0)
        ->and($html)->toContain(__('capell-admin::form.meta_description.label'));
});

it('keeps the lock and draft notices in the same gapless group as the form, so they add no empty row', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $instance = $editor->instance();
    assert($instance instanceof EditPage);

    $topLevel = $instance->getSchema('content')?->getComponents() ?? [];
    $group = collect($topLevel)->first(static fn (mixed $component): bool => $component instanceof Group);

    expect(collect($topLevel)->contains(static fn (mixed $component): bool => $component instanceof View))->toBeFalse()
        ->and($group)->toBeInstanceOf(Group::class);
    assert($group instanceof Group);

    expect($group->hasGap())->toBeFalse();
});

it('shows the web addresses in the SEO settings tab without a second card around them', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $html = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html();

    preg_match('/fi-section-header-heading[^>]*>\s*' . preg_quote(__('capell-admin::form.web_address'), '/') . '\s*</', $html, $match, PREG_OFFSET_CAPTURE);
    $headingAt = $match[0][1] ?? null;
    expect($headingAt)->toBeInt();
    assert(is_int($headingAt));

    // The section around the Web address heading is the nearest one opened before it.
    $sectionAt = strrpos(substr($html, 0, $headingAt), '<section');
    expect($sectionAt)->toBeInt();
    assert(is_int($sectionAt));

    $sectionTag = substr($html, $sectionAt, (int) strpos($html, '>', $sectionAt) - $sectionAt);

    expect($sectionTag)->toContain('fi-section-not-contained');
});

it("saves each language's search fields to its own translation from the SEO settings tab", function (): void {
    $english = Language::factory()->english()->createOne();
    $welsh = Language::factory()->forCountry('Cymraeg', 'cy', 'cy', 'gb-wls', 2)->createOne();
    $page = pageEditorPageIn($english, $welsh);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $items = $editor->get('data.translations');
    expect($items)->toBeArray();
    assert(is_array($items));

    foreach ($items as $key => $item) {
        $language = is_array($item) ? ($item['language_id'] ?? null) : null;
        $isWelsh = is_numeric($language) && (int) $language === $welsh->getKey();
        $editor->set('data.translations.' . $key . '.meta.description', $isWelsh ? 'Disgrifiad' : 'Description');
    }

    $editor->call('save')->assertHasNoFormErrors();

    $descriptions = $page->refresh()->translations()->get()
        ->mapWithKeys(static fn (Translation $translation): array => [(int) $translation->language_id => data_get($translation->meta, 'description')])
        ->all();

    expect($descriptions)->toBe([$english->getKey() => 'Description', $welsh->getKey() => 'Disgrifiad']);
});

it('renders page sidebar components from extensions in the sidebar, below the page settings', function (): void {
    $extender = new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            return $tabs;
        }

        public function extendTranslationComponentsForHook(Schema $configurator, PageTranslationSchemaHookEnum $hook): array
        {
            return [];
        }

        public function extendSidebarComponents(Schema $configurator): array
        {
            return [Text::make('In 2 menus')->key('sidebar-extension-note')];
        }
    };
    app()->instance($extender::class, $extender);
    app()->tag([$extender::class], PageSchemaExtender::TAG);

    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSeeText('In 2 menus');

    $sidebar = collect(pageEditorComponents($editor))->first(static fn (mixed $component): bool => $component instanceof FixedWidthSidebar);
    expect($sidebar)->toBeInstanceOf(FixedWidthSidebar::class);
    assert($sidebar instanceof FixedWidthSidebar);

    $inSidebar = false;
    $walk = static function (array $components) use (&$walk, &$inSidebar): void {
        foreach ($components as $component) {
            if ($component instanceof Text && $component->getKey(isAbsolute: false) === 'sidebar-extension-note') {
                $inSidebar = true;
            }

            if ($component instanceof Component) {
                $walk(ReadsRawSchemaComponents::childComponents($component));
            }
        }
    };
    $walk($sidebar->getSidebarSchema());

    expect($inSidebar)->toBeTrue();
});

it('keeps a hidden extension tab hidden as an Advanced section, and shows a component that is not a tab in Advanced', function (): void {
    $extender = new class implements PageSchemaExtender
    {
        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            $tabs[] = Tab::make('Hidden probe')
                ->key('hidden-probe')
                ->visible(static fn (?Model $record): bool => ! $record instanceof Page)
                ->schema([TextInput::make('meta.hidden_probe')]);
            $tabs[] = Text::make('Loose probe')->key('loose-probe');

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
        ->assertSeeText('Loose probe')
        ->assertDontSeeText('Hidden probe')
        ->assertFormFieldDoesNotExist('meta.hidden_probe');
});
