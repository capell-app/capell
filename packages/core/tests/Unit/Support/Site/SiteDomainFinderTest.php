<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Site\SiteDomainFinder;

it('finds the first enabled default domain across sites', function (): void {
    [$withoutDefault, $first, $second] = array_map(
        fn (bool $default): Site => Site::factory()->has(SiteDomain::factory()->state(['default' => $default, 'status' => true]), 'siteDomains')->createOne(),
        [false, true, true],
    );

    $found = expectPresent(SiteDomainFinder::firstEnabledDefault(collect([$withoutDefault, $first, $second])));

    expect($found->site_id)->toBe($first->id)
        ->and($found->default)->toBeTrue()
        ->and($found->status)->toBeTrue();
});

it('returns null when no enabled default domain exists', function (): void {
    $sites = collect([
        Site::factory()->has(SiteDomain::factory()->state(['default' => false, 'status' => true]), 'siteDomains')->create(),
    ]);

    expect(SiteDomainFinder::firstEnabledDefault($sites))->toBeNull();
});
