<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('shows no site or language control on a one-site, one-language install', function (): void {
    // Catches: site and language filters, or the Languages column in the column menu, offered with nothing to choose between.
    Site::factory()->language(Language::factory()->english()->createOne())->createOne();

    Livewire::test(ListPages::class)
        ->assertOk()
        ->assertTableFilterHidden('site_id')
        ->assertTableFilterHidden('filter')
        ->assertTableFilterHidden('missing_translation')
        ->assertTableColumnHidden('translations.language')
        ->assertDontSee(__('capell-admin::filter.missing_translation'));
});

it('shows the site filter once there is a second site', function (): void {
    $english = Language::factory()->english()->createOne();
    Site::factory()->language($english)->count(2)->create();

    Livewire::test(ListPages::class)
        ->assertTableFilterVisible('site_id')
        ->assertTableFilterHidden('filter')
        ->assertTableFilterHidden('missing_translation');
});

it('shows the language filters and column once a site has a second language', function (): void {
    $english = Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->createOne();
    $site->translations()->delete();
    Translation::factory()->translatable($site)->language($english)->createOne(['title' => 'Site in English']);
    Translation::factory()->translatable($site)->language(Language::factory()->french()->createOne())->createOne(['title' => 'Site en français']);

    $table = Livewire::test(ListPages::class)
        ->assertTableFilterHidden('site_id')
        ->assertTableFilterVisible('filter')
        ->assertTableFilterVisible('missing_translation')
        ->assertTableColumnVisible('translations.language')
        ->instance();

    // On without anybody turning it on: the owner of such a site would not look for it in the column menu.
    expect($table->isTableColumnToggledHidden('translations.language'))->toBeFalse();
});
