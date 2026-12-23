<?php

declare(strict_types=1);

use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;

beforeEach(function (): void {
    config([
        'capell-frontend.html_cache' => false,
        'capell-frontend.write_html_cache' => false,
    ]);
});

/** @return array{Page, string} */
function pageAtFirstAddress(): array
{
    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->language($language)->withTranslations([$language], siteDomainData: [
        'domain' => 'moved.example.test', 'scheme' => 'http', 'port' => 8127, 'path' => null,
    ])->createOne();
    $page = Page::factory()->site($site)->withTranslations($language, [], slug: 'first')->published()->createOne([
        'content_structure_override' => ContentStructure::Html->value,
    ]);
    $page->translations()->sole()->update(['title' => 'Our services', 'content' => '<p>Our services here</p>']);

    return [$page, (string) $site->siteDomains()->sole()->full_url];
}

function moveToAddress(Page $page, string $slug): void
{
    $translation = $page->translations()->sole();
    $translation->update(['meta' => array_replace((array) $translation->meta, ['slug' => $slug])]);
}

it('takes visitors from both older addresses to the newest one', function (): void {
    [$page, $origin] = pageAtFirstAddress();
    moveToAddress($page, 'second');
    moveToAddress($page, 'third');

    foreach (['/first', '/second'] as $older) {
        $this->followingRedirects()->get($origin . $older)->assertOk()->assertSeeText('Our services here');
    }

    $this->get($origin . '/third')->assertOk()->assertSeeText('Our services here');
});

it('serves a page that went back to its first address without a loop', function (): void {
    [$page, $origin] = pageAtFirstAddress();
    moveToAddress($page, 'second');
    moveToAddress($page, 'first');

    $this->get($origin . '/first')->assertOk()->assertSeeText('Our services here');
    $this->followingRedirects()->get($origin . '/second')->assertOk()->assertSeeText('Our services here');
});
