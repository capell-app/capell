<?php

declare(strict_types=1);

use Capell\Core\Support\Install\CacheProgressReporter;
use Capell\Core\Support\Install\FileCacheStoreDirectory;
use Capell\Core\Support\Install\NullProgressReporter;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

it('CacheProgressReporter writes step lines to cache', function (): void {
    $reporter = new CacheProgressReporter('test-install-id');
    $reporter->step('Installing packages…');

    $raw = Cache::get('capell.install.test-install-id.output', '');
    $lines = array_filter(array_map(json_decode(...), explode("\n", trim((string) $raw))), fn ($item): bool => $item !== null);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->type)->toBe('step')
        ->and($lines[0]->line)->toBe('Installing packages…');
});

it('CacheProgressReporter separates later step lines', function (): void {
    $reporter = new CacheProgressReporter('test-install-id-separated-steps');
    $reporter->step('Preparing environment…');
    $reporter->report('✓ Database is ready');
    $reporter->step('Publishing migrations…');

    $raw = Cache::get('capell.install.test-install-id-separated-steps.output', '');
    $lines = array_filter(array_map(json_decode(...), explode("\n", trim((string) $raw))), fn ($item): bool => $item !== null);

    expect($lines)->toHaveCount(4)
        ->and($lines[2]->type)->toBe('separator')
        ->and($lines[2]->line)->toBe('')
        ->and($lines[3]->type)->toBe('step')
        ->and($lines[3]->line)->toBe('Publishing migrations…');
});

it('CacheProgressReporter writes info lines to cache', function (): void {
    $reporter = new CacheProgressReporter('test-install-id-2');
    $reporter->report('✓ Done');

    $raw = Cache::get('capell.install.test-install-id-2.output', '');
    $decoded = json_decode(trim((string) $raw));

    expect($decoded->type)->toBe('info')
        ->and($decoded->line)->toBe('✓ Done');
});

it('CacheProgressReporter writes error lines to cache', function (): void {
    $reporter = new CacheProgressReporter('test-install-id-3');
    $reporter->error('Something failed');

    $raw = Cache::get('capell.install.test-install-id-3.output', '');
    $decoded = json_decode(trim((string) $raw));

    expect($decoded->type)->toBe('error')
        ->and($decoded->line)->toBe('Something failed');
});

it('CacheProgressReporter truncates individual lines before caching output', function (): void {
    $reporter = new CacheProgressReporter('test-install-id-long-line');
    $reporter->report(str_repeat('x', 9000));

    $raw = Cache::get('capell.install.test-install-id-long-line.output', '');
    $decoded = json_decode(trim((string) $raw));

    expect(strlen((string) $decoded->line))->toBe(8192);
});

it('CacheProgressReporter caps cached output to recent complete lines', function (): void {
    $reporter = new CacheProgressReporter('test-install-id-output-cap');

    for ($index = 0; $index < 400; $index++) {
        $reporter->report(str_repeat('x', 1000) . ' line ' . $index);
    }

    $raw = (string) Cache::get('capell.install.test-install-id-output-cap.output', '');

    expect(strlen($raw))->toBeLessThanOrEqual(262144)
        ->and($raw)->toEndWith("\n");

    $lines = array_map(json_decode(...), explode("\n", trim($raw)));

    expect($lines)->not->toContain(null)
        ->and(end($lines)->line)->toEndWith(' line 399');
});

it('CacheProgressReporter sets running status', function (): void {
    $reporter = new CacheProgressReporter('test-status-id');
    $reporter->markRunning();

    expect(Cache::get('capell.install.test-status-id.status'))->toBe('running');
});

it('CacheProgressReporter sets complete status', function (): void {
    $reporter = new CacheProgressReporter('test-status-id-2');
    $reporter->markComplete();

    expect(Cache::get('capell.install.test-status-id-2.status'))->toBe('complete');
});

it('CacheProgressReporter sets failed status', function (): void {
    $reporter = new CacheProgressReporter('test-status-id-3');
    $reporter->markFailed();

    expect(Cache::get('capell.install.test-status-id-3.status'))->toBe('failed');
});

it('CacheProgressReporter recreates missing file cache directories before writing', function (): void {
    config([
        'cache.default' => 'file',
        'cache.stores.file.path' => storage_path('framework/cache/data'),
    ]);

    File::deleteDirectory((string) config('cache.stores.file.path'));

    $reporter = new CacheProgressReporter('test-missing-cache-directory');
    $reporter->markRunning();
    $reporter->report('Cache directory was recreated');

    expect(File::isDirectory((string) config('cache.stores.file.path')))->toBeTrue()
        ->and(Cache::get('capell.install.test-missing-cache-directory.status'))->toBe('running')
        ->and((string) Cache::get('capell.install.test-missing-cache-directory.output'))->toContain('Cache directory was recreated');
});

it('FileCacheStoreDirectory retries file cache writes after missing directory failures', function (): void {
    config([
        'cache.default' => 'file',
        'cache.stores.file.path' => storage_path('framework/cache/data'),
    ]);

    File::deleteDirectory((string) config('cache.stores.file.path'));

    $store = Cache::store()->getStore();
    $failingStore = Mockery::mock(Store::class);
    $missing = true;
    $failingStore->shouldReceive('put')->andReturnUsing(function (string $key, mixed $value, int $seconds) use ($store, &$missing): bool {
        if ($missing) {
            $missing = false;
            File::deleteDirectory((string) config('cache.stores.file.path'));
            throw new ErrorException('file_put_contents(/tmp/missing/cache/file): Failed to open stream: No such file or directory');
        }

        return $store->put($key, $value, $seconds);
    });
    Cache::swap(new Repository($failingStore));

    $result = new FileCacheStoreDirectory(new Filesystem)->put('capell.install.test-retry.status', 'running', 7200);

    expect($result)->toBeTrue()
        ->and($store->get('capell.install.test-retry.status'))->toBe('running');
});

it('FileCacheStoreDirectory retries cache-sensitive callbacks after missing directory failures', function (): void {
    config([
        'cache.default' => 'file',
        'cache.stores.file.path' => storage_path('framework/cache/data'),
    ]);

    File::deleteDirectory((string) config('cache.stores.file.path'));

    $missing = true;
    $result = new FileCacheStoreDirectory(new Filesystem)->retryAfterMissingDirectoryFailure(
        function () use (&$missing): string {
            $firstAttempt = $missing;
            $missing = false;

            throw_if($firstAttempt, ErrorException::class, 'file_put_contents(/tmp/missing/cache/file): Failed to open stream: No such file or directory');

            return 'retried';
        },
    );

    expect($result)->toBe('retried')
        ->and(File::isDirectory((string) config('cache.stores.file.path')))->toBeTrue();
});

it('NullProgressReporter discards all output without error', function (): void {
    $reporter = new NullProgressReporter;

    ob_start();
    $reporter->step('x');
    $reporter->report('x');
    $reporter->error('x');

    $output = (string) ob_get_clean();

    expect($output)->toBe('')
        ->and(Cache::get('capell.install.x.output'))->toBeNull();
});
