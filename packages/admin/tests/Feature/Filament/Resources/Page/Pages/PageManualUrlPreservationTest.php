<?php

declare(strict_types=1);

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\ResultsPageConfigurator;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Fixtures\Autoload\SlugEditorClientForTest;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

/** @param class-string<ConfiguratorInterface> $configurator */
it('preserves a manually chosen URL in a deferred first page draft submission', function (string $configurator, string $interaction): void {
    test()->actingAsAdmin();
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $blueprint = Blueprint::factory()->page()->admin('configurator', $configurator::getKey())->createOne();
    $layout = Layout::factory()->site($site)->createOne();
    $form = Livewire::test(CreatePage::class)->fillForm([
        'site_id' => $site->getKey(),
        'blueprint_id' => $blueprint->getKey(),
        'layout_id' => $layout->getKey(),
    ]);
    $translations = $form->get('data.translations');
    assert(is_array($translations));
    $key = array_key_first($translations);
    assert($key !== null);
    $path = sprintf('data.translations.%s', $key);
    $client = SlugEditorClientForTest::update($form->html(), $path . '.meta.slug', 'my-chosen-first-page-url', $interaction);

    // A single browser request installs all values, then executes title before
    // slug hooks. Using fillForm() for these values would disable the hooks.
    // Equal Name and Title isolate the URL defect from the separate Name default.
    $form->update(
        calls: [['method' => 'createAsDraft', 'params' => []]],
        updates: [
            'data.name' => 'My first Capell page',
            $path . '.language_id' => $language->getKey(),
            $path . '.title' => 'My first Capell page',
            $path . '.meta.slug' => $client['slug'],
            $path . '.slug_auto_update_disabled' => $client['manual'],
        ],
    )->assertHasNoFormErrors();

    $page = Page::query()->where('blueprint_id', $blueprint->getKey())->sole();
    $translation = $page->translations()->sole();
    expect($page->name)->toBe('My first Capell page')
        ->and($translation->title)->toBe('My first Capell page')
        ->and(data_get($translation->meta, 'slug'))->toBe('my-chosen-first-page-url');
})->with([
    DefaultPageConfigurator::class,
    LandingPageConfigurator::class,
    ResultsPageConfigurator::class,
])->with(['ok', 'enter', 'submit']);

it('keeps automatic URL generation on a deferred first page draft', function (): void {
    test()->actingAsAdmin();
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $blueprint = Blueprint::factory()->page()->admin('configurator', DefaultPageConfigurator::getKey())->createOne();
    $layout = Layout::factory()->site($site)->createOne();
    $form = Livewire::test(CreatePage::class)->fillForm([
        'site_id' => $site->getKey(),
        'blueprint_id' => $blueprint->getKey(),
        'layout_id' => $layout->getKey(),
    ]);
    $translations = $form->get('data.translations');
    assert(is_array($translations));
    $key = array_key_first($translations);
    assert($key !== null);
    $path = sprintf('data.translations.%s', $key);

    $form->update(
        calls: [['method' => 'createAsDraft', 'params' => []]],
        updates: [
            'data.name' => 'Automatic first page',
            $path . '.language_id' => $language->getKey(),
            $path . '.title' => 'Automatic first page',
        ],
    )->assertHasNoFormErrors();

    $translation = Page::query()->where('blueprint_id', $blueprint->getKey())->sole()->translations()->sole();
    expect($translation->title)->toBe('Automatic first page')
        ->and(data_get($translation->meta, 'slug'))->toBe('automatic-first-page');
});

it('keeps an edited manual URL when title and URL are deferred in the same save', function (): void {
    test()->actingAsAdmin();
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $blueprint = Blueprint::factory()->page()->admin('configurator', DefaultPageConfigurator::getKey())->createOne();
    $page = Page::factory()->site($site)->type($blueprint)->createOne(['name' => 'Original title']);
    $translation = $page->translations()->save(Translation::factory()->make([
        'language_id' => $language->getKey(),
        'title' => 'Original title',
        'meta' => ['slug' => 'original-url'],
    ]));
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $path = sprintf('data.translations.record-%s', $translation->getKey());
    $client = SlugEditorClientForTest::update($form->html(), $path . '.meta.slug', 'chosen-edited-url', 'ok', manual: true);
    $form->update(
        calls: [['method' => 'save', 'params' => []]],
        updates: [
            $path . '.title' => 'Updated title',
            $path . '.meta.slug' => $client['slug'],
            $path . '.slug_auto_update_disabled' => $client['manual'],
        ],
    )->assertHasNoFormErrors();

    expect($translation->refresh()->title)->toBe('Updated title')
        ->and(data_get($translation->meta, 'slug'))->toBe('chosen-edited-url');
});

