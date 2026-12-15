<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * An English page with every translatable field filled, and its Welsh translation with the
 * given meta values; any meta key not given is translated.
 *
 * @param  array<string, string>  $welshMeta
 */
function translationCompletenessPage(array $welshMeta = [], ?Language $translated = null): Page
{
    $english = Language::factory()->english()->createOne();
    $welsh = $translated ?? Language::factory()->forCountry('Cymraeg', 'cy', 'cy', 'gb-wls', 2)->createOne();
    $site = Site::factory()->language($english)->createOne();
    $page = Page::factory()->site($site)->createOne(['name' => 'Opening times']);
    $page->translations()->forceDelete();

    Translation::factory()->translatable($page)->language($english)->createOne([
        'title' => 'Opening times',
        'content' => '<p>We are open every day.</p>',
        'meta' => ['hero' => '<p>Visit us</p>', 'summary' => 'When we are open', 'label' => 'Hours', 'link_text' => 'See the hours', 'title' => 'Opening times | Example', 'keywords' => 'opening, hours', 'description' => 'Our opening times for every day of the week.'],
    ]);
    Translation::factory()->translatable($page)->language($welsh)->createOne([
        'title' => 'Oriau agor',
        'content' => '<p>Rydym ar agor bob dydd.</p>',
        'meta' => [...['hero' => '<p>Dewch i ymweld</p>', 'summary' => 'Pryd rydym ar agor', 'label' => 'Oriau', 'link_text' => 'Gweld yr oriau', 'title' => 'Oriau agor | Enghraifft', 'keywords' => 'oriau, agor', 'description' => 'Ein horiau agor ar gyfer pob diwrnod o’r wythnos.'], ...$welshMeta],
    ]);

    return $page;
}

/** @return array{label: ?string, color: string, tooltip: string}|null the Welsh tab's badge on the page editor */
function welshTabBadge(Page $page): ?array
{
    $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->instance()->form;
    throw_unless($form instanceof Schema, LogicException::class, 'Expected the page form.');
    $repeater = $form->getComponent(static fn (Component $component): bool => $component instanceof TranslationsRepeater, withHidden: true);
    throw_unless($repeater instanceof TranslationsRepeater, LogicException::class, 'Expected the translations repeater.');

    foreach ($repeater->getItems() as $uuid => $item) {
        $record = $item->getRecord();
        if ($record instanceof Translation && $record->language->code === 'cy') {
            /** @var array{label: ?string, color: string, tooltip: string}|null */
            return $repeater->getItemBadge($uuid);
        }
    }

    throw new LogicException('Expected a Welsh tab.');
}

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('shows a Welsh page as incomplete while its meta description is still empty', function (): void {
    $badge = welshTabBadge(translationCompletenessPage(['description' => '']));

    expect($badge['label'] ?? '')->toMatch('/^\d+%/');
    expect((int) ($badge['label'] ?? '100'))->toBeLessThan(100);
});

it('counts the meta title on its own, not as the page title', function (): void {
    $badge = welshTabBadge(translationCompletenessPage(['title' => '']));

    expect($badge['label'] ?? '')->toMatch('/^\d+%/');
});

// Hero text comes from the hero package's editor, a container with ->statePath('meta') like these;
// GetFlatComponentKeysActionTest covers that shape without the package.
it('counts the summary, label and link text', function (string $key): void {
    $badge = welshTabBadge(translationCompletenessPage([$key => '']));

    expect($badge['label'] ?? '')->toMatch('/^\d+%/');
})->with(['summary', 'label', 'link_text']);

it('shows no badge or notice on a Welsh tab once every field, meta included, is translated', function (): void {
    expect(welshTabBadge(translationCompletenessPage()))->toBeNull();
});

it('explains the Welsh percentage as a bullet under the tabs', function (): void {
    $page = translationCompletenessPage(['title' => '']);
    $percent = (int) (welshTabBadge($page)['label'] ?? '0');

    expect($percent)->toBeGreaterThan(0)->toBeLessThan(100);

    $this->get(EditPage::getUrl(['record' => $page]))
        ->assertOk()
        ->assertSee('fi-callout', escape: false)
        ->assertSee('<li>' . e(__('capell-admin::generic.translation_incomplete_meta_title_info', ['percent' => $percent])) . '</li>', escape: false);
});

it('lists the empty fields inside the incomplete tab and nowhere on a complete one', function (): void {
    $page = translationCompletenessPage(['description' => '', 'keywords' => '']);

    $this->get(EditPage::getUrl(['record' => $page]))
        ->assertOk()
        ->assertSee('<li>Meta Description</li>', escape: false)
        ->assertSee('<li>Meta Keywords</li>', escape: false);

    $complete = translationCompletenessPage();

    $this->get(EditPage::getUrl(['record' => $complete]))
        ->assertOk()
        ->assertDontSee('<li>Meta Description</li>', escape: false);
});

it('sets the writing direction of each language tab from its language', function (): void {
    $arabic = Language::factory()->forCountry('العربية', 'ar', 'ar', 'sa', 2)->createOne();
    $page = translationCompletenessPage([], $arabic);

    $html = $this->get(EditPage::getUrl(['record' => $page]))->assertOk()->getContent();

    expect($html)->toMatch('/dir="rtl"[^>]*role="tabpanel"|role="tabpanel"[^>]*dir="rtl"/')
        ->and($html)->toMatch('/dir="ltr"[^>]*role="tabpanel"|role="tabpanel"[^>]*dir="ltr"/');
});
