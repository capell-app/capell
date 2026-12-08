<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\TranslatedFields;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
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

it('puts the content first and Layout, SEO settings and Sub-pages in tabs below it, with no Advanced tab', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(pageEditorTabRows($editor))->toContain([
        __('capell-admin::tab.layout'),
        __('capell-admin::tab.seo_settings'),
        __('capell-admin::tab.children'),
    ])
        ->and(collect(pageEditorTabRows($editor))->flatten()->all())
        ->not->toContain(__('capell-admin::tab.advanced'))
        ->not->toContain(__('capell-admin::tab.content'));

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

it('adds a Siblings tab below the content when the page has a parent', function (): void {
    $parent = Page::factory()->withTranslations()->createOne();
    $page = Page::factory()->withTranslations()->parent($parent)->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    expect(pageEditorTabRows($editor))->toContain([
        __('capell-admin::tab.layout'),
        __('capell-admin::tab.seo_settings'),
        __('capell-admin::tab.children'),
        __('capell-admin::tab.siblings'),
    ]);
});

it('shows Name above Parent page and Template in the sidebar, and no page order field', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['order' => 7]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $names = pageEditorFieldNames($editor);
    $positions = array_flip($names);

    expect($names)->not->toContain('order')
        ->and($positions)->toHaveKeys(['name', 'parent_id', 'blueprint_id'])
        ->and($positions['name'])->toBeLessThan($positions['parent_id'])
        ->and($positions['parent_id'])->toBeLessThan($positions['blueprint_id']);

    $editor->fillForm(['name' => 'Renamed page'])
        ->call('save')
        ->assertHasNoFormErrors();

    // Ordering stays where pages are listed; saving the editor keeps it.
    expect($page->refresh())
        ->name->toBe('Renamed page')
        ->order->toBe(7);
});

it('shows Add image until the page has an image, and the source choice only once it is clicked', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $actions = imageActionsKey($editor);

    $editor->assertActionVisible(TestAction::make('addImage')->schemaComponent($actions, schema: 'form'))
        ->assertDontSeeText(__('capell-admin::form.image_source_type'));

    $editor->callAction(TestAction::make('addImage')->schemaComponent($actions, schema: 'form'))
        ->assertSeeText(__('capell-admin::form.image_source_type'));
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
        __('capell-admin::tab.children'),
    ])
        ->and(pageEditorFieldNames($editor))->not->toContain('order');
})->with([
    'landing' => [LandingPageConfigurator::getKey()],
    'results' => [ResultsPageConfigurator::getKey()],
]);
