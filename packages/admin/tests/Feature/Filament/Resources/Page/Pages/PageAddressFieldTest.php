<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\SlugInput;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @return array{Page, Language} */
function homePageInOneOfTwoLanguages(): array
{
    $english = Language::factory()->createOne(['default' => true]);
    $french = Language::factory()->createOne(['default' => false]);
    $site = Site::factory()->language($english)->withTranslations([$english, $french])->createOne();

    return [Page::factory()->site($site)->home()->withTranslations($english, ['title' => 'Welcome'], slug: '/')->createOne(['meta' => null]), $french];
}

it('lets the address be changed, whether or not visitors can open the page type', function (?bool $accessible): void {
    $type = Blueprint::factory()->page()->createOne(['meta' => array_filter(['accessible' => $accessible], static fn (?bool $set): bool => $set !== null)]);
    $page = Page::factory()->site(Site::factory()->withTranslations()->createOne())->for($type, 'blueprint')->withTranslations()->createOne();

    $schema = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->instance()->getSchema('form');
    $address = collect($schema?->getFlatComponents(withActions: false, withHidden: true))
        ->first(static fn (mixed $component): bool => $component instanceof SlugInput);
    assert($address instanceof SlugInput);

    expect($address->getReadOnly())->toBeFalse();
})->with(['never saved' => [null], 'saved unchanged' => [true], 'closed' => [false]]);

it('offers a new language the start of its own address on the home page', function (): void {
    [$home, $french] = homePageInOneOfTwoLanguages();

    $livewire = Livewire::test(EditPage::class, ['record' => $home->getRouteKey()])
        ->callAction(TestAction::make('add')->schemaComponent('translations', schema: 'form')->arguments(['language_id' => $french->id]));
    $key = collect($livewire->get('data.translations'))->search(fn (array $translation): bool => (int) ($translation['language_id'] ?? 0) === $french->id);

    $livewire->assertSet('data.translations.' . $key . '.meta.slug', '/')
        ->set('data.translations.' . $key . '.title', 'Bienvenue')
        ->assertSet('data.translations.' . $key . '.meta.slug', '/')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($home->pageUrls()->where('language_id', $french->id)->value('url'))->toBe('/');
});

it('saves the home page without a language that was opened and left empty', function (): void {
    [$home, $french] = homePageInOneOfTwoLanguages();

    Livewire::test(EditPage::class, ['record' => $home->getRouteKey()])
        ->callAction(TestAction::make('add')->schemaComponent('translations', schema: 'form')->arguments(['language_id' => $french->id]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($home->translations()->count())->toBe(1);
});

it('lets a page keep its address beside its own copy, and no other page', function (bool $isItsOwnCopy): void {
    $language = Language::factory()->createOne(['default' => true]);
    $site = Site::factory()->language($language)->withTranslations($language)->createOne();
    $page = Page::factory()->site($site)->withTranslations($language, ['title' => 'Prices'], slug: 'prices')->createOne();

    // An extension keeps the copy of a page as a row of its own, with the uuid of the page.
    $other = Page::factory()->site($site)->createOne($isItsOwnCopy ? ['uuid' => $page->uuid] : []);
    $other->translations()->make(['language_id' => $language->id, 'title' => 'Prices', 'meta' => ['slug' => 'prices']])->saveQuietly();

    $livewire = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Prices of today')->call('save');

    $isItsOwnCopy
        ? $livewire->assertHasNoFormErrors()
        : $livewire->assertSee(__('capell-admin::form.slug_taken'));

    expect($page->refresh()->name === 'Prices of today')->toBe($isItsOwnCopy);
})->with(['its own copy' => [true], 'another page' => [false]]);