it('saves the original permalink after cancelling an edit', function (string $interaction): void {
    test()->actingAsAdmin();
    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'original-url')->createOne();
    $translation = $page->translation;
    $originalUrl = $page->pageUrl()->where('language_id', $language->getKey())->firstOrFail();
    $originalPublicUrl = $originalUrl->full_url;
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();
    $path = sprintf('data.translations.record-%s', $translation->getKey());
    $client = SlugEditorClientForTest::update($form->html(), $path . '.meta.slug', 'discard-this-url', $interaction, manual: true);

    $form->update(
        calls: [['method' => 'save', 'params' => []]],
        updates: [
            $path . '.title' => 'Updated title',
            $path . '.meta.slug' => $client['slug'],
            $path . '.slug_auto_update_disabled' => $client['manual'],
        ],
    )->assertHasNoFormErrors()
        ->assertNotNotified(__('capell-admin::message.url_changed'));

    expect($translation->refresh()->title)->toBe('Updated title')
        ->and(data_get($translation->meta, 'slug'))->toBe('original-url')
        ->and($originalUrl->refresh()->full_url)->toBe($originalPublicUrl)
        ->and($page->pageUrl()->where('language_id', $language->getKey())->count())->toBe(1);
})->with(['cancel', 'escape']);

it('saves an applied permalink after cancelling a later edit', function (string $interaction): void {
    test()->actingAsAdmin();
    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'original-url')->createOne();
    $translation = $page->translation;
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();
    $path = sprintf('data.translations.record-%s', $translation->getKey());
    $client = SlugEditorClientForTest::sequence($form->html(), $path . '.meta.slug', [
        ['slug' => 'Applied URL', 'interaction' => 'ok'],
        ['slug' => 'discard-this-url', 'interaction' => $interaction],
    ], manual: true);

    $form->update(
        calls: [['method' => 'save', 'params' => []]],
        updates: [
            $path . '.meta.slug' => $client['slug'],
            $path . '.slug_auto_update_disabled' => $client['manual'],
        ],
    )->assertHasNoFormErrors();

    expect(data_get($translation->refresh()->meta, 'slug'))->toBe('applied-url')
        ->and($page->pageUrl()->where('language_id', $language->getKey())->whereNull('type')->value('url'))->toBe('/applied-url');
})->with(['cancel', 'escape']);

it('takes the addresses people use and says what an address can hold', function (string $slug, bool $taken): void {
    test()->actingAsAdmin();
    $language = Language::factory()->createOne();
    $page = Page::factory()->recycle($language)->withTranslations(slug: 'original-url')->createOne();
    $translation = $page->translation;
    $field = sprintf('translations.record-%s.meta.slug', $translation->getKey());

    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->update(calls: [['method' => 'save', 'params' => []]], updates: ['data.' . $field => $slug]);

    $taken
        ? $form->assertHasNoFormErrors()
        : $form->assertHasFormErrors([$field => 'regex'])->assertSee(__('capell-admin::form.page_address_format'));

    expect(data_get($translation->refresh()->meta, 'slug'))->toBe($taken ? $slug : 'original-url');
})->with([
    'plain' => ['about-us_2', true],
    'the home page' => ['/', true],
    'any address below' => ['*', true],
    'nested' => ['about/our-team', true],
    'a file' => ['old-page.html', true],
    'capital letters' => ['About', true],
    'accents and other alphabets' => ['über-uns/日本語', true],
    'encoded' => ['caf%C3%A9', true],
    'a space' => ['about us', false],
    'a sign an address cannot hold' => ['about<us', false],
    'a quote' => ["about'us", false],
    'a double quote' => ['about"us', false],
    'a question mark' => ['about?us', false],
]);
