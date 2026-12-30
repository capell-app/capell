<?php

declare(strict_types=1);

use Capell\Core\Actions\SlowPages\ListSlowPagesAction;
use Capell\Core\Actions\SlowPages\MendSlowPageAction;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Enums\Diagnostics\NotStoredReason;
use Capell\Core\Enums\Diagnostics\SlowPageCause;
use Capell\Core\Models\SlowPageDay;
use Capell\Core\Support\Diagnostics\Checks\SlowPagesCheck;
use Capell\Core\Support\SlowPages\RequestMeter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\call;

beforeEach(function (): void {
    // A test process is a command, and only a process that serves pages is timed.
    resolve(RequestMeter::class)->listen(resolve(Dispatcher::class));
});

/** Opens a page that began this many seconds ago. */
function openAfter(float $seconds, string $address, string $method = 'GET', array $server = []): TestResponse
{
    return call($method, $address, server: [...$server, 'REQUEST_TIME_FLOAT' => microtime(true) - $seconds]);
}

/** @return list<SlowPageData> */
function slowPagesFound(): array
{
    return resolve(ListSlowPagesAction::class)->handle();
}

it('counts a slow page with what it cost, and leaves a quick one alone', function (): void {
    Route::get('/slow', function (): string {
        foreach (range(1, 12) as $number) {
            DB::select('select ' . $number . ' as answer');
        }

        DB::select('select ? as other_question', ['x']);

        return 'slow';
    })->name('shop.slow');
    Route::get('/quick', fn (): string => 'quick')->name('shop.quick');

    openAfter(1.5, '/slow')->assertOk();
    openAfter(2.5, '/slow')->assertOk();
    openAfter(0, '/quick')->assertOk();

    $pages = slowPagesFound();

    expect($pages)->toHaveCount(1)
        ->and($pages[0]->name)->toBe('shop.slow')
        ->and($pages[0]->times)->toBe(2)
        ->and($pages[0]->usualMilliseconds)->toBeGreaterThanOrEqual(2000)->toBeLessThan(2500)
        ->and($pages[0]->worstMilliseconds)->toBeGreaterThanOrEqual(2500)
        ->and($pages[0]->queries)->toBeGreaterThanOrEqual(13)
        ->and($pages[0]->repeats)->toBe(12)
        ->and($pages[0]->repeatedQuery)->toContain('answer')
        ->and($pages[0]->peakMemory)->toBeGreaterThan(0)
        ->and($pages[0]->cause())->toBe(SlowPageCause::RepeatedQuery);
});

it('writes once for a slow request and never for a quick one', function (): void {
    Route::get('/page', fn (): string => 'page');
    $writes = 0;
    Event::listen(QueryExecuted::class, function (QueryExecuted $event) use (&$writes): void {
        $writes += preg_match('/^\s*(insert|update|delete|replace)/i', $event->sql);
    });

    openAfter(0, '/page');
    expect($writes)->toBe(0);

    openAfter(3, '/page');
    expect($writes)->toBe(1);
});

it('keeps nothing about the visitor', function (): void {
    Route::get('/find/{token}', function (): string {
        for ($time = 1; $time <= 3; $time++) {
            DB::select("select 'ben@example.test' as found, 4711 as account /* 203.0.113.9 */");
        }

        return 'found';
    });

    $this->actingAs(UserFactory::new()->createOne(['email' => 'visitor@example.test']));
    openAfter(3, '/find/secret-token?q=private-words', server: ['REMOTE_ADDR' => '203.0.113.9'])->assertOk();

    $stored = json_encode(DB::table((new SlowPageDay)->getTable())->get(), JSON_THROW_ON_ERROR);

    expect(slowPagesFound())->toHaveCount(1)
        ->and($stored)->toContain('find\/{token}')
        ->not->toContain('secret-token')
        ->not->toContain('private-words')
        ->not->toContain('203.0.113.9')
        ->not->toContain('example.test')
        ->not->toContain('4711');
});

it('keeps no text between double quotes where the database takes it for text', function (): void {
    $connection = new MySqlConnection(static fn (): never => throw new LogicException('Nothing is asked of this database.'), config: ['name' => 'shop']);
    Route::get('/shop', function () use ($connection): string {
        for ($time = 1; $time <= 3; $time++) {
            event(new QueryExecuted('select * from `orders` where `customer` = "Jane Visitor"', [], 1.0, $connection));
        }

        return 'shop';
    });

    openAfter(3, '/shop')->assertOk();

    expect(slowPagesFound()[0]->repeatedQuery)->toContain('orders')->not->toContain('Jane');
});

it('counts addresses that do not exist together, without the addresses', function (): void {
    openAfter(3, '/no-such-page')->assertNotFound();
    openAfter(3, '/another-private-address')->assertNotFound();

    expect(slowPagesFound())->toHaveCount(1)
        ->and(slowPagesFound()[0]->times)->toBe(2)
        ->and(json_encode(DB::table((new SlowPageDay)->getTable())->get(), JSON_THROW_ON_ERROR))->not->toContain('private-address');
});

it('counts no answer of a server that failed', function (): void {
    Route::get('/down', fn (): Response => response('down', 503));

    openAfter(3, '/down')->assertStatus(503);

    expect(slowPagesFound())->toBe([]);
});

