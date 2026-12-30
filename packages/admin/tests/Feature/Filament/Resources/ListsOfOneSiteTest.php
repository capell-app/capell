<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\PageUrls\Pages\ManagePageUrls;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

dataset('lists with a site or language filter', [
    'page addresses' => [ManagePageUrls::class, ['site_id', 'language_id']],
    'redirects' => [ManageRedirects::class, ['site_id', 'language_id']],
    'layouts' => [ListLayouts::class, ['site_id']],
]);

it('offers no site or language filter on a one-site, one-language install', function (string $list, array $filters): void {
    Site::factory()->language(Language::factory()->english()->createOne())->createOne();

    $component = Livewire::test($list)->assertOk();

    foreach ($filters as $filter) {
        $component->assertTableFilterHidden($filter);
    }
})->with('lists with a site or language filter');

it('offers them once there is a second site and a second language', function (string $list, array $filters): void {
    $english = Language::factory()->english()->createOne();
    Site::factory()->language($english)->createOne();
    $site = Site::factory()->language($english)->createOne();
    $site->translations()->delete();
    Translation::factory()->translatable($site)->language($english)->createOne(['title' => 'Site in English']);
    Translation::factory()->translatable($site)->language(Language::factory()->french()->createOne())->createOne(['title' => 'Site en français']);

    $component = Livewire::test($list)->assertOk();

    foreach ($filters as $filter) {
        $component->assertTableFilterVisible($filter);
    }
})->with('lists with a site or language filter');
