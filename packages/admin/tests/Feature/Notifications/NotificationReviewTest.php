<?php

declare(strict_types=1);

use Capell\Admin\Actions\Notifications\SendToNotificationGroupAction;
use Capell\Admin\Filament\Pages\NotificationSettingsPage;
use Capell\Admin\Models\AdminNotificationChannel;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Admin\Support\Notifications\SlackConnection;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Tests\Fixtures\Notifications\EnquiryNotification;
use Capell\Admin\Tests\Support\NotificationPeople;
use Capell\Admin\Tests\Support\NotificationsTable;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    NotificationsTable::create();
    $this->actingAsAdmin();
    foreach (['editor', 'author'] as $role) {
        Role::findOrCreate($role, 'web');
    }
});

const REVIEW_WEBHOOK = 'https://hooks.slack.com/services/T0/B0/very-secret';

/**
 * @param  list<Model>  $people
 * @param  array<string, mixed>  $options
 */
function reviewGroup(array $people, array $options = []): void
{
    resolve(AdminNotificationGroupRegistry::class)->register(...[
        'key' => 'enquiries',
        'label' => 'New enquiries',
        'description' => 'Somebody wrote to the site.',
        'defaultRecipients' => static fn (): Collection => NotificationPeople::these($people),
        'channels' => ['capell', 'mail', 'slack'],
        'defaultChannels' => ['mail'],
        ...$options,
    ]);
}

/** @param  list<Response>  $answers */
function reviewSlack(array $answers): void
{
    $calls = new ArrayObject;
    test()->slackCalls = $calls;
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($calls));

    app()->instance(Client::class, new Client(['handler' => $stack, 'allow_redirects' => false]));
}

function reviewRole(string $role): string
{
    return (string) Role::findByName($role, 'web')->getKey();
}

/** @param  list<string>  $channels */
function reviewDefault(string $role, array $channels, bool $peopleMayChange = true): void
{
    AdminNotificationRoleDefault::query()->create(['role_key' => reviewRole($role), 'group_key' => 'enquiries', 'channels' => $channels, 'people_may_change' => $peopleMayChange]);
}

it('connects Slack again after the application key has changed', function (): void {
    SlackConnection::connect(REVIEW_WEBHOOK, '#website');
    AdminNotificationChannel::encryptUsing(new Encrypter(random_bytes(32), 'AES-256-CBC'));

    try {
        expect(SlackConnection::isReady())->toBeFalse();
        SlackConnection::connect('https://hooks.slack.com/services/T0/B0/new', '#website');
        expect(SlackConnection::address())->toBe('https://hooks.slack.com/services/T0/B0/new');
    } finally {
        AdminNotificationChannel::encryptUsing(null);
    }
});

it('still writes to Slack for the next person when it did not take the message for the first', function (): void {
    reviewSlack([new Response(500), new Response(200), new Response(200)]);
    SlackConnection::connect(REVIEW_WEBHOOK, '#website');
    reviewGroup([$this->createUser(), $this->createUser(), $this->createUser()], ['defaultChannels' => ['slack']]);

    SendToNotificationGroupAction::run(new EnquiryNotification);

    // Refused, taken, and not once more.
    expect($this->slackCalls)->toHaveCount(2);
});

it('does not count a redirect as a message that arrived', function (): void {
    reviewSlack([new Response(302, ['Location' => 'https://example.org'])]);
    SlackConnection::connect(REVIEW_WEBHOOK, '#website');

    Livewire::test(NotificationSettingsPage::class)->callAction('testSlack')->assertNotified(__('capell-admin::notification_settings.slack_test_failed'));
});

it('sends what a role shows as switched on, beside a role that is switched off', function (): void {
    $both = $this->createUserWithRole(['editor', 'author']);
    reviewGroup([$both]);
    reviewDefault('editor', []);

    $rules = new NotificationRules;
    $group = NotificationPeople::group('enquiries');

    expect($rules->channelsOfRole(reviewRole('author'), $group))->toBe(['mail'])
        ->and($rules->channelsFor($both, $group))->toBe(['mail']);
});

it('forgets what was set for a role that may no longer receive the message', function (): void {
    Permission::findOrCreate('ViewAny:Enquiry', 'web');
    Role::findByName('author', 'web')->givePermissionTo('ViewAny:Enquiry');
    $both = $this->createUserWithRole(['editor', 'author']);
    reviewGroup([$both], ['permission' => 'ViewAny:Enquiry']);
    // Set while editors could still see enquiries. The settings screen no longer lists it for them.
    reviewDefault('editor', [], peopleMayChange: false);

    $rules = new NotificationRules;
    $group = NotificationPeople::group('enquiries');

    expect($rules->roleMayReceive(reviewRole('editor'), $group))->toBeFalse()
        ->and($rules->choiceFor($both, $group)?->mayChange)->toBeTrue()
        ->and($rules->channelsFor($both, $group))->toBe(['mail']);
});

it('tells nobody about a site they do not work on, also when they may read the same thing on another', function (): void {
    config(['capell.install.mode' => 'embedded', 'auth.providers.users.model' => User::class]);
    [$here, $elsewhere] = [Site::factory()->create(), Site::factory()->create()];
    [$worksHere, $worksElsewhere] = [$this->createUser(), $this->createUser()];
    resolve(UserAccess::class)->assignOnSite($worksHere, $here, RoleTemplate::Author->value);
    resolve(UserAccess::class)->assignOnSite($worksElsewhere, $elsewhere, RoleTemplate::Author->value);
    reviewGroup([$worksHere, $worksElsewhere], ['permission' => 'ViewAny:Page', 'defaultChannels' => ['capell']]);

    SendToNotificationGroupAction::run(new class($here) extends Notification
    {
        use ChoosesNotificationChannels;

        public function __construct(private readonly Site $site) {}

        public function notificationGroup(): string
        {
            return 'enquiries';
        }

        public function mayBeReadBy(Model $person): bool
        {
            return CapellAbility::allowsOnSite($person, 'ViewAny:Page', $this->site);
        }

        /** @return array<string, string> */
        public function toDatabase(): array
        {
            return ['title' => 'A new enquiry'];
        }
    });

    expect(DB::table('notifications')->pluck('notifiable_id')->map(intval(...))->all())->toBe([$worksHere->getKey()]);
});

it('sends nothing to an account that was closed but kept', function (): void {
    reviewGroup([], ['namesThePerson' => true]);
    $open = $this->createUser();
    $closed = new class extends User
    {
        public function getMorphClass(): string
        {
            return new User()->getMorphClass();
        }

        public function trashed(): bool
        {
            return true;
        }
    };
    $closed->forceFill($open->getAttributes());

    expect(NotificationPeople::channels($open, 'enquiries'))->toBe(['mail'])
        ->and(NotificationPeople::channels($closed, 'enquiries'))->toBe([]);
});
