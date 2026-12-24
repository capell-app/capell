<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\Diagnostics\BuildProductionEnvironmentDiagnosticsAction;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\EmailUserSignInLinkAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Actions\Users\RequireUserPasswordResetAction;
use Capell\Admin\Actions\Users\ResendUserInvitationAction;
use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Notifications\PasswordChangedNotification;
use Capell\Admin\Support\Auth\AccountLinkAddress;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Auth\Notifications\VerifyEmailChange;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\postJson;

use Symfony\Component\Mime\Email;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config([
        'app.url' => 'https://install.test',
        'mail.default' => 'array',
        'queue.default' => 'sync',
        'filament-shield.panel_user.enabled' => true,
        'capell-admin.login_links.email_requests' => true,
    ]);

    if (! Schema::hasTable('password_reset_tokens')) {
        Schema::create('password_reset_tokens', static function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    AssignPermissionsToRole::run(resources: ResourceEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();
});

function accountOwner(string $email = 'owner@example.test'): User
{
    return test()->createUserWithRole('super_admin', ['email' => $email]);
}

/** Everything after this is asked for at the given address. */
function askedAt(string $origin): void
{
    $request = Request::create($origin . '/admin');
    app()->instance('request', $request);
    URL::setRequest($request);
}

/** Opens a page of the panel at an address and presses its button, both as a browser would. */
function pressAt(string $origin, string $path, string $email): TestResponse
{
    $page = test()->get($origin . $path)->assertSuccessful();
    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);

    foreach ($matches[1] as $raw) {
        $snapshot = html_entity_decode($raw, ENT_QUOTES);
        $state = json_decode($snapshot, true)['data'] ?? [];
        $field = array_key_exists('data', $state) ? 'data.email' : (array_key_exists('email', $state) ? 'email' : null);

        if ($field !== null) {
            return postJson($origin . resolve('livewire')->getUpdateUri(), ['_token' => csrf_token(), 'components' => [[
                'snapshot' => $snapshot,
                'updates' => [$field => $email],
                'calls' => [['path' => '', 'method' => 'request', 'params' => []]],
            ]]], ['X-Livewire' => '1'])->assertSuccessful();
        }
    }

    throw new RuntimeException('The page has no form.');
}

/** @return list<Email> */
function accountEmails(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);

    $emails = [];

    foreach ($transport->messages() as $sent) {
        $email = $sent->getOriginalMessage();
        assert($email instanceof Email);
        $emails[] = $email;
    }

    return $emails;
}

/** The link of the newest email's button. */
function emailedLink(string $part = 'signature='): string
{
    $emails = accountEmails();
    $newest = end($emails);
    throw_unless($newest instanceof Email, RuntimeException::class, 'No email arrived.');
    preg_match_all('/href="([^"]+)"/', (string) $newest->getHtmlBody(), $matches);

    foreach ($matches[1] as $link) {
        if (str_contains($link, $part)) {
            return html_entity_decode($link);
        }
    }

    throw new RuntimeException('The email has no such link.');
}

function invitedPerson(User $owner): User
{
    InviteUserAction::run(new UserInvitationData('New Colleague', 'colleague@example.test', RolePreset::Editor), $owner);

    return User::query()->where('email', 'colleague@example.test')->firstOrFail();
}

/** @param  array<string, mixed>  $attributes */
function siteAt(?string $domain, array $attributes = []): SiteDomain
{
    return SiteDomain::factory()->create([
        'site_id' => Site::factory()->createOne()->getKey(),
        'domain' => $domain,
        'scheme' => 'https',
        'path' => null,
        ...$attributes,
    ]);
}

function appUrlRow(): object
{
    return new Collection(BuildProductionEnvironmentDiagnosticsAction::run())
        ->firstWhere('label', __('capell-admin::diagnostics.app_url'));
}

dataset('account emails', [
    'password reset' => [static function (): void {
        accountOwner();
        pressAt('https://unlisted.test', '/admin/password-reset/request', 'owner@example.test');
    }],
    'sign-in link asked for' => [static function (): void {
        accountOwner();
        pressAt('https://unlisted.test', '/admin/sign-in-link/request', 'owner@example.test');
    }],
    'sign-in link sent by an administrator' => [static function (): void {
        $person = accountOwner('person@example.test');
        $owner = accountOwner();
        test()->actingAs($owner);
        askedAt('https://unlisted.test');
        EmailUserSignInLinkAction::run($person, $owner);
        auth()->logout();
    }],
    'password reset required by an administrator' => [static function (): void {
        $person = accountOwner('person@example.test');
        $owner = accountOwner();
        test()->actingAs($owner);
        askedAt('https://unlisted.test');
        RequireUserPasswordResetAction::run($person, $owner);
        auth()->logout();
    }],
    'invitation' => [static function (): void {
        $owner = accountOwner();
        test()->actingAs($owner);
        askedAt('https://unlisted.test');
        invitedPerson($owner);
        auth()->logout();
    }],
    'invitation sent again' => [static function (): void {
        $owner = accountOwner();
        test()->actingAs($owner);
        $person = invitedPerson($owner);
        askedAt('https://unlisted.test');
        ResendUserInvitationAction::run($person, $owner);
        auth()->logout();
    }],
]);

