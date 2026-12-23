<?php

declare(strict_types=1);

use Capell\Admin\Enums\CacheEnum;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Support\Loader\LanguageLoader;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function siteEditTranslations(Site $site): TranslationsRepeater
{
    Cache::forget(CacheEnum::LanguageTotal->value);

    $page = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->instance();
    throw_unless($page instanceof EditSite, RuntimeException::class, 'Expected the Site edit page.');

    $repeater = array_find(
        $page->form->getFlatComponents(withHidden: true),
        static fn (mixed $component): bool => $component instanceof TranslationsRepeater,
    );
    throw_unless($repeater instanceof TranslationsRepeater, RuntimeException::class, 'Site edit must offer its translations.');

    return $repeater;
}

it('shows the translation fields without language tabs on a site with one language', function (): void {
    $site = Site::factory()->withTranslations()->createOne();

    expect(Language::query()->count())->toBe(1)
        ->and(siteEditTranslations($site)->getView())->toBe('capell-admin::components.schemas.repeater-tabs-minimal');
});

it('keeps the language tabs when the site has more than one language', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    Language::factory()->createOne();

    expect(Language::query()->count())->toBe(2)
        ->and(siteEditTranslations($site)->getView())->not->toBe('capell-admin::components.schemas.repeater-tabs-minimal');
});

it('brings the language tabs back as soon as a second language is added, and drops them when it is removed', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    Cache::forget(CacheEnum::LanguageTotal->value);
    LanguageLoader::getTotalLanguages();

    $second = Language::factory()->createOne();

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->assertDontSeeHtml('fi-fo-repeater-minimal');

    $second->delete();

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtml('fi-fo-repeater-minimal');
});

it('draws the single-language translation fields in place, without pinning them to the top of the page', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    Cache::forget(CacheEnum::LanguageTotal->value);

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSuccessful()
        ->assertSeeHtml('fi-fo-repeater-minimal')
        ->assertDontSeeHtml('sticky top-16');
});

it('lines the fields up with the rest of the form when there is one language, and keeps the box round the tabs when there are more', function (int $languages): void {
    $site = Site::factory()->withTranslations()->createOne();
    Language::factory()->count($languages - 1)->create();
    Cache::forget(CacheEnum::LanguageTotal->value);

    $html = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertSuccessful()->html();

    if ($languages === 1) {
        expect($html)->toMatch('/class="[^"]*fi-fo-repeater-minimal/')
            // No padding of its own, and not the look of a box, before or after the marker class.
            ->and($html)->not->toMatch('/class="(?=[^"]*fi-fo-repeater-minimal)[^"]*(?<=[\s"])(p|px|ps)-\d/')
            ->and($html)->not->toMatch('/class="(?=[^"]*fi-fo-repeater-minimal)[^"]*fi-contained/');

        return;
    }

    expect($html)->toMatch('/class="[^"]*fi-sc-tabs[^"]*fi-contained/')
        ->and($html)->not->toContain('fi-fo-repeater-minimal');
})->with(['one language' => 1, 'two languages' => 2]);
