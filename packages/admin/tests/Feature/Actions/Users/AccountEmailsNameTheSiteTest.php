<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Actions\Users\ResendUserInvitationAction;
use Capell\Admin\Actions\Users\SendTwoFactorRemindersAction;
use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Notifications\TwoFactorReminderNotification;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mime\Email;

uses(CreatesAdminUser::class)->group('user');

dataset('emails', ['invitation' => ['invitation'], 'invitation sent again' => ['resend'], 'two-factor reminder' => ['reminder']]);

beforeEach(function (): void {
    config([
        'app.name' => 'Laravel',
        'app.url' => 'http://localhost',
        'mail.default' => 'array',
        'mail.from' => ['address' => 'hello@example.test', 'name' => 'Example sender'],
        'auth.providers.users.model' => Person::class,
    ]);
    URL::useOrigin('https://cms.example.test');
    AssignPermissionsToRole::run(resources: ResourceEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    if (! Schema::hasColumn('users', 'app_authentication_secret')) {
        Schema::table('users', fn (Blueprint $table) => $table->text('app_authentication_secret')->nullable());
    }

    test()->actingAs(accountEmailPerson('super_admin', [null], ['name' => 'Olive Owner']));
});

afterEach(function (): void {
    auth()->logout();
});

/**
 * @param  list<int|null>  $siteIds  Where they hold the role: a site, or null for the whole account.
 * @param  array<string, mixed>  $attributes
 */
function accountEmailPerson(string $role, array $siteIds, array $attributes = []): Person
{
    $person = Person::query()->whereKey(test()->createUser($attributes)->getKey())->firstOrFail();

    foreach ($siteIds as $siteId) {
        DB::table('model_has_roles')->insert([
            'role_id' => Role::findByName($role)->getKey(),
            'model_type' => $person->getMorphClass(),
            'model_id' => $person->getKey(),
            'team_id' => $siteId,
        ]);
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return $person;
}

/** @param list<string> $names */
function sitesCalled(array $names): void
{
    foreach ($names as $name) {
        Site::factory()->createOne(['name' => $name]);
    }
}

/**
 * Sends the email for real, to someone with this role on these sites, and returns what arrives.
 *
 * @param  list<string>  $siteNames
 * @param  array<string, mixed>  $attributes
 */
function emailReceived(string $email, array $siteNames, array $attributes = [], bool $superAdmin = false): Email
{
    $owner = auth()->user();
    throw_unless($owner instanceof Person, RuntimeException::class, 'Nobody is signed in.');
    $siteIds = array_values(Site::query()->whereIn('name', $siteNames)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    sentEmails()->flush();

    if ($email === 'invitation') {
        InviteUserAction::run(new UserInvitationData('Sam Jones', 'sam@example.test', RolePreset::Editor, $siteIds), $owner);
    } else {
        $person = $superAdmin
            ? accountEmailPerson('super_admin', [null], ['name' => 'Sam Jones', ...$attributes])
            : accountEmailPerson('editor', $siteIds, ['name' => 'Sam Jones', ...$attributes]);

        if ($email === 'resend') {
            InvitationPasswordBroker::broker()->createToken($person);
            ResendUserInvitationAction::run($person, $owner);
        } else {
            expect(SendTwoFactorRemindersAction::run([$person], $owner))->toBe(1);
        }
    }

    $messages = sentEmails()->messages();
    expect($messages)->toHaveCount(1);
    $message = $messages->first()?->getOriginalMessage();
    throw_unless($message instanceof Email, RuntimeException::class, 'No email arrived.');

    return $message;
}

function sentEmails(): ArrayTransport
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    throw_unless($transport instanceof ArrayTransport, RuntimeException::class, 'Emails are not kept in memory.');

    return $transport;
}

function subjectFor(string $email, string $sites): string
{
    return $email === 'reminder' ? 'Turn on two-factor sign-in for ' . $sites : 'You have been invited to edit ' . $sites;
}

/** The words someone reads in an HTML email. Its title is left out: that is the application's own layout. */
function wordsOf(Email $email): string
{
    $html = (string) preg_replace('/<(style|title).*?<\/\1>/s', '', (string) $email->getHtmlBody());

    return html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags($html)), ENT_QUOTES);
}

it('names the site everywhere in the email, and never the app', function (string $email): void {
    sitesCalled(['Alpha', 'Beta']);

    $message = emailReceived($email, ['Alpha']);
    $words = wordsOf($message);

    expect($message->getSubject())->toBe(subjectFor($email, 'Alpha'))
        ->and($words)->toContain('Alpha')->not->toContain('Beta')
        ->and((string) $message->getTextBody())->toContain('Alpha')
        // The header, sign-off and footer as well as the message itself.
        ->and(substr_count($words, 'Alpha'))->toBeGreaterThanOrEqual(4);

    foreach ([(string) $message->getSubject(), $words, (string) $message->getTextBody()] as $part) {
        expect($part)->not->toContain('Laravel')
            ->and($part)->not->toContain('localhost');
    }
})->with('emails');

