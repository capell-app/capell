<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRenderData;
use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Settings\CoreSettings;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

require_once dirname(__DIR__, 5) . '/tests/Support/FrontendViewFixture.php';
require_once dirname(__DIR__, 2) . '/Support/PublicOutputReading.php';

it('shows anonymous and signed-in visitors the same words, links and pictures of an asset', function (bool $signedIn, string $template, array $expected): void {
    if ($signedIn) {
        $visitor = new User(['name' => 'Private visitor']);
        $this->actingAs($visitor);
        $this->assertAuthenticatedAs($visitor);
    } else {
        $this->assertGuest();
    }

    ['page' => $page, 'media' => $media] = frontendViewFixture();
    // Supply the hydrated image policy settings before measuring public rendering.
    $settings = Mockery::mock(CoreSettings::class);
    $settings->allowed_remote_image_domains = ['example.test'];
    $settings->allow_relative_image_urls = true;

    app()->instance(CoreSettings::class, $settings);
    resolve(FrontendState::class)->withTheme(new Theme(['meta' => ['rounded_images' => true, 'list_bullets' => true]]));
    $page->setRelation('translation', new Translation(['title' => 'Parent title', 'meta' => ['label' => 'Arts & culture']]));
    $page->setRelation('image', $media);

    $unloaded = new Page;
    $date = Date::parse('2025-04-16T10:30:00+00:00');
    $author = (object) ['name' => 'Public & Co'];
    foreach ([RenderHookLocation::BeforeTitle, RenderHookLocation::AfterTitle, RenderHookLocation::Footer] as $location) {
        resolve(RenderHookRegistry::class)->register($location, '<i>' . $location->value . '</i>');
    }

    view()->addNamespace('asset-parity', dirname(__DIR__, 2) . '/Fixtures/views');
    resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(
        key: 'asset-parity.custom',
        type: RenderableTypeEnum::Asset,
        blade: 'asset-parity::asset-parity-child',
    ));
    $render = static function () use ($template, $page, $media, $unloaded, $date, $author): string {
        $html = Blade::render($template, ['page' => $page, 'media' => $media, 'unloaded' => $unloaded, 'date' => $date, 'author' => $author]);

        return trim((string) preg_replace('/>\s+</', '><', $html));
    };
    $payloads = [];
    view()->composer(['capell::public.asset-index', 'capell::public.media-asset'], function (View $view) use (&$payloads): void {
        $inputs = $view->getData();
        expect($inputs['renderData'])->toBeInstanceOf(PublicRenderData::class);
        foreach ([...$inputs, ...$inputs['attributes']->all()] as $input) {
            expect($input)->not->toBeInstanceOf(Model::class);
        }

        foreach (get_object_vars($inputs['renderData']) as $value) {
            expect($value === null || is_scalar($value))->toBeTrue();
        }

        $payloads[] = $inputs['renderData'];
    });

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $actual = $render();
        expect($payloads)->not->toBeEmpty()
            ->and($connection->getQueryLog())->toBe([]);
    } finally {
        $connection->disableQueryLog();
    }

    $reading = publicOutputReading($actual);
    // A case that says nothing about alternative text leaves it open.
    expect($reading)->toBe([...publicOutputReading(''), 'alts' => $reading['alts'], ...$expected])
        ->and($actual)->not->toContain('Private visitor')
        ->and($actual)->not->toContain('data-capell-authoring');
})->with(['anonymous' => false, 'signed in' => true])->with([
    'empty index' => ['<x-capell::asset.index />', ['text' => 'footer']],
    'index title' => ['<x-capell::asset.index title="Public title" role="article" class="external" data-secret="Private visitor" />', ['text' => 'Public title beforeTitle afterTitle footer']],
    'index full top' => ['<x-capell::asset.index title="A &amp; B" summary="Public &amp; summary" :with-summary="true" :parent="$page" :publish-date="$date" :author="$author" publish-date-position="top" :image="$media" url="/article" link-text="Open" heading-size="h2" count="12" icon="heroicon-o-star" size="lg" :title-balance="true" />', ['text' => '16 Apr 2025 by Public & Co A &amp; B beforeTitle 12 Public &amp; summary Arts & culture afterTitle Open footer', 'headings' => ['h2 A &amp; B'], 'links' => ['/article', 'https://example.test/public-page'], 'images' => ['http://localhost/storage/1/public.jpg'], 'alts' => ['A &amp; B'], 'dates' => ['2025-04-16T10:30:00+00:00']]],
    'index blog bottom' => ['<x-capell::asset.index title="Article" :image="$media" :square-image="true" :parent="$page" :publish-date="$date" :author="$author" class="capell-blog-article-card external" url="/article" link-text="Open" size="sm" :has-bullet="false" />', ['text' => 'Article beforeTitle Arts & culture afterTitle 16 Apr 2025 by Public & Co Open footer', 'links' => ['/article', 'https://example.test/public-page'], 'images' => ['http://localhost/storage/1/public.jpg'], 'alts' => ['Article'], 'dates' => ['2025-04-16T10:30:00+00:00']]],
    'index no link' => ['<x-capell::asset.index title="Article" :image="$media" :parent="$unloaded" :publish-date="$date" heading-size="h3" icon="heroicon-o-star" size="md" />', ['text' => 'Article beforeTitle afterTitle 16 Apr 2025 footer', 'headings' => ['h3 Article'], 'images' => ['http://localhost/storage/1/public.jpg'], 'alts' => ['Article'], 'dates' => ['2025-04-16T10:30:00+00:00']]],
    'index source image' => ['<x-capell::asset.index title="Remote" image="https://example.test/image.jpg" />', ['text' => 'Remote beforeTitle afterTitle footer', 'images' => ['https://example.test/image.jpg'], 'alts' => ['Remote']]],
    'index structured image' => ['<x-capell::asset.index title="Structured" :image="[\'type\' => \'url\', \'url\' => \'https://example.test/image.jpg\']" />', ['text' => 'Structured beforeTitle afterTitle footer', 'images' => ['https://example.test/image.jpg'], 'alts' => ['Structured']]],
    'media fallback relation' => ['<x-capell::media.asset :asset="$page->unsetRelation(\'image\')" :loop="null" />', ['text' => 'footer', 'images' => ['http://localhost/storage/1/public.jpg']]],
    'media direct' => ['<x-capell::media.asset :asset="$media" :loop="null" />', ['text' => 'footer', 'images' => ['http://localhost/storage/1/public.jpg']]],
    'media image relation' => ['<x-capell::media.asset :asset="$page" :loop="null" />', ['text' => 'footer', 'images' => ['http://localhost/storage/1/public.jpg']]],
    'media unloaded' => ['<x-capell::media.asset :asset="$unloaded" :loop="null" />', ['text' => 'footer']],
    'media custom component' => ['<x-capell::media.asset :asset="$media" :loop="(object) [\'iteration\' => 4]" component-item="asset-parity.custom" />', ['text' => 'Item 4', 'images' => ['http://localhost/storage/1/public.jpg'], 'alts' => ['Custom & preserved']]],
]);

it('does not query for an unhydrated parent domain in an index card', function (): void {
    $page = frontendViewFixture()['page'];
    $page->setRelation('translation', new Translation(['meta' => ['label' => 'Parent']]));
    $page->pageUrl->unsetRelation('siteDomain');

    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $html = Blade::render('<x-capell::asset.index title="Public title" :parent="$page" />', ['page' => $page]);
        expect(domCount(frontendRenderedDom($html), '//a'))->toBe(0)
            ->and($connection->getQueryLog())->toBe([]);
    } finally {
        $connection->disableQueryLog();
    }
});
