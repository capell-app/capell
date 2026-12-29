<?php

declare(strict_types=1);

use Capell\Core\Actions\SlowPages\ListSlowPagesAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\SlowPages\RequestMeter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();
    resolve(RequestMeter::class)->listen(resolve(Dispatcher::class));
    $this->site = Site::factory()->withTranslations(siteDomainData: ['domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true])->create();
});

it('names a slow page of the site, with its own address and without what the visitor added', function (): void {
    Page::factory()->site($this->site)->published()->withTranslations(slug: 'opening-hours')->create(['name' => 'Opening hours']);

    $this->call('GET', 'http://localhost/opening-hours?q=private-words', server: ['REQUEST_TIME_FLOAT' => microtime(true) - 3])->assertOk();

    $pages = resolve(ListSlowPagesAction::class)->forSite($this->site->getKey());

    expect($pages)->toHaveCount(1)
        ->and($pages[0]->label)->toBe('Opening hours')
        ->and($pages[0]->link)->toBe('http://localhost/opening-hours')
        ->and($pages[0]->siteId)->toBe($this->site->getKey())
        ->and(resolve(ListSlowPagesAction::class)->forSite($this->site->getKey() + 1))->toBe([]);
});

it('keeps the address of a page that does not exist out of the list', function (): void {
    $this->call('GET', 'http://localhost/no-such-private-page', server: ['REQUEST_TIME_FLOAT' => microtime(true) - 3])->assertNotFound();

    expect(json_encode(resolve(ListSlowPagesAction::class)->handle(), JSON_THROW_ON_ERROR))
        ->toContain('not-found')
        ->not->toContain('private-page');
});
