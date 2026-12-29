<?php

declare(strict_types=1);

use Capell\Admin\Actions\Notifications\ListAdminNotificationSubscriptionStateAction;
use Capell\Admin\Actions\Notifications\ResolveAdminNotificationRecipientsAction;
use Capell\Admin\Actions\Notifications\SaveNotificationChoicesAction;
use Capell\Admin\Actions\Notifications\SaveRoleNotificationDefaultAction;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Models\AdminNotificationSubscription;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\SlackConnection;
use Capell\Admin\Tests\Support\NotificationPeople;
use Capell\Admin\Tests\Support\NotificationsTable;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    NotificationsTable::create();
    Permission::findOrCreate('ViewAny:Enquiry', 'web');

    foreach (['super_admin', 'editor', 'author'] as $role) {
        Role::findOrCreate($role, 'web');
    }

    Role::findByName('editor', 'web')->givePermissionTo('ViewAny:Enquiry');
    Role::findByName('author', 'web')->givePermissionTo('ViewAny:Enquiry');
});

/**
 * @param  array<string, mixed>  $options
 * @param  Collection<int, User>|null  $recipients
 */
function notificationGroup(array $options = [], string $key = 'enquiries', ?Collection $recipients = null): void
{
    resolve(AdminNotificationGroupRegistry::class)->register(...[
        'key' => $key,
        'label' => 'New enquiries',
        'description' => 'Somebody wrote to the site.',
        'defaultRecipients' => static fn (): Collection => NotificationPeople::these($recipients ?? []),
        'channels' => ['capell', 'mail', 'slack'],
        'defaultChannels' => ['capell', 'mail'],
        'permission' => 'ViewAny:Enquiry',
        ...$options,
    ]);
}

/** @return list<string> */
function notificationChannelsOf(Model $person, string $key = 'enquiries'): array
{
    return NotificationPeople::channels($person, $key);
}

/** @param list<string> $channels */
function notificationRoleDefault(string $role, array $channels, bool $peopleMayChange = true, string $key = 'enquiries'): void
{
    AdminNotificationRoleDefault::query()->create([
        'role_key' => (string) Role::findByName($role, 'web')->getKey(),
        'group_key' => $key,
        'channels' => $channels,
        'people_may_change' => $peopleMayChange,
    ]);
}

it('sends what must be sent, whatever the person and their role chose', function (): void {
    $editor = $this->createUserWithRole('editor');
    notificationGroup(['mustBeSent' => true, 'defaultChannels' => ['mail'], 'permission' => null], 'sign_in_alerts', new Collection([$editor]));
    notificationRoleDefault('editor', [], key: 'sign_in_alerts');
    AdminNotificationSubscription::query()->create(['user_type' => $editor::class, 'user_id' => $editor->getKey(), 'group_key' => 'sign_in_alerts', 'subscribed' => false, 'channels' => []]);

    SaveNotificationChoicesAction::run($editor, $editor, ['sign_in_alerts' => []]);

    expect(notificationChannelsOf($editor, 'sign_in_alerts'))->toBe(['mail'])
        ->and(ResolveAdminNotificationRecipientsAction::run('sign_in_alerts')->modelKeys())->toBe([$editor->getKey()]);
});

it('counts account security as something that must be sent', function (): void {
    $author = $this->createUserWithRole('author');

    SaveNotificationChoicesAction::run($author, $author, [AdminNotificationGroupEnum::AccountSecurity->value => []]);

    expect(notificationChannelsOf($author, AdminNotificationGroupEnum::AccountSecurity->value))->toContain('mail');
});

it('follows the role and not the person when an administrator let nobody with the role change it', function (): void {
    $editor = $this->createUserWithRole('editor');
    notificationGroup();
    SaveNotificationChoicesAction::run($editor, $editor, ['enquiries' => ['capell']]);
    expect(notificationChannelsOf($editor))->toBe(['capell']);

    notificationRoleDefault('editor', ['mail'], peopleMayChange: false);
    SaveNotificationChoicesAction::run($editor, $editor, ['enquiries' => []]);

    expect(notificationChannelsOf($editor))->toBe(['mail']);
});

it('puts the choice of a person before the default of their role', function (): void {
    [$quiet, $follower] = [$this->createUserWithRole('editor'), $this->createUserWithRole('editor')];
    notificationGroup();
    notificationRoleDefault('editor', ['capell', 'mail']);

    SaveNotificationChoicesAction::run($quiet, $quiet, ['enquiries' => []]);

    expect(notificationChannelsOf($quiet))->toBe([])
        ->and(notificationChannelsOf($follower))->toBe(['capell', 'mail'])
        ->and(ResolveAdminNotificationRecipientsAction::run('enquiries')->modelKeys())->toBe([$follower->getKey()]);
});

