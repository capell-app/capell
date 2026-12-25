<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config(['cache.default' => 'array', 'capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();
    $this->site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->createOne();
});

function redirectFromOldAddress(string $from, string $to = '/stoves'): PageUrl
{
    return PageUrl::factory()->manualRedirect()->site(test()->site)->language(test()->site->language)
        ->createOne(['url' => $from, 'target_url' => $to, 'status' => true]);
}

it('follows a redirect from an address that ends like a file', function (string $from): void {
    redirectFromOldAddress($from);

    $this->get('http://localhost' . $from)->assertStatus(301)->assertRedirect('/stoves');
})->with(['/shop/ashdown-5.htm', '/shop/item.php', '/about.asp', '/about.aspx', '/leaflets/stoves.pdf', '/OLD.PDF']);

it('still answers "not found" without a redirect, or with one that is off', function (): void {
    redirectFromOldAddress('/off.php')->update(['status' => false]);

    $this->get('http://localhost/off.php')->assertNotFound();
    $this->get('http://localhost/nothing.pdf')->assertNotFound();
});

it('shows no page at such an address, only a redirect', function (): void {
    Page::factory()->site($this->site)->withTranslations(data: ['title' => 'Leaflet'], slug: 'leaflet')->published()->createOne(['meta' => null])
        ->pageUrls()->whereNull('type')->firstOrFail()->forceFill(['url' => '/leaflet.pdf'])->saveQuietly();

    $this->get('http://localhost/leaflet.pdf')->assertNotFound();
});

it('finds a redirect that is made after the address was asked for', function (): void {
    $this->get('http://localhost/later.php')->assertNotFound();
    redirectFromOldAddress('/later.php');

    $this->get('http://localhost/later.php')->assertStatus(301);
});

it("leaves other methods, and the files of a site's look, as they are", function (): void {
    redirectFromOldAddress('/shop/item.php');
    redirectFromOldAddress('/build/app.js');
    $this->post('http://localhost/shop/item.php')->assertNotFound();

    DB::enableQueryLog();
    foreach (['/build/app.js', '/build/app.css', '/logo.png', '/font.woff2'] as $file) {
        $this->get('http://localhost' . $file)->assertNotFound();
    }

    expect(DB::getQueryLog())->toBe([]);
});

it('asks the database for a missing address once in a while, not on every visit', function (): void {
    $this->get('http://localhost/first.php')->assertNotFound();
    DB::enableQueryLog();
    $this->get('http://localhost/wp-login.php')->assertNotFound();
    $first = count(DB::getQueryLog());
    DB::flushQueryLog();
    $this->get('http://localhost/wp-login.php')->assertNotFound();

    expect($first)->toBeLessThanOrEqual(2)->and(DB::getQueryLog())->toBe([]);
});
