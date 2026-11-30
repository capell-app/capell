<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

uses(CreatesAdminUser::class)
    ->group('admin');

function renderSiteSwitcher(Site $current, Site $other): string
{
    $request = Request::create('/admin/pages', Symfony\Component\HttpFoundation\Request::METHOD_GET, ['foo' => 'bar']);
    $request->setLaravelSession(resolve(Session::class));
    $request->session()->put('capell.current_site_id', $current->getKey());
    app()->instance('request', $request);

    return view('capell-admin::components.header.sites', [
        'sites' => $current->newCollection([$current, $other]),
    ])->render();
}

it('offers a switch link for other sites and marks the current site in words', function (): void {
    $current = Site::factory()->createOne(['name' => 'Editorial Site']);
    $other = Site::factory()->createOne(['name' => 'Shop Site']);
    test()->actingAsAdmin();

    $html = renderSiteSwitcher($current, $other);

    expect($html)
        ->toContain('foo=bar&amp;site=' . $other->getKey())
        ->not->toContain('foo=bar&amp;site=' . $current->getKey())
        ->toContain(__('capell-admin::generic.use_site_in_admin', ['site' => 'Shop Site']))
        ->toContain(__('capell-admin::generic.current_site'))
        ->toContain('aria-current="true"')
        ->toContain('aria-label="' . e(__('capell-admin::generic.site_switcher_label', ['site' => 'Editorial Site'])) . '"');
});

it('shows a single site as a plain preview link instead of a switcher', function (): void {
    $only = Site::factory()->createOne(['name' => 'Only Site']);
    $domain = SiteDomain::factory()->for($only)->createOne();
    test()->actingAsAdmin();

    $html = view('capell-admin::components.header.sites', ['sites' => $only->newCollection([$only->fresh('siteDomains')])])->render();

    expect($html)
        ->toContain('data-capell-site-preview')
        ->toContain(__('capell-admin::generic.preview_site'))
        ->toContain('href="' . e($domain->fresh()->full_url) . '"')
        ->not->toContain('data-capell-site-switcher')
        ->not->toContain(__('capell-admin::generic.all_sites'))
        ->not->toContain(__('capell-admin::generic.use_site_in_admin', ['site' => 'Only Site']));
});

it('previews the default domain when a single site has several domains', function (): void {
    $only = Site::factory()->createOne(['name' => 'Only Site']);
    $other = SiteDomain::factory()->for($only)->createOne(['default' => false, 'domain' => 'other.example.test']);
    $default = SiteDomain::factory()->for($only)->default()->createOne(['domain' => 'main.example.test']);
    test()->actingAsAdmin();

    $html = view('capell-admin::components.header.sites', ['sites' => $only->newCollection([$only->fresh(['siteDomains', 'defaultDomain'])])])->render();

    expect($html)
        ->toContain('href="' . e($default->fresh()->full_url) . '"')
        ->not->toContain('href="' . e($other->fresh()->full_url) . '"');
});

it('links to site settings only for a person who can update the site', function (): void {
    $current = Site::factory()->createOne(['name' => 'Editorial Site']);
    $other = Site::factory()->createOne(['name' => 'Shop Site']);

    test()->actingAsAdmin();
    expect(renderSiteSwitcher($current, $other))->toContain(__('capell-admin::generic.edit_site_settings'));

    test()->actingAsUser();
    expect(renderSiteSwitcher($current, $other))->not->toContain(__('capell-admin::generic.edit_site_settings'));
});
