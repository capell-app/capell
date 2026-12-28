<?php

declare(strict_types=1);

use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;

/*
 * A page number after the last page of a list is no page. The visitor still gets the sentence and the link that lead
 * back, and nobody may store that answer.
 */
/**
 * @param  list<int>  $totals  the number of entries of each list on the page, ten to a page
 */
function visitListPage(array $totals, string $query): TestResponse
{
    config(['capell-frontend.html_cache' => false, 'capell-frontend.write_html_cache' => false]);
    $namespace = 'list-page-' . str_replace('.', '', uniqid('', true));
    $path = storage_path('framework/testing/' . $namespace);
    $english = Language::factory()->english()->createOne();
    $site = Site::factory()->language($english)->withTranslations([$english], siteDomainData: [
        'domain' => 'lists.example.test', 'scheme' => 'https', 'port' => null, 'path' => null,
    ])->createOne();
    $page = Page::factory()->site($site)->withTranslations([$english], slug: 'news')->published()
        ->createOne(['content_structure_override' => ContentStructure::Html->value]);
    $page->pageUrls()->update(['url' => '/news']);

    View::addNamespace($namespace, $path);
    resolve(LayoutViewRegistry::class)->registerMaster($namespace . '::master', 'A page with lists');
    $page->layout->update(['meta' => ['master_file' => $namespace . '::master']]);
    $number = (int) (str_replace('?page=', '', $query) ?: 1);
    // Loaded here, as a page does before its view is drawn.
    $entries = Page::query()->with(['blueprint', 'translation', 'pageUrl'])->whereKey($page->getKey())->get();
    $lists = array_map(static fn (int $total): LengthAwarePaginator => new LengthAwarePaginator(
        $total > ($number - 1) * 10 ? $entries : [],
        $total,
        10,
        $number,
        ['path' => 'https://lists.example.test/news'],
    ), $totals);
    View::composer($namespace . '::master', static fn (Illuminate\View\View $view) => $view->with('lists', $lists));
    File::ensureDirectoryExists($path);
    File::put($path . '/master.blade.php', '<main>@foreach ($lists as $list)<x-capell::page.results :results="$list" no-results-text="Nothing here yet" :wire-links="false" />@endforeach</main>');

    try {
        return test()->get('https://lists.example.test/news' . $query);
    } finally {
        File::deleteDirectory($path);
    }
}

it('answers not found past the last page, with the way back, and lets nobody store it', function (): void {
    $response = visitListPage([25], '?page=4');

    $response->assertNotFound()->assertSee('first page')->assertSee('https://lists.example.test/news', false);
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        // What the stored pages of a site look at before they write one.
        ->and(PrivateFrontendResponse::isMarked(request()))->toBeTrue();
});

it('answers as before for a page that is there', function (array $totals, string $query): void {
    visitListPage($totals, $query)->assertOk();

    expect(request()->attributes->get('capell.frontend.list_past_last_page'))->toBe(count($totals) > 1 ? true : null);
})->with([
    'the first page of an empty list' => [[0], ''],
    'the first page' => [[25], ''],
    'the last page' => [[25], '?page=3'],
    'a second list on the page is shorter' => [[25, 5], '?page=3'],
    'a second list on the page is longer' => [[5, 25], '?page=3'],
]);