it('puts the default of a role before the default of the group', function (): void {
    $editor = $this->createUserWithRole('editor');
    $author = $this->createUserWithRole('author');
    notificationGroup(recipients: new Collection([$editor]));
    expect(notificationChannelsOf($editor))->toBe(['capell', 'mail'])
        ->and(notificationChannelsOf($author))->toBe([]);

    notificationRoleDefault('editor', ['capell']);
    notificationRoleDefault('author', ['mail']);

    expect(notificationChannelsOf($editor))->toBe(['capell'])
        ->and(notificationChannelsOf($author))->toBe(['mail'])
        ->and(ResolveAdminNotificationRecipientsAction::run('enquiries', 'mail')->modelKeys())->toBe([$author->getKey()]);
});

it('sends what any role of a person sends when they have several', function (): void {
    $both = $this->createUserWithRole(['editor', 'author']);
    notificationGroup();
    notificationRoleDefault('editor', []);
    notificationRoleDefault('author', ['mail']);

    expect(notificationChannelsOf($both))->toBe(['mail']);
});

it('keeps the default of the group for a role nobody has set, beside one that is switched off', function (): void {
    $both = $this->createUserWithRole(['super_admin', 'editor']);
    notificationGroup(recipients: new Collection([$both]));
    notificationRoleDefault('editor', []);

    expect(notificationChannelsOf($both))->toBe(['capell', 'mail']);
});

it('keeps every yes and no from before there were channels, and sends nobody more than before', function (): void {
    [$byDefault, $optedOut, $optedIn, $neither] = array_map(fn (): User => $this->createUserWithRole('editor'), range(1, 4));
    notificationGroup(recipients: new Collection([$byDefault, $optedOut]));

    foreach ([[$optedOut, false], [$optedIn, true]] as [$person, $subscribed]) {
        // As an earlier release wrote it: without any channels.
        AdminNotificationSubscription::query()->create(['user_type' => $person::class, 'user_id' => $person->getKey(), 'group_key' => 'enquiries', 'subscribed' => $subscribed]);
    }

    SlackConnection::connect('https://hooks.slack.com/services/T0/B0/abc', '#website');

    expect(notificationChannelsOf($byDefault))->toBe(['capell', 'mail'])
        ->and(notificationChannelsOf($optedIn))->toBe(['capell', 'mail'])
        ->and(notificationChannelsOf($optedOut))->toBe([])
        ->and(notificationChannelsOf($neither))->toBe([])
        ->and(ResolveAdminNotificationRecipientsAction::run('enquiries')->modelKeys())->toEqualCanonicalizing([$byDefault->getKey(), $optedIn->getKey()]);
});

it('goes on as before while the new tables are not there yet', function (): void {
    [$byDefault, $optedOut] = [$this->createUserWithRole('editor'), $this->createUserWithRole('editor')];
    notificationGroup(recipients: new Collection([$byDefault, $optedOut]));
    AdminNotificationSubscription::query()->create(['user_type' => $optedOut::class, 'user_id' => $optedOut->getKey(), 'group_key' => 'enquiries', 'subscribed' => false]);

    Schema::drop(TableName::resolve('capell_admin_notification_role_defaults'));
    Schema::drop(TableName::resolve('capell_admin_notification_channels'));
    Schema::dropColumns(TableName::resolve('capell_admin_notification_subscriptions'), 'channels');

    expect(ResolveAdminNotificationRecipientsAction::run('enquiries')->modelKeys())->toBe([$byDefault->getKey()]);
});

it('never switches a newsletter on by a role, by the group or by an administrator', function (): void {
    $this->actingAsAdmin();
    $editor = $this->createUserWithRole('editor');
    notificationGroup(['channels' => ['mail'], 'defaultChannels' => [], 'onlyByChoice' => true, 'permission' => null], 'capell_newsletter', new Collection([$editor]));
    // Even a row that should not be there switches nothing on.
    notificationRoleDefault('editor', ['mail'], peopleMayChange: false, key: 'capell_newsletter');

    expect(notificationChannelsOf($editor, 'capell_newsletter'))->toBe([]);
    expect(fn (): mixed => SaveRoleNotificationDefaultAction::run($this->authenticatedUser(), (string) Role::findByName('editor', 'web')->getKey(), 'capell_newsletter', ['mail']))
        ->toThrow(InvalidArgumentException::class);

    SaveNotificationChoicesAction::run($this->authenticatedUser(), $editor, ['capell_newsletter' => ['mail']]);
    expect(notificationChannelsOf($editor, 'capell_newsletter'))->toBe([]);

    SaveNotificationChoicesAction::run($editor, $editor, ['capell_newsletter' => ['mail']]);
    expect(notificationChannelsOf($editor, 'capell_newsletter'))->toBe(['mail']);
});

