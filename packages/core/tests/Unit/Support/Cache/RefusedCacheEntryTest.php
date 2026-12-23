<?php

declare(strict_types=1);

use Capell\Core\Support\Cache\CapellCacheManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
        'capell.disable_cache_save_keys' => [],
    ]);
    Cache::flush();
    $this->manager = resolve(CapellCacheManager::class);
    $this->manager->setToCache('refused-entry', 'old');
    $this->manager->flushLocalCache();
});

it('builds a refused entry again and stores the new one', function (): void {
    $accepts = static fn (mixed $value): bool => $value !== 'old';

    expect($this->manager->rememberCache('refused-entry', static fn (): string => 'new', accepts: $accepts))->toBe('new');
    $this->manager->flushLocalCache();
    expect($this->manager->rememberCache('refused-entry', static fn (): string => 'newer', accepts: $accepts))->toBe('new');
});

it('refuses the copy kept in memory as well', function (): void {
    expect($this->manager->rememberCache('refused-entry', static fn (): string => 'unused'))->toBe('old')
        ->and($this->manager->rememberCache('refused-entry', static fn (): string => 'new', accepts: static fn (): bool => false))->toBe('new');
});

it('builds once when many visitors find the same refused entry', function (): void {
    $asked = 0;
    // Another visitor finishes the rebuild while this one waits for its turn.
    $accepts = function (mixed $value) use (&$asked): bool {
        if (++$asked === 1) {
            (new CapellCacheManager)->setToCache('refused-entry', 'built by the first visitor');
        }

        return $value !== 'old';
    };

    $value = $this->manager->rememberCache('refused-entry', static fn (): string => 'built twice', accepts: $accepts);

    expect($value)->toBe('built by the first visitor')->and($asked)->toBe(2);
});

it('keeps a stored null without asking about it', function (): void {
    $this->manager->rememberCache('null-entry', static fn (): null => null);
    $this->manager->flushLocalCache();

    expect($this->manager->rememberCache('null-entry', static fn (): string => 'built', accepts: static fn (): bool => false))->toBeNull();
});

it('counts up for every process and never returns to a number after the counter is lost', function (): void {
    $first = $this->manager->incrementSharedCounter('shared-counter');
    config(['app.url' => 'http://worker.test:8080']);
    $second = (new CapellCacheManager)->incrementSharedCounter('shared-counter');
    Cache::flush();
    $third = $this->manager->incrementSharedCounter('shared-counter');

    expect($second)->toBe($first + 1)->and($third)->toBeGreaterThan($second);
});

it('takes the clock when the counter is dropped while it is counted', function (): void {
    $store = Mockery::mock(new ArrayStore);
    $store->shouldReceive('increment')->once()->andReturnFalse();
    Cache::extend('forgetful', fn (): Repository => Cache::repository($store));
    config(['cache.default' => 'forgetful', 'cache.stores.forgetful' => ['driver' => 'forgetful']]);
    $before = (int) (microtime(true) * 1_000_000);

    $number = $this->manager->incrementSharedCounter('shared-counter');

    expect($number)->toBeGreaterThanOrEqual($before)->and(Cache::get('shared-counter'))->toBe($number);
});
