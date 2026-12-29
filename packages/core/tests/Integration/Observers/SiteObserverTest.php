<?php

declare(strict_types=1);

use Capell\Core\Enums\CacheEnum;
use Capell\Core\Models\Site;
use Capell\Core\Support\CapellCoreHelper;
use Illuminate\Support\Facades\Cache;

it('clears total sites cache on create/delete', function (): void {
    config()->set('cache.default', 'array');

    Cache::driver('array')->forever(CacheEnum::TotalSites->value, 123);

    $site = Site::factory()->createOne();

    expect(Cache::driver('array')->get(CacheEnum::TotalSites->value))->toBeNull();

    Cache::driver('array')->forever(CacheEnum::TotalSites->value, 123);

    $site->delete();

    expect(Cache::driver('array')->get(CacheEnum::TotalSites->value))->toBeNull();
});

it('answers again which sites there are and whether one is the default once a site is saved', function (): void {
    $site = Site::factory()->createOne(['name' => 'Before', 'default' => false]);
    $answers = static fn (): array => [
        CapellCoreHelper::getSite($site->id)?->name,
        CapellCoreHelper::getSites()->pluck('name')->all(),
        CapellCoreHelper::hasDefaultSite(),
    ];

    expect($answers())->toBe(['Before', ['Before'], false]);

    $site->update(['name' => 'After', 'default' => true]);

    expect($answers())->toBe(['After', ['After'], true]);
});