it('does not hold the process while somebody else is writing to an SQLite database', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'slow-pages');
    $usual = config('database.default');

    try {
        config(['database.connections.busy' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 8000], 'database.default' => 'busy']);
        $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_29_000010_create_capell_slow_page_days_table.php';
        $migration->up();
        Route::get('/page', fn (): string => 'page');
        $writer = new PDO('sqlite:' . $file);
        $writer->exec('BEGIN IMMEDIATE');
        $started = microtime(true);

        openAfter(3, '/page')->assertOk();

        expect(microtime(true) - $started)->toBeLessThan(5)
            ->and((int) DB::scalar('PRAGMA busy_timeout'))->toBe(8000);

        $writer->exec('ROLLBACK');
        openAfter(3, '/page')->assertOk();
        expect(slowPagesFound())->toHaveCount(1);
    } finally {
        config(['database.default' => $usual]);
        DB::purge('busy');
        unlink($file);
    }
});

it('uses the limit that is set', function (): void {
    Route::get('/page', fn (): string => 'page');
    config(['capell.health.slow_pages.visitor_limit_ms' => 5000]);

    openAfter(3, '/page');
    expect(slowPagesFound())->toBe([]);

    openAfter(6, '/page');
    expect(slowPagesFound())->toHaveCount(1);
});

it('counts and lists nothing once it is switched off', function (): void {
    Route::get('/page', fn (): string => 'page');
    openAfter(3, '/page');
    config(['capell.health.slow_pages.enabled' => false]);
    openAfter(3, '/page');

    expect(slowPagesFound())->toBe([])
        ->and(SlowPageDay::query()->sum('hits'))->toEqual(1)
        ->and(resolve(SlowPagesCheck::class)->check()->passed)->toBeTrue();
});

it('says why a page is built again for every visit', function (string $cacheControl, bool $cookie, NotStoredReason $reason): void {
    Route::get('/page', function () use ($cacheControl, $cookie): Response {
        $answer = response('x')->header('Cache-Control', $cacheControl);

        return $cookie ? $answer->cookie('seen', '1') : $answer;
    });
    openAfter(3, '/page');

    expect(slowPagesFound()[0]->notStored)->toBe($reason)
        ->and(slowPagesFound()[0]->cause())->toBe(SlowPageCause::NotStored);
})->with([
    'it sets a cookie' => ['public, max-age=60', true, NotStoredReason::SetsCookie],
    'it is marked private' => ['private', false, NotStoredReason::MarkedPrivate],
]);

it('blames no storing for a page that may be stored', function (): void {
    Route::get('/page', fn () => response('x')->header('Cache-Control', 'public, max-age=60'));
    openAfter(3, '/page');

    expect(slowPagesFound()[0]->notStored)->toBeNull();
});

it('puts the slowest first, and what was slow only once after the rest', function (): void {
    Route::get('/two', fn (): string => 'x')->name('two');
    Route::get('/four', fn (): string => 'x')->name('four');
    Route::get('/once', fn (): string => 'x')->name('once');

    for ($time = 1; $time <= 2; $time++) {
        openAfter(2, '/two');
        openAfter(4, '/four');
    }

    openAfter(9, '/once');

    expect(array_column(slowPagesFound(), 'name'))->toBe(['four', 'two', 'once']);
});

it('forgets a mended page until it is slow again', function (): void {
    Route::get('/page', fn (): string => 'page');
    openAfter(3, '/page');

    expect(resolve(MendSlowPageAction::class)->handle(slowPagesFound()[0]->key, null, true))->toBeTrue()
        ->and(slowPagesFound())->toBe([]);

    openAfter(3, '/page');
    expect(slowPagesFound())->toHaveCount(1);
});

it('leaves what is older than a week off the list, and removes old lines', function (): void {
    Route::get('/page', fn (): string => 'page');
    openAfter(3, '/page');

    $this->travel(8)->days();
    expect(slowPagesFound())->toBe([]);

    $this->travel(30)->days();
    Artisan::call('model:prune', ['--model' => [SlowPageDay::class]]);
    expect(SlowPageDay::query()->count())->toBe(0);
});

it('names the three slowest in the doctor without stopping it', function (): void {
    foreach ([2, 3, 4, 5] as $seconds) {
        Route::get('/wait-' . $seconds, fn (): string => 'x');
        openAfter($seconds, '/wait-' . $seconds);
    }

    $result = resolve(SlowPagesCheck::class)->check();

    expect($result->passed)->toBeFalse()
        ->and($result->isCriticalFailure())->toBeFalse()
        ->and($result->message)->toContain('/wait-5')->toContain('/wait-4')->toContain('/wait-3')->toContain('Cloudflare')
        ->not->toContain('/wait-2');
});

it('answers the page where the table is not there yet', function (): void {
    Route::get('/page', fn (): string => 'page');
    Schema::drop((new SlowPageDay)->getTable());

    openAfter(3, '/page')->assertOk();

    expect(slowPagesFound())->toBe([])
        ->and(resolve(SlowPagesCheck::class)->check()->passed)->toBeTrue();
});