it("builds the link from the site's own address, and the link opens", function (Closure $send): void {
    $send();

    $url = emailedLink();

    expect($url)->toStartWith('https://install.test/admin/');
    foreach (accountEmails() as $email) {
        expect($email->getHtmlBody() . $email->getTextBody())->not->toContain('unlisted.test');
    }

    test()->get($url)->assertSuccessful();
    test()->get($url . '0')->assertForbidden();
})->with('account emails');

it("builds the verification link from the site's own address", function (): void {
    $owner = accountOwner();
    $notification = new VerifyEmail;
    askedAt('https://unlisted.test');
    // Any signed address of the installation stands in for the panel's verification page.
    $notification->url = URL::temporarySignedRoute('filament.admin.auth.password-reset.reset', now()->addHour(), ['email' => 'owner@example.test']);

    $owner->notify($notification);

    $url = emailedLink();
    expect($url)->toStartWith('https://install.test/admin/')
        ->and(URL::hasValidSignature(Request::create($url)))->toBeTrue();
});

it("leads to the site's own address from the email about a changed password", function (): void {
    $owner = accountOwner();
    askedAt('https://unlisted.test');

    $owner->notify(new PasswordChangedNotification);

    expect(emailedLink('/password-reset/request'))->toBe('https://install.test/admin/password-reset/request');
});

it('sends neither email about a new address until the address is known', function (): void {
    $owner = accountOwner();

    foreach (['https://unlisted.test' => 0, 'https://install.test' => 2] as $origin => $expected) {
        askedAt($origin);
        $url = URL::temporarySignedRoute('filament.admin.auth.password-reset.reset', now()->addHour());
        $verify = new VerifyEmailChange;
        $verify->url = $url;
        $owner->notify(new NoticeOfEmailChangeRequest('new@example.test', $url));
        $owner->notify($verify);

        expect(accountEmails())->toHaveCount($expected);
    }
});

it('keeps the address a person used when the installation knows it', function (string $origin, Closure $arrange): void {
    $arrange();
    accountOwner();

    pressAt($origin, '/admin/password-reset/request', 'owner@example.test');

    $url = emailedLink();
    expect($url)->toStartWith($origin . '/admin/');
    test()->get($url)->assertSuccessful();
    expect(resolve(AccountLinkAddress::class)->recentlyMoved())->toBeFalse();
})->with([
    'APP_URL' => ['https://install.test', static fn (): null => null],
    'APP_URL seen as http behind a proxy' => ['http://install.test', static fn (): null => null],
    'APP_URL with a port' => ['http://install.test:8443', static fn () => config(['app.url' => 'http://install.test:8443'])],
    'a local address on a port nobody named' => ['http://localhost:8200', static fn () => config(['app.url' => 'http://localhost'])],
    'the first of two sites' => ['https://first.test', static function (): void {
        siteAt('first.test');
        siteAt('second.test');
    }],
    'the second of two sites' => ['https://second.test', static function (): void {
        siteAt('first.test');
        siteAt('second.test');
    }],
    'a site on its own port' => ['https://first.test:9443', static fn (): SiteDomain => siteAt('first.test', ['port' => 9443])],
]);

it('uses APP_URL for an address no active site has', function (Closure $arrange): void {
    $arrange();
    accountOwner();

    pressAt('https://unlisted.test', '/admin/password-reset/request', 'owner@example.test');

    expect(emailedLink())->toStartWith('https://install.test/admin/');
})->with([
    'a site that answers on any address' => [static fn (): SiteDomain => siteAt(null)],
    'a domain that is turned off' => [static fn (): SiteDomain => siteAt('unlisted.test', ['status' => false])],
    'a deleted domain' => [static fn () => siteAt('unlisted.test')->delete()],
    'a site that is turned off' => [static fn () => siteAt('unlisted.test')->site->forceFill(['status' => false])->saveQuietly()],
]);

it('drops a port that nothing names, and keeps the known host', function (): void {
    siteAt('first.test');
    $links = resolve(AccountLinkAddress::class);

    expect($links->trusted('https://first.test:4444/admin/login'))->toBe('https://first.test/admin/login')
        ->and($links->trusted('https://install.test:4444/admin/login'))->toBe('https://install.test/admin/login');
});

