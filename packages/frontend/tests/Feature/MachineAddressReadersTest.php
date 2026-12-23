<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Frontend\Http\Controllers\PageController;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Tests\Support\WebReaders;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();

    $site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    $this->baseUrl = rtrim((string) $site->siteDomains->firstOrFail()->full_url, '/');

    $home = Page::factory()->site($site)->home()->withTranslations(data: ['title' => 'Home'], slug: '/')->published()->createOne(['meta' => null]);
    $page = fn (string $title, string $slug): Page => Page::factory()->site($site)
        ->withTranslations(data: ['title' => $title, 'content' => '<p>Words of ' . $title . '.</p>'], slug: $slug)
        ->published()->createOne(['parent_id' => $home->id, 'meta' => null]);

    $page('Open guide', 'open-guide');
    $page('Hidden page', 'hidden-page')->update(['meta' => ['robots' => ['noindex']]]);
    $page('Draft page', 'draft-page')->update(['visible_from' => PublishSentinel::draftValue()]);
    $page('Scheduled page', 'scheduled-page')->update(['visible_from' => now()->addDay()]);
    $page('Expired page', 'expired-page')->update(['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()]);

    // Every reader comes from one address here, and this is not a test of the rate limits.
    config(['capell.agent.rate_limit' => 1000]);
    $this->withoutMiddleware(ThrottleRequests::class);

    $this->ask = fn (string $path, string $userAgent): TestResponse => $this
        ->withHeader('User-Agent', $userAgent)
        ->get($this->baseUrl . '/' . ltrim($path, '/'));
});

/**
 * Every GET address that a route other than Core's own page route answers. A route with a
 * parameter needs a sample value here: without one this fails, so it cannot go untested.
 *
 * @return list<string>
 */
function machineAddresses(): array
{
    $samples = ['agent/v1/taxonomies/{key}/terms' => 'agent/v1/taxonomies/topics/terms', 'package-feed/{item}/feed.xml' => 'package-feed/12/feed.xml'];
    $addresses = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }

        if ($route->getControllerClass() === PageController::class) {
            continue;
        }

        if (! in_array('frontend.resolve', $route->gatherMiddleware(), true) && ! str_starts_with($route->uri(), 'agent/')) {
            continue;
        }

        $address = $route->parameterNames() === [] ? $route->uri() : $samples[$route->uri()] ?? null;
        expect($address)->not->toBeNull(sprintf('Add a sample address for %s to machineAddresses().', $route->uri()));
        $addresses[] = (string) $address;
    }

    return array_values(array_unique($addresses));
}

it('answers every machine address the same for each reader', function (): void {
    // Stands for any address a package or the host application adds.
    Route::get('package-feed.xml', static fn (): string => '<feed/>')->middleware(['web', 'frontend.resolve']);
    Route::get('package-feed/{item}/feed.xml', static fn (string $item): string => '<feed>' . $item . '</feed>')->middleware(['web', 'frontend.resolve']);

    $addresses = machineAddresses();

    expect($addresses)->toContain('llms.txt', 'llms-full.txt', 'agent/v1/pages', 'agent/v1/search', 'package-feed.xml', 'package-feed/12/feed.xml');

    foreach ($addresses as $address) {
        $browser = ($this->ask)($address, WebReaders::BROWSER);

        foreach (WebReaders::AUTOMATED as $reader => $userAgent) {
            $response = ($this->ask)($address, $userAgent);

            expect([$response->baseResponse->getStatusCode(), $response->getContent()])
                ->toBe([$browser->baseResponse->getStatusCode(), $browser->getContent()], sprintf('%s is refused or changed for %s', $address, $reader));
        }
    }
});

it('keeps pages that are not public out of the files for each reader', function (string $userAgent): void {
    foreach (['llms.txt', 'llms-full.txt'] as $address) {
        expect(($this->ask)($address, $userAgent)->assertOk()->getContent())
            ->toContain('Open guide')
            ->not->toContain('Hidden page')
            ->not->toContain('Draft page')
            ->not->toContain('Scheduled page')
            ->not->toContain('Expired page');
    }

    foreach (['draft-page', 'scheduled-page', 'expired-page'] as $address) {
        ($this->ask)($address, $userAgent)->assertNotFound()->assertDontSee('Words of');
    }
})->with(['browser' => WebReaders::BROWSER, ...WebReaders::AUTOMATED]);

it('serves an ordinary page to each reader', function (string $userAgent): void {
    ($this->ask)('open-guide', $userAgent)->assertOk()->assertSee('Open guide');
})->with(['browser' => WebReaders::BROWSER, ...WebReaders::AUTOMATED]);

it('keeps the plain not-found answer for crawlers and never lets it be stored for people', function (string $userAgent): void {
    $crawler = ($this->ask)('never-existed', $userAgent)->assertNotFound();
    $crawlerPrivate = PrivateFrontendResponse::isMarked(request());

    $person = ($this->ask)('never-existed', WebReaders::BROWSER)->assertNotFound();

    expect($crawler->getContent())->not->toBe($person->getContent())
        ->and(strlen((string) $crawler->getContent()))->toBeLessThan(strlen((string) $person->getContent()))
        ->and($crawlerPrivate)->toBeTrue()
        ->and(PrivateFrontendResponse::isMarked(request()))->toBeFalse();
})->with(WebReaders::AUTOMATED);
