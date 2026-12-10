<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Testing\Filament\SiteScopedResourceAudit;
use Capell\Admin\Tests\Fixtures\SiteScoping\ScopedPageResource;
use Capell\Admin\Tests\Fixtures\SiteScoping\UnscopedPageResource;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

/**
 * Resources whose records are the same on every site, with the reason. Keep each entry
 * deliberate: a site-owned resource missing from here and not narrowed fails the build.
 *
 * @return array<class-string, string>
 */
function globalResources(): array
{
    return require __DIR__ . '/global-resources.php';
}

/** @return array{0: User, 1: User} someone restricted to one site, and someone who may use every site */
function siteScopingActors(): array
{
    $site = Site::factory()->createOne();
    Site::factory()->createOne();

    $restricted = User::factory()->createOne();
    $restricted->assignedSiteIds = collect([(int) $site->getKey()]);

    Role::findOrCreate((string) config('capell.roles.super_admin', 'super_admin'), 'web');
    $global = test()->createUserWithRole((string) config('capell.roles.super_admin', 'super_admin'));

    return [$restricted, $global];
}

it('narrows every registered site-owned resource to the sites a person may use', function (): void {
    [$restricted, $global] = siteScopingActors();
    $resources = SiteScopedResourceAudit::registeredResources();
    $siteOwned = array_filter($resources, SiteScopedResourceAudit::isSiteOwned(...));

    // Guards the guard: if site ownership stopped being detected, nothing would be checked.
    expect($siteOwned)->toContain(PageResource::class)
        ->and(SiteScopedResourceAudit::unscoped($resources, $restricted, $global, globalResources()))->toBe([]);
});

it('reports a resource on a site-owned model that skips the site scope', function (): void {
    [$restricted, $global] = siteScopingActors();

    expect(SiteScopedResourceAudit::unscoped([UnscopedPageResource::class, ScopedPageResource::class], $restricted, $global))
        ->toHaveKeys([UnscopedPageResource::class])
        ->not->toHaveKey(ScopedPageResource::class)
        ->and(SiteScopedResourceAudit::unscoped([UnscopedPageResource::class], $restricted, $global, [UnscopedPageResource::class => 'Fixture']))->toBe([]);
});

it('keeps every allowlisted resource registered and site-owned, so the list does not go stale', function (): void {
    $registered = SiteScopedResourceAudit::registeredResources();
    $stale = [];

    foreach (globalResources() as $resource => $reason) {
        if (! in_array($resource, $registered, true) || ! SiteScopedResourceAudit::isSiteOwned($resource) || trim($reason) === '') {
            $stale[] = $resource;
        }
    }

    expect($stale)->toBe([]);
});
