<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Sites\Pages\CreateSite;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Core\Actions\CreateSiteAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('site');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('edits the footer line visitors see, for each language', function (): void {
    $english = Language::factory()->english()->create();
    $german = Language::factory()->german()->create();
    $site = Site::factory()->language($english)->withTranslations([$english, $german])->create();
    $site->translations->each(fn ($translation) => $translation->update(['meta' => ['footer_copy' => '© :year :name', 'tagline' => 'Kept']]));

    $form = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertSuccessful();
    $items = $form->get('data.translations');

    foreach ($items as $key => $item) {
        expect($item['meta']['footer_copy'])->toBe('© :year :name');
        $form->set(sprintf('data.translations.%s.meta.footer_copy', $key), 'Line ' . $item['language_id']);
    }

    $form->call('save')->assertHasNoFormErrors();

    foreach ([$english, $german] as $language) {
        expect($site->translations()->firstWhere('language_id', $language->id)->meta)
            ->toMatchArray(['footer_copy' => 'Line ' . $language->id, 'tagline' => 'Kept']);
    }
});

it('keeps what the form has no box for, and says that visitors never saw the words of the old box', function (): void {
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create(['meta' => ['footer_content' => 'Open since 1987', 'guided_setup' => ['completed_at' => '2026-12-01']]]);

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertFormFieldDoesNotExist('meta.footer_content')
        ->assertSee(__('capell-admin::generic.footer_copy_never_shown', ['words' => 'Open since 1987']))
        ->fillForm(['meta' => ['phone' => '0123456789']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($site->refresh()->meta)->toMatchArray(['phone' => '0123456789', 'footer_content' => 'Open since 1987', 'guided_setup' => ['completed_at' => '2026-12-01']])
        ->and($site->translation->getMeta('footer_copy'))->not->toBe('Open since 1987');
});

it('forgets the words of the old box when a person asks for that', function (): void {
    $language = Language::factory()->english()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create(['meta' => ['footer_content' => 'Open since 1987', 'phone' => '0123456789']]);
    $said = __('capell-admin::generic.footer_copy_never_shown', ['words' => 'Open since 1987']);

    $form = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertSee($said);
    $box = sprintf('translations.%s.meta.footer_copy', array_key_first($form->get('data.translations')));

    $form->callAction(TestAction::make('forgetEarlierFooterWords')->schemaComponent($box))
        ->assertDontSee($said)
        ->assertDontSee(__('capell-admin::button.forget_these_words'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($site->refresh()->meta)->not->toHaveKey('footer_content')->toHaveKey('phone', '0123456789');
});

it('gives a site made on the create screen the line a new site starts with', function (): void {
    Blueprint::factory()->site()->default()->createOne();
    [$english, $german] = [Language::factory()->english()->createOne(), Language::factory()->german()->createOne()];

    Livewire::test(CreateSite::class)
        ->fillForm([
            'name' => 'Bakery',
            'theme_id' => Theme::factory()->createOne()->getKey(),
            'language_id' => $english->getKey(),
            'languages' => [$german->getKey()],
        ])
        ->goToNextWizardStep()
        ->fillForm(['site_domains' => [
            (string) Str::uuid() => ['url' => 'https://bakery.test', 'language_id' => $english->getKey(), 'default' => true],
        ]])
        ->call('create')
        ->assertHasNoFormErrors();

    $site = Site::query()->where('name', 'Bakery')->sole();

    expect($site->translations()->get()->map(fn (Translation $translation): mixed => $translation->getMeta('footer_copy'))->all())
        ->toBe([CreateSiteAction::FOOTER_LINE, CreateSiteAction::FOOTER_LINE]);
});
