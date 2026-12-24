<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Enums\PageTranslationSchemaHookEnum;
use Capell\Admin\Filament\Components\Forms\TranslatedFields;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Feature\Filament\Components\Fixtures\TranslatedFieldsTestExtender;
use Capell\Admin\Tests\Feature\Filament\Components\Fixtures\TranslationRepeaterFieldTestExtender;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/** @return array{Page, Translation, Translation} */
function translatedFieldsPage(string $welshShareText = 'Rhannwch ein horiau'): array
{
    $english = Language::factory()->english()->createOne();
    $welsh = Language::factory()->forCountry('Cymraeg', 'cy', 'cy', 'gb-wls', 2)->createOne();
    $site = Site::factory()->language($english)->createOne();
    $page = Page::factory()->site($site)->createOne(['name' => 'Opening times']);
    $page->translations()->forceDelete();

    $englishTranslation = Translation::factory()->translatable($page)->language($english)->createOne([
        'title' => 'Opening times',
        'content' => '<p>We are open every day.</p>',
        'meta' => ['share_text' => 'Share our hours'],
    ]);
    $welshTranslation = Translation::factory()->translatable($page)->language($welsh)->createOne([
        'title' => 'Oriau agor',
        'content' => '<p>Rydym ar agor bob dydd.</p>',
        'meta' => ['share_text' => $welshShareText],
    ]);

    return [$page, $englishTranslation, $welshTranslation];
}

function translatedFieldsEditor(Page $page): Testable
{
    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
}

function translatedFieldsRepeater(Testable $editor): TranslationsRepeater
{
    $form = $editor->instance()->form;
    throw_unless($form instanceof Schema, LogicException::class, 'Expected the page form.');
    $repeater = $form->getComponent(static fn (Component $component): bool => $component instanceof TranslationsRepeater, withHidden: true);
    throw_unless($repeater instanceof TranslationsRepeater, LogicException::class, 'Expected the translations repeater.');

    return $repeater;
}

beforeEach(function (): void {
    test()->actingAsAdmin();
    app()->tag([TranslatedFieldsTestExtender::class], PageSchemaExtender::TAG);
});

it('saves a per-language field edited outside the language tabs with that language only', function (): void {
    [$page, $english, $welsh] = translatedFieldsPage();

    translatedFieldsEditor($page)
        ->set('data.translations.record-' . $welsh->getKey() . '.meta.share_text', 'Rhannwch yr oriau newydd')
        ->call('save')
        ->assertHasNoErrors();

    expect($welsh->refresh()->meta['share_text'] ?? null)->toBe('Rhannwch yr oriau newydd')
        ->and($english->refresh()->meta['share_text'] ?? null)->toBe('Share our hours');
});

it('applies the field rules to each language edited outside the language tabs', function (): void {
    [$page, , $welsh] = translatedFieldsPage();

    translatedFieldsEditor($page)
        ->set('data.translations.record-' . $welsh->getKey() . '.meta.share_text', str_repeat('a', 41))
        ->call('save')
        ->assertHasErrors(['data.translations.record-' . $welsh->getKey() . '.meta.share_text']);

    expect($welsh->refresh()->meta['share_text'] ?? null)->toBe('Rhannwch ein horiau');
});

it('keeps a language with a field error shown while another language tab is chosen', function (): void {
    [$page, , $welsh] = translatedFieldsPage();

    translatedFieldsEditor($page)
        ->set('data.activeTab', 1)
        ->set('data.translations.record-' . $welsh->getKey() . '.meta.share_text', str_repeat('a', 41))
        ->call('save')
        ->assertSeeHtml('(activeTab === 1)')
        ->assertDontSeeHtml('(activeTab === 2)');
});

it('renders the field once per language, shown only for the language tab chosen in the content', function (): void {
    [$page, $english, $welsh] = translatedFieldsPage();

    translatedFieldsEditor($page)
        ->assertSeeHtml('data.translations.record-' . $english->getKey() . '.meta.share_text')
        ->assertSeeHtml('data.translations.record-' . $welsh->getKey() . '.meta.share_text')
        ->assertSeeHtml('(activeTab === 1)')
        ->assertSeeHtml('(activeTab === 2)');
});

it("counts a per-language field edited outside the language tabs in that language's percentage", function (): void {
    [$page, , $welsh] = translatedFieldsPage(welshShareText: '');

    $badge = translatedFieldsRepeater(translatedFieldsEditor($page))->getItemBadge('record-' . $welsh->getKey());

    expect(is_array($badge) ? $badge['label'] : null)->toMatch('/^\d+%/');
});

it('saves a per-language field typed outside the tabs for a language added before the first save', function (): void {
    $english = Language::factory()->english()->createOne();
    $welsh = Language::factory()->forCountry('Cymraeg', 'cy', 'cy', 'gb-wls', 2)->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $welsh])->createOne();
    $page = Page::factory()->site($site)->withTranslations($english)->createOne();

    $editor = translatedFieldsEditor($page)
        ->callAction(TestAction::make('add')->schemaComponent('translations', schema: 'form')->arguments(['language_id' => $welsh->id]));
    $welshKey = collect($editor->get('data.translations'))->search(fn (array $item): bool => (int) ($item['language_id'] ?? 0) === $welsh->id);
    expect($welshKey)->toBeString();

    $editor->assertSeeHtml('data.translations.' . $welshKey . '.meta.share_text')
        ->set('data.translations.' . $welshKey . '.title', 'Oriau agor')
        ->set('data.translations.' . $welshKey . '.meta.share_text', 'Rhannwch ein horiau')
        ->call('save')
        ->assertHasNoFormErrors();

    $saved = $page->translations()->where('language_id', $welsh->id)->sole();
    expect($saved->meta['share_text'] ?? null)->toBe('Rhannwch ein horiau');
});