it('sends nothing to somebody who may no longer receive it, whatever they or their role chose', function (): void {
    $editor = $this->createUserWithRole('editor');
    notificationGroup(recipients: new Collection([$editor]));
    notificationRoleDefault('editor', ['capell', 'mail']);
    SaveNotificationChoicesAction::run($editor, $editor, ['enquiries' => ['mail']]);
    expect(notificationChannelsOf($editor))->toBe(['mail']);

    Role::findByName('editor', 'web')->revokePermissionTo('ViewAny:Enquiry');

    expect(notificationChannelsOf(User::query()->whereKey($editor->getKey())->sole()))->toBe([])
        ->and(ResolveAdminNotificationRecipientsAction::run('enquiries')->all())->toBe([]);
});

it('stores nothing for a group the person may not receive', function (): void {
    $outsider = $this->createUser();
    notificationGroup();
    // Its extension does not say who may have it, so nobody can let themselves in.
    notificationGroup(['permission' => null], 'orders');

    SaveNotificationChoicesAction::run($outsider, $outsider, ['enquiries' => ['mail'], 'orders' => ['mail'], 'no_such_group' => ['mail']]);

    expect(AdminNotificationSubscription::query()->count())->toBe(0)
        ->and(ListAdminNotificationSubscriptionStateAction::run($outsider))->toBe([]);
});

it('lets somebody who may edit accounts switch on for themselves what its extension leaves to them', function (): void {
    notificationGroup(['permission' => null, 'channels' => null, 'defaultChannels' => []], 'every_chat');
    Permission::findOrCreate(ResourceEnum::User->permission('update'), 'web');
    Role::findByName('author', 'web')->givePermissionTo(ResourceEnum::User->permission('update'));
    [$superAdmin, $mayEditAccounts, $editor] = [$this->createUserWithRole('super_admin'), $this->createUserWithRole('author'), $this->createUserWithRole('editor')];

    foreach ([$superAdmin, $mayEditAccounts, $editor] as $person) {
        SaveNotificationChoicesAction::run($person, $person, ['every_chat' => ['*']]);
    }

    expect(ResolveAdminNotificationRecipientsAction::run('every_chat')->modelKeys())->toBe([$superAdmin->getKey(), $mayEditAccounts->getKey()]);
});

it('lets nobody change the choice of a person they may not edit', function (): void {
    $editor = $this->createUserWithRole('editor');
    $colleague = $this->createUserWithRole('editor');
    notificationGroup();

    expect(fn (): mixed => SaveNotificationChoicesAction::run($colleague, $editor, ['enquiries' => ['mail']]))->toThrow(AuthorizationException::class);
    expect(notificationChannelsOf($editor))->toBe([]);

    SaveNotificationChoicesAction::run($this->createUserWithRole('super_admin'), $editor, ['enquiries' => ['mail']]);
    expect(notificationChannelsOf($editor))->toBe(['mail']);
});

it('lets only a super admin set the default of a role', function (): void {
    notificationGroup();
    $role = (string) Role::findByName('editor', 'web')->getKey();

    expect(fn (): mixed => SaveRoleNotificationDefaultAction::run($this->createUserWithRole('editor'), $role, 'enquiries', ['mail']))->toThrow(AuthorizationException::class);
    expect(AdminNotificationRoleDefault::query()->count())->toBe(0);
});

it('leaves a choice for a channel alone while the channel is not connected', function (): void {
    $editor = $this->createUserWithRole('editor');
    notificationGroup();
    SlackConnection::connect('https://hooks.slack.com/services/T0/B0/abc', '#website');
    SaveNotificationChoicesAction::run($editor, $editor, ['enquiries' => ['slack']]);
    expect(notificationChannelsOf($editor))->toBe(['slack']);

    SlackConnection::disconnect();
    expect(notificationChannelsOf($editor))->toBe([]);
    SaveNotificationChoicesAction::run($editor, $editor, ['enquiries' => ['mail']]);
    SlackConnection::connect('https://hooks.slack.com/services/T0/B0/abc', '#website');

    expect(notificationChannelsOf($editor))->toBe(['mail', 'slack']);
});

it('goes on following the role after somebody saved without a change', function (): void {
    $editor = $this->createUserWithRole('editor');
    notificationGroup();
    notificationRoleDefault('editor', ['mail']);

    SaveNotificationChoicesAction::run($editor, $editor, ['enquiries' => ['mail']]);
    AdminNotificationRoleDefault::query()->update(['channels' => json_encode(['capell'])]);

    expect(notificationChannelsOf($editor))->toBe(['capell']);
});

it('refuses a group whose settings contradict each other', function (array $options): void {
    expect(fn () => notificationGroup($options))->toThrow(InvalidArgumentException::class);
})->with([
    'a default channel it does not list' => [['channels' => ['mail'], 'defaultChannels' => ['capell']]],
    'sent always, but by nothing' => [['mustBeSent' => true, 'defaultChannels' => []]],
    'a newsletter that starts by itself' => [['onlyByChoice' => true]],
]);
