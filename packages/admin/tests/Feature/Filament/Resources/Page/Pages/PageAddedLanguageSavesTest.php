<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\PageSchemaExtender;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Tests\Feature\Filament\Components\Fixtures\TranslatedFieldsTestExtender;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('saves a page again and again after a language was added', function (string $save, bool $hasFieldsOutsideTabs): void {
    test()->actingAsAdmin();

    if ($hasFieldsOutsideTabs) {
        app()->tag([TranslatedFieldsTestExtender::class], PageSchemaExtender::TAG);
    }

    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $page = Page::factory()->site($site)->withTranslations($english)->createOne(['visible_from' => null, 'visible_until' => null]);
    $englishKey = 'record-' . $page->translations()->sole()->getKey();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(TestAction::make('add')->schemaComponent('translations', schema: 'form')->arguments(['language_id' => $french->getKey()]))
        ->assertHasNoFormErrors();
    $newKey = array_key_last($editor->get('data.translations'));
    $openTab = $editor->get('data.activeTab');
    expect($openTab)->toBe(2);

    $editor
        ->set(sprintf('data.translations.%s.title', $newKey), 'Horaires')
        ->set(sprintf('data.translations.%s.content', $newKey), '<p>Ouvert tous les jours.</p>')
        ->set(sprintf('data.translations.%s.meta.summary', $newKey), 'Nos horaires')
        ->call($save)
        ->assertHasNoFormErrors();

    $frenchRow = $page->translations()->where('language_id', $french->getKey())->sole();
    $frenchKey = 'record-' . $frenchRow->getKey();
    expect(array_keys($editor->get('data.translations')))->toBe([$englishKey, $frenchKey])
        ->and($editor->get('data.activeTab'))->toBe($openTab);

    $editor->call($save)->assertHasNoFormErrors();

    $editor
        ->set(sprintf('data.translations.%s.title', $frenchKey), 'Horaires et accès')
        ->call($save)
        ->assertHasNoFormErrors();

    expect(array_keys($editor->get('data.translations')))->toBe([$englishKey, $frenchKey])
        ->and($editor->get('data.activeTab'))->toBe($openTab)
        ->and($page->translations()->withTrashed()->count())->toBe(2)
        ->and($frenchRow->refresh()->title)->toBe('Horaires et accès')
        ->and($frenchRow->content)->toBe('<p>Ouvert tous les jours.</p>')
        ->and(data_get($frenchRow->meta, 'summary'))->toBe('Nos horaires');

    if ($hasFieldsOutsideTabs) {
        $editor->assertSeeHtml(sprintf('data.translations.%s.meta.share_text', $frenchKey))
            ->assertDontSeeHtml(sprintf('data.translations.%s.', $newKey));
    }
})->with([
    'draft' => 'saveAsDraft',
    'publish' => 'saveAndPublish',
])->with([
    'fields in the language tabs' => false,
    'fields outside the language tabs too' => true,
]);

it('saves a site again and again after a language was added', function (): void {
    test()->actingAsAdmin();

    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations($english)->createOne();
    $languages = $site->translations()->count();

    $editor = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->callAction(TestAction::make('add')->schemaComponent('translations', schema: 'form')->arguments(['language_id' => $french->getKey()]));
    $newKey = array_key_last($editor->get('data.translations'));

    $editor
        ->set(sprintf('data.translations.%s.title', $newKey), 'Notre site')
        ->call('save')
        ->assertHasNoFormErrors()
        ->call('save')
        ->assertHasNoFormErrors();

    $frenchRow = $site->translations()->where('language_id', $french->getKey())->sole();

    $editor
        ->set('data.translations.record-' . $frenchRow->getKey() . '.title', 'Notre nouveau site')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($editor->get('data.translations'))->toHaveCount($languages + 1)
        ->and($site->translations()->count())->toBe($languages + 1)
        ->and($frenchRow->refresh()->title)->toBe('Notre nouveau site');
});

it('writes the text that a new language is given the way the editor writes typed text', function (): void {
    test()->actingAsAdmin();

    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();
    $page = Page::factory()->site($site)->withTranslations($english)->createOne(['visible_from' => null, 'visible_until' => null]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(TestAction::make('add')->schemaComponent('translations', schema: 'form')->arguments([
            'language_id' => $french->getKey(),
            'content' => '<p class="intro">Bonjour <span data-made-up="1">à tous</span></p>',
        ]))
        ->assertHasNoFormErrors();
    $newKey = array_key_last($editor->get('data.translations'));

    $editor
        ->set(sprintf('data.translations.%s.title', $newKey), 'Horaires')
        ->set(sprintf('data.translations.%s.meta.summary', $newKey), 'Nos horaires')
        ->call('saveAndPublish')
        ->assertHasNoFormErrors();

    expect($page->translations()->where('language_id', $french->getKey())->sole()->content)->toBe('<p>Bonjour à tous</p>');
});