it('keeps translation meta that no field edits when the page is saved', function (): void {
    [$page, , $welsh] = translatedFieldsPage();
    $welsh->forceFill(['meta' => [...($welsh->meta ?? []), 'imported_note' => 'Kept from the import']])->save();

    translatedFieldsEditor($page)
        ->set('data.translations.record-' . $welsh->getKey() . '.title', 'Oriau agor newydd')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($welsh->refresh()->meta['imported_note'] ?? null)->toBe('Kept from the import')
        ->and($welsh->title)->toBe('Oriau agor newydd');
});

it('leaves translation meta exactly as stored when the page is saved without changing it', function (): void {
    [$page, , $welsh] = translatedFieldsPage();
    $stored = $welsh->refresh()->meta;

    translatedFieldsEditor($page)
        ->set('data.translations.record-' . $welsh->getKey() . '.title', 'Oriau agor newydd')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($welsh->refresh()->meta)->toBe($stored);
});

it('stores null when an editor clears a translated meta value', function (): void {
    [$page, , $welsh] = translatedFieldsPage();

    translatedFieldsEditor($page)
        ->set('data.translations.record-' . $welsh->getKey() . '.meta.share_text', '')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($welsh->refresh()->meta)->toHaveKey('share_text')
        ->and(data_get($welsh->meta, 'share_text'))->toBeNull();
});

it('clears a meta field bound inside the translation when the editor empties it', function (?string $cleared): void {
    [$page, , $welsh] = translatedFieldsPage();
    $welsh->forceFill(['meta' => [...($welsh->meta ?? []), 'description' => 'Ein horiau agor.']])->save();

    translatedFieldsEditor($page)
        ->set('data.translations.record-' . $welsh->getKey() . '.meta.description', $cleared)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($welsh->refresh()->meta)->toHaveKey('description')
        ->and(data_get($welsh->meta, 'description'))->toBeNull();
})->with(['an empty string' => [''], 'null' => [null]]);

it("counts a repeater inside each translation in that language's percentage", function (array $welshQuestions, bool $complete): void {
    app()->tag([TranslationRepeaterFieldTestExtender::class], PageSchemaExtender::TAG);
    [$page, $english, $welsh] = translatedFieldsPage();
    $english->forceFill(['meta' => [...($english->meta ?? []), 'questions' => [['question' => 'When are you open?']]]])->save();
    $welsh->forceFill(['meta' => [...($welsh->meta ?? []), 'questions' => $welshQuestions]])->save();

    $badge = translatedFieldsRepeater(translatedFieldsEditor($page))->getItemBadge('record-' . $welsh->getKey());

    $complete
        ? expect($badge)->toBeNull()
        : expect(is_array($badge) ? $badge['label'] : null)->toMatch('/^\d+%/');
})->with([
    'no questions translated' => [[], false],
    'every question translated' => [[['question' => 'Pryd ydych chi ar agor?']], true],
]);

it('builds the fields once per language when they are given as a closure', function (): void {
    $calls = 0;
    $extender = new class($calls) implements PageSchemaExtender
    {
        public function __construct(private int &$calls) {}

        public function extendRelationManagers(Model $record, array $relationManagers): array
        {
            return $relationManagers;
        }

        public function extendTabs(Schema $configurator, array $tabs): array
        {
            $tabs[] = Tab::make('Sharing')->schema([
                TranslatedFields::for('meta')->fields(function (): array {
                    $this->calls++;

                    return [TextInput::make('share_text')];
                }),
            ]);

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
    app()->forgetInstance(TranslatedFieldsTestExtender::class);
    app()->bind(TranslatedFieldsTestExtender::class, fn (): PageSchemaExtender => $extender);
    [$page, $english, $welsh] = translatedFieldsPage();

    translatedFieldsEditor($page)
        ->assertSeeHtml('data.translations.record-' . $english->getKey() . '.meta.share_text')
        ->assertSeeHtml('data.translations.record-' . $welsh->getKey() . '.meta.share_text')
        ->set('data.translations.record-' . $welsh->getKey() . '.meta.share_text', 'Rhannwch yr oriau newydd')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($calls)->toBeGreaterThanOrEqual(2)
        ->and($welsh->refresh()->meta['share_text'] ?? null)->toBe('Rhannwch yr oriau newydd');
});

it('keeps a place for an empty field after a save, so words typed during the save have somewhere to stay', function (): void {
    [$page, $english] = translatedFieldsPage();
    $meta = 'data.translations.record-' . $english->getKey() . '.meta';

    $editor = translatedFieldsEditor($page)->set($meta . '.share_text', '')->call('save')->assertHasNoErrors();

    expect($editor->get($meta))->toHaveKeys(['share_text', 'summary', 'description']);
});

it('answers a save in the shape it was sent, so the browser keeps words typed meanwhile', function (string $save): void {
    [$page, $english] = translatedFieldsPage();
    $row = 'data.translations.record-' . $english->getKey();

    $editor = translatedFieldsEditor($page)
        ->set($row . '.title', 'Our ')
        ->set($row . '.meta.keywords', '')
        ->set($row . '.meta.summary', 'First summary');
    $sent = $editor->get($row . '.meta');

    $editor->call($save)->assertHasNoErrors();

    expect($editor->get($row . '.title'))->toBe('Our ')
        ->and($editor->get($row . '.meta.keywords'))->toBe('')
        ->and(array_slice(array_keys($editor->get($row . '.meta')), 0, count($sent)))->toBe(array_keys($sent))
        ->and($english->refresh()->title)->toBe('Our')
        ->and($english->meta['summary'] ?? null)->toBe('First summary');
})->with(['save', 'saveAndPublish', 'saveFormOnly']);
