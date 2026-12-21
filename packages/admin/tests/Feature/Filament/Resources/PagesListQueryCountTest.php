<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Render the Pages list as a Livewire update that has written nothing, and return
 * every query it ran.
 *
 * @return list<string>
 */
function pagesListQueries(int $pages): array
{
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    session()->put('capell.current_site_id', $site->getKey());
    Page::factory()->site($site)->withTranslations()->count($pages)->create();

    // Setup wrote rows; the request under test starts clean, as a real Livewire update does.
    foreach (DB::getConnections() as $connection) {
        $connection->forgetRecordModificationState();
    }

    $request = Request::create('/livewire/update', Symfony\Component\HttpFoundation\Request::METHOD_POST);
    $request->headers->set('X-Livewire', 'true');
    $request->setRouteResolver(static fn (): Route => new Route('POST', '/livewire/update', []));
    $request->setUserResolver(static fn () => auth()->user());

    app()->instance('request', $request);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListPages::class)->assertSuccessful();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $queries;
}

it('does not repeat role or site queries for every page row', function (): void {
    $queries = pagesListQueries(12);

    $roleChecks = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'from "roles" where "name"'));
    $siteQueries = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'from "sites"'));

    expect(count($roleChecks))->toBeLessThanOrEqual(2)
        ->and(count($siteQueries))->toBeLessThanOrEqual(12)
        ->and(count($queries))->toBeLessThan(80);
});

it('runs no more queries for a longer list of pages', function (): void {
    $few = count(pagesListQueries(3));
    $many = count(pagesListQueries(25));

    // One extra query per row would be 22 more; the page size caps rows, so allow none beyond noise.
    expect($many - $few)->toBeLessThanOrEqual(5);
});