it('knows the admin domain and the domains of every panel', function (): void {
    config(['capell-admin.domain' => 'manage.test']);
    resolve(PanelRegistry::class)->register(Panel::make()->id('members')->path('members')->domains(['members.test', '{team}.teams.test']));
    $links = resolve(AccountLinkAddress::class);

    foreach (['https://manage.test/login', 'https://members.test/members', 'https://red.teams.test/members'] as $known) {
        expect($links->trusted($known))->toBe($known);
    }

    foreach (['https://notmembers.test/members', 'https://members.test.unlisted.test/members', 'https://a.b.teams.test/members'] as $unknown) {
        expect($links->trusted($unknown))->toBe('https://install.test/members');
    }
});

it('keeps the address the application forces on its links in code', function (): void {
    URL::useOrigin('https://forced.test');
    accountOwner();

    pressAt('https://unlisted.test', '/admin/password-reset/request', 'owner@example.test');

    expect(emailedLink())->toStartWith('https://forced.test/admin/');
    test()->get(emailedLink())->assertSuccessful();
});

it('does not take the address of the request for one the application forces', function (): void {
    askedAt('https://unlisted.test');
    URL::useOrigin('https://unlisted.test');

    expect(resolve(AccountLinkAddress::class)->trusted(url('/admin/login')))->toBe('https://install.test/admin/login');
});

it('does not know every host because a panel gives each team its own domain', function (): void {
    resolve(PanelRegistry::class)->register(Panel::make()->id('teams')->path('teams')->domains(['{team}']));

    expect(resolve(AccountLinkAddress::class)->trusted('https://unlisted.test/teams'))->toBe('https://install.test/teams');
});

it('signs the link for an installation in a sub-folder', function (string $origin, string $folder): void {
    config(['app.url' => 'https://install.test/cms']);
    $server = static fn (string $folder): array => ['SCRIPT_NAME' => $folder . '/index.php', 'SCRIPT_FILENAME' => 'index.php'];
    URL::setRequest(Request::create($origin . $folder . '/admin', server: $server($folder)));

    $url = resolve(AccountLinkAddress::class)->trusted(
        URL::signedRoute('filament.admin.auth.password-reset.reset', ['email' => 'owner+one@example.test', 'token' => 'a b']),
    );

    expect($url)->toStartWith('https://install.test/cms/admin/password-reset/reset?')
        ->and(URL::hasValidSignature(Request::create($url, server: $server('/cms'))))->toBeTrue();
})->with([
    'asked for inside the folder' => ['https://unlisted.test', '/cms'],
    'asked for outside the folder' => ['https://unlisted.test', ''],
    'at the known address' => ['https://install.test', '/cms'],
]);

it('signs the link when the installation serves public pages with a link generator of their own', function (): void {
    // Frontend gives Laravel's class a second generator, which has no signing key.
    app()->bind(UrlGenerator::class, static fn (): UrlGenerator => new UrlGenerator(Route::getRoutes(), request()));
    accountOwner();

    pressAt('https://unlisted.test', '/admin/password-reset/request', 'owner@example.test');

    expect(emailedLink())->toStartWith('https://install.test/admin/');
    test()->get(emailedLink())->assertSuccessful();
});

it('does not give a good signature to a link that had none', function (): void {
    $url = resolve(AccountLinkAddress::class)->trusted('https://unlisted.test/admin/password-reset/reset?token=x&signature=wrong');

    expect(URL::hasValidSignature(Request::create($url)))->toBeFalse();
});

it('says in the log and in Site Health which setting to correct', function (): void {
    config(['app.url' => 'http://localhost']);
    $log = Log::spy();
    accountOwner();

    pressAt('https://unlisted.test', '/admin/password-reset/request', 'owner@example.test');
    resolve(AccountLinkAddress::class)->trusted('https://unlisted.test/admin');

    expect(emailedLink())->toStartWith('http://localhost/admin/')
        ->and(appUrlRow())
        ->status->toBe('amber')
        ->detail->toBe(__('capell-admin::diagnostics.app_url_account_links', ['url' => 'http://localhost']))
        ->remediation->toContain('APP_URL')
        ->and(json_encode(appUrlRow()))->not->toContain('unlisted.test');

    $log->shouldHaveReceived('warning')
        ->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'set APP_URL') && ! str_contains($message . json_encode($context), 'unlisted.test'))
        ->once();

    config(['app.url' => 'https://install.test']);
    expect(appUrlRow()->status)->toBe('green');
});
