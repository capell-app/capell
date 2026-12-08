<?php

declare(strict_types=1);

use Capell\Admin\Actions\Redirects\TestRedirectAction;
use Capell\Admin\Enums\RedirectTestOutcomeEnum;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Policies\RedirectPolicy;
use Capell\Core\Contracts\Security\ResolvesHostAddresses;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Redirects\PageUrlRedirectHitRecorder;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('redirect');

/** @param array<string, list<string>> $answers */
function fakeRedirectCheckDns(array $answers): void
{
    app()->instance(ResolvesHostAddresses::class, new readonly class($answers) implements ResolvesHostAddresses
    {
        /** @param array<string, list<string>> $answers */
        public function __construct(private array $answers) {}

        public function resolve(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    });
}

/**
 * A manual redirect on a site served at https://shop.example.test.
 *
 * @param  array<string, mixed>  $attributes
 */
function redirectOnTestDomain(string $url, array $attributes = []): PageUrl
{
    $language = Language::factory()->createOne();
    $site = Site::factory()->state(['language_id' => $language->id])->createOne();
    SiteDomain::factory()->state([
        'site_id' => $site->id,
        'language_id' => $language->id,
        'domain' => 'shop.example.test',
        'scheme' => 'https',
        'path' => null,
        'default' => true,
    ])->createOne();

    return PageUrl::factory()->manualRedirect()->site($site)->language($language)->createOne([
        'url' => $url,
        'target_url' => '/new',
        'status' => true,
        ...$attributes,
    ]);
}

/** The redirect reloaded with the relations the list eager-loads. */
function freshRedirect(PageUrl $redirect): PageUrl
{
    $fresh = $redirect->fresh(['site.defaultDomain', 'siteDomain']);
    assert($fresh instanceof PageUrl);

    return $fresh;
}

beforeEach(function (): void {
    Gate::policy(PageUrl::class, RedirectPolicy::class);
    fakeRedirectCheckDns(['shop.example.test' => ['93.184.216.34']]);
});

it('opens the old address on the site domain in a new tab', function (): void {
    test()->actingAsAdmin();
    $redirect = redirectOnTestDomain('/old-shoes');

    Livewire::test(ManageRedirects::class)
        ->assertActionHasUrl(TestAction::make('open-source')->table($redirect), 'https://shop.example.test/old-shoes')
        ->assertActionShouldOpenUrlInNewTab(TestAction::make('open-source')->table($redirect));
});

it('reports a working 301 chain with its first response, final page and hop count', function (): void {
    test()->actingAsAdmin();
    $redirect = redirectOnTestDomain('/old');
    Http::fake([
        'https://shop.example.test/old' => Http::response('', 301, ['Location' => '/middle']),
        'https://shop.example.test/middle' => Http::response('', 301, ['Location' => 'https://shop.example.test/new']),
        'https://shop.example.test/new' => Http::response('ok', 200),
    ]);

    Livewire::test(ManageRedirects::class)
        ->callAction(TestAction::make('test-redirect')->table($redirect))
        ->assertNotified(__('capell-admin::redirects.test_result_works'));

    $result = TestRedirectAction::run(freshRedirect($redirect));

    expect($result->outcome)->toBe(RedirectTestOutcomeEnum::Works)
        ->and($result->statusCode)->toBe(301)
        ->and($result->location)->toBe('/middle')
        ->and($result->finalUrl)->toBe('https://shop.example.test/new')
        ->and($result->finalStatusCode)->toBe(200)
        ->and($result->hops)->toBe(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://shop.example.test/new');
    // Every hop is marked as a check, so the site does not count it as a visit.
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader(PageUrlRedirectHitRecorder::CHECK_HEADER));
});

it('stops and warns when the redirects loop back to an address already visited', function (): void {
    test()->actingAsAdmin();
    $redirect = redirectOnTestDomain('/a');
    Http::fake([
        'https://shop.example.test/a' => Http::response('', 301, ['Location' => '/b']),
        'https://shop.example.test/b' => Http::response('', 302, ['Location' => '/a']),
    ]);

    Livewire::test(ManageRedirects::class)
        ->callAction(TestAction::make('test-redirect')->table($redirect))
        ->assertNotified(__('capell-admin::redirects.test_result_loop'));

    $result = TestRedirectAction::run(freshRedirect($redirect));

    expect($result->outcome)->toBe(RedirectTestOutcomeEnum::Loop)
        ->and($result->finalUrl)->toBe('https://shop.example.test/a')
        ->and($result->hops)->toBe(2);
});

it('reports an off-site destination as where the chain ends and never requests it', function (string $host, string $resolvesTo): void {
    test()->actingAsAdmin();
    $redirect = redirectOnTestDomain('/to-elsewhere', ['target_url' => 'https://' . $host . '/landing']);
    fakeRedirectCheckDns(['shop.example.test' => ['93.184.216.34'], $host => [$resolvesTo]]);
    Http::fake([
        'https://shop.example.test/to-elsewhere' => Http::response('', 301, ['Location' => 'https://' . $host . '/landing']),
        '*' => Http::response('should not be requested', 200),
    ]);

    Livewire::test(ManageRedirects::class)
        ->callAction(TestAction::make('test-redirect')->table($redirect))
        ->assertNotified(__('capell-admin::redirects.test_result_works'));

    $result = TestRedirectAction::run(freshRedirect($redirect));

    expect($result->outcome)->toBe(RedirectTestOutcomeEnum::Works)
        ->and($result->finalUrl)->toBe('https://' . $host . '/landing')
        ->and($result->finalStatusCode)->toBeNull()
        ->and($result->hops)->toBe(1);
    // Only the site's own address is requested; the check header never reaches another host.
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), $host));
    Http::assertSentCount(2);
})->with([
    'a third-party host' => ['partner.example.org', '203.0.113.7'],
    'a host that resolves to a private address' => ['intranet.example.test', '10.0.0.5'],
]);

it('refuses a loopback site domain outside the local environment', function (): void {
    test()->actingAsAdmin();
    $redirect = redirectOnTestDomain('/old');
    fakeRedirectCheckDns(['shop.example.test' => ['127.0.0.1']]);
    Http::fake();

    expect(TestRedirectAction::run(freshRedirect($redirect))->outcome)->toBe(RedirectTestOutcomeEnum::Blocked);
    Http::assertNothingSent();
});

it('hides the test action from people who cannot edit redirects', function (): void {
    Permission::findOrCreate('ViewAny:PageUrl');
    $redirect = redirectOnTestDomain('/old');
    $viewer = test()->createUserWithPermission('ViewAny:PageUrl');
    // Assigned to the redirect's site, so the row is listed and only edit permission is missing.
    $viewer->assignedSiteIds = collect([(int) $redirect->site_id]);

    test()->actingAs($viewer);

    Livewire::test(ManageRedirects::class)
        ->assertActionHidden(TestAction::make('test-redirect')->table($redirect));
});
