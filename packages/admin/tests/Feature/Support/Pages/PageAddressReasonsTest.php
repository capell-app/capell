<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Filament\Components\Forms\Page\ParentSelect;
use Capell\Admin\Filament\Components\Forms\PageMorphToOptionSelect;
use Capell\Admin\Filament\Components\Forms\PageSelect;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Support\Diagnostics\PagesOutOfReachSiteHealthReportExtender;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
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
    'the site has a domain for another language only' => [static function (Site $site): Page {
        SiteDomain::query()->where('site_id', $site->id)->update(['language_id' => Language::factory()->createOne()->id]);

        return pageAt($site, 'Preise', '/preise');
    }, 'No domain for its language'],
    'only an old address is on' => [static function (Site $site): Page {
        $page = pageAt($site, 'Prices', '/prices', false);
        PageUrl::factory()->page($page)->site($site)->language($site->language)->createOne(['url' => '/old-prices', 'status' => true, 'type' => UrlTypeEnum::Redirect]);

        return $page->refresh();
    }, 'Address switched off'],
]);

it('says that nobody sees the page that holds the address', function (): void {
    $site = siteWithAddress();
    pageAt($site, 'New home', '/')->update(['visible_from' => now()->addYear()]);
    $state = ResolvePageAvailabilityStateAction::run(pageAt($site, 'Old home', '/', false))->state();

    expect($state?->description)->toContain('which visitors cannot see now')->not->toContain('see “New home”');
});

it('names on Site health the published pages nobody can open, with the same reason', function (): void {
    $site = siteWithAddress();
    pageAt($site, 'Home', '/');
    pageAt($site, 'Old home', '/', false);
    pageAt($site, 'Draft', null)->update(['visible_from' => now()->addYear()]);
    pageAt($site, 'Only for the team', null)->update(['blueprint_id' => Blueprint::factory()->page()->createOne(['meta' => ['accessible' => false]])->id]);

    $other = pageAt(Site::factory()->withTranslations()->createOne(), 'Elsewhere', null);

    $checks = static fn (?int $siteId): array => collect(resolve(PagesOutOfReachSiteHealthReportExtender::class)->sectionsForSite($siteId))
        ->flatMap(static fn (DiagnosticSectionData $section): array => $section->checks)
        ->map(static fn (DiagnosticCheckData $check): array => [$check->label, $check->detail])
        ->all();

    expect($checks($site->id))->toHaveCount(1)
        ->and($checks($site->id)[0][0])->toContain('Old home')
        ->and($checks($site->id)[0][1])->toContain('see “Home” and not this page')
        ->and($checks($other->site_id))->toHaveCount(1)
        ->and($checks(null))->toHaveCount(2);

    Livewire::test(SiteHealthPage::class)->set('selectedSiteId', $site->id)->assertSee('Visitors cannot open “Old home”');
});

it('asks no more of the database for more pages to choose from', function (Closure $options): void {
    $site = siteWithAddress();
    $queries = static function () use ($options): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $options();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    pageAt($site, 'Prices', '/prices');
    pageAt($site, 'Off', '/off', false);
    $queries();
    $few = $queries();

    foreach (range(1, 6) as $number) {
        pageAt($site, 'Page ' . $number, '/off-' . $number, $number % 2 === 0);
    }

    expect($queries())->toBe($few);
})->with([
    'the page chooser' => [static fn (): array => new ReflectionMethod(PageSelect::class, 'getPageOptions')->invoke(PageSelect::make('page_id'))],
    'the parent chooser' => [static fn (): array => new ReflectionMethod(ParentSelect::class, 'getPageOptions')->invoke(ParentSelect::make('parent_id')->modifySelectOptionsQueryUsing(null))],
    'the chooser beside other kinds' => [static fn (): array => new ReflectionMethod(PageMorphToOptionSelect::class, 'getPageOptions')->invoke(PageMorphToOptionSelect::make(Page::class), Page::query(), 'name')],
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
