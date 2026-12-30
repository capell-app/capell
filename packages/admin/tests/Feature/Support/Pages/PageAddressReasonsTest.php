<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
});

function siteWithAddress(): Site
{
    return Site::factory()->withTranslations(siteDomainData: ['scheme' => 'https', 'domain' => 'shop.test', 'path' => null])->createOne();
}

function pageAt(Site $site, string $name, ?string $address, bool $isOn = true): Page
{
    $page = Page::factory()->site($site)->createOne(['name' => $name, 'visible_from' => now()->subDay(), 'visible_until' => null]);
    $page->pageUrls()->forceDelete();

    if ($address !== null) {
        PageUrl::factory()->page($page)->site($site)->language($site->language)->createOne(['url' => $address, 'status' => $isOn, 'type' => null]);
    }

    return $page->refresh();
}

it('says why visitors cannot open a page', function (Closure $given, ?string $reason): void {
    $site = siteWithAddress();
    $page = $given($site);

    app()->forgetScopedInstances();
    $state = ResolvePageAvailabilityStateAction::run($page->refresh())->state();

    expect($state?->label)->toBe($reason);
})->with([
    'nothing is wrong' => [static fn (Site $site): Page => pageAt($site, 'Prices', '/prices'), null],
    'another page has the address' => [static function (Site $site): Page {
        pageAt($site, 'Home', '/');

        return pageAt($site, 'Old home', '/', false);
    }, '“/” belongs to “Home”'],
    'the page of another site with the same address is no reason' => [static function (Site $site): Page {
        pageAt(Site::factory()->withTranslations()->createOne(), 'Their home', '/');

        return pageAt($site, 'Old home', '/', false);
    }, 'Address switched off'],
    'a screen of the application answers' => [static function (Site $site): Page {
        Route::get('trust', static fn (): string => 'Built in')->name('own.trust');

        return pageAt($site, 'Trust', '/trust', false);
    }, '“/trust” is taken'],
    'it is switched off' => [static fn (Site $site): Page => pageAt($site, 'Prices', '/prices', false), 'Address switched off'],
    'it has none' => [static fn (Site $site): Page => pageAt($site, 'Prices', null), 'No address yet'],
    'the site has no domain' => [static function (Site $site): Page {
        SiteDomain::query()->where('site_id', $site->id)->update(['status' => false]);

        return pageAt($site, 'Prices', '/prices');
    }, 'Site has no domain'],
]);

it('explains it in the page form, with the way to the other page', function (): void {
    $site = siteWithAddress();
    $home = pageAt($site, 'Home', '/');
    $old = pageAt($site, 'Old home', '/', false);

    Livewire::test(EditPage::class, ['record' => $old->getRouteKey()])
        ->assertSee('Visitors who open “/” see “Home” and not this page.')
        ->assertSeeHtml('href="' . EditPage::getUrl(['record' => $home]) . '"');
});

it('links an address in the list only when it opens this page', function (): void {
    $site = siteWithAddress();
    pageAt($site, 'Home', '/');
    pageAt($site, 'Prices', '/prices');
    pageAt($site, 'Old prices', '/prices', false);

    $html = Livewire::test(ListPages::class)->assertSee('“/prices” belongs to “Prices”')->html();

    // The address under the title and the button that visits it, both of the page that answers there.
    expect(substr_count($html, 'href="https://shop.test/prices"'))->toBe(2);
});

it('asks no more of the database for more pages that cannot be opened', function (): void {
    $site = siteWithAddress();
    pageAt($site, 'Home', '/');
    $addTwo = static function (int $number) use ($site): void {
        pageAt($site, 'Copy ' . $number, '/', false);
        pageAt($site, 'Off ' . $number, '/off-' . $number, false);
    };
    $queries = static function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListPages::class)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $addTwo(1);
    $queries();
    $few = $queries();
    $addTwo(2);
    $addTwo(3);

    expect($queries())->toBe($few);
});
