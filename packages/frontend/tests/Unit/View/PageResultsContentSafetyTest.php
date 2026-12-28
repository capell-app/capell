<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;

it('sanitizes no results content before rendering public results output', function (): void {
    $html = Blade::render(
        '<x-capell::page.results :results="$results" :no-results-text="$noResultsText" />',
        [
            'results' => collect(),
            'noResultsText' => '<strong>Nothing found</strong><script>alert(1)</script><span onclick="alert(2)">Try again</span>',
        ],
    );

    expect($html)
        ->toContain('<strong>Nothing found</strong>')
        ->toContain('<span>Try again</span>')
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('onclick=');
});

it('leads a visitor past the last page back to the first one', function (string $address): void {
    app()->setLocale('en');
    $request = Request::create('https://news.test' . $address);
    app()->instance('request', $request);
    Facade::clearResolvedInstance('request');
    Route::get('articles/{pageQuery?}', fn (): string => '')->where('pageQuery', '.*');
    Route::dispatch($request);

    $html = Blade::render('<x-capell::page.results :results="$results" no-results-text="Nothing has been written yet" :wire-links="false" />', [
        'results' => new LengthAwarePaginator([], 25, 10, 4, ['path' => 'https://news.test/articles']),
    ]);
    $read = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));

    expect($read)->toContain('4', 'first page')
        // Neither a range that runs backwards, nor a count of entries that are not there, nor "nothing yet".
        ->and($read)->not->toContain('31')
        ->and($read)->not->toContain('25')
        ->and($read)->not->toContain('Nothing has been written yet')
        ->and(preg_match_all('/<a[^>]+href="([^"]*)"/', $html, $links))->toBe(1)
        ->and(html_entity_decode($links[1][0]))->toBe('https://news.test/articles' . (str_contains($address, 'topic') ? '?topic=art' : ''));
})->with([
    'page in the path' => ['/articles/page/4'],
    'page in the query' => ['/articles?page=4'],
    'with a filter' => ['/articles?topic=art&page=4'],
]);

it('gives no range in a summary past the last page', function (): void {
    expect(trim(Blade::render('<x-capell::pagination.summary :results="$results" />', [
        'results' => new LengthAwarePaginator([], 25, 10, 4),
    ])))->toBe('');
});
