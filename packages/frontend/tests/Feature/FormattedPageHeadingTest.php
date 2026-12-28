<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Frontend\Actions\BuildPublicLayoutShellDataAction;
use Capell\Frontend\Actions\BuildPublicMainLayoutDataAction;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;

require_once dirname(__DIR__, 4) . '/tests/Support/FrontendViewFixture.php';

/** The markup inside the only h1. */
function onlyHeading(string $html): string
{
    expect(preg_match_all('#<h1\b[^>]*>(.*?)</h1>#s', $html, $headings))->toBe(1);

    return trim($headings[1][0]);
}

it('prints the formatted heading in the h1 and the plain title everywhere else on the page', function (): void {
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    Cache::flush();
    $site = Site::factory()->withTranslations(siteDomainData: ['domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true])->create();
    $page = Page::factory()->site($site)->home()->published()->withTranslations(slug: '/')->create(['meta' => null]);
    $translation = $page->translations()->sole();
    $translation->update(['title' => 'Fish & Chips', 'meta' => [...$translation->meta ?? [], 'title_html' => 'Fish <em>&amp;</em><br><span class="accent">Chips</span>']]);

    $html = (string) $this->get('http://localhost/')->assertOk()->getContent();

    expect(onlyHeading($html))->toBe('Fish <em>&amp;</em><br><span class="accent">Chips</span>')
        ->and(substr_count($html, 'class="accent"'))->toBe(1)
        ->and($html)->not->toContain('title_html')
        ->and($html)->not->toContain('&lt;em&gt;')
        ->and($html)->not->toContain('\u003Cem')
        ->and(preg_match('#<title>[^<]*Fish &amp; Chips[^<]*</title>#', $html))->toBe(1);
});

it('cleans a stored heading that never went through a save', function (): void {
    ['page' => $page] = frontendViewFixture();
    $page->setRelation('translation', new Translation(['title' => 'Public title', 'content' => '', 'meta' => ['title_html' => '<em onclick="alert(1)">Public</em> title<script>alert(1)</script>']]));

    $html = BuildPublicMainLayoutDataAction::run(null, $page, null, [], null, null, null)->contentHtml;

    expect(onlyHeading($html))->toBe('<em>Public</em> title')->and($html)->not->toContain('alert(1)');
});

it('escapes a title that looks like markup', function (): void {
    ['page' => $page] = frontendViewFixture();
    $page->setRelation('translation', new Translation(['title' => '<em>Public</em> title', 'content' => '']));

    expect(onlyHeading(BuildPublicMainLayoutDataAction::run(null, $page, null, [], null, null, null)->contentHtml))->toBe('&lt;em&gt;Public&lt;/em&gt; title');
});

it('formats the heading of an error or maintenance page too', function (): void {
    ['page' => $page] = frontendViewFixture(system: true);
    $page->setRelation('translation', new Translation(['title' => 'Public title', 'content' => '', 'meta' => ['title_html' => 'Public <em>title</em>']]));
    $state = resolve(FrontendState::class);
    $renderData = BuildPublicLayoutShellDataAction::run($state->theme(), $page, $state->layout(), $state->site());

    expect(onlyHeading(Blade::render('<x-capell::content :title="$data->pageTitle" :heading="$data->pageHeading" heading-tag="h1" />', ['data' => $renderData])))->toBe('Public <em>title</em>');
});