it('leads to the address of the site they work on, not to the address the admin was opened at', function (string $email): void {
    sitesCalled(['Alpha', 'Beta']);
    foreach (['Alpha' => 'alpha.example.test', 'Beta' => 'beta.example.test'] as $name => $domain) {
        $site = Site::query()->where('name', $name)->firstOrFail();
        SiteDomain::query()->where('site_id', $site->getKey())->delete();
        SiteDomain::factory()->for($site)->createOne(['domain' => $domain, 'scheme' => 'https', 'path' => null, 'default' => true]);
    }

    $html = (string) emailReceived($email, ['Beta'])->getHtmlBody();

    expect($html)->toContain('href="https://beta.example.test"')
        ->not->toContain('alpha.example.test')
        ->not->toContain('://cms.example.test"')
        // The button still opens the admin.
        ->toContain('://cms.example.test/');
})->with('emails');

it('still sends a reminder that was queued before it carried the address of the site', function (): void {
    // A property that holds its default is left out, so this is stored exactly as it was before the address was added.
    $queued = serialize(new TwoFactorReminderNotification('https://cms.example.test/admin', false, 'Olive Owner', 'Alpha'));
    $notification = unserialize($queued);

    expect($queued)->not->toContain('siteUrl')
        ->and($notification)->toBeInstanceOf(TwoFactorReminderNotification::class)
        ->and($notification instanceof TwoFactorReminderNotification ? (string) $notification->toMail(new Person)->render() : '')->toContain('href="https://cms.example.test"');
});

it('names up to three sites, and counts the rest of a longer list', function (string $email, array $sites, string $named): void {
    $sites = array_values(array_filter($sites, is_string(...)));
    sitesCalled([...$sites, 'Not theirs']);

    $message = emailReceived($email, $sites);

    expect($message->getSubject())->toBe(subjectFor($email, $named))
        ->and(wordsOf($message))->toContain($named)->not->toContain('Not theirs');
})->with('emails')->with([
    'two sites' => [['Beta', 'Alpha'], 'Alpha and Beta'],
    'three sites' => [['Alpha', 'Beta', 'Gamma'], 'Alpha, Beta and Gamma'],
    'five sites' => [['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'], 'Alpha, Beta and 3 more sites'],
]);

it('names the address they sign in at when there is no site', function (string $email): void {
    $message = emailReceived($email, []);

    expect($message->getSubject())->toBe(subjectFor($email, 'cms.example.test'))
        ->and(wordsOf($message))->toContain('cms.example.test')->not->toContain('Laravel');
})->with('emails');

it('names every site for a super admin', function (string $email): void {
    sitesCalled(['Alpha', 'Beta']);

    expect(emailReceived($email, [], superAdmin: true)->getSubject())->toBe(subjectFor($email, 'Alpha and Beta'));
})->with(['resend', 'reminder']);

it('writes the email in the admin language the person chose, where it is translated', function (string $email, string $subject): void {
    sitesCalled(['Alpha', 'Beta']);
    $language = Language::factory()->forCountry('Deutsch', 'de', 'de', 'de')->create(['status' => true]);
    resolve(Translator::class)->addLines([
        'site_permissions.and' => ' und ',
        'invitations.mail.subject' => 'Einladung für :site',
        'users_list.two_factor_reminder.mail.subject' => 'Zwei Schritte für :site',
        'account_emails.button_help' => 'Falls die Schaltfläche nicht geht, öffnen Sie diese Adresse:',
    ], 'de', 'capell-admin');

    $message = emailReceived($email, ['Alpha', 'Beta'], ['preferred_admin_language_id' => $language->getKey()]);

    expect($message->getSubject())->toBe($subject)
        ->and(wordsOf($message))->toContain('Alpha und Beta')->toContain('Falls die Schaltfläche nicht geht')
        // Not translated in this test, so it stays in English instead of showing a key.
        ->toContain('Hello,')
        ->and(app()->getLocale())->toBe('en');
})->with([
    'invitation sent again' => ['resend', 'Einladung für Alpha und Beta'],
    'two-factor reminder' => ['reminder', 'Zwei Schritte für Alpha und Beta'],
]);

it('shows a site name as plain text, never as a link or emphasis', function (string $email): void {
    sitesCalled(['[Alpha](https://elsewhere.test) *now* & <b>more</b>']);

    $message = emailReceived($email, ['[Alpha](https://elsewhere.test) *now* & <b>more</b>']);
    $html = (string) $message->getHtmlBody();

    expect($message->getSubject())->toBe(subjectFor($email, '[Alpha](https://elsewhere.test) *now* & <b>more</b>'))
        ->and($html)->not->toContain('href="https://elsewhere.test"')
        ->and($html)->not->toContain('<em>now</em>')
        ->and($html)->not->toContain('<b>more</b>');
})->with('emails');

it('writes names in the plain-text version as they are', function (string $email, string $name): void {
    sitesCalled([$name]);

    expect((string) emailReceived($email, [$name])->getTextBody())->toContain($name)->not->toContain('\\');
})->with('emails')->with(['1. FC Köln', 'My_Site *v2*', "Tom & Jerry's"]);
