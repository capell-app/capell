<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Feature\Filament\Components\Fixtures\TranslatedFieldsTestExtender;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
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
