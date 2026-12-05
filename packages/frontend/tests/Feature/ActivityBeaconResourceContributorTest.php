<?php

declare(strict_types=1);

use Capell\Core\Actions\Security\ResolveCspHashSourcesAction;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Page;
use Capell\Core\Support\Security\CspHashSource;
use Capell\Frontend\Support\Assets\ActivityBeaconResourceContributor;
use Illuminate\Http\Request;

function activityBeaconContributionsForTest(?Page $page, ?string $userAgent): array
{
    $request = Request::create('http://localhost/pricing', Symfony\Component\HttpFoundation\Request::METHOD_GET, server: $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]);
    app()->instance('request', $request);

    return resolve(ActivityBeaconResourceContributor::class)->resources(new FrontendResourceContextData(
        $page,
        null,
        null,
        null,
        null,
        FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    ));
}

it('puts the beacon in a page whoever renders it, so a cached copy carries it for every visitor', function (?string $userAgent): void {
    // A static page artifact is rendered from the console and a crawler can be the first
    // visitor of a cached page; the copy is then served to everyone, so the script cannot
    // depend on who rendered it. The beacon endpoint refuses crawlers itself.
    $contributions = activityBeaconContributionsForTest(Page::factory()->createOne(), $userAgent);

    expect($contributions)->toHaveCount(1)
        ->and($contributions[0]->resource->source->content)->toContain('_capell\/activity', 'const firstPartyCounter = ');
})->with([
    'a browser' => 'Mozilla/5.0 (Macintosh) Safari/605.1.15',
    'a crawler' => 'Mozilla/5.0 (compatible; Baiduspider-render/2.0; +http://www.baidu.com/search/spider.html)',
    'no user agent, as a console render' => null,
]);

it('puts no beacon in a page that disables visit logging or has no page', function (): void {
    $page = Page::factory()->createOne();
    $page->blueprint->update(['meta' => ['disable_visit_logs' => true]]);

    expect(activityBeaconContributionsForTest($page, 'Mozilla/5.0'))->toBe([])
        ->and(activityBeaconContributionsForTest(null, 'Mozilla/5.0'))->toBe([]);
});

it('offers a CSP hash that authorises the beacon exactly as a cached page carries it', function (bool $firstPartyCounter): void {
    // Cached pages are served without PHP, so a strict policy can only accept the inline beacon by
    // the hash of its exact bytes; a missing hash blocks page-view counting once CSP is enforced.
    config()->set('capell.privacy.first_party_counter', $firstPartyCounter);
    $contributions = activityBeaconContributionsForTest(Page::factory()->createOne(), 'Mozilla/5.0');

    $hashes = ResolveCspHashSourcesAction::run()->script;

    expect($contributions)->toHaveCount(1)
        ->and($hashes)->toContain(CspHashSource::forContent($contributions[0]->resource->source->content));
})->with([
    'with the first-party counter' => true,
    'without the first-party counter' => false,
]);
